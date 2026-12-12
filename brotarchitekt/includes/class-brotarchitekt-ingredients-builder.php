<?php
/**
 * Zutatenliste: Sauerteig, Kochstueck, Bruehstueck, Hauptteig.
 *
 * Regelwerk-Quellen: C.1-C.2, D.5, E.1-E.5
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Brotarchitekt_Ingredients_Builder {

	private Brotarchitekt_Recipe_Context $ctx;

	/**
	 * @return array<string, array{label: string, items: list<array{name: string, amount: int|float, unit: string, percent?: float}>}>
	 */
	public function build( Brotarchitekt_Recipe_Context $ctx ): array {
		$this->ctx = $ctx;

		// Mehlmengen pro Sorte (Arbeitskopie, wird durch Abzuege veraendert)
		$flour_amounts = array();
		foreach ( $ctx->flour_breakdown as $id => $pct ) {
			$g = round( $ctx->total_flour * $pct / 100, 0 );
			if ( $g > 0 ) {
				$flour_amounts[ $id ] = $g;
			}
		}

		$extras_weight = $this->get_extras_weight( $ctx );
		$salt_base     = $ctx->total_flour + $extras_weight;
		$salt          = round( $salt_base * 0.02, 0 );
		$ctx->log( 'Ingredients', 'Salz', 'Salz: 2% von (' . $ctx->total_flour . 'g Mehl + ' . $extras_weight . 'g Extras = ' . $salt_base . 'g) = ' . $salt . 'g' );
		$water_main = $ctx->water_total;
		$groups     = array();

		// ── Kochstueck (Tangzhong, Regelwerk E.1) – vor dem Sauerteig, damit es sein Urkorn-Mehl zuerst bekommt ──
		if ( $ctx->has_kochstueck ) {
			$kochstueck_mehl  = round( $ctx->total_flour * 0.04, 0 );
			$kochstueck_water = $kochstueck_mehl * 5;
			$water_main      -= $kochstueck_water;
			$taken            = $this->subtract_flour_from_grains( $flour_amounts, array( 'spelt', 'emmer', 'einkorn', 'kamut' ), $kochstueck_mehl );
			$label            = $this->flour_label( $taken, __( 'Mehl', 'brotarchitekt' ) );
			$ctx->kochstueck_flour_label = $label;

			$ctx->log( 'Ingredients', 'E.1: Kochstueck', $label . ' ' . $kochstueck_mehl . 'g (4%), Wasser ' . $kochstueck_water . 'g (1:5), Hauptwasser -' . $kochstueck_water . 'g' );

			$groups['kochstueck'] = array(
				'label' => __( 'Kochstück (Tangzhong)', 'brotarchitekt' ),
				'items' => array(
					array( 'name' => $label, 'amount' => $kochstueck_mehl, 'unit' => 'g', 'percent' => $this->pct( $kochstueck_mehl ) ),
					array( 'name' => __( 'Wasser', 'brotarchitekt' ), 'amount' => $kochstueck_water, 'unit' => 'g', 'percent' => $this->pct( $kochstueck_water ) ),
				),
			);
		}

		// ── Sauerteig ──
		$plan = $ctx->sourdough_plan();
		if ( $plan !== null ) {
			$st_types = Brotarchitekt_Data::get_sourdough_types();
			$st       = $st_types[ $ctx->input['sourdoughType'] ] ?? $st_types['rye'];
			$st_flour = round( $ctx->total_flour * ( $ctx->sourdough_pct / 100 ), 0 );

			// C.1: ST-Mehl kommt aus dem passenden Getreide; fehlt es im Rezept, zaehlt es als
			// zusaetzliches Mehl dieser Sorte und wird bei den anderen Mehlen abgezogen.
			$taken   = $this->subtract_flour_from_grains( $flour_amounts, array( $st['flour_grain'] ), $st_flour );
			$missing = $st_flour - array_sum( $taken );
			$label   = $this->flour_label( $taken, '' );
			if ( $missing > 0 ) {
				$this->subtract_flour_from_grains( $flour_amounts, null, $missing );
				$default = Brotarchitekt_Data::get_flour_label( $st['flour_grain'] . '_' . self::DEFAULT_TYPE[ $st['flour_grain'] ] );
				$label   = $label === '' ? $default : $label . ', ' . $default;
			}
			$ctx->sourdough_flour_label = $label;
			/* translators: %s: Sauerteig-Typ */
			$asg = sprintf( __( 'Anstellgut (%s)', 'brotarchitekt' ), $st['name'] );
			/* translators: %d: Stufe */
			$stage = fn( $n ) => sprintf( __( 'Stufe %d: ', 'brotarchitekt' ), $n );

			if ( $plan['type'] === 'ready' ) {
				$st_water = round( $st_flour * ( ( $st['ta'] - 100 ) / 100 ), 0 );
				$items    = array(
					array(
						/* translators: 1: ST-Typ, 2: Mehl g, 3: Mehlsorte, 4: Wasser g */
						'name'    => sprintf( __( 'Aktiver %1$s (darin %2$d g %3$s + %4$d g Wasser)', 'brotarchitekt' ), $st['name'], $st_flour, $label, $st_water ),
						'amount'  => $st_flour + $st_water,
						'unit'    => 'g',
						'percent' => $this->pct( $st_flour + $st_water ),
					),
				);
			} elseif ( $plan['type'] === 'two_stage' ) {
				// C.3: Stufe 2 = ST1 : Mehl : Wasser 1 : 1 : 1,2 → Stufe 1 traegt ein Drittel des Mehls.
				$f1       = round( $st_flour / 3, 0 );
				$w1       = $f1;
				$a1       = round( $f1 / 10, 0 );
				$f2       = $st_flour - $f1;
				$w2       = round( $f2 * 1.2, 0 );
				$st_water = $w1 + $w2;
				$water    = __( 'Wasser', 'brotarchitekt' );
				$items    = array(
					array( 'name' => $stage( 1 ) . $asg, 'amount' => $a1, 'unit' => 'g', 'percent' => $this->pct( $a1 ) ),
					array( 'name' => $stage( 1 ) . $label, 'amount' => $f1, 'unit' => 'g', 'percent' => $this->pct( $f1 ) ),
					array( 'name' => $stage( 1 ) . $water, 'amount' => $w1, 'unit' => 'g', 'percent' => $this->pct( $w1 ) ),
					array( 'name' => $stage( 2 ) . $label, 'amount' => $f2, 'unit' => 'g', 'percent' => $this->pct( $f2 ) ),
					array( 'name' => $stage( 2 ) . $water, 'amount' => $w2, 'unit' => 'g', 'percent' => $this->pct( $w2 ) ),
				);
			} else {
				list( $ra, $rm, $rw ) = $plan['ratio'];
				$a        = round( $st_flour * $ra / $rm, 0 );
				$st_water = round( $st_flour * $rw / $rm, 0 );
				$items    = array(
					array( 'name' => $asg, 'amount' => $a, 'unit' => 'g', 'percent' => $this->pct( $a ) ),
					array( 'name' => $label, 'amount' => $st_flour, 'unit' => 'g', 'percent' => $this->pct( $st_flour ) ),
					array( 'name' => __( 'Wasser', 'brotarchitekt' ), 'amount' => $st_water, 'unit' => 'g', 'percent' => $this->pct( $st_water ) ),
				);
			}
			$water_main -= $st_water;
			$ctx->log( 'Ingredients', 'C.1: Sauerteig', 'ST-Mehl ' . $st_flour . 'g ' . $label . ' (' . $ctx->sourdough_pct . '% von ' . $ctx->total_flour . 'g), ST-Wasser ' . $st_water . 'g, Hauptwasser -' . $st_water . 'g' );
			$groups['sourdough'] = array( 'label' => __( 'Sauerteig', 'brotarchitekt' ), 'items' => $items );
		}

		// ── Extras / Bruehstueck (Regelwerk E.2-E.5) ──
		$bruehstueck_items = $this->build_extras( $ctx, $water_main );
		$water_main = $bruehstueck_items['water_main'];

		if ( ! empty( $bruehstueck_items['items'] ) ) {
			$groups['bruehstueck'] = array(
				'label' => __( 'Brühstück', 'brotarchitekt' ),
				'items' => $bruehstueck_items['items'],
			);
		}

		// ── Hauptteig ──
		$water_main = max( 0, round( $water_main, 0 ) );
		$yeast_total = $ctx->yeast_pct + $ctx->beginner_yeast_pct;
		$hefe_g = round( $ctx->total_flour * $yeast_total / 100, 1 );

		$ctx->log( 'Ingredients', 'Hauptteig', 'Restwasser ' . $water_main . 'g, Hefe ' . $hefe_g . 'g (' . $yeast_total . '%), Salz ' . $salt . 'g (2%)' );

		$main_items = array();
		foreach ( $flour_amounts as $id => $g ) {
			if ( $g <= 0 ) {
				continue;
			}
			$main_items[] = array(
				'name'    => Brotarchitekt_Data::get_flour_label( $id ),
				'amount'  => $g,
				'unit'    => 'g',
				'percent' => $this->pct( $g ),
			);
		}
		$water_item = array( 'name' => __( 'Wasser', 'brotarchitekt' ), 'amount' => $water_main, 'unit' => 'g', 'percent' => $this->pct( $water_main ) );
		// Alles Wasser steckt schon in Sauerteig, Brueh- und Kochstueck: Hinweis statt "0 g".
		if ( $water_main <= 0 ) {
			$water_item['note'] = __( 'Kein extra Wasser – das Wasser steckt in den Vorteigen', 'brotarchitekt' );
		}
		$main_items[] = $water_item;
		if ( $hefe_g > 0 ) {
			$main_items[] = array( 'name' => __( 'Hefe (frisch)', 'brotarchitekt' ), 'amount' => $hefe_g, 'unit' => 'g', 'percent' => $this->pct( $hefe_g ) );
		}
		$main_items[] = array( 'name' => __( 'Salz', 'brotarchitekt' ), 'amount' => $salt, 'unit' => 'g', 'percent' => $this->pct( $salt ) );

		$groups['main'] = array( 'label' => __( 'Hauptteig', 'brotarchitekt' ), 'items' => $main_items );

		// Feste Reihenfolge: Sauerteig, Kochstueck, Bruehstueck, Hauptteig
		$ordered = array();
		foreach ( array( 'sourdough', 'kochstueck', 'bruehstueck', 'main' ) as $k ) {
			if ( isset( $groups[ $k ] ) ) {
				$ordered[ $k ] = $groups[ $k ];
			}
		}
		return $ordered;
	}

	/**
	 * Extras-Gewicht (fuer Gesamtgewicht-Anzeige, Fix 15).
	 */
	public function get_extras_weight( Brotarchitekt_Recipe_Context $ctx ): float {
		$extras     = (array) $ctx->input['extras'];
		$extra_data = Brotarchitekt_Data::get_extras();

		$kern_count     = 0;
		$ta_raise_count = 0;
		foreach ( $extras as $eid ) {
			if ( ! isset( $extra_data[ $eid ] ) ) {
				continue;
			}
			if ( $extra_data[ $eid ]['category'] === 'kern' ) {
				$kern_count++;
			} else {
				$ta_raise_count++;
			}
		}

		$max_kern = $ctx->level <= 3 ? 20 : 30;
		$weight   = 0.0;

		foreach ( $extras as $eid ) {
			if ( ! isset( $extra_data[ $eid ] ) ) {
				continue;
			}
			$e = $extra_data[ $eid ];
			if ( $e['category'] === 'kern' ) {
				$pct = $kern_count === 1 ? 15 : $max_kern / $kern_count;
			} else {
				$pct = $ta_raise_count === 1 ? 10 : 5;
			}
			$weight += $ctx->total_flour * $pct / 100;
		}

		// Gesamte Zugaben auf max. 30% vom Mehl begrenzen
		$max_weight = $ctx->total_flour * 0.30;
		if ( $weight > $max_weight ) {
			$weight = $max_weight;
		}

		return $weight;
	}

	// ── Private Helpers ──

	/**
	 * Extras verarbeiten: Bruehstueck, trocken oder mit Extra-Wasser (je nach Verfuegbarkeit).
	 *
	 * Fix 13: 4h-Brot → Koerner trocken, TA-Extras mit 1:1 Wasser, Schrot nicht verfuegbar
	 * Fix 16: 6-8h + ST → kein Bruehstueck-Wasser abziehen
	 *
	 * @return array{items: list<array>, water_main: float}
	 */
	private function build_extras( Brotarchitekt_Recipe_Context $ctx, float $water_main ): array {
		$extras     = (array) $ctx->input['extras'];
		$extra_data = Brotarchitekt_Data::get_extras();
		$items      = array();
		// Wasser aller Extras in einer Zeile sammeln (sonst steht "Wasser (heiß)" je Extra doppelt da)
		$water_hot         = 0.0;
		$water_extra_quick = 0.0;

		if ( empty( $extras ) ) {
			return array( 'items' => $items, 'water_main' => $water_main );
		}

		// Kategorien zaehlen
		$kern_count     = 0;
		$ta_raise_count = 0;
		foreach ( $extras as $eid ) {
			if ( ! isset( $extra_data[ $eid ] ) ) {
				continue;
			}
			if ( $extra_data[ $eid ]['category'] === 'kern' ) {
				$kern_count++;
			} else {
				$ta_raise_count++;
			}
		}

		$max_kern      = $ctx->level <= 3 ? 20 : 30;
		$h             = (int) $ctx->input['timeBudget'];
		$is_quick      = $h <= 6; // 4-6h Bucket

		// Gesamt-% aller Extras berechnen und auf 30% deckeln
		$total_pct = 0;
		foreach ( $extras as $eid ) {
			if ( ! isset( $extra_data[ $eid ] ) ) {
				continue;
			}
			if ( $is_quick && $eid === 'grist' ) {
				continue;
			}
			$e = $extra_data[ $eid ];
			if ( $e['category'] === 'kern' ) {
				$total_pct += $kern_count === 1 ? 15 : $max_kern / $kern_count;
			} else {
				$total_pct += $ta_raise_count === 1 ? 10 : 5;
			}
		}
		$extras_scale = $total_pct > 30 ? 30 / $total_pct : 1.0;
		if ( $extras_scale < 1.0 ) {
			$ctx->log( 'Ingredients', 'Extras-Cap', 'Zugaben ' . round( $total_pct, 1 ) . '% > 30% → auf 30% skaliert (Faktor ' . round( $extras_scale, 3 ) . ')' );
		}

		foreach ( $extras as $eid ) {
			if ( ! isset( $extra_data[ $eid ] ) ) {
				continue;
			}
			$e = $extra_data[ $eid ];

			// Schrot bei 4h nicht verfuegbar (Regelwerk E.4)
			if ( $is_quick && $eid === 'grist' ) {
				continue;
			}

			// Menge berechnen (Regelwerk E.4), skaliert auf max 30% gesamt
			if ( $e['category'] === 'kern' ) {
				$pct = $kern_count === 1 ? 15 : $max_kern / $kern_count;
			} else {
				$pct = $ta_raise_count === 1 ? 10 : 5;
			}
			$pct    *= $extras_scale;
			$amount = round( $ctx->total_flour * $pct / 100, 0 );

			if ( $is_quick ) {
				// ── 4h: Kein Bruehstueck (Fix 13) ──
				if ( $e['category'] === 'kern' ) {
					// Koerner trocken, kein extra Wasser
					$items[] = array( 'name' => $e['name'] . __( ' (trocken einarbeiten)', 'brotarchitekt' ), 'amount' => $amount, 'unit' => 'g', 'percent' => $this->pct( $amount ) );
				} else {
					// TA-Extras: mit Mehl einarbeiten + gleiche Menge Wasser extra
					// E.4: gleiche Menge Wasser extra – steht als eigene Zeile, NICHT zusaetzlich im Hauptteig-Wasser.
					$items[] = array( 'name' => $e['name'] . __( ' (mit Mehl einarbeiten)', 'brotarchitekt' ), 'amount' => $amount, 'unit' => 'g', 'percent' => $this->pct( $amount ) );
					$water_extra_quick += $amount;
				}
			} elseif ( $ctx->bruehstueck_available ) {
				// ── Bruehstueck normal ──
				$water_extra = round( $amount * $e['ratio'], 0 );
				$water_main -= $water_extra;
				$items[] = array( 'name' => $e['name'], 'amount' => $amount, 'unit' => 'g', 'percent' => $this->pct( $amount ) );
				$water_hot  += $water_extra;
			} else {
				// ── 6-8h + ST: Kein Bruehstueck (Fix 16) ──
				$items[] = array( 'name' => $e['name'] . __( ' (trocken einarbeiten)', 'brotarchitekt' ), 'amount' => $amount, 'unit' => 'g', 'percent' => $this->pct( $amount ) );
			}
		}

		if ( $water_hot > 0 ) {
			$items[] = array( 'name' => __( 'Wasser (heiß)', 'brotarchitekt' ), 'amount' => $water_hot, 'unit' => 'g', 'percent' => $this->pct( $water_hot ) );
		}
		if ( $water_extra_quick > 0 ) {
			$items[] = array( 'name' => __( 'Wasser (extra)', 'brotarchitekt' ), 'amount' => $water_extra_quick, 'unit' => 'g', 'percent' => $this->pct( $water_extra_quick ) );
		}

		return array( 'items' => $items, 'water_main' => $water_main );
	}

	/** Prozent bezogen auf Gesamtmehl. */
	private function pct( float $amount ): float {
		return $this->ctx->total_flour > 0
			? round( $amount / $this->ctx->total_flour * 100, 1 )
			: 0;
	}

	/** Mehlmenge von einem bestimmten Getreide abziehen. */
	private const DEFAULT_TYPE = array( 'rye' => '1150', 'wheat' => '1050', 'spelt' => '630' );

	/**
	 * Zieht Mehl von den Mehlen der angegebenen Getreide ab (null = von allen).
	 *
	 * @return array<string,float> abgezogene Menge je Mehl-ID
	 */
	private function subtract_flour_from_grains( array &$flour_amounts, ?array $grains, float $amount ): array {
		$remaining = $amount;
		$taken     = array();
		foreach ( array_keys( $flour_amounts ) as $id ) {
			if ( $remaining <= 0 ) {
				break;
			}
			if ( $grains !== null && ! in_array( explode( '_', $id, 2 )[0], $grains, true ) ) {
				continue;
			}
			$take = min( $remaining, (float) $flour_amounts[ $id ] );
			if ( $take <= 0 ) {
				continue;
			}
			$flour_amounts[ $id ] -= $take;
			$remaining            -= $take;
			$taken[ $id ]          = $take;
			if ( $flour_amounts[ $id ] <= 0 ) {
				unset( $flour_amounts[ $id ] );
			}
		}
		return $taken;
	}

	/** Lesbarer Name der verwendeten Mehle, z. B. "Roggen 1150" oder "Dinkel 630 + Emmer 812". */
	private function flour_label( array $taken, string $fallback ): string {
		if ( empty( $taken ) ) {
			return $fallback;
		}
		return implode( ' + ', array_map( fn( $id ) => Brotarchitekt_Data::get_flour_label( $id ), array_keys( $taken ) ) );
	}
}
