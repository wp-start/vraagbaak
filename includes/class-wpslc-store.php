<?php
/**
 * Opslag: database-tabellen, instellingen, FAQ's, gesprekken, leerlijst, statistiek en e-mail.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPSLC_Store {

	const DB_VERSION = '2';

	/* ------------------------------------------------------------------ *
	 * Installatie
	 * ------------------------------------------------------------------ */

	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'wpslc_' . $name;
	}

	public static function activate() {
		self::install_tables();
		if ( 0 === self::faq_count() ) {
			self::import_file( WPSLC_DIR . 'data/faq-start.json', 'import' );
		}
		if ( ! wp_next_scheduled( 'wpslc_daily_cleanup' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'wpslc_daily_cleanup' );
		}
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( 'wpslc_daily_cleanup' );
	}

	public static function maybe_upgrade() {
		if ( get_option( 'wpslc_db_version' ) !== self::DB_VERSION ) {
			self::install_tables();
		}
	}

	private static function install_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();

		dbDelta(
			'CREATE TABLE ' . self::table( 'faq' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			question text NOT NULL,
			answer text NOT NULL,
			triggers text NOT NULL,
			category varchar(190) NOT NULL DEFAULT '',
			link varchar(255) NOT NULL DEFAULT '',
			active tinyint(1) NOT NULL DEFAULT 1,
			hits int(10) unsigned NOT NULL DEFAULT 0,
			source varchar(20) NOT NULL DEFAULT 'manual',
			action varchar(20) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY active (active)
		) $c;"
		);

		dbDelta(
			'CREATE TABLE ' . self::table( 'conv' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			token char(32) NOT NULL,
			name varchar(100) NOT NULL DEFAULT '',
			email varchar(190) NOT NULL DEFAULT '',
			phone varchar(40) NOT NULL DEFAULT '',
			page varchar(255) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'open',
			unread tinyint(1) NOT NULL DEFAULT 1,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			notified_at datetime NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY token (token),
			KEY status (status)
		) $c;"
		);

		dbDelta(
			'CREATE TABLE ' . self::table( 'msg' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			conv_id bigint(20) unsigned NOT NULL,
			sender varchar(10) NOT NULL,
			body text NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY conv_id (conv_id)
		) $c;"
		);

		dbDelta(
			'CREATE TABLE ' . self::table( 'learn' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			hash char(32) NOT NULL,
			kind varchar(20) NOT NULL,
			text varchar(500) NOT NULL,
			faq_id bigint(20) unsigned NULL DEFAULT NULL,
			conv_id bigint(20) unsigned NULL DEFAULT NULL,
			count int(10) unsigned NOT NULL DEFAULT 1,
			status varchar(20) NOT NULL DEFAULT 'new',
			first_at datetime NOT NULL,
			last_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY hash (hash),
			KEY status (status)
		) $c;"
		);

		update_option( 'wpslc_db_version', self::DB_VERSION );
	}

	/* ------------------------------------------------------------------ *
	 * Instellingen
	 * ------------------------------------------------------------------ */

	public static function defaults() {
		return array(
			'enabled'          => 1,
			'hide_on_checkout' => 0,
			'notify_email'     => get_option( 'admin_email' ),
			'contact_email'    => get_option( 'woocommerce_email_from_address' ) ? get_option( 'woocommerce_email_from_address' ) : get_option( 'admin_email' ),
			'bot_name'         => get_bloginfo( 'name' ),
			'welcome'          => 'Hoi! 👋 Stel je vraag over bestellen, verzending, retour of producten. Ik help je direct, en kan ik het niet beantwoorden, dan verbind ik je door met een medewerker.',
			'online_text'      => 'Een medewerker is online en reageert hier zo.',
			'offline_text'     => 'Er is nu geen medewerker online. We beantwoorden je vraag per e-mail, meestal binnen één werkdag.',
			'color'            => '#2563eb',
			'header_color'     => '#1f2937',
			'threshold'        => 2.5,
			'retention_days'   => 180,
			'privacy_url'      => get_privacy_policy_url(),
			'popular'          => '',
			'formal'           => 0,
		);
	}

	/**
	 * Publiek e-mailadres voor klanten (instelling "Publiek e-mailadres"; standaard het afzenderadres van WooCommerce,
	 * anders het beheerdersadres). Het meldingsadres wordt nooit aan klanten getoond.
	 */
	public static function contact_email() {
		$s = self::settings();
		return is_email( $s['contact_email'] ) ? $s['contact_email'] : '';
	}

	/**
	 * Vervangt placeholders in FAQ-teksten door de instellingen van deze site,
	 * zodat dezelfde FAQ-set op elke site bruikbaar is.
	 */
	public static function fill_placeholders( $text ) {
		$s = self::settings();
		return strtr(
			(string) $text,
			array(
				'{shop_name}'     => $s['bot_name'],
				'{contact_email}' => self::contact_email(),
				'{privacy_url}'   => $s['privacy_url'] ? $s['privacy_url'] : home_url( '/' ),
				'{site_url}'      => home_url( '/' ),
			)
		);
	}

	public static function settings() {
		$s = get_option( 'wpslc_settings', array() );
		return wp_parse_args( is_array( $s ) ? $s : array(), self::defaults() );
	}

	public static function save_settings( array $in ) {
		$d = self::defaults();
		$s = array(
			'enabled'          => empty( $in['enabled'] ) ? 0 : 1,
			'hide_on_checkout' => empty( $in['hide_on_checkout'] ) ? 0 : 1,
			'notify_email'     => sanitize_email( $in['notify_email'] ?? '' ),
			'contact_email'    => sanitize_email( $in['contact_email'] ?? '' ),
			'bot_name'         => sanitize_text_field( $in['bot_name'] ?? '' ),
			'welcome'          => sanitize_textarea_field( $in['welcome'] ?? '' ),
			'online_text'      => sanitize_text_field( $in['online_text'] ?? '' ),
			'offline_text'     => sanitize_text_field( $in['offline_text'] ?? '' ),
			'color'            => sanitize_hex_color( $in['color'] ?? '' ),
			'header_color'     => sanitize_hex_color( $in['header_color'] ?? '' ),
			'threshold'        => max( 1, min( 10, (float) ( $in['threshold'] ?? $d['threshold'] ) ) ),
			'retention_days'   => max( 7, min( 3650, (int) ( $in['retention_days'] ?? $d['retention_days'] ) ) ),
			'privacy_url'      => esc_url_raw( $in['privacy_url'] ?? '' ),
			'formal'           => empty( $in['formal'] ) ? 0 : 1,
			'popular'          => implode( ',', array_filter( array_map( 'absint', explode( ',', (string) ( $in['popular'] ?? '' ) ) ) ) ),
		);
		foreach ( $s as $k => $v ) {
			if ( '' === $v || null === $v ) {
				$s[ $k ] = $d[ $k ];
			}
		}
		update_option( 'wpslc_settings', $s );
	}

	/* ------------------------------------------------------------------ *
	 * FAQ
	 * ------------------------------------------------------------------ */

	/** Wat de chat na een antwoord doet: '' (niets) of 'contact' (meteen contactformulier tonen). */
	public static function clean_action( $a ) {
		return in_array( $a, array( 'contact' ), true ) ? $a : '';
	}

	/** Telefoonnummer opschonen; geeft '' als het geen bruikbaar nummer is (8–15 cijfers). */
	public static function clean_phone( $p ) {
		$p = trim( preg_replace( '/[^0-9+()\-. ]/', '', (string) $p ) );
		$digits = preg_replace( '/\D/', '', $p );
		return ( strlen( $digits ) >= 8 && strlen( $digits ) <= 15 ) ? mb_substr( $p, 0, 40 ) : '';
	}

	public static function faq_count() {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table( 'faq' ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function bump_version() {
		update_option( 'wpslc_faq_version', (int) get_option( 'wpslc_faq_version', 1 ) + 1 );
	}

	public static function clean_triggers( $triggers ) {
		if ( is_string( $triggers ) ) {
			$triggers = preg_split( '/[,\n;]+/', $triggers );
		}
		$out = array();
		foreach ( (array) $triggers as $t ) {
			$t = trim( mb_strtolower( sanitize_text_field( $t ) ) );
			if ( '' !== $t && mb_strlen( $t ) <= 80 ) {
				$out[ $t ] = true;
			}
		}
		return array_keys( $out );
	}

	public static function get_faqs( $only_active = true ) {
		global $wpdb;
		$where = $only_active ? 'WHERE active = 1' : '';
		$rows  = $wpdb->get_results( 'SELECT * FROM ' . self::table( 'faq' ) . " $where ORDER BY category, id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return $rows ? $rows : array();
	}

	public static function get_faq( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'faq' ) . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Maakt of wijzigt een FAQ. Geeft het id terug.
	 */
	public static function save_faq( array $f, $id = 0, $source = 'manual' ) {
		global $wpdb;
		$now  = current_time( 'mysql' );
		$question = sanitize_text_field( $f['question'] ?? '' );
		if ( 'learned' === $source ) {
			// Vraagtekst komt van een bezoeker en verschijnt later als knop: geen links of e-mailadressen.
			$question = trim( preg_replace( '#(https?://\S+|www\.\S+|\S+@\S+)#i', '', $question ) );
		}
		$data = array(
			'question'   => $question,
			'answer'     => sanitize_textarea_field( $f['answer'] ?? '' ),
			'triggers'   => implode( ', ', self::clean_triggers( $f['triggers'] ?? '' ) ),
			'category'   => sanitize_text_field( $f['category'] ?? '' ),
			'link'       => esc_url_raw( $f['link'] ?? '' ),
			'action'     => self::clean_action( $f['action'] ?? '' ),
			'active'     => isset( $f['active'] ) ? ( $f['active'] ? 1 : 0 ) : 1,
			'updated_at' => $now,
		);
		if ( '' === $data['question'] || '' === $data['answer'] ) {
			return 0;
		}
		if ( $id ) {
			$wpdb->update( self::table( 'faq' ), $data, array( 'id' => (int) $id ) );
		} else {
			$data['created_at'] = $now;
			$data['source']     = sanitize_key( $source );
			$wpdb->insert( self::table( 'faq' ), $data );
			$id = (int) $wpdb->insert_id;
		}
		self::bump_version();
		return (int) $id;
	}

	public static function add_triggers( $faq_id, $triggers ) {
		$faq = self::get_faq( $faq_id );
		if ( ! $faq ) {
			return false;
		}
		$merged = array_unique( array_merge( self::clean_triggers( $faq['triggers'] ), self::clean_triggers( $triggers ) ) );
		global $wpdb;
		$wpdb->update(
			self::table( 'faq' ),
			array(
				'triggers'   => implode( ', ', $merged ),
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'id' => (int) $faq_id )
		);
		self::bump_version();
		return true;
	}

	public static function delete_faq( $id ) {
		global $wpdb;
		$wpdb->delete( self::table( 'faq' ), array( 'id' => (int) $id ) );
		self::bump_version();
	}

	public static function faq_hit( $id ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table( 'faq' ) . ' SET hits = hits + 1 WHERE id = %d', $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Importeert FAQ's uit JSON ({"faqs":[...]} of een lijst) of CSV (vraag;antwoord;triggers;categorie;link).
	 * Bestaande vragen met exact dezelfde tekst worden bijgewerkt in plaats van dubbel toegevoegd.
	 */
	public static function import_string( $content, $source = 'import' ) {
		$items   = array();
		$content = trim( (string) $content );
		$json    = json_decode( $content, true );

		if ( is_array( $json ) ) {
			$list = isset( $json['faqs'] ) ? $json['faqs'] : $json;
			foreach ( (array) $list as $r ) {
				if ( is_array( $r ) ) {
					$items[] = array(
						'question' => $r['question'] ?? ( $r['q'] ?? '' ),
						'answer'   => $r['answer'] ?? ( $r['a'] ?? '' ),
						'triggers' => $r['triggers'] ?? ( $r['t'] ?? '' ),
						'category' => $r['category'] ?? '',
						'link'     => $r['link'] ?? '',
						'action'   => $r['action'] ?? '',
					);
				}
			}
		} else {
			$lines = preg_split( '/\r\n|\r|\n/', $content );
			$delim = ( substr_count( $lines[0] ?? '', ';' ) >= substr_count( $lines[0] ?? '', ',' ) ) ? ';' : ',';
			foreach ( $lines as $i => $line ) {
				if ( '' === trim( $line ) ) {
					continue;
				}
				$c = str_getcsv( $line, $delim );
				if ( 0 === $i && preg_match( '/^(vraag|question)$/i', trim( $c[0] ?? '' ) ) ) {
					continue; // kopregel
				}
				$items[] = array(
					'question' => $c[0] ?? '',
					'answer'   => $c[1] ?? '',
					'triggers' => str_replace( '|', ',', $c[2] ?? '' ),
					'category' => $c[3] ?? '',
					'link'     => $c[4] ?? '',
				);
			}
		}

		global $wpdb;
		$n = 0;
		foreach ( $items as $it ) {
			$q = sanitize_text_field( $it['question'] );
			if ( '' === $q ) {
				continue;
			}
			$existing = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table( 'faq' ) . ' WHERE question = %s LIMIT 1', $q ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( self::save_faq( $it, $existing, $source ) ) {
				$n++;
			}
		}
		return $n;
	}

	public static function import_file( $path, $source = 'import' ) {
		if ( ! is_readable( $path ) ) {
			return 0;
		}
		return self::import_string( file_get_contents( $path ), $source ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	public static function export_faqs() {
		$out = array();
		foreach ( self::get_faqs( false ) as $f ) {
			$out[] = array(
				'question' => $f['question'],
				'answer'   => $f['answer'],
				'triggers' => self::clean_triggers( $f['triggers'] ),
				'category' => $f['category'],
				'link'     => $f['link'],
				'action'   => $f['action'],
				'active'   => (int) $f['active'],
			);
		}
		return array(
			'version'  => 1,
			'exported' => current_time( 'c' ),
			'faqs'     => $out,
		);
	}

	/**
	 * Populaire vragen voor de snelknoppen in de chat.
	 */
	public static function popular_questions( $limit = 4 ) {
		global $wpdb;
		$s   = self::settings();
		$ids = array_filter( array_map( 'absint', explode( ',', (string) $s['popular'] ) ) );
		if ( $ids ) {
			$in   = implode( ',', $ids );
			$rows = $wpdb->get_col( 'SELECT question FROM ' . self::table( 'faq' ) . " WHERE active = 1 AND id IN ($in) ORDER BY FIELD(id, $in)" ); // phpcs:ignore WordPress.DB.PreparedSQL
		} else {
			$rows = $wpdb->get_col( $wpdb->prepare( 'SELECT question FROM ' . self::table( 'faq' ) . ' WHERE active = 1 ORDER BY hits DESC, id ASC LIMIT %d', $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		return array_slice( $rows ? $rows : array(), 0, $limit );
	}

	/**
	 * Stelt triggerwoorden voor op basis van een klantvraag (woorden van 4+ letters zonder stopwoorden).
	 */
	public static function suggest_triggers( $text ) {
		$stop = array_flip(
			explode(
				' ',
				'heeft hebben hebt kunnen kunt moet moeten mijn jullie wordt worden zijn waar wanneer welke welk hoeveel waarom graag even alstublieft bedankt hallo goedemorgen goedemiddag goedenavond vraag vraagje deze dit dat die maar want omdat voor naar over door zodat nog niet geen ook wel echt toch iets allemaal staat krijg krijgen gaat komt zitten word doen hier daar shop webshop winkel'
			)
		);
		$t     = remove_accents( mb_strtolower( wp_strip_all_tags( $text ) ) );
		$words = preg_split( '/[^a-z0-9]+/', $t );
		$out   = array();
		foreach ( $words as $w ) {
			if ( mb_strlen( $w ) >= 4 && ! isset( $stop[ $w ] ) ) {
				$out[ $w ] = true;
			}
		}
		return array_slice( array_keys( $out ), 0, 8 );
	}

	/* ------------------------------------------------------------------ *
	 * Leerlijst (vragen die de bot niet (goed) kon beantwoorden)
	 * ------------------------------------------------------------------ */

	public static function learn( $kind, $text, $faq_id = null, $conv_id = null ) {
		global $wpdb;
		$text = mb_substr( sanitize_text_field( $text ), 0, 500 );
		if ( '' === $text ) {
			return;
		}
		$norm = remove_accents( mb_strtolower( preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $text ) ) );
		$hash = md5( $kind . '|' . trim( $norm ) . '|' . (int) $faq_id );
		$now  = current_time( 'mysql' );
		$t    = self::table( 'learn' );
		// phpcs:ignore WordPress.DB.PreparedSQL
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO $t (hash, kind, text, faq_id, conv_id, count, status, first_at, last_at)
				 VALUES (%s, %s, %s, %d, %d, 1, 'new', %s, %s)
				 ON DUPLICATE KEY UPDATE count = count + 1, last_at = VALUES(last_at), status = IF(status = 'ignored', status, 'new'),
				 conv_id = IF(VALUES(conv_id) > 0, VALUES(conv_id), conv_id)",
				$hash,
				sanitize_key( $kind ),
				$text,
				(int) $faq_id,
				(int) $conv_id,
				$now,
				$now
			)
		);
	}

	public static function learn_items( $status = 'new' ) {
		global $wpdb;
		$t = self::table( 'learn' );
		$f = self::table( 'faq' );
		// phpcs:ignore WordPress.DB.PreparedSQL
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.*, f.question AS faq_question FROM $t l LEFT JOIN $f f ON f.id = l.faq_id
				 WHERE l.status = %s ORDER BY l.count DESC, l.last_at DESC LIMIT 300",
				$status
			),
			ARRAY_A
		);
	}

	public static function learn_get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'learn' ) . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function learn_set_status( $id, $status ) {
		global $wpdb;
		$wpdb->update( self::table( 'learn' ), array( 'status' => sanitize_key( $status ) ), array( 'id' => (int) $id ) );
	}

	public static function learn_open_count() {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table( 'learn' ) . " WHERE status = 'new'" ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/* ------------------------------------------------------------------ *
	 * Gesprekken
	 * ------------------------------------------------------------------ */

	public static function create_conv( $name, $email, $page, $phone = '' ) {
		global $wpdb;
		$now   = current_time( 'mysql' );
		$token = bin2hex( random_bytes( 16 ) );
		$wpdb->insert(
			self::table( 'conv' ),
			array(
				'token'      => $token,
				'name'       => mb_substr( sanitize_text_field( $name ), 0, 100 ),
				'email'      => sanitize_email( $email ),
				'phone'      => self::clean_phone( $phone ),
				'page'       => mb_substr( esc_url_raw( $page ), 0, 255 ),
				'status'     => 'open',
				'unread'     => 1,
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		return array(
			'id'    => (int) $wpdb->insert_id,
			'token' => $token,
		);
	}

	public static function conv_by_token( $token ) {
		global $wpdb;
		if ( ! preg_match( '/^[a-f0-9]{32}$/', (string) $token ) ) {
			return null;
		}
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'conv' ) . ' WHERE token = %s', $token ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function conv( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'conv' ) . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function update_conv( $id, array $data ) {
		global $wpdb;
		$data['updated_at'] = current_time( 'mysql' );
		$wpdb->update( self::table( 'conv' ), $data, array( 'id' => (int) $id ) );
	}

	public static function list_convs( $status = '' ) {
		global $wpdb;
		$c = self::table( 'conv' );
		$m = self::table( 'msg' );
		$w = $status ? $wpdb->prepare( 'WHERE c.status = %s', $status ) : "WHERE c.status <> 'closed'";
		// phpcs:ignore WordPress.DB.PreparedSQL
		return $wpdb->get_results(
			"SELECT c.id, c.name, c.email, c.phone, c.status, c.unread, c.created_at, c.updated_at,
			 (SELECT body FROM $m WHERE conv_id = c.id AND sender = 'customer' ORDER BY id DESC LIMIT 1) AS last_customer
			 FROM $c c $w ORDER BY c.unread DESC, c.updated_at DESC LIMIT 200",
			ARRAY_A
		);
	}

	public static function add_msg( $conv_id, $sender, $body ) {
		global $wpdb;
		$body = mb_substr( sanitize_textarea_field( $body ), 0, 4000 );
		if ( '' === trim( $body ) ) {
			return 0;
		}
		$wpdb->insert(
			self::table( 'msg' ),
			array(
				'conv_id'    => (int) $conv_id,
				'sender'     => in_array( $sender, array( 'customer', 'bot', 'agent', 'system' ), true ) ? $sender : 'customer',
				'body'       => $body,
				'created_at' => current_time( 'mysql' ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	public static function messages( $conv_id, $after = 0 ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, sender, body, created_at FROM ' . self::table( 'msg' ) . ' WHERE conv_id = %d AND id > %d ORDER BY id ASC LIMIT 200', $conv_id, $after ),
			ARRAY_A
		);
		return $rows ? $rows : array();
	}

	public static function open_conv_count() {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table( 'conv' ) . ' WHERE unread = 1 AND status <> \'closed\'' ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/* ------------------------------------------------------------------ *
	 * Medewerker online-status (wordt gezet zolang de inbox in wp-admin open staat)
	 * ------------------------------------------------------------------ */

	public static function agent_heartbeat() {
		set_transient( 'wpslc_agent_online', time(), 90 );
	}

	public static function agent_online() {
		return (bool) get_transient( 'wpslc_agent_online' );
	}

	/* ------------------------------------------------------------------ *
	 * Statistiek
	 * ------------------------------------------------------------------ */

	public static function stat( $key ) {
		$allowed = array( 'answered', 'unmatched', 'unhelpful', 'escalated' );
		if ( ! in_array( $key, $allowed, true ) ) {
			return;
		}
		$stats = get_option( 'wpslc_stats', array() );
		$day   = current_time( 'Y-m-d' );
		if ( ! isset( $stats[ $day ] ) ) {
			$stats[ $day ] = array_fill_keys( $allowed, 0 );
		}
		$stats[ $day ][ $key ] = ( $stats[ $day ][ $key ] ?? 0 ) + 1;
		ksort( $stats );
		$stats = array_slice( $stats, -120, null, true );
		update_option( 'wpslc_stats', $stats, false );
	}

	public static function stats_sum( $days = 30 ) {
		$stats = get_option( 'wpslc_stats', array() );
		$from  = gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) . " -$days days" ) );
		$sum   = array(
			'answered'  => 0,
			'unmatched' => 0,
			'unhelpful' => 0,
			'escalated' => 0,
		);
		foreach ( $stats as $day => $row ) {
			if ( $day > $from ) {
				foreach ( $sum as $k => $v ) {
					$sum[ $k ] += (int) ( $row[ $k ] ?? 0 );
				}
			}
		}
		return $sum;
	}

	/* ------------------------------------------------------------------ *
	 * E-mail
	 * ------------------------------------------------------------------ */

	public static function notify_team( $conv_id, $subject, $intro ) {
		$s    = self::settings();
		$conv = self::conv( $conv_id );
		if ( ! $conv || ! is_email( $s['notify_email'] ) ) {
			return false;
		}
		$lines = array( $intro, '' );
		$lines[] = 'Naam:     ' . ( $conv['name'] ? $conv['name'] : '-' );
		$lines[] = 'E-mail:   ' . ( $conv['email'] ? $conv['email'] : '-' );
		$lines[] = 'Telefoon: ' . ( $conv['phone'] ? $conv['phone'] : '-' );
		if ( $conv['page'] ) {
			$lines[] = 'Pagina:  ' . $conv['page'];
		}
		$lines[] = '';
		$lines[] = '--- Gesprek ---';
		foreach ( self::messages( $conv_id ) as $m ) {
			$who     = array(
				'customer' => 'Klant',
				'bot'      => 'Bot',
				'agent'    => 'Medewerker',
				'system'   => 'Systeem',
			)[ $m['sender'] ] ?? $m['sender'];
			$lines[] = '[' . mysql2date( 'H:i', $m['created_at'] ) . "] $who: " . $m['body'];
		}
		$lines[] = '';
		$lines[] = 'Beantwoorden in de chat (klant ziet het direct en krijgt het ook per mail):';
		$lines[] = admin_url( 'admin.php?page=wpslc-chat&conv=' . (int) $conv_id );

		$headers = array( 'Content-Type: text/plain; charset=UTF-8' );
		if ( is_email( $conv['email'] ) ) {
			$name      = str_replace( array( "\r", "\n", '"', '<', '>' ), '', $conv['name'] );
			$headers[] = 'Reply-To: ' . ( $name ? "\"$name\" " : '' ) . '<' . $conv['email'] . '>';
		}
		$sent = wp_mail( $s['notify_email'], $subject, implode( "\n", $lines ), $headers );
		self::update_conv( $conv_id, array( 'notified_at' => current_time( 'mysql' ) ) );
		return $sent;
	}

	public static function mail_customer( $conv_id, $reply ) {
		$s    = self::settings();
		$conv = self::conv( $conv_id );
		if ( ! $conv || ! is_email( $conv['email'] ) ) {
			return false;
		}
		$shop = $s['bot_name'];
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		// Naam bewust weggelaten: die is niet geverifieerd.
		if ( ! empty( $s['formal'] ) ) {
			$body = "Beste klant,\n\nU heeft ons een vraag gesteld via de chat op " . $host . ". Hier is ons antwoord:\n\n"
				. $reply
				. "\n\nHeeft u nog een vraag? Beantwoord deze e-mail of open de chat opnieuw op de website.\n\nMet vriendelijke groet,\n" . $shop;
		} else {
			$body = "Hoi,\n\nJe hebt ons een vraag gesteld via de chat op " . $host . ". Hier is ons antwoord:\n\n"
				. $reply
				. "\n\nHeb je nog een vraag? Beantwoord deze e-mail of open de chat opnieuw op de website.\n\nMet vriendelijke groet,\n" . $shop;
		}
		$headers = array( 'Content-Type: text/plain; charset=UTF-8' );
		$reply_to = self::contact_email();
		if ( is_email( $reply_to ) ) {
			$headers[] = 'Reply-To: ' . str_replace( array( '"', "\r", "\n" ), '', $shop ) . ' <' . $reply_to . '>';
		}
		return wp_mail( $conv['email'], 'Antwoord op je vraag aan ' . $shop, $body, $headers );
	}

	/* ------------------------------------------------------------------ *
	 * Opruimen (AVG): oude gesprekken en leeritems verwijderen
	 * ------------------------------------------------------------------ */

	public static function cleanup() {
		global $wpdb;
		$s      = self::settings();
		$before = gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) . ' -' . (int) $s['retention_days'] . ' days' ) );
		$c      = self::table( 'conv' );
		$m      = self::table( 'msg' );
		$l      = self::table( 'learn' );
		// phpcs:disable WordPress.DB.PreparedSQL
		$wpdb->query( $wpdb->prepare( "DELETE m FROM $m m INNER JOIN $c c ON c.id = m.conv_id WHERE c.updated_at < %s", $before ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM $c WHERE updated_at < %s", $before ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM $l WHERE last_at < %s", $before ) );
		// phpcs:enable
	}

	/* ------------------------------------------------------------------ *
	 * AVG: koppeling met Extra → Persoonsgegevens exporteren/wissen
	 * ------------------------------------------------------------------ */

	public static function register_privacy() {
		add_filter(
			'wp_privacy_personal_data_exporters',
			static function ( $e ) {
				$e['vraagbaak'] = array( 'exporter_friendly_name' => 'Vraagbaak live chat', 'callback' => array( __CLASS__, 'privacy_export' ) );
				return $e;
			}
		);
		add_filter(
			'wp_privacy_personal_data_erasers',
			static function ( $e ) {
				$e['vraagbaak'] = array( 'eraser_friendly_name' => 'Vraagbaak live chat', 'callback' => array( __CLASS__, 'privacy_erase' ) );
				return $e;
			}
		);
	}

	private static function convs_by_email( $email ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'conv' ) . ' WHERE email = %s ORDER BY id', $email ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function privacy_export( $email, $page = 1 ) {
		$items = array();
		foreach ( (array) self::convs_by_email( $email ) as $c ) {
			$data = array(
				array( 'name' => 'Naam', 'value' => $c['name'] ),
				array( 'name' => 'E-mail', 'value' => $c['email'] ),
				array( 'name' => 'Telefoon', 'value' => $c['phone'] ),
				array( 'name' => 'Pagina', 'value' => $c['page'] ),
				array( 'name' => 'Gestart', 'value' => $c['created_at'] ),
			);
			foreach ( self::messages( $c['id'] ) as $m ) {
				$data[] = array( 'name' => $m['created_at'] . ' ' . $m['sender'], 'value' => $m['body'] );
			}
			$items[] = array( 'group_id' => 'vraagbaak', 'group_label' => 'Live chat', 'item_id' => 'conv-' . $c['id'], 'data' => $data );
		}
		return array( 'data' => $items, 'done' => true );
	}

	public static function privacy_erase( $email, $page = 1 ) {
		global $wpdb;
		$n = 0;
		foreach ( (array) self::convs_by_email( $email ) as $c ) {
			$wpdb->delete( self::table( 'msg' ), array( 'conv_id' => (int) $c['id'] ) );
			$wpdb->delete( self::table( 'learn' ), array( 'conv_id' => (int) $c['id'] ) );
			$wpdb->delete( self::table( 'conv' ), array( 'id' => (int) $c['id'] ) );
			$n++;
		}
		return array( 'items_removed' => $n > 0, 'items_retained' => false, 'messages' => array(), 'done' => true );
	}
}
