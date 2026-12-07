<?php
/**
 * Rezept-Engine: Orchestriert die Berechnung von TA, Zutaten, Zeitplan und Backprofil.
 *
 * Delegiert an spezialisierte Klassen:
 * - Recipe_Context:       Gemeinsamer Zustand
 * - Leaven_Calculator:    Triebmittel + Time-Bucket
 * - Flour_Calculator:     Mehl, TA, Wasser
 * - Ingredients_Builder:  Zutatenliste
 * - Timeline_Builder:     Zeitplan
 * - Baking_Profile:       Backprofil
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Brotarchitekt_Calculator {

	/** Spielraum: Brot darf hoechstens so viel nach Ablauf des Zeitbudgets aus dem Ofen kommen. */
	public const BUDGET_TOLERANCE_MIN = 30;
	public const MIN_BUDGET_H         = 4;
	public const MAX_BUDGET_H         = 48;

	/**
	 * Berechnet das Rezept. Passt es mit der laengsten Sauerteig-Fuehrung nicht ins Zeitbudget,
	 * wird die naechstkuerzere Fuehrung gewaehlt (12h → 8h → 4h).
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	public function calculate( array $input ): array {
		$ctx    = null;
		$recipe = $this->calculate_once( $input, $ctx );
		while ( ! $recipe['feasibility']['fits'] && ( $plan = $ctx->sourdough_plan() ) !== null ) {
			if ( $plan['type'] === 'two_stage' ) {
				$input['_noTwoStage'] = true;
			} elseif ( $plan['type'] === 'single' && $plan['minutes'] > 240 ) {
				$input['_stMaxMinutes'] = $plan['minutes'] - 1;
			} else {
				break;
			}
			$recipe = $this->calculate_once( $input, $ctx );
		}
		return $recipe;
	}

	/**
	 * Kleinstes ganzzahliges Zeitbudget (h), bei dem diese Auswahl ins Budget passt; null = keins bis 48h.
	 *
	 * @param array<string, mixed> $input
	 */
	public function min_budget( array $input ): ?int {
		for ( $h = self::MIN_BUDGET_H; $h <= self::MAX_BUDGET_H; $h++ ) {
			$input['timeBudget'] = $h;
			if ( $this->calculate( $input )['feasibility']['fits'] ) {
				return $h;
			}
		}
		return null;
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	private function calculate_once( array $input, ?Brotarchitekt_Recipe_Context &$ctx = null ): array {
		$ctx = new Brotarchitekt_Recipe_Context( $input );

		// 1. Triebmittel ZUERST (time_bucket wird von Flour_Calculator fuer Bruehstueck-Verfuegbarkeit gebraucht)
		( new Brotarchitekt_Leaven_Calculator() )->compute( $ctx );

		// 2. Mehl + TA (braucht time_bucket)
		( new Brotarchitekt_Flour_Calculator() )->compute( $ctx );

		// 3. Outputs generieren
		$ingredients_builder = new Brotarchitekt_Ingredients_Builder();
		$ingredients = $ingredients_builder->build( $ctx );
		$timeline    = ( new Brotarchitekt_Timeline_Builder() )->build( $ctx );
		$baking      = new Brotarchitekt_Baking_Profile();

		return array(
			'name'        => $this->get_recipe_name( $ctx ),
			'meta'        => $this->get_recipe_meta( $ctx, $ingredients ),
			'teaser'      => array( 'ta' => $ctx->ta, 'weight' => self::dough_weight( $ingredients ) ),
			'ingredients' => $ingredients,
			'timeline'    => $timeline,
			'baking'      => $baking->get_instructions( $ctx ),
			'warnings'    => $this->get_warnings( $ctx ),
			'feasibility' => self::feasibility( $ctx, $timeline ),
			'debug'       => array(
				'input'     => $ctx->get_input_summary(),
				'decisions' => $ctx->decisions,
			),
		);
	}

	/**
	 * Passt der Zeitplan ins Budget? Massgeblich ist das Ende des Backens.
	 *
	 * @param array<int, array<string, mixed>> $timeline
	 * @return array{fits: bool, end_hours: float}
	 */
	private static function feasibility( Brotarchitekt_Recipe_Context $ctx, array $timeline ): array {
		$bake_end = 0;
		foreach ( $timeline as $s ) {
			if ( $s['label'] === __( 'Backen', 'brotarchitekt' ) ) {
				$bake_end = $s['time'] + $s['duration'] * 60;
			}
		}
		$budget = (int) $ctx->input['timeBudget'] * 3600;
		return array(
			'fits'      => $bake_end <= $budget + self::BUDGET_TOLERANCE_MIN * 60,
			'end_hours' => round( $bake_end / 3600, 2 ),
		);
	}

	/**
	 * Dynamischer Rezeptname (Regelwerk Abschnitt 8).
	 *
	 * Schema: [Geschwindigkeit] [Hauptmehl][-Mischbrot/brot] [mit Extras]
	 */
	private function get_recipe_name( Brotarchitekt_Recipe_Context $ctx ): string {
		$h = (int) $ctx->input['timeBudget'];
		$speed = '';
		if ( $h < 8 ) {
			$speed = __( 'Schnelles', 'brotarchitekt' );
		} elseif ( $h > 16 ) {
			$speed = __( 'Langsam geführtes', 'brotarchitekt' );
		}

		$main = array_filter( (array) $ctx->input['mainFlours'] );
		$flour_names = array();
		$flours_js = Brotarchitekt_Data::get_flours_for_js();
		foreach ( $main as $id ) {
			foreach ( $flours_js as $f ) {
				if ( $f['id'] === $id ) {
					$flour_names[] = $f['label'];
					break;
				}
			}
		}

		$flour_part = count( $flour_names ) === 1
			? preg_replace( '/\s+\d+$/', '', $flour_names[0] )
			: __( 'Mischbrot', 'brotarchitekt' );

		$name = trim( $speed . ' ' . $flour_part . '-' . __( 'brot', 'brotarchitekt' ) );

		$extras = (array) $ctx->input['extras'];
		if ( ! empty( $extras ) ) {
			$extra_names = array();
			foreach ( Brotarchitekt_Data::get_extras() as $key => $data ) {
				if ( in_array( $key, $extras, true ) ) {
					$extra_names[] = $data['name'];
				}
			}
			$name .= ' ' . __( 'mit', 'brotarchitekt' ) . ' ' . implode( __( ' und ', 'brotarchitekt' ), $extra_names );
		}

		return $name;
	}

	/**
	 * Rezept-Meta (Level, Zeit, Backmethode, TA, Gewicht).
	 *
	 * @return array<string, mixed>
	 */
	private function get_recipe_meta( Brotarchitekt_Recipe_Context $ctx, array $ingredients ): array {
		$back_labels = array(
			'pot'   => __( 'Topf', 'brotarchitekt' ),
			'stone' => __( 'Pizzastein', 'brotarchitekt' ),
			'steel' => __( 'Backstahl', 'brotarchitekt' ),
			'tray'  => __( 'Backblech', 'brotarchitekt' ),
		);
		$back = $ctx->input['backMethod'];

		return array(
			'level'  => $ctx->level_info['label'],
			'time'   => $ctx->input['timeBudget'] . ' h',
			'back'   => $back_labels[ $back ] ?? $back,
			'ta'     => $ctx->ta,
			'weight' => self::dough_weight( $ingredients ),
		);
	}

	/** Teiggewicht = Summe aller Zutaten. */
	private static function dough_weight( array $ingredients ): int {
		$sum = 0.0;
		foreach ( $ingredients as $g ) {
			foreach ( $g['items'] as $it ) {
				$sum += (float) $it['amount'];
			}
		}
		return (int) round( $sum );
	}

	/**
	 * Warnungen.
	 *
	 * @return list<string>
	 */
	private function get_warnings( Brotarchitekt_Recipe_Context $ctx ): array {
		$w = array();

		if ( (int) $ctx->input['timeBudget'] < 8 && $ctx->input['leavening'] !== 'yeast' ) {
			$w[] = __( 'Dein Sauerteig muss bereits einsatzbereit sein.', 'brotarchitekt' );
		}
		if ( $ctx->cold_skipped ) {
			$w[] = __( 'Für eine kalte Gare im Kühlschrank (mind. 6 Stunden) reicht das Zeitbudget nicht – dieses Rezept wird warm geführt. Mit mehr Zeit oder aktivem Sauerteig ist die kalte Gare möglich.', 'brotarchitekt' );
		}
		if ( $ctx->rye_share >= 75 ) {
			$w[] = __( 'Roggenbrot mind. 24 Stunden vor dem Anschneiden ruhen lassen.', 'brotarchitekt' );
		}

		return $w;
	}
}
