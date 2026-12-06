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
			$input = array(
				'timeBudget'      => $request->get_param( 'timeBudget' ),
				'experienceLevel' => $request->get_param( 'experienceLevel' ),
				'bakeFromFridge'  => $request->get_param( 'bakeFromFridge' ),
				'leavening'       => $request->get_param( 'leavening' ),
				'sourdoughType'   => $request->get_param( 'sourdoughType' ),
				'sourdoughReady'  => $request->get_param( 'sourdoughReady' ),
				'flourAmount'     => $request->get_param( 'flourAmount' ),
				'mainFlours'      => $request->get_param( 'mainFlours' ),
				'sideFlours'      => $request->get_param( 'sideFlours' ),
				'extras'          => $request->get_param( 'extras' ),
				'backMethod'      => $request->get_param( 'backMethod' ),
			);

			// Falls WordPress den JSON-Body nicht geparst hat: Body direkt lesen
			if ( $input['timeBudget'] === null && $input['mainFlours'] === null ) {
				$body = $request->get_body();
				if ( $body !== '' ) {
					$decoded = json_decode( $body, true );
					if ( is_array( $decoded ) ) {
						$input = array_merge( $input, $decoded );
					}
				}
			}

			// Sicherstellen, dass Arrays vorliegen
			$input['mainFlours'] = is_array( $input['mainFlours'] ?? null ) ? $input['mainFlours'] : array();
			$input['sideFlours'] = is_array( $input['sideFlours'] ?? null ) ? $input['sideFlours'] : array();
			$input['extras']     = is_array( $input['extras'] ?? null ) ? $input['extras'] : array();
			if ( empty( $input['timeBudget'] ) ) {
				$input['timeBudget'] = 12;
			}
			if ( empty( $input['backMethod'] ) ) {
				$input['backMethod'] = 'pot';
			}

			$calc = new Brotarchitekt_Calculator();

			// Vorab-Pruefung fuer die Oberflaeche: passt die Auswahl ins Zeitbudget?
			$mode = $request->get_param( 'mode' ) ?? ( $input['mode'] ?? 'recipe' );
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
