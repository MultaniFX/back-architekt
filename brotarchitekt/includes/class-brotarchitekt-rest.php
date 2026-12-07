<?php
/**
 * REST API: Rezept berechnen
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Brotarchitekt_REST {

	public static function register_routes(): void {
		register_rest_route( 'brotarchitekt/v1', '/recipe', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( __CLASS__, 'calculate_recipe' ),
			'permission_callback' => '__return_true',
			'args'                => array(
				'timeBudget'      => array( 'required' => true, 'type' => 'integer', 'minimum' => 4, 'maximum' => 48 ),
				'experienceLevel' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 5, 'default' => 2 ),
				'bakeFromFridge'  => array( 'type' => 'boolean', 'default' => false ),
				'leavening'       => array( 'type' => 'string', 'enum' => array( 'yeast', 'sourdough', 'hybrid' ), 'default' => 'yeast' ),
				'sourdoughType'   => array( 'type' => 'string', 'default' => 'rye' ),
				'sourdoughReady'  => array( 'type' => 'string', 'enum' => array( 'yes', 'no' ), 'default' => 'yes' ),
				'flourAmount'     => array( 'type' => 'integer', 'minimum' => 250, 'maximum' => 1000, 'default' => 500 ),
				'mainFlours'      => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'default' => array() ),
				'sideFlours'      => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'default' => array() ),
				'extras'          => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'default' => array() ),
				'backMethod'      => array( 'type' => 'string', 'enum' => array( 'pot', 'stone', 'steel', 'tray' ), 'default' => 'pot' ),
				'mode'            => array( 'type' => 'string', 'enum' => array( 'recipe', 'check' ), 'default' => 'recipe' ),
			),
		) );
	}

	public static function calculate_recipe( WP_REST_Request $request ) {
		try {
			$params = $request->get_json_params();
			if ( ! is_array( $params ) || ! $params ) {
				$params = $request->get_params();
				$body   = json_decode( $request->get_body(), true );
				if ( is_array( $body ) ) {
					$params = array_merge( $params, $body );
				}
			}
			$input = self::build_input( $params );

			$calc = new Brotarchitekt_Calculator();

			// Vorab-Pruefung fuer die Oberflaeche: passt die Auswahl ins Zeitbudget?
			$mode = $params['mode'] ?? 'recipe';
			if ( $mode === 'check' ) {
				return new WP_REST_Response( self::time_check( $calc, $input ), 200 );
			}

			$recipe = $calc->calculate( $input );
			if ( ! $recipe['feasibility']['fits'] ) {
				$recipe['feasibility'] = array_merge( $recipe['feasibility'], self::time_check( $calc, $input ) );
			}

			return new WP_REST_Response( $recipe, 200 );
		} catch ( \Throwable $e ) {
			return new WP_REST_Response(
				array(
					'code'    => 'recipe_error',
					'message' => $e->getMessage(),
				),
				500
			);
		}
	}

	/**
	 * Rezept-Eingaben aus Request-Parametern, mit Standardwerten.
	 *
	 * @param array<string, mixed> $params
	 * @return array<string, mixed>
	 */
	public static function build_input( array $params ): array {
		$input = array(
			'timeBudget'      => (int) ( $params['timeBudget'] ?? 12 ),
			'experienceLevel' => (int) ( $params['experienceLevel'] ?? 2 ),
			'bakeFromFridge'  => filter_var( $params['bakeFromFridge'] ?? false, FILTER_VALIDATE_BOOLEAN ),
			'leavening'       => in_array( $params['leavening'] ?? '', array( 'yeast', 'sourdough', 'hybrid' ), true ) ? $params['leavening'] : 'yeast',
			'sourdoughType'   => in_array( $params['sourdoughType'] ?? '', array( 'rye', 'wheat', 'spelt', 'lievito_madre' ), true ) ? $params['sourdoughType'] : 'rye',
			'sourdoughReady'  => ( $params['sourdoughReady'] ?? 'yes' ) === 'no' ? 'no' : 'yes',
			'flourAmount'     => (int) ( $params['flourAmount'] ?? 500 ),
			'mainFlours'      => array_values( array_map( 'strval', array_filter( (array) ( $params['mainFlours'] ?? array() ), 'is_string' ) ) ),
			'sideFlours'      => array_values( array_map( 'strval', array_filter( (array) ( $params['sideFlours'] ?? array() ), 'is_string' ) ) ),
			'extras'          => array_values( array_map( 'strval', array_filter( (array) ( $params['extras'] ?? array() ), 'is_string' ) ) ),
			'backMethod'      => in_array( $params['backMethod'] ?? '', array( 'pot', 'stone', 'steel', 'tray' ), true ) ? $params['backMethod'] : 'pot',
		);
		$input['timeBudget']      = min( 48, max( 4, $input['timeBudget'] ?: 12 ) );
		$input['experienceLevel'] = min( 5, max( 1, $input['experienceLevel'] ) );
		$input['flourAmount']     = min( 1000, max( 250, $input['flourAmount'] ) );
		return $input;
	}

	/**
	 * Mindestzeit fuer die Auswahl, zusaetzlich mit aktivem Sauerteig (fuer den Hilfetext).
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	private static function time_check( Brotarchitekt_Calculator $calc, array $input ): array {
		$fits = $calc->calculate( $input )['feasibility'];
		$out  = array(
			'fits'       => $fits['fits'],
			'end_hours'  => $fits['end_hours'],
			'min_budget' => $calc->min_budget( $input ),
		);
		if ( ( $input['leavening'] ?? 'yeast' ) !== 'yeast' && ( $input['sourdoughReady'] ?? 'yes' ) !== 'yes' ) {
			$out['min_budget_ready'] = $calc->min_budget( array_merge( $input, array( 'sourdoughReady' => 'yes' ) ) );
		}
		return $out;
	}
}
