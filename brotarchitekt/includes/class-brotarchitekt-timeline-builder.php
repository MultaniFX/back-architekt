<?php
/**
 * Zeitplan-Generator: Schritte mit Uhrzeiten, Dauern und Anleitungstexten.
 *
 * Drei Kuehlschrank-Varianten:
 * 1. Warm only   (<12h oder Roggen >75%)
 * 2. Cold stock   (12h+, "Normal": Anspringzeit → Kuehlschrank-Stockgare → Formen → warme Stueckgare)
 * 3. Cold proof   (12h+, "Direkt": warme Stockgare → Formen → Kuehlschrank-Stueckgare → direkt backen)
 *
 * Regelwerk-Quellen: F.1-F.9, C.3-C.6
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Brotarchitekt_Timeline_Builder {

	private Brotarchitekt_Recipe_Context $ctx;
	private Brotarchitekt_Baking_Profile $baking;

	/** @var list<array{time: int, label: string, duration: int, desc: string}> */
	private array $steps = [];

	/** Aktuelle Uhrzeit (Unix-Timestamp, wird fortgeschrieben) */
	private int $t;

	/** Zeitpunkt, an dem der Teig gemischt wird (Anspringzeit zaehlt ab hier). */
	private int $dough_start = 0;

	/**
	 * @return list<array{time: int, label: string, duration: int, desc: string, time_formatted: string, duration_formatted: string}>
	 */
	public function build( Brotarchitekt_Recipe_Context $ctx ): array {
		$this->ctx    = $ctx;
		$this->baking = new Brotarchitekt_Baking_Profile();
		$this->steps  = array();
		$this->t      = 0; // Relative Zeit: Start bei 0:00

		$from_fridge   = ! empty( $ctx->input['bakeFromFridge'] );
		$time_budget_h = (int) $ctx->input['timeBudget'];

		$ctx->log( 'Timeline', 'Zeitbudget', $time_budget_h . 'h gesamt (inkl. ST-Vorbereitung, ohne Vorstufen mit Minuszeit)' );

		// ── Phase 1: Vorbereitungen (ST, Bruehstueck, Kochstueck) ──
		$has_st_step = $this->add_sourdough_steps();
		$this->add_pre_doughs( $has_st_step );

		// ── Phase 2: Teigherstellung ──
		$this->dough_start = $this->t;
		$this->add_fermentolyse();
		$this->add_kneading();
		$sf_minutes = $this->add_stretch_fold();

		// ── Phase 3: Gaerung → Variante je nach Kuehlschrank-Modus ──
		$stockgare_total = $this->compute_stockgare_minutes();

		$ctx->log( 'Timeline', 'F.3: Stretch & Fold', 'S&F ' . $sf_minutes . ' min verbraucht' );
		$ctx->log( 'Timeline', 'F.4: Stockgare gesamt', $stockgare_total . ' min (davon S&F ' . $sf_minutes . ' min, Rest ' . max( 0, $stockgare_total - $sf_minutes ) . ' min)' );

		// Kalte Gare nur, wenn mindestens COLD_MIN_H Stunden ins Budget passen; sonst warm fuehren.
		$cold_done = false;
		if ( $ctx->uses_fridge && ! $from_fridge ) {
			$ctx->log( 'Timeline', 'F.6: Gaervariante', 'Kalte Stockgare (Normal) — uses_fridge=true, bakeFromFridge=false' );
			$cold_done = $this->build_cold_stock( $time_budget_h );
		} elseif ( $ctx->uses_fridge && $from_fridge ) {
			$ctx->log( 'Timeline', 'F.6: Gaervariante', 'Kalte Stueckgare (Direkt) — uses_fridge=true, bakeFromFridge=true' );
			$cold_done = $this->build_cold_proof( $stockgare_total, $sf_minutes, $time_budget_h );
		}
		if ( $ctx->uses_fridge && ! $cold_done ) {
			$ctx->cold_skipped = true;
			$ctx->log( 'Timeline', 'F.6: Gaervariante', 'Kalte Gare passt nicht ins Zeitbudget (< ' . self::COLD_MIN_H . 'h) → warm' );
			$this->build_warm_only( $stockgare_total, $sf_minutes );
		} elseif ( ! $ctx->uses_fridge ) {
			$ctx->log( 'Timeline', 'F.6: Gaervariante', 'Warm only — uses_fridge=false' );
			$this->build_warm_only( $stockgare_total, $sf_minutes );
		}

		// ── Phase 4: Backen ──
		$this->add_baking();

		// Zeitformatierung
		foreach ( $this->steps as &$s ) {
			$s['time_formatted']     = self::format_clock( (int) $s['time'] );
			$s['duration_formatted'] = self::format_duration( (int) $s['duration'] );
		}
		unset( $s );

		return $this->steps;
	}

	// ══════════════════════════════════════════════════
	// Phase 1: Vorbereitungen
	// ══════════════════════════════════════════════════

	/** Uhrzeit relativ zum Start, auch negativ (Vorstufen vor 0:00). */
	public static function format_clock( int $sec ): string {
		$sign = $sec < 0 ? '-' : '';
		$min  = intdiv( abs( $sec ), 60 );
		return sprintf( '%s%d:%02d', $sign, intdiv( $min, 60 ), $min % 60 );
	}

	public static function format_duration( int $min ): string {
		if ( $min < 60 ) {
			return $min . ' min';
		}
		return intdiv( $min, 60 ) . ' h' . ( $min % 60 ? ' ' . ( $min % 60 ) . ' min' : '' );
	}

	/**
	 * Sauerteig-Schritt (Regelwerk C.2/C.3/C.4/C.6).
	 *
	 * @return bool true, wenn ein Sauerteig-Schritt Zeit braucht (nicht aktiv).
	 */
	private function add_sourdough_steps(): bool {
		$ctx           = $this->ctx;
		$plan          = $ctx->sourdough_plan();
		$time_budget_h = (int) $ctx->input['timeBudget'];

		if ( $plan === null ) {
			return false;
		}
		if ( $plan['type'] === 'ready' ) {
			$ctx->log( 'Timeline', 'C.6: ST bereit', 'Auffrischung + Ansetzen entfallen' );
			return false;
		}

		// Inaktiver Sauerteig wird EINMAL aufgefrischt; diese Auffrischung ist zugleich
		// der Sauerteig fuer den Teig. Zweistufig nur nach C.3.
		$flour = $ctx->sourdough_flour_label;
		if ( $plan['type'] === 'two_stage' ) {
			$this->step(
				__( 'Sauerteig Stufe 1', 'brotarchitekt' ),
				960,
				/* translators: %s: Mehlsorte */
				sprintf( __( 'Anstellgut mit Mehl und Wasser im Verhältnis 1:10:10 mischen (Mengen siehe Zutaten, Mehl: %s). 16 Stunden bei 23–24 °C reifen lassen.', 'brotarchitekt' ), $flour )
			);
			$this->step(
				__( 'Sauerteig Stufe 2', 'brotarchitekt' ),
				240,
				/* translators: %s: Mehlsorte */
				sprintf( __( 'Sauerteig aus Stufe 1 mit Mehl und Wasser im Verhältnis 1:1:1,2 mischen (Mengen siehe Zutaten, Mehl: %s). 4 Stunden bei 20–21 °C reifen lassen.', 'brotarchitekt' ), $flour ),
				false // parallele Steps folgen
			);
			$ctx->log( 'Timeline', 'C.3: Zweistufiger Roggensauer', 'Stufe 1 16h (1:10:10) + Stufe 2 4h (1:1:1,2)' );
			return true;
		}

		$ratio = Brotarchitekt_Recipe_Context::ratio_label( $plan['ratio'] );
		$hours = intdiv( $plan['minutes'], 60 );
		$this->step(
			__( 'Sauerteig ansetzen', 'brotarchitekt' ),
			$plan['minutes'],
			sprintf(
				/* translators: 1: Mehlsorte, 2: Verhaeltnis Anstellgut:Mehl:Wasser, 3: Stunden */
				__( 'Anstellgut mit %1$s und Wasser im Verhältnis %2$s (Anstellgut:Mehl:Wasser) mischen und ca. %3$d Stunden bei 23–24 °C reifen lassen, bis er deutlich aufgegangen ist. Das ist der Sauerteig für den Teig.', 'brotarchitekt' ),
				$flour,
				$ratio,
				$hours
			),
			false // Zeit NICHT vorruecken — parallele Steps folgen
		);
		$ctx->log( 'Timeline', 'C.6: ST-Auffrischung', $time_budget_h . 'h → eine Stufe ' . $ratio . ', ' . $hours . 'h' );
		return true;
	}

	/**
	 * Bruehstueck und Kochstueck werden immer zusammen angesetzt.
	 * Mit Sauerteig-Schritt laufen sie parallel dazu. Ohne Sauerteig bekommen sie eine
	 * Minuszeit (-2:00): sie stehen vor dem eigentlichen Start und zaehlen nicht zum Zeitbudget.
	 */
	private function add_pre_doughs( bool $has_st_step ): void {
		$ctx   = $this->ctx;
		$items = array();
		if ( ! empty( $ctx->input['extras'] ) && $ctx->bruehstueck_available ) {
			$items[] = array(
				__( 'Brühstück ansetzen', 'brotarchitekt' ),
				__( 'Extras mit kochendem Wasser übergießen, quellen und abkühlen lassen (mind. 2 Stunden).', 'brotarchitekt' ),
			);
		}
		if ( $ctx->has_kochstueck ) {
			$items[] = array(
				__( 'Kochstück zubereiten (Tangzhong)', 'brotarchitekt' ),
				/* translators: %s: Mehlsorte */
				sprintf( __( '%s und Wasser im Topf unter Rühren auf 65°C erhitzen bis die Masse puddingartig eindickt. Abkühlen lassen (mind. 2 Stunden gesamt).', 'brotarchitekt' ), $ctx->kochstueck_flour_label ),
			);
		}
		if ( empty( $items ) ) {
			if ( $has_st_step ) {
				$this->advance_past_parallel(); // Teig wartet auf den Sauerteig
			}
			return;
		}

		if ( $has_st_step ) {
			foreach ( $items as $item ) {
				$this->step_parallel( $item[0], 120, $item[1] );
			}
			$this->advance_past_parallel();
			return;
		}

		$saved_t = $this->t;
		$this->t = -120 * 60;
		foreach ( $items as $item ) {
			$this->step_parallel( $item[0], 120, $item[1] . ' ' . __( 'Kann mindestens 2 Stunden, aber auch bis zu 12 Stunden vorher zubereitet werden (z. B. am Vorabend).', 'brotarchitekt' ) );
		}
		$this->t = $saved_t;
		$ctx->log( 'Timeline', 'E: Vorstufen', 'Kein Sauerteig-Schritt → Brueh-/Kochstueck bei -2:00 (2-12h vorher moeglich)' );
	}

	/** Fermentolyse (Fix 3: nur bei Dinkel/Urkorn >= 60% oder Vollkorn >= 60%). */
	private function add_fermentolyse(): void {
		if ( ! $this->needs_fermentolyse() ) {
			return;
		}
		$this->step(
			__( 'Fermentolyse', 'brotarchitekt' ),
			15,
			__( 'Mehl und Wasser mit Triebmittel grob vermischen. Noch kein Salz! 15 Minuten ruhen lassen.', 'brotarchitekt' )
		);
	}

	/** Kneten/Mischen (Regelwerk F.2). */
	private function add_kneading(): void {
		$ctx = $this->ctx;

		if ( $ctx->rye_share >= 75 ) {
			$this->step(
				__( 'Teig mischen (Roggen)', 'brotarchitekt' ),
				4,
				__( 'Alle Zutaten in einer Schüssel 3–5 Minuten kräftig zusammenrühren. Roggenteig nicht kneten wie Weizen.', 'brotarchitekt' )
			);
		} else {
			$this->step(
				__( 'Kneten', 'brotarchitekt' ),
				12,
				__( 'Teig auf bemehlte Fläche geben. 2–3 min langsam, dann 2–3 min kräftiger kneten. Salz zugeben, weitere 4–8 min kneten bis glatt und elastisch.', 'brotarchitekt' )
			);
		}
	}

	/**
	 * Stretch & Fold (Fix 8: innerhalb der Stockgare).
	 *
	 * Regelwerk F.3: 3 Runden im Abstand von 15 min, nicht bei Roggen >= 75%.
	 * Die erste Runde kommt nach 15 min Teigruhe, nach der letzten geht es
	 * ohne Wartezeit mit der Stockgare weiter.
	 *
	 * @return int Verbrauchte Minuten (50 oder 0)
	 */
	private function add_stretch_fold(): int {
		if ( $this->ctx->rye_share >= 75 ) {
			return 0;
		}

		$fold_min = 5;
		for ( $i = 1; $i <= 3; $i++ ) {
			$this->t += 15 * 60;
			if ( 1 === $i ) {
				$desc = __( 'Nach dem Kneten 15 Min abgedeckt ruhen lassen. Dann den Teig in der Schüssel lassen, mit nassen Händen eine Seite hochziehen, zur Mitte falten. Schüssel 90° drehen, wiederholen. 4x (Nord, Süd, Ost, West). Abdecken, nach 15 Min folgt die nächste Runde.', 'brotarchitekt' );
			} elseif ( 3 === $i ) {
				$desc = __( 'Letzte Runde: eine Seite hochziehen, zur Mitte falten. Schüssel 90° drehen, wiederholen. 4x (Nord, Süd, Ost, West). Abdecken, danach direkt weiter mit der Stockgare – keine zusätzliche Wartezeit.', 'brotarchitekt' );
			} else {
				$desc = __( 'Teig in der Schüssel: eine Seite hochziehen, zur Mitte falten. Schüssel 90° drehen, wiederholen. 4x (Nord, Süd, Ost, West). Abdecken, nach 15 Min folgt die nächste Runde.', 'brotarchitekt' );
			}
			$this->step(
				sprintf( __( 'Stretch & Fold Runde %d', 'brotarchitekt' ), $i ),
				$fold_min,
				$desc,
				false
			);
		}
		$this->t += $fold_min * 60;

		return 45 + $fold_min;
	}

	// ══════════════════════════════════════════════════
	// Phase 3: Gaerungsvarianten
	// ══════════════════════════════════════════════════

	/**
	 * Variante 1: Kein Kuehlschrank (<12h oder Roggen >75%).
	 *
	 * Ablauf: [S&F bereits gelaufen] → Restliche Stockgare → Formen → Warme Stueckgare
	 */
	private function build_warm_only( int $stockgare_total, int $sf_minutes ): void {
		$ctx = $this->ctx;

		// Restliche Stockgare (S&F-Zeit schon abgelaufen, Fix 8)
		$rest = max( 0, $stockgare_total - $sf_minutes );
		if ( $rest > 0 ) {
			$label = $sf_minutes > 0
				? __( 'Restliche Stockgare', 'brotarchitekt' )
				: __( 'Stockgare', 'brotarchitekt' );
			$this->step( $label, $rest, __( 'Teig abdecken und gehen lassen.', 'brotarchitekt' ) );
		}

		// Formen
		$this->add_forming();

		// Warme Stueckgare
		$stueck_min = $ctx->rye_share >= 75 ? 150 : 90;
		$desc = $ctx->rye_share >= 75
			? __( 'Brot im Gärkörbchen gehen lassen. Fertig wenn feine Risse im Mehl auf der Oberfläche sichtbar werden.', 'brotarchitekt' )
			: __( 'Geformtes Brot abdecken und gehen lassen. Fingertest: Delle soll langsam zurückgehen.', 'brotarchitekt' );

		$this->step( __( 'Stückgare', 'brotarchitekt' ), $stueck_min, $desc );
	}

	/**
	 * Variante 2: Kalte Stockgare, "Normal" (Fix 10).
	 *
	 * Ablauf: [S&F] → Anspringzeit (warm) → Kalte Stockgare (Kuehlschrank) → Formen → Warme Stueckgare
	 *
	 * Regelwerk F.4 (Kalte Stockgare) + F.6 (Kuehlschrank-Logik)
	 */
	/** Kalte Gare: mindestens 6 h, Rest aus dem Zeitbudget. */
	private const COLD_MIN_H = 6;

	private function build_cold_stock( int $time_budget_h ): bool {
		$ctx = $this->ctx;

		// ── Rückwärtsrechnung: verfügbare Zeit für kalte Stockgare ──
		$formen_min     = 10;
		$akklim_min     = 30;  // Akklimatisierung nach Kühlschrank
		$stueckgare_min = 120; // mind. 2h Stückgare nach Kälte, Vorheizen läuft parallel
		$bake_min       = $this->baking->get_duration( $ctx );
		$budget_min     = $time_budget_h * 60;
		$fixed_after    = $formen_min + $akklim_min + $stueckgare_min + $bake_min;

		// Anspringzeit zaehlt ab Teigbeginn: Fermentolyse, Kneten und Stretch & Fold sind schon enthalten.
		$since_dough_min = intdiv( $this->t - $this->dough_start, 60 );
		$elapsed_min     = intdiv( $this->t, 60 );
		$cold_estimate_h = intdiv( $budget_min - $elapsed_min - $fixed_after - 120, 60 );
		$anspring_min    = $this->compute_anspringzeit( $time_budget_h, max( self::COLD_MIN_H, $cold_estimate_h ) );
		$anspring_rest   = max( 0, $anspring_min - $since_dough_min );

		$available_for_cold = $budget_min - $elapsed_min - $anspring_rest - $fixed_after;
		if ( intdiv( $available_for_cold, 60 ) < self::COLD_MIN_H ) {
			return false;
		}
		$cold_hours = intdiv( $available_for_cold, 60 );

		$ctx->log( 'Timeline', 'F.6: Anspringzeit', $anspring_min . ' min ab Teigbeginn, davon ' . $since_dough_min . ' min Kneten/S&F → Rest ' . $anspring_rest . ' min' );
		$ctx->log( 'Timeline', 'F.6: Kalte Stockgare', floor( $available_for_cold / 60 ) . 'h verfuegbar → ' . $cold_hours . 'h (min ' . self::COLD_MIN_H . 'h)' );

		if ( $anspring_rest > 0 ) {
			$this->step(
				__( 'Anspringzeit (warm)', 'brotarchitekt' ),
				$anspring_rest,
				__( 'Teig abgedeckt bei Raumtemperatur anspringen lassen, bevor er in den Kühlschrank kommt. Die Anspringzeit zählt ab dem Kneten – Kneten und Stretch & Fold sind schon eingerechnet.', 'brotarchitekt' )
			);
		}

		$this->step(
			__( 'Stockgare im Kühlschrank', 'brotarchitekt' ),
			$cold_hours * 60,
			/* translators: %d: Stunden */
			sprintf( __( 'Teig abgedeckt %d Stunden im Kühlschrank (4–5°C) gehen lassen.', 'brotarchitekt' ), $cold_hours ) . $this->cold_hint( $cold_hours )
		);

		$this->step(
			__( 'Akklimatisieren', 'brotarchitekt' ),
			$akklim_min,
			__( 'Teig aus dem Kühlschrank nehmen und 30 Minuten bei Raumtemperatur akklimatisieren lassen.', 'brotarchitekt' )
		);

		$this->add_forming();

		// Warme Stückgare (mind. 2h nach Kälte, Regelwerk F.5)
		$this->step(
			__( 'Stückgare (warm)', 'brotarchitekt' ),
			$stueckgare_min,
			__( 'Geformtes Brot abdecken und mind. 2 Stunden bei Raumtemperatur gehen lassen. Fingertest: Delle soll langsam zurückgehen.', 'brotarchitekt' )
		);
		return true;
	}

	/**
	 * Variante 3: Direkt aus Kuehlschrank.
	 *
	 * Ablauf: [S&F] → Warme Stockgare → Formen → Kalte Stueckgare (Restbudget, mind. 6h) → Direkt backen
	 */
	private function build_cold_proof( int $stockgare_total, int $sf_minutes, int $time_budget_h ): bool {
		$ctx  = $this->ctx;
		$rest = max( 0, $stockgare_total - $sf_minutes );
		// Restbudget bis zum Backen; vorgeheizt wird waehrend der letzten Minuten im Kuehlschrank.
		$bake_min  = $this->baking->get_duration( $ctx );
		$available = $time_budget_h * 60 - intdiv( $this->t, 60 ) - $rest - 10 - $bake_min;
		if ( intdiv( $available, 60 ) < self::COLD_MIN_H ) {
			return false;
		}
		$cold_hours = intdiv( $available, 60 );
		if ( $rest > 0 ) {
			$this->step(
				__( 'Restliche Stockgare', 'brotarchitekt' ),
				$rest,
				__( 'Teig abdecken und gehen lassen.', 'brotarchitekt' )
			);
		}

		$this->step(
			__( 'Formen', 'brotarchitekt' ),
			10,
			__( 'Teig zur Mitte falten, umdrehen, zu Kugel formen. In bemehltes Gärkörbchen legen.', 'brotarchitekt' )
		);

		$ctx->log( 'Timeline', 'F.6: Kalte Stueckgare', floor( $available / 60 ) . 'h verfuegbar → ' . $cold_hours . 'h (min ' . self::COLD_MIN_H . 'h)' );

		$this->step(
			__( 'Stückgare im Kühlschrank', 'brotarchitekt' ),
			$cold_hours * 60,
			/* translators: %d: Stunden */
			sprintf( __( 'Geformtes Brot abgedeckt %d Stunden im Kühlschrank lassen. Direkt aus dem Kühlschrank backen.', 'brotarchitekt' ), $cold_hours ) . $this->cold_hint( $cold_hours )
		);
		return true;
	}

	/** Hinweis bei kurzer kalter Gare: Uebernacht mit 8-10 h ist ebenso gut. */
	private function cold_hint( int $cold_hours ): string {
		return $cold_hours < 10
			? ' ' . __( 'Hinweis: Für eine Übernachtgare sind auch 8 Stunden kein Problem, die kalte Gare kann auf bis zu 10 Stunden verlängert werden.', 'brotarchitekt' )
			: '';
	}

	// ══════════════════════════════════════════════════
	// Phase 4: Backen
	// ══════════════════════════════════════════════════

	private function add_baking(): void {
		$ctx = $this->ctx;

		// Ofen vorheizen — startet WÄHREND der Stückgare, so dass er fertig ist wenn gebacken wird
		$preheat = $this->baking->get_preheat( $ctx );
		$preheat_start = max( 0, $this->t - $preheat * 60 );
		$method        = $ctx->input['backMethod'];
		if ( $method === 'pot' ) {
			/* translators: %d: Minuten */
			$preheat_desc = sprintf( __( 'Topf mit Deckel im Ofen mit aufheizen (%d Min).', 'brotarchitekt' ), $preheat );
		} elseif ( $method === 'tray' ) {
			/* translators: %d: Minuten */
			$preheat_desc = sprintf( __( 'Backblech im Ofen vorheizen (%d Min).', 'brotarchitekt' ), $preheat );
		} elseif ( $method === 'steel' ) {
			/* translators: %d: Minuten */
			$preheat_desc = sprintf( __( 'Backstahl im Ofen vorheizen (%d Min).', 'brotarchitekt' ), $preheat );
		} else {
			/* translators: %d: Minuten */
			$preheat_desc = sprintf( __( 'Backstein im Ofen vorheizen (%d Min).', 'brotarchitekt' ), $preheat );
		}

		$this->steps[] = array(
			'time'     => $preheat_start,
			'label'    => __( 'Ofen vorheizen', 'brotarchitekt' ),
			'duration' => $preheat,
			'desc'     => $preheat_desc,
		);
		// $this->t bleibt unverändert — Vorheizen läuft parallel zur Stückgare

		// Backen
		$bake_min = $this->baking->get_duration( $ctx );
		$this->step(
			__( 'Backen', 'brotarchitekt' ),
			$bake_min,
			__( 'Brot einschießen. Mit Schwaden/Dampf starten, dann Temperatur reduzieren.', 'brotarchitekt' )
		);

		// Auskuehlen
		$this->steps[] = array(
			'time'     => $this->t,
			'label'    => __( 'Auskühlen', 'brotarchitekt' ),
			'duration' => 45,
			'desc'     => $ctx->rye_share >= 75
				? __( 'Mind. 24 Stunden liegen lassen, bevor angeschnitten wird!', 'brotarchitekt' )
				: __( '30–60 Min auf Gitter auskühlen lassen.', 'brotarchitekt' ),
		);
	}

	// ══════════════════════════════════════════════════
	// Berechnungs-Helpers
	// ══════════════════════════════════════════════════

	/**
	 * Stockgare-Dauer (GESAMT inkl. S&F-Anteil) nach Triebmittel.
	 *
	 * Regelwerk F.4: Tabellen nach Hefe-%, ST-% und Roggen-Anteil.
	 */
	private function compute_stockgare_minutes(): int {
		$ctx = $this->ctx;
		$result = 0;
		$rule   = '';

		if ( $ctx->rye_share >= 75 ) {
			// Regelwerk C.5 / F.4: Roggen-Stockgare nach ST-Anteil
			if ( $ctx->sourdough_pct >= 40 ) {
				$result = 30;
				$rule = 'Roggen ≥75%, ST ≥40% → 30 min';
			} elseif ( $ctx->sourdough_pct >= 25 ) {
				$result = 60;
				$rule = 'Roggen ≥75%, ST ≥25% → 60 min';
			} else {
				$result = 120;
				$rule = 'Roggen ≥75%, ST <25% → 120 min';
			}
		} else {
			$has_st   = $ctx->sourdough_pct > 0;
			$has_hefe = $ctx->yeast_pct > 0 || $ctx->beginner_yeast_pct > 0;

			if ( $has_st && ! $has_hefe ) {
				// Reiner Sauerteig (F.4 "Mit Sauerteig pur")
				if ( $ctx->sourdough_pct >= 20 ) {
					$result = 150;
					$rule = 'ST pur ≥20% → 150 min';
				} elseif ( $ctx->sourdough_pct >= 15 ) {
					$result = 210;
					$rule = 'ST pur ≥15% → 210 min';
				} elseif ( $ctx->sourdough_pct >= 10 ) {
					$result = 270;
					$rule = 'ST pur ≥10% → 270 min';
				} else {
					$result = 330;
					$rule = 'ST pur <10% → 330 min';
				}
			} elseif ( $has_st && $has_hefe ) {
				// Hybrid oder Anfaenger-Hefe (F.4 "Mit ST + minimaler Hefe")
				if ( $ctx->sourdough_pct >= 20 ) {
					$result = 120;
					$rule = 'ST+Hefe ≥20% → 120 min';
				} elseif ( $ctx->sourdough_pct >= 15 ) {
					$result = 180;
					$rule = 'ST+Hefe ≥15% → 180 min';
				} elseif ( $ctx->sourdough_pct >= 10 ) {
					$result = 240;
					$rule = 'ST+Hefe ≥10% → 240 min';
				} elseif ( $ctx->sourdough_pct >= 7.5 ) {
					$result = 300;
					$rule = 'ST+Hefe ≥7.5% → 300 min';
				} else {
					$result = 360;
					$rule = 'ST+Hefe <7.5% → 360 min';
				}
			} else {
				// Nur Hefe (F.4 "Mit Hefe")
				if ( $ctx->yeast_pct >= 1.0 ) {
					$result = 105;
					$rule = 'Hefe ≥1% → 105 min';
				} elseif ( $ctx->yeast_pct >= 0.3 ) {
					$result = 180;
					$rule = 'Hefe ≥0.3% → 180 min';
				} else {
					$result = 300;
					$rule = 'Hefe <0.3% → 300 min';
				}
			}
		}

		$ctx->log( 'Timeline', 'F.4: Stockgare-Regel', $rule . ' (ST ' . $ctx->sourdough_pct . '%, Hefe ' . $ctx->yeast_pct . '%, Roggen ' . $ctx->rye_share . '%)' );
		return $result;
	}

	/**
	 * Anspringzeit (warm, vor Kuehlschrank).
	 *
	 * Regelwerk F.4: 8h kalt → 120 min, 12h kalt → 90 min, 16h+ kalt → 60 min.
	 */
	private function compute_anspringzeit( int $time_budget_h, int $cold_hours ): int {
		if ( $cold_hours >= 16 ) {
			$result = 60;
			$rule = '≥16h kalt → 60 min';
		} elseif ( $cold_hours >= 12 ) {
			$result = 90;
			$rule = '≥12h kalt → 90 min';
		} else {
			$result = 120;
			$rule = '<12h kalt → 120 min';
		}

		$this->ctx->log( 'Timeline', 'F.4: Anspringzeit', $rule . ' (Kühlschrank ' . $cold_hours . 'h, Budget ' . $time_budget_h . 'h)' );
		return $result;
	}

	/**
	 * Fermentolyse noetig? (Fix 3)
	 *
	 * Regelwerk F.1: Pflicht bei Dinkel/Urkorn >= 60% oder Vollkorn >= 60%.
	 */
	private function needs_fermentolyse(): bool {
		$ancient_share  = 0;
		$vollkorn_share = 0;

		foreach ( $this->ctx->flour_breakdown as $id => $pct ) {
			$grain = explode( '_', $id, 2 )[0];
			if ( in_array( $grain, array( 'spelt', 'emmer', 'einkorn', 'kamut' ), true ) ) {
				$ancient_share += $pct;
			}
			if ( strpos( $id, '_Vollkorn' ) !== false ) {
				$vollkorn_share += $pct;
			}
		}

		$needs = $ancient_share >= 60 || $vollkorn_share >= 60;
		$this->ctx->log( 'Timeline', 'F.1: Fermentolyse', 'Dinkel/Urkorn ' . $ancient_share . '%, Vollkorn ' . $vollkorn_share . '% → ' . ( $needs ? 'Ja' : 'Nein' ) );
		return $needs;
	}

	// ══════════════════════════════════════════════════
	// Step-Helpers
	// ══════════════════════════════════════════════════

	/** Schritt hinzufuegen und Zeit vorruecken. */
	private function step( string $label, int $duration_min, string $desc, bool $advance = true ): void {
		$this->steps[] = array(
			'time'     => $this->t,
			'label'    => $label,
			'duration' => $duration_min,
			'desc'     => $desc,
		);
		if ( $advance ) {
			$this->t += $duration_min * 60;
		}
	}

	/** Paralleler Schritt (gleicher Zeitpunkt, keine Zeitvorrueckung). */
	private function step_parallel( string $label, int $duration_min, string $desc ): void {
		$this->step( $label, $duration_min, $desc, false );
	}

	/**
	 * Zeit vorruecken bis nach dem laengsten parallelen Schritt.
	 *
	 * Sucht den letzten Schritt ohne advance und findet die laengste Dauer seit dessen Startzeit.
	 */
	private function advance_past_parallel(): void {
		if ( empty( $this->steps ) ) {
			return;
		}

		// Finde die frueheste parallele Startzeit und die laengste Gesamtdauer
		$max_end = $this->t;
		foreach ( $this->steps as $s ) {
			$end = $s['time'] + $s['duration'] * 60;
			if ( $end > $max_end ) {
				$max_end = $end;
			}
		}

		$this->t = $max_end;
	}

	/** Formen-Schritt (DRY fuer alle Varianten). */
	private function add_forming(): void {
		$desc = $this->ctx->rye_share >= 75
			? __( 'Hände und Fläche anfeuchten. Teig vorsichtig zu Laib oder Kugel formen. In bemehltes Gärkörbchen legen.', 'brotarchitekt' )
			: __( 'Teig zur Mitte falten, umdrehen, zu Kugel formen. Spannung auf der Oberfläche aufbauen.', 'brotarchitekt' );

		$this->step( __( 'Formen', 'brotarchitekt' ), 10, $desc );
	}
}
