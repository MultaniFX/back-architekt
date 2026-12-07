<?php
/**
 * Community-Rezepte: Nutzer speichern ein berechnetes Rezept als Blogbeitrag.
 *
 * Der Beitrag ist veroeffentlicht (damit Besucher ihn ansehen und kommentieren koennen), bleibt aber
 * versteckt, bis der Admin ihn freigibt: zufaelliger Slug als geheimer Link, nicht in Blog, Archiven,
 * Suche, Feeds, Sitemap, REST-Listen, Widgets oder Vor/Zurueck-Links, dazu noindex.
 * Nicht freigegebene Beitraege kommen nach 90 Tagen in den Papierkorb.
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Brotarchitekt_Community {

	public const META_UNLISTED = '_ba_unlisted';
	public const META_NAME     = '_ba_author_name';
	public const META_INPUT    = '_ba_input';
	public const CATEGORY_SLUG = 'community-rezepte';
	public const CRON_HOOK     = 'brotarchitekt_community_cleanup';
	public const MAX_AGE_DAYS  = 90;
	public const RATE_LIMIT    = 5; // Beitraege pro Stunde und IP

	/** @var int[]|null */
	private static ?array $unlisted_ids = null;

	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );

		// Versteckt halten
		add_action( 'pre_get_posts', array( __CLASS__, 'exclude_from_queries' ) );
		add_action( 'pre_get_comments', array( __CLASS__, 'exclude_comments' ) );
		add_filter( 'get_next_post_where', array( __CLASS__, 'exclude_adjacent' ) );
		add_filter( 'get_previous_post_where', array( __CLASS__, 'exclude_adjacent' ) );
		add_filter( 'wp_robots', array( __CLASS__, 'robots' ) );

		// Jetpack: versteckte Beitraege nicht teilen, nicht mailen, nicht zu WordPress.com senden.
		add_filter( 'publicize_should_publicize_published_post', array( __CLASS__, 'jetpack_no_publicize' ), 20, 2 );
		add_filter( 'jetpack_sync_prevent_sending_post_data', array( __CLASS__, 'jetpack_block_sync' ), 20, 2 );
		add_filter( 'jetpack_sitemap_skip_post', array( __CLASS__, 'jetpack_skip_post' ), 20, 2 );
		add_filter( 'jetpack_relatedposts_filter_exclude_post_ids', array( __CLASS__, 'jetpack_related_exclude' ), 20 );
		add_filter( 'the_content', array( __CLASS__, 'append_feedback_note' ), 20 );

		// Name der Person als Autor anzeigen
		add_filter( 'the_author', array( __CLASS__, 'author_name' ) );
		add_filter( 'get_the_author_display_name', array( __CLASS__, 'author_name' ) );

		// Admin: Freigabe nur im Editor (Meta-Box), nachdem die Fotos eingefuegt sind
		add_filter( 'manage_post_posts_columns', array( __CLASS__, 'admin_column' ) );
		add_action( 'manage_post_posts_custom_column', array( __CLASS__, 'admin_column_value' ), 10, 2 );
		add_filter( 'views_edit-post', array( __CLASS__, 'admin_view' ) );
		add_action( 'add_meta_boxes_post', array( __CLASS__, 'meta_box' ) );
		add_action( 'save_post_post', array( __CLASS__, 'save_meta_box' ), 10, 2 );

		// Aufraeumen
		add_action( self::CRON_HOOK, array( __CLASS__, 'cleanup' ) );
		add_action( 'init', array( __CLASS__, 'schedule_cleanup' ) );
	}

	// ─────────────────────────── Speichern (REST) ───────────────────────────

	public static function register_routes(): void {
		register_rest_route( 'brotarchitekt/v1', '/share', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( __CLASS__, 'handle_share' ),
			'permission_callback' => '__return_true',
		) );
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_share( WP_REST_Request $request ) {
		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = $request->get_params();
		}

		// Spam-Schutz: verstecktes Feld muss leer bleiben, Formular nicht in unter 3 Sekunden ausgefuellt.
		if ( ! empty( $params['website'] ) || ( isset( $params['formTime'] ) && (int) $params['formTime'] < 3 ) ) {
			return new WP_Error( 'ba_spam', __( 'Das hat leider nicht geklappt. Bitte versuche es noch einmal.', 'brotarchitekt' ), array( 'status' => 400 ) );
		}

		$title       = trim( sanitize_text_field( (string) ( $params['title'] ?? '' ) ) );
		$description = trim( sanitize_textarea_field( (string) ( $params['description'] ?? '' ) ) );
		$name        = trim( sanitize_text_field( (string) ( $params['name'] ?? '' ) ) );
		$email       = trim( (string) ( $params['email'] ?? '' ) );

		$errors = array();
		if ( mb_strlen( $title ) < 3 || mb_strlen( $title ) > 120 ) {
			$errors[] = __( 'Bitte gib einen Titel mit 3 bis 120 Zeichen ein.', 'brotarchitekt' );
		}
		if ( mb_strlen( $description ) > 3000 ) {
			$errors[] = __( 'Die Beschreibung darf höchstens 3000 Zeichen lang sein.', 'brotarchitekt' );
		}
		if ( mb_strlen( $name ) < 2 || mb_strlen( $name ) > 60 ) {
			$errors[] = __( 'Bitte gib deinen Namen ein (2 bis 60 Zeichen).', 'brotarchitekt' );
		}
		if ( $email !== '' && ! is_email( $email ) ) {
			$errors[] = __( 'Die E-Mail-Adresse sieht nicht gültig aus.', 'brotarchitekt' );
		}
		if ( $errors ) {
			return new WP_Error( 'ba_invalid', implode( ' ', $errors ), array( 'status' => 400 ) );
		}

		// Rate-Limit pro IP (nur als Hash gespeichert, laeuft nach einer Stunde ab)
		$ip_key = 'ba_share_' . md5( (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) . wp_salt( 'nonce' ) );
		$count  = (int) get_transient( $ip_key );
		if ( $count >= self::RATE_LIMIT ) {
			return new WP_Error( 'ba_rate', __( 'Du hast gerade schon mehrere Rezepte gespeichert. Bitte versuche es in einer Stunde noch einmal.', 'brotarchitekt' ), array( 'status' => 429 ) );
		}

		// Rezept serverseitig neu berechnen – nichts aus dem Browser uebernehmen.
		$input  = Brotarchitekt_REST::build_input( $params );
		$recipe = ( new Brotarchitekt_Calculator() )->calculate( $input );
		if ( empty( $recipe['feasibility']['fits'] ) ) {
			return new WP_Error( 'ba_infeasible', __( 'Dieses Rezept passt nicht in das gewählte Zeitbudget und kann nicht gespeichert werden.', 'brotarchitekt' ), array( 'status' => 400 ) );
		}

		$source_url = self::same_site_url( (string) ( $params['sourceUrl'] ?? '' ) );
		$content    = self::build_content( $recipe, $input, $description, $name, $source_url );

		$post_id = wp_insert_post( array(
			'post_type'      => 'post',
			'post_status'    => 'publish',
			'post_title'     => $title,
			'post_name'      => self::secret_slug(),
			'post_content'   => $content,
			'post_excerpt'   => self::intro( $input, $name ),
			'post_author'    => self::author_id(),
			'post_category'  => array( self::category_id() ),
			'comment_status' => 'open',
			'ping_status'    => 'closed',
			'meta_input'     => array(
				self::META_UNLISTED => '1',
				self::META_NAME     => $name,
				self::META_INPUT    => wp_json_encode( $input ),
				// Jetpack: keine Abo-Mail und kein automatisches Teilen (Publicize/Jetpack Social),
				// auch nicht spaeter bei der Freigabe. Im Editor kann Volker das bewusst aendern.
				'_jetpack_dont_email_post_to_subs' => '1',
				'_wpas_done_all'                   => '1',
			),
		), true );
		if ( is_wp_error( $post_id ) ) {
			return new WP_Error( 'ba_save', __( 'Das Rezept konnte nicht gespeichert werden.', 'brotarchitekt' ), array( 'status' => 500 ) );
		}
		self::$unlisted_ids = null;
		set_transient( $ip_key, $count + 1, HOUR_IN_SECONDS );

		$url = get_permalink( $post_id );

		// Link per Mail schicken; die Adresse wird nirgends gespeichert.
		$mailed = false;
		if ( $email !== '' ) {
			$mailed = wp_mail(
				$email,
				/* translators: %s: Rezepttitel */
				sprintf( __( 'Dein Brotrezept: %s', 'brotarchitekt' ), $title ),
				sprintf(
					/* translators: 1: Name, 2: Titel, 3: Link */
					__( "Hallo %1\$s,\n\ndein Rezept „%2\$s“ ist gespeichert. Hier ist dein persönlicher Link:\n\n%3\$s\n\nDer Beitrag ist nur über diesen Link erreichbar. Wenn du das Brot gebacken hast, kommentiere dort gern mit einem Foto – vielleicht erscheint dein Rezept dann im Blog.\n\nViel Spaß beim Backen!", 'brotarchitekt' ),
					$name,
					$title,
					$url
				)
			);
		}

		return new WP_REST_Response( array( 'url' => $url, 'title' => $title, 'mailed' => (bool) $mailed ), 201 );
	}

	// ─────────────────────────── Beitragsinhalt ───────────────────────────

	/** Pre-dough-Gruppen und die Zeitplan-Schritte, die dazugehoeren. */
	private const PRE_DOUGH_STEPS = array(
		'sourdough'   => '/^Sauerteig/u',
		'kochstueck'  => '/^Kochstück/u',
		'bruehstueck' => '/^Brühstück/u',
	);

	/**
	 * Aufbau: Einleitung, Beschreibung, je Zutatenblock die Liste und die Zubereitung des Vorteigs,
	 * nach dem letzten Block (Hauptteig) die vollstaendige Zubereitung.
	 *
	 * @param array<string, mixed> $recipe
	 * @param array<string, mixed> $input
	 */
	public static function build_content( array $recipe, array $input, string $description, string $name, string $source_url = '' ): string {
		$b = array();
		$b[] = self::block_p( '<em>' . esc_html( self::intro( $input, $name ) ) . '</em>' );

		foreach ( preg_split( "/\n\s*\n/", $description ) ?: array() as $para ) {
			$para = trim( $para );
			if ( $para !== '' ) {
				$b[] = self::block_p( nl2br( esc_html( $para ), false ) );
			}
		}

		$meta = $recipe['meta'] ?? array();
		$b[]  = self::block_heading( __( 'Zutaten', 'brotarchitekt' ), 2 );
		$b[]  = self::block_p( esc_html( sprintf(
			/* translators: 1: Teiggewicht, 2: TA, 3: Stunden, 4: Backmethode */
			__( 'Für ein Brot von ca. %1$s g · Teigausbeute %2$s · Zeitbedarf ca. %3$s · Backen: %4$s', 'brotarchitekt' ),
			(string) ( $meta['weight'] ?? '' ),
			(string) ( $meta['ta'] ?? '' ),
			(string) ( $meta['time'] ?? '' ),
			(string) ( $meta['back'] ?? '' )
		) ) );

		$timeline  = (array) ( $recipe['timeline'] ?? array() );
		$used      = array();
		foreach ( (array) ( $recipe['ingredients'] ?? array() ) as $key => $group ) {
			$b[]   = self::block_heading( (string) $group['label'], 3 );
			$items = array();
			foreach ( (array) $group['items'] as $it ) {
				if ( ! empty( $it['note'] ) ) {
					$items[] = '<strong>' . esc_html( (string) $it['name'] ) . ':</strong> ' . esc_html( (string) $it['note'] );
				} else {
					$items[] = esc_html( self::amount( $it['amount'] ) . ' ' . ( $it['unit'] ?? 'g' ) . ' ' . $it['name'] );
				}
			}
			$b[] = self::block_list( $items, false );

			if ( isset( self::PRE_DOUGH_STEPS[ $key ] ) ) {
				foreach ( $timeline as $i => $step ) {
					if ( preg_match( self::PRE_DOUGH_STEPS[ $key ], (string) $step['label'] ) ) {
						$used[ $i ] = true;
						$b[]        = self::block_p( '<strong>' . esc_html( $step['label'] ) . '</strong> (' . esc_html( (string) $step['duration_formatted'] ) . '): ' . esc_html( (string) $step['desc'] ) );
					}
				}
			}
		}

		// Vollstaendige Zubereitung nach dem letzten Block
		$b[]   = self::block_heading( __( 'Zubereitung', 'brotarchitekt' ), 2 );
		$steps = array();
		foreach ( $timeline as $i => $step ) {
			if ( isset( $used[ $i ] ) ) {
				continue;
			}
			$steps[] = '<strong>' . esc_html( (string) $step['label'] ) . '</strong> (' . esc_html( (string) $step['duration_formatted'] ) . '): ' . esc_html( (string) $step['desc'] );
		}
		$b[] = self::block_list( $steps, true );
		if ( ! empty( $recipe['baking'] ) ) {
			$b[] = self::block_p( '<strong>' . esc_html__( 'Backen:', 'brotarchitekt' ) . '</strong> ' . esc_html( (string) $recipe['baking'] ) );
		}
		foreach ( (array) ( $recipe['warnings'] ?? array() ) as $w ) {
			// Ruhezeit-Hinweis fuer Roggen steht schon bei den Backhinweisen.
			if ( str_contains( (string) $w, '24 Stunden' ) && str_contains( (string) ( $recipe['baking'] ?? '' ), '24 Stunden' ) ) {
				continue;
			}
			$b[] = self::block_p( '<strong>' . esc_html__( 'Hinweis:', 'brotarchitekt' ) . '</strong> ' . esc_html( (string) $w ) );
		}

		$made_with = $source_url !== ''
			? sprintf( '<a href="%s">%s</a>', esc_url( $source_url ), esc_html__( 'Brot-Architekten', 'brotarchitekt' ) )
			: esc_html__( 'Brot-Architekten', 'brotarchitekt' );
		/* translators: %s: Link zum Brot-Architekten */
		$b[] = self::block_p( '<em>' . sprintf( esc_html__( 'Berechnet mit dem %s.', 'brotarchitekt' ), $made_with ) . '</em>' );

		return implode( "\n\n", $b );
	}

	/**
	 * "Ein langsam geführtes Dinkelbrot mit Haferflocken und Sonnenblumenkernen von Anna."
	 *
	 * @param array<string, mixed> $input
	 */
	public static function intro( array $input, string $name ): string {
		$h     = (int) ( $input['timeBudget'] ?? 12 );
		$speed = $h < 8 ? __( 'schnelles', 'brotarchitekt' ) : ( $h > 16 ? __( 'langsam geführtes', 'brotarchitekt' ) : '' );

		$grains = array(
			'wheat'   => __( 'Weizen', 'brotarchitekt' ),
			'rye'     => __( 'Roggen', 'brotarchitekt' ),
			'spelt'   => __( 'Dinkel', 'brotarchitekt' ),
			'emmer'   => __( 'Emmer', 'brotarchitekt' ),
			'einkorn' => __( 'Einkorn', 'brotarchitekt' ),
			'kamut'   => __( 'Kamut', 'brotarchitekt' ),
			'semola'  => __( 'Semola', 'brotarchitekt' ),
		);
		$main = array_values( array_filter( (array) ( $input['mainFlours'] ?? array() ) ) );
		if ( count( $main ) === 1 ) {
			[ $grain, $type ] = array_pad( explode( '_', (string) $main[0], 2 ), 2, '' );
			$bread = ( $grains[ $grain ] ?? __( 'Misch', 'brotarchitekt' ) ) . ( $type === 'Vollkorn' ? __( 'vollkorn', 'brotarchitekt' ) : '' ) . __( 'brot', 'brotarchitekt' );
		} else {
			$bread = __( 'Mischbrot', 'brotarchitekt' );
		}

		$extra_names = array();
		$extras      = (array) ( $input['extras'] ?? array() );
		foreach ( Brotarchitekt_Data::get_extras() as $key => $data ) {
			if ( in_array( $key, $extras, true ) ) {
				$n = trim( (string) preg_replace( '/\s*\(.*\)$/', '', (string) $data['name'] ) );
				// Dativ Plural: "mit Sonnenblumenkernen", "mit Kürbiskernen"
				$extra_names[] = (string) preg_replace( '/kerne$/u', 'kernen', $n );
			}
		}
		$with = '';
		if ( $extra_names ) {
			$last = array_pop( $extra_names );
			$with = ' ' . __( 'mit', 'brotarchitekt' ) . ' ' . ( $extra_names ? implode( ', ', $extra_names ) . ' ' . __( 'und', 'brotarchitekt' ) . ' ' : '' ) . $last;
		}

		$article = $speed !== '' ? __( 'Ein', 'brotarchitekt' ) . ' ' . $speed : __( 'Ein', 'brotarchitekt' );
		/* translators: 1: "Ein schnelles", 2: Brotname, 3: " mit ...", 4: Name */
		return sprintf( __( '%1$s %2$s%3$s von %4$s.', 'brotarchitekt' ), $article, $bread, $with, $name );
	}

	private static function amount( $v ): string {
		$f = (float) $v;
		return floor( $f ) == $f ? (string) (int) $f : str_replace( '.', ',', (string) round( $f, 1 ) );
	}

	private static function block_p( string $html ): string {
		return "<!-- wp:paragraph -->\n<p>" . $html . "</p>\n<!-- /wp:paragraph -->";
	}

	private static function block_heading( string $text, int $level ): string {
		$attr = $level === 2 ? '' : ' {"level":' . $level . '}';
		return "<!-- wp:heading$attr -->\n<h$level class=\"wp-block-heading\">" . esc_html( $text ) . "</h$level>\n<!-- /wp:heading -->";
	}

	/** @param string[] $items HTML je Eintrag (bereits escaped) */
	private static function block_list( array $items, bool $ordered ): string {
		$tag   = $ordered ? 'ol' : 'ul';
		$attr  = $ordered ? ' {"ordered":true}' : '';
		$inner = '';
		foreach ( $items as $it ) {
			$inner .= "<!-- wp:list-item -->\n<li>" . $it . "</li>\n<!-- /wp:list-item -->\n";
		}
		return "<!-- wp:list$attr -->\n<$tag class=\"wp-block-list\">" . "\n" . $inner . "</$tag>\n<!-- /wp:list -->";
	}

	private static function secret_slug(): string {
		return 'rezept-' . strtolower( wp_generate_password( 16, false, false ) );
	}

	private static function category_id(): int {
		$term = get_term_by( 'slug', self::CATEGORY_SLUG, 'category' );
		if ( $term ) {
			return (int) $term->term_id;
		}
		$created = wp_insert_term( __( 'Community Rezepte', 'brotarchitekt' ), 'category', array( 'slug' => self::CATEGORY_SLUG ) );
		return is_wp_error( $created ) ? (int) get_option( 'default_category' ) : (int) $created['term_id'];
	}

	/** Beitraege brauchen einen Autor: der erste Administrator. */
	private static function author_id(): int {
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'fields' => 'ID' ) );
		return $admins ? (int) $admins[0] : 0;
	}

	private static function same_site_url( string $url ): string {
		if ( $url === '' ) {
			return '';
		}
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		return wp_parse_url( $url, PHP_URL_HOST ) === $host ? esc_url_raw( strtok( $url, '#' ) ) : '';
	}

	// ─────────────────────────── Bitte um Rueckmeldung ───────────────────────────

	/** @return string[] Absaetze (Text, nicht escaped) */
	public static function feedback_paragraphs(): array {
		return array(
			__( 'Um den Beitrag zu veröffentlichen, brauche ich Deine Rückmeldung. Hat alles geklappt oder hast Du Anmerkungen? Bitte kommentiere nach dem Backen mit einem Foto vom Brot – ganz und im Anschnitt –, sodass unsere Leser sehen können, was sie erwartet :)', 'brotarchitekt' ),
			__( 'Natürlich kannst Du das Rezept auch einfach so nutzen und genießen. Für die nächsten 90 Tage steht es Dir hier zur Verfügung.', 'brotarchitekt' ),
		);
	}

	public static function feedback_html(): string {
		return implode( '', array_map( static fn( $p ) => '<p>' . esc_html( $p ) . '</p>', self::feedback_paragraphs() ) );
	}

	/** Unter nicht freigegebenen Beitraegen: Bitte um Rueckmeldung mit Foto. */
	public static function append_feedback_note( $content ) {
		$id = (int) get_the_ID();
		if ( $id && is_singular( 'post' ) && in_the_loop() && is_main_query() && self::is_unlisted( $id ) ) {
			$content .= '<div class="brotarchitekt-feedback-note" style="margin-top:2em;padding:1em 1.25em;border-left:4px solid #c45c26;background:rgba(196,92,38,.08)">' . self::feedback_html() . '</div>';
		}
		return $content;
	}

	// ─────────────────────────── Versteckt halten ───────────────────────────

	public static function is_unlisted( int $post_id ): bool {
		return get_post_meta( $post_id, self::META_UNLISTED, true ) === '1';
	}

	/** @return int[] */
	private static function unlisted_ids(): array {
		if ( self::$unlisted_ids === null ) {
			global $wpdb;
			self::$unlisted_ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = '1'",
				self::META_UNLISTED
			) ) );
		}
		return self::$unlisted_ids;
	}

	/** Alle Listen im Frontend (Blog, Archive, Suche, Feeds, Sitemap, Widgets, Query-Blocks) und REST. */
	public static function exclude_from_queries( WP_Query $q ): void {
		if ( is_admin() && ! wp_doing_ajax() ) {
			if ( $q->is_main_query() && isset( $_GET['ba_unlisted'] ) && $q->get( 'post_type' ) === 'post' ) {
				$q->set( 'meta_key', self::META_UNLISTED );
				$q->set( 'meta_value', '1' );
			}
			return;
		}
		// Einzelansicht ueber den (geheimen) Link bleibt erlaubt; das Aufraeumen braucht alle.
		if ( $q->is_singular() || $q->get( 'p' ) || $q->get( 'name' ) || $q->get( 'ba_include_unlisted' ) ) {
			return;
		}
		$ids = self::unlisted_ids();
		if ( ! $ids ) {
			return;
		}
		$q->set( 'post__not_in', array_unique( array_merge( (array) $q->get( 'post__not_in' ), $ids ) ) );
	}

	/** Kommentar-Listen (z. B. Widget „Neueste Kommentare“) ohne versteckte Beitraege. */
	public static function exclude_comments( WP_Comment_Query $q ): void {
		if ( is_admin() || ! empty( $q->query_vars['post_id'] ) || ! empty( $q->query_vars['post__in'] ) ) {
			return;
		}
		$ids = self::unlisted_ids();
		if ( $ids ) {
			$q->query_vars['post__not_in'] = array_unique( array_merge( (array) ( $q->query_vars['post__not_in'] ?? array() ), $ids ) );
		}
	}

	public static function exclude_adjacent( string $where ): string {
		$ids = self::unlisted_ids();
		return $ids ? $where . ' AND p.ID NOT IN (' . implode( ',', $ids ) . ')' : $where;
	}

	/** @param mixed $post */
	private static function post_is_unlisted( $post ): bool {
		$id = is_object( $post ) ? (int) ( $post->ID ?? 0 ) : (int) $post;
		return $id > 0 && self::is_unlisted( $id );
	}

	/** Jetpack Social/Publicize: versteckte Beitraege nie automatisch teilen. */
	public static function jetpack_no_publicize( $should, $post ) {
		return self::post_is_unlisted( $post ) ? false : $should;
	}

	/**
	 * Jetpack Sync: Inhalt versteckter Beitraege nicht an WordPress.com senden.
	 * Damit tauchen sie weder im Reader, in der Jetpack-Suche, bei aehnlichen Beitraegen
	 * noch in Abo-Mails auf. Nach der Freigabe wird der Beitrag normal synchronisiert.
	 */
	public static function jetpack_block_sync( $prevent, $post ) {
		return self::post_is_unlisted( $post ) ? true : $prevent;
	}

	/** Jetpack-Sitemap. */
	public static function jetpack_skip_post( $skip, $post ) {
		return self::post_is_unlisted( $post ) ? true : $skip;
	}

	/** Jetpack „Aehnliche Beitraege“. */
	public static function jetpack_related_exclude( $ids ) {
		return array_values( array_unique( array_merge( (array) $ids, self::unlisted_ids() ) ) );
	}

	/** @param array<string, bool|string> $robots */
	public static function robots( array $robots ): array {
		if ( is_singular( 'post' ) && self::is_unlisted( (int) get_queried_object_id() ) ) {
			$robots['noindex']  = true;
			$robots['nofollow'] = true;
		}
		return $robots;
	}

	public static function author_name( $name ) {
		$post = get_post();
		if ( $post && $post->post_type === 'post' ) {
			$custom = get_post_meta( $post->ID, self::META_NAME, true );
			if ( is_string( $custom ) && $custom !== '' ) {
				return $custom;
			}
		}
		return $name;
	}

	// ─────────────────────────── Admin ───────────────────────────

	/** @param array<string, string> $cols */
	public static function admin_column( array $cols ): array {
		$cols['ba_community'] = __( 'Community', 'brotarchitekt' );
		return $cols;
	}

	public static function admin_column_value( string $col, int $post_id ): void {
		if ( $col !== 'ba_community' ) {
			return;
		}
		if ( self::is_unlisted( $post_id ) ) {
			$counts = wp_count_comments( $post_id );
			$c      = (int) $counts->approved + (int) $counts->moderated;
			echo '<strong>' . esc_html__( 'Wartet auf Freigabe', 'brotarchitekt' ) . '</strong><br>';
			/* translators: %d: Anzahl Kommentare */
			echo esc_html( sprintf( _n( '%d Kommentar', '%d Kommentare', $c, 'brotarchitekt' ), $c ) );
			if ( (int) $counts->moderated > 0 ) {
				/* translators: %d: Anzahl wartender Kommentare */
				echo ' (' . esc_html( sprintf( __( '%d noch nicht freigeschaltet', 'brotarchitekt' ), (int) $counts->moderated ) ) . ')';
			}
		} elseif ( get_post_meta( $post_id, self::META_NAME, true ) !== '' ) {
			echo esc_html__( 'Freigegeben', 'brotarchitekt' );
		}
	}

	/** @param array<string, string> $views */
	public static function admin_view( array $views ): array {
		$n = count( self::unlisted_ids() );
		$url = add_query_arg( array( 'post_type' => 'post', 'ba_unlisted' => 1 ), admin_url( 'edit.php' ) );
		$cur = isset( $_GET['ba_unlisted'] ) ? ' class="current" aria-current="page"' : '';
		$views['ba_unlisted'] = sprintf( '<a href="%s"%s>%s <span class="count">(%d)</span></a>', esc_url( $url ), $cur, esc_html__( 'Community: wartet auf Freigabe', 'brotarchitekt' ), $n );
		return $views;
	}

	/**
	 * Freigeben: sichtbar machen und einen lesbaren Slug aus dem Titel vergeben.
	 * Der alte geheime Link leitet automatisch weiter (WordPress merkt sich alte Slugs).
	 */
	public static function release( int $post_id ): void {
		delete_post_meta( $post_id, self::META_UNLISTED );
		self::$unlisted_ids = null;
		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}
		// Immer speichern, damit Jetpack den nun sichtbaren Beitrag synchronisiert.
		$update = array( 'ID' => $post_id );
		if ( str_starts_with( $post->post_name, 'rezept-' ) ) {
			$update['post_name'] = sanitize_title( $post->post_title );
		}
		remove_action( 'save_post_post', array( __CLASS__, 'save_meta_box' ), 10 );
		wp_update_post( $update );
		add_action( 'save_post_post', array( __CLASS__, 'save_meta_box' ), 10, 2 );
	}

	public static function meta_box( WP_Post $post ): void {
		if ( get_post_meta( $post->ID, self::META_NAME, true ) === '' ) {
			return; // kein Community-Rezept
		}
		add_meta_box( 'ba_community', __( 'Community-Rezept', 'brotarchitekt' ), array( __CLASS__, 'render_meta_box' ), 'post', 'side', 'high' );
	}

	public static function render_meta_box( WP_Post $post ): void {
		wp_nonce_field( 'ba_community_box', 'ba_community_nonce' );
		$unlisted = self::is_unlisted( $post->ID );
		echo '<p>' . esc_html__( 'Gespeichert von:', 'brotarchitekt' ) . ' <strong>' . esc_html( (string) get_post_meta( $post->ID, self::META_NAME, true ) ) . '</strong></p>';
		echo '<p><label><input type="checkbox" name="ba_unlisted" value="1"' . checked( $unlisted, true, false ) . '> ' . esc_html__( 'Noch nicht freigegeben (nur über den geheimen Link erreichbar)', 'brotarchitekt' ) . '</label></p>';
		if ( $unlisted ) {
			echo '<p><a href="' . esc_url( get_permalink( $post ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Geheimen Link öffnen', 'brotarchitekt' ) . '</a></p>';
			/* translators: %d: Tage */
			echo '<p class="description">' . esc_html( sprintf( __( 'Ohne Freigabe kommt der Beitrag %d Tage nach dem Speichern automatisch in den Papierkorb.', 'brotarchitekt' ), self::MAX_AGE_DAYS ) ) . '</p>';
		}
	}

	public static function save_meta_box( int $post_id, WP_Post $post ): void {
		if ( ! isset( $_POST['ba_community_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['ba_community_nonce'] ) ), 'ba_community_box' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$want_unlisted = ! empty( $_POST['ba_unlisted'] );
		if ( ! $want_unlisted && self::is_unlisted( $post_id ) ) {
			self::release( $post_id );
		} elseif ( $want_unlisted && ! self::is_unlisted( $post_id ) ) {
			update_post_meta( $post_id, self::META_UNLISTED, '1' );
			self::$unlisted_ids = null;
		}
	}

	// ─────────────────────────── Aufraeumen ───────────────────────────

	public static function schedule_cleanup(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	public static function unschedule_cleanup(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/** Nicht freigegebene Beitraege nach 90 Tagen in den Papierkorb. */
	public static function cleanup(): int {
		$old = get_posts( array(
			'post_type'        => 'post',
			'post_status'      => 'any',
			'posts_per_page'   => 200,
			'fields'           => 'ids',
			'suppress_filters'    => true,
			'ba_include_unlisted' => true,
			'meta_key'         => self::META_UNLISTED,
			'meta_value'       => '1',
			'date_query'       => array( array( 'column' => 'post_date_gmt', 'before' => self::MAX_AGE_DAYS . ' days ago' ) ),
		) );
		foreach ( $old as $id ) {
			wp_trash_post( (int) $id );
		}
		self::$unlisted_ids = null;
		return count( $old );
	}
}
