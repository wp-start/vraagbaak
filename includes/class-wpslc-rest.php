<?php
/**
 * REST-API voor de chatwidget (publiek) en de inbox in wp-admin (alleen medewerkers).
 * Namespace: /wp-json/wpslc/v1/
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPSLC_Rest {

	const NS = 'wpslc/v1';

	public static function register_routes() {
		$public = '__return_true';
		$staff  = array( __CLASS__, 'is_staff' );

		register_rest_route( self::NS, '/faq', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'faq' ),
			'permission_callback' => $public,
		) );
		register_rest_route( self::NS, '/event', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'event' ),
			'permission_callback' => $public,
		) );
		register_rest_route( self::NS, '/handoff', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'handoff' ),
			'permission_callback' => $public,
		) );
		register_rest_route( self::NS, '/conv/(?P<token>[a-f0-9]{32})', array(
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'conv_get' ),
				'permission_callback' => $public,
			),
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'conv_post' ),
				'permission_callback' => $public,
			),
		) );

		// Medewerkers
		register_rest_route( self::NS, '/admin/convs', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'admin_convs' ),
			'permission_callback' => $staff,
		) );
		register_rest_route( self::NS, '/admin/conv/(?P<id>\d+)', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'admin_conv' ),
			'permission_callback' => $staff,
		) );
		register_rest_route( self::NS, '/admin/conv/(?P<id>\d+)/reply', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'admin_reply' ),
			'permission_callback' => $staff,
		) );
		register_rest_route( self::NS, '/admin/conv/(?P<id>\d+)/status', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'admin_status' ),
			'permission_callback' => $staff,
		) );
	}

	public static function is_staff() {
		return current_user_can( 'manage_woocommerce' ) || current_user_can( 'manage_options' );
	}

	/* ------------------------------------------------------------------ *
	 * Hulpfuncties
	 * ------------------------------------------------------------------ */

	/** Eenvoudige rate limit per IP (gehasht opgeslagen). */
	private static function limited( $bucket, $max, $window ) {
		/**
		 * Alleen voor testomgevingen (loadtests vanaf één IP): zet via een mu-plugin
		 * add_filter( 'wpslc_rate_limit_enabled', '__return_false' ). Standaard altijd aan.
		 */
		if ( ! apply_filters( 'wpslc_rate_limit_enabled', true, $bucket ) ) {
			return false;
		}
		$key = 'wpslc_rl_' . $bucket . '_' . substr( md5( self::client_ip() . wp_salt( 'nonce' ) ), 0, 16 );
		$n   = (int) get_transient( $key );
		if ( $n >= $max ) {
			return true;
		}
		set_transient( $key, $n + 1, $window );
		return false;
	}

	/**
	 * IP van de bezoeker, alleen gebruikt als (gehashte) sleutel voor de rate limit.
	 * IPv6 wordt teruggebracht tot het /64-netwerk, anders kan één aansluiting eindeloos wisselen.
	 * Achter een proxy of CDN kan de site het echte adres doorgeven via het filter 'wpslc_client_ip'.
	 */
	private static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0';
		$ip = (string) apply_filters( 'wpslc_client_ip', $ip );
		if ( false !== strpos( $ip, ':' ) ) {
			$bin = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( false !== $bin && 16 === strlen( $bin ) ) {
				$ip = inet_ntop( substr( $bin, 0, 8 ) . str_repeat( "\0", 8 ) );
			}
		}
		return $ip;
	}

	/** Teller voor de hele site (niet per IP), als vangnet tegen mail- en databaseflooding. */
	private static function limited_global( $bucket, $max, $window ) {
		if ( ! apply_filters( 'wpslc_rate_limit_enabled', true, $bucket ) ) {
			return false;
		}
		$key = 'wpslc_rlg_' . $bucket;
		$n   = (int) get_transient( $key );
		if ( $n >= $max ) {
			return true;
		}
		set_transient( $key, $n + 1, $window );
		return false;
	}

	private static function too_many() {
		return new WP_REST_Response( array( 'error' => 'Even rustig aan, probeer het zo opnieuw.' ), 429 );
	}

	private static function nocache( $data, $status = 200 ) {
		$r = new WP_REST_Response( $data, $status );
		$r->header( 'Cache-Control', 'no-store, max-age=0' );
		return $r;
	}

	private static function fmt_messages( array $rows ) {
		return array_map(
			function ( $m ) {
				return array(
					'id'   => (int) $m['id'],
					'from' => $m['sender'],
					'text' => $m['body'],
					'time' => mysql2date( 'H:i', $m['created_at'] ),
					'date' => mysql2date( 'j M', $m['created_at'] ),
				);
			},
			$rows
		);
	}

	/* ------------------------------------------------------------------ *
	 * Publiek
	 * ------------------------------------------------------------------ */

	public static function faq() {
		$out = array();
		foreach ( WPSLC_Store::get_faqs( true ) as $f ) {
			$out[] = array(
				'id'       => (int) $f['id'],
				'question' => WPSLC_Store::fill_placeholders( $f['question'] ),
				'answer'   => WPSLC_Store::fill_placeholders( $f['answer'] ),
				'triggers' => WPSLC_Store::clean_triggers( $f['triggers'] ),
				'link'     => $f['link'],
				'action'   => $f['action'],
			);
		}
		$r = new WP_REST_Response(
			array(
				'version' => (int) get_option( 'wpslc_faq_version', 1 ),
				'online'  => WPSLC_Store::agent_online(),
				'faqs'    => $out,
			)
		);
		$r->header( 'Cache-Control', 'public, max-age=60' );
		return $r;
	}

	/**
	 * Gebeurtenissen uit de widget:
	 *  answered  – bot gaf antwoord (faq_id)
	 *  unmatched – bot wist het niet (text)
	 *  unhelpful – klant gaf duim omlaag (text + faq_id)
	 *  picked    – bot twijfelde, klant koos zelf een suggestie (text + faq_id)
	 */
	public static function event( WP_REST_Request $req ) {
		if ( self::limited( 'ev', 120, 10 * MINUTE_IN_SECONDS ) ) {
			return self::too_many();
		}
		$type   = sanitize_key( $req->get_param( 'type' ) );
		$text   = mb_substr( sanitize_text_field( (string) $req->get_param( 'text' ) ), 0, 500 );
		$faq_id = absint( $req->get_param( 'faq_id' ) );

		switch ( $type ) {
			case 'answered':
				if ( $faq_id ) {
					WPSLC_Store::faq_hit( $faq_id );
				}
				WPSLC_Store::stat( 'answered' );
				break;
			case 'unmatched':
				WPSLC_Store::learn( 'unmatched', $text );
				WPSLC_Store::stat( 'unmatched' );
				break;
			case 'unhelpful':
				WPSLC_Store::learn( 'unhelpful', $text, $faq_id );
				WPSLC_Store::stat( 'unhelpful' );
				break;
			case 'picked':
				if ( $faq_id ) {
					WPSLC_Store::faq_hit( $faq_id );
				}
				WPSLC_Store::learn( 'picked', $text, $faq_id );
				WPSLC_Store::stat( 'answered' );
				break;
			default:
				return self::nocache( array( 'ok' => false ), 400 );
		}
		return self::nocache( array( 'ok' => true ) );
	}

	/** Klant wil een medewerker: gesprek aanmaken + e-mail naar het team. */
	public static function handoff( WP_REST_Request $req ) {
		// Honeypot: echte mensen vullen dit verborgen veld niet in.
		if ( '' !== (string) $req->get_param( 'website' ) ) {
			return self::nocache( array( 'ok' => true, 'token' => str_repeat( '0', 32 ) ) );
		}
		if ( self::limited( 'ho', 6, HOUR_IN_SECONDS ) || self::limited_global( 'ho', (int) apply_filters( 'wpslc_handoff_limit_per_hour', 60 ), HOUR_IN_SECONDS ) ) {
			return self::too_many();
		}

		$name     = sanitize_text_field( (string) $req->get_param( 'name' ) );
		$email    = sanitize_email( (string) $req->get_param( 'email' ) );
		$phone    = WPSLC_Store::clean_phone( (string) $req->get_param( 'phone' ) );
		$question = sanitize_textarea_field( (string) $req->get_param( 'question' ) );
		$page     = esc_url_raw( (string) $req->get_param( 'page' ) );

		if ( ! is_email( $email ) ) {
			$email = '';
		}
		if ( '' === $email && '' === $phone ) {
			return self::nocache( array( 'error' => 'Vul een geldig e-mailadres of telefoonnummer in.' ), 400 );
		}
		if ( mb_strlen( trim( $question ) ) < 2 ) {
			return self::nocache( array( 'error' => 'Vul een vraag in.' ), 400 );
		}

		$conv = WPSLC_Store::create_conv( $name, $email, $page, $phone );

		// Eerdere chat met de bot meesturen zodat de medewerker context heeft.
		// De browser stuurt dit mee en kan het vervalsen: alleen echte FAQ-antwoorden worden als "Bot" opgeslagen,
		// overige bot-regels als systeemregel met de vermelding dat ze niet gecontroleerd zijn.
		$transcript = $req->get_param( 'transcript' );
		if ( is_array( $transcript ) ) {
			$answers = array();
			foreach ( WPSLC_Store::get_faqs( true ) as $f ) {
				$answers[ WPSLC_Store::fill_placeholders( $f['answer'] ) ] = true;
			}
			foreach ( array_slice( $transcript, -20 ) as $t ) {
				if ( is_array( $t ) && isset( $t['from'], $t['text'] ) ) {
					$text = mb_substr( sanitize_textarea_field( (string) $t['text'] ), 0, 1500 );
					if ( 'bot' !== $t['from'] ) {
						WPSLC_Store::add_msg( $conv['id'], 'customer', $text );
					} elseif ( isset( $answers[ $text ] ) ) {
						WPSLC_Store::add_msg( $conv['id'], 'bot', $text );
					} else {
						WPSLC_Store::add_msg( $conv['id'], 'system', 'Bot (niet gecontroleerd): ' . $text );
					}
				}
			}
		}
		WPSLC_Store::add_msg( $conv['id'], 'customer', $question );
		WPSLC_Store::learn( 'escalated', $question, null, $conv['id'] );
		WPSLC_Store::stat( 'escalated' );

		$online = WPSLC_Store::agent_online();
		WPSLC_Store::add_msg(
			$conv['id'],
			'system',
			$online ? WPSLC_Store::settings()['online_text'] : WPSLC_Store::settings()['offline_text']
		);

		WPSLC_Store::notify_team(
			$conv['id'],
			( $phone ? '[Live chat] Terugbellen ' . $phone : '[Live chat] Nieuwe vraag' ) . ( $name ? ' – ' . $name : '' ) . ': ' . mb_substr( preg_replace( '/\s+/', ' ', $question ), 0, 60 ),
			'Een klant wil een medewerker spreken in de live chat. De bot kon deze vraag niet beantwoorden.'
		);

		return self::nocache(
			array(
				'ok'       => true,
				'token'    => $conv['token'],
				'online'   => $online,
				'messages' => self::fmt_messages( WPSLC_Store::messages( $conv['id'] ) ),
			)
		);
	}

	public static function conv_get( WP_REST_Request $req ) {
		if ( self::limited( 'poll', 400, 10 * MINUTE_IN_SECONDS ) ) {
			return self::too_many();
		}
		$conv = WPSLC_Store::conv_by_token( $req['token'] );
		if ( ! $conv ) {
			return self::nocache( array( 'error' => 'not_found' ), 404 );
		}
		return self::nocache(
			array(
				'status'   => $conv['status'],
				'online'   => WPSLC_Store::agent_online(),
				'messages' => self::fmt_messages( WPSLC_Store::messages( $conv['id'], absint( $req->get_param( 'after' ) ) ) ),
			)
		);
	}

	public static function conv_post( WP_REST_Request $req ) {
		if ( self::limited( 'msg', 40, 10 * MINUTE_IN_SECONDS ) ) {
			return self::too_many();
		}
		$conv = WPSLC_Store::conv_by_token( $req['token'] );
		if ( ! $conv ) {
			return self::nocache( array( 'error' => 'not_found' ), 404 );
		}
		$text = sanitize_textarea_field( (string) $req->get_param( 'text' ) );
		if ( '' === trim( $text ) ) {
			return self::nocache( array( 'error' => 'empty' ), 400 );
		}
		$id = WPSLC_Store::add_msg( $conv['id'], 'customer', $text );
		WPSLC_Store::update_conv( $conv['id'], array( 'status' => 'open', 'unread' => 1 ) );

		// Geen medewerker online? Mail het team, maar hooguit één keer per 10 minuten per gesprek.
		$last = $conv['notified_at'] ? strtotime( $conv['notified_at'] ) : 0;
		if ( ! WPSLC_Store::agent_online() && ( strtotime( current_time( 'mysql' ) ) - $last ) > 10 * MINUTE_IN_SECONDS ) {
			WPSLC_Store::notify_team( $conv['id'], '[Live chat] Nieuw bericht van ' . ( $conv['name'] ? $conv['name'] : $conv['email'] ), 'De klant heeft een nieuw bericht gestuurd in de live chat.' );
		}
		return self::nocache( array( 'ok' => true, 'id' => $id ) );
	}

	/* ------------------------------------------------------------------ *
	 * Medewerkers
	 * ------------------------------------------------------------------ */

	public static function admin_convs( WP_REST_Request $req ) {
		WPSLC_Store::agent_heartbeat();
		$status = sanitize_key( (string) $req->get_param( 'status' ) );
		$rows   = WPSLC_Store::list_convs( in_array( $status, array( 'open', 'answered', 'closed' ), true ) ? $status : '' );
		return self::nocache(
			array(
				'convs'  => array_map(
					function ( $c ) {
						return array(
							'id'      => (int) $c['id'],
							'name'    => $c['name'],
							'email'   => $c['email'] ? $c['email'] : $c['phone'],
							'status'  => $c['status'],
							'unread'  => (int) $c['unread'],
							'preview' => mb_substr( (string) $c['last_customer'], 0, 90 ),
							'updated' => mysql2date( 'j M H:i', $c['updated_at'] ),
						);
					},
					$rows ? $rows : array()
				),
				'unread' => WPSLC_Store::open_conv_count(),
				'learn'  => WPSLC_Store::learn_open_count(),
			)
		);
	}

	public static function admin_conv( WP_REST_Request $req ) {
		WPSLC_Store::agent_heartbeat();
		$conv = WPSLC_Store::conv( (int) $req['id'] );
		if ( ! $conv ) {
			return self::nocache( array( 'error' => 'not_found' ), 404 );
		}
		$after = absint( $req->get_param( 'after' ) );
		if ( $conv['unread'] ) {
			WPSLC_Store::update_conv( $conv['id'], array( 'unread' => 0 ) );
		}
		$msgs  = WPSLC_Store::messages( $conv['id'], $after );
		$first = '';
		foreach ( WPSLC_Store::messages( $conv['id'] ) as $m ) {
			if ( 'customer' === $m['sender'] ) {
				$first = $m['body']; // laatste klantvraag vóór de overdracht = beste kandidaat voor een nieuwe FAQ
			}
			if ( 'system' === $m['sender'] && 0 !== strpos( $m['body'], 'Bot (niet gecontroleerd)' ) ) {
				break;
			}
		}
		return self::nocache(
			array(
				'conv'     => array(
					'id'      => (int) $conv['id'],
					'name'    => $conv['name'],
					'email'   => $conv['email'],
					'phone'   => $conv['phone'],
					'page'    => $conv['page'],
					'status'  => $conv['status'],
					'created' => mysql2date( 'j M Y H:i', $conv['created_at'] ),
				),
				'question' => $first,
				'triggers' => implode( ', ', WPSLC_Store::suggest_triggers( $first ) ),
				'messages' => self::fmt_messages( $msgs ),
			)
		);
	}

	public static function admin_reply( WP_REST_Request $req ) {
		$conv = WPSLC_Store::conv( (int) $req['id'] );
		if ( ! $conv ) {
			return self::nocache( array( 'error' => 'not_found' ), 404 );
		}
		$text = sanitize_textarea_field( (string) $req->get_param( 'text' ) );
		if ( '' === trim( $text ) ) {
			return self::nocache( array( 'error' => 'Leeg bericht' ), 400 );
		}
		$id = WPSLC_Store::add_msg( $conv['id'], 'agent', $text );
		WPSLC_Store::update_conv( $conv['id'], array( 'status' => 'answered', 'unread' => 0 ) );

		$mailed = false;
		if ( $req->get_param( 'mail' ) ) {
			$mailed = WPSLC_Store::mail_customer( $conv['id'], $text );
		}

		// Antwoord meteen aan de bot leren.
		$faq_id = 0;
		$learn  = $req->get_param( 'learn' );
		if ( is_array( $learn ) && ! empty( $learn['question'] ) ) {
			$existing = absint( $learn['faq_id'] ?? 0 );
			if ( $existing ) {
				WPSLC_Store::add_triggers( $existing, $learn['triggers'] ?? '' );
				$faq_id = $existing;
			} else {
				$faq_id = WPSLC_Store::save_faq(
					array(
						'question' => $learn['question'],
						'answer'   => ! empty( $learn['answer'] ) ? $learn['answer'] : $text,
						'triggers' => $learn['triggers'] ?? '',
						'category' => 'Geleerd uit chat',
					),
					0,
					'learned'
				);
			}
			// Bijbehorende items op de leerlijst afvinken (dit gesprek + dezelfde vraag eerder zonder antwoord).
			global $wpdb;
			$t = WPSLC_Store::table( 'learn' );
			// phpcs:ignore WordPress.DB.PreparedSQL
			$wpdb->query( $wpdb->prepare( "UPDATE $t SET status = 'done' WHERE status = 'new' AND (conv_id = %d OR text = %s)", $conv['id'], sanitize_text_field( $learn['question'] ) ) );
		}

		return self::nocache( array( 'ok' => true, 'id' => $id, 'mailed' => (bool) $mailed, 'faq_id' => $faq_id ) );
	}

	public static function admin_status( WP_REST_Request $req ) {
		$conv   = WPSLC_Store::conv( (int) $req['id'] );
		$status = sanitize_key( (string) $req->get_param( 'status' ) );
		if ( ! $conv || ! in_array( $status, array( 'open', 'answered', 'closed' ), true ) ) {
			return self::nocache( array( 'error' => 'bad_request' ), 400 );
		}
		WPSLC_Store::update_conv( $conv['id'], array( 'status' => $status, 'unread' => 0 ) );
		if ( 'closed' === $status ) {
			WPSLC_Store::add_msg( $conv['id'], 'system', 'Dit gesprek is afgesloten. Nog een vraag? Stel hem gerust hieronder.' );
		}
		return self::nocache( array( 'ok' => true ) );
	}
}
