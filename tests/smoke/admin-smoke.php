<?php
/**
 * Rooktest beheerkant, ALLEEN testomgeving. Draaien met:
 *   wp eval-file tests/smoke/admin-smoke.php
 * Test: tabellen, beheer-REST-routes als beheerder en als klant, beheerpagina's renderen,
 * leerlijst, rate limit, opschoon-cron.
 */
if ( 'production' === wp_get_environment_type() ) {
	WP_CLI::error( 'Niet op productie draaien.' );
}
global $wpdb;
$pass = 0;
$fail = 0;
$ok   = static function ( $name, $cond, $extra = '' ) use ( &$pass, &$fail ) {
	$cond ? $pass++ : $fail++;
	WP_CLI::line( ( $cond ? 'PASS' : 'FAIL' ) . '  ' . $name . ( '' !== $extra ? '  — ' . $extra : '' ) );
};
$rest = static function ( $method, $route, $params = array() ) {
	$r = new WP_REST_Request( $method, '/wpslc/v1/' . $route );
	foreach ( $params as $k => $v ) {
		$r->set_param( $k, $v );
	}
	return rest_do_request( $r );
};

// Tabellen.
foreach ( array( 'faq', 'conv', 'msg', 'learn' ) as $t ) {
	$name = $wpdb->prefix . 'wpslc_' . $t;
	$ok( "tabel $name bestaat", $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $name ) ) === $name );
}
$start = json_decode( file_get_contents( WPSLC_DIR . 'data/faq-start.json' ), true );
$have  = $wpdb->get_col( "SELECT question FROM {$wpdb->prefix}wpslc_faq" );
$miss  = array_diff( array_map( 'sanitize_text_field', array_column( $start['faqs'], 'question' ) ), $have );
$ok( 'alle ' . count( $start['faqs'] ) . ' vragen uit de startset ingeladen', ! $miss, implode( ' | ', $miss ) );

// Generieke standaardinstellingen (niets shopspecifieks).
$s = WPSLC_Store::settings();
$ok( 'naam = sitenaam', get_bloginfo( 'name' ) === $s['bot_name'], $s['bot_name'] );
$ok( 'meldingen naar = beheerdersadres', get_option( 'admin_email' ) === $s['notify_email'] );
$ok( 'publiek adres ingesteld', is_email( WPSLC_Store::contact_email() ) );
$filled = WPSLC_Store::fill_placeholders( 'Mail {contact_email} – {shop_name} – {privacy_url} – {site_url}' );
$ok( 'placeholders vervangen', false === strpos( $filled, '{' ), $filled );
$ok( 'standaardkleuren neutraal', '#2563eb' === $s['color'] && '#1f2937' === $s['header_color'] );

// Als klant (subscriber) geen toegang.
$sub = get_user_by( 'login', 'rooktest_klant' );
$sub_id = $sub ? $sub->ID : wp_insert_user( array( 'user_login' => 'rooktest_klant', 'user_pass' => wp_generate_password( 24 ), 'user_email' => 'klant@example.test', 'role' => 'subscriber' ) );
wp_set_current_user( $sub_id );
$ok( 'klant: admin/convs geweigerd', in_array( $rest( 'GET', 'admin/convs' )->get_status(), array( 401, 403 ), true ) );
$shop = get_user_by( 'login', 'rooktest_shopmanager' );
$shop_id = $shop ? $shop->ID : wp_insert_user( array( 'user_login' => 'rooktest_shopmanager', 'user_pass' => wp_generate_password( 24 ), 'user_email' => 'shopmanager@example.test', 'role' => 'shop_manager' ) );
wp_set_current_user( $shop_id );
$ok( 'shopmanager: admin/convs toegestaan', 200 === $rest( 'GET', 'admin/convs' )->get_status() );

// Als beheerder.
wp_set_current_user( 1 );
$list = $rest( 'GET', 'admin/convs' );
$ok( 'beheerder: admin/convs → 200', 200 === $list->get_status() );
$data  = $list->get_data();
$convs = isset( $data['convs'] ) ? $data['convs'] : $data;
$ok( 'er is minstens één gesprek (van smoke.mjs)', is_array( $convs ) && count( $convs ) > 0, is_array( $convs ) ? count( $convs ) . ' gesprekken' : gettype( $convs ) );
$cid = (int) $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}wpslc_conv WHERE email <> '' AND status <> 'closed' ORDER BY id DESC LIMIT 1" ); // gesprek mét e-mailadres (mailtest)
if ( $cid ) {
	$one = $rest( 'GET', "admin/conv/$cid" );
	$ok( 'admin/conv/{id} → 200', 200 === $one->get_status() );
	$before = (int) get_option( 'wpslc_loadtest_mails', 0 );
	$rep = $rest( 'POST', "admin/conv/$cid/reply", array( 'text' => 'Rooktest antwoord van medewerker', 'mail' => 1, 'learn' => array( 'mode' => 'new', 'question' => 'Rooktest geleerde vraag?', 'triggers' => 'rooktest geleerd' ) ) );
	$ok( 'admin reply → 200', 200 === $rep->get_status(), (string) $rep->get_status() );
	$ok( 'reply verstuurt mail naar klant (onderschept)', (int) get_option( 'wpslc_loadtest_mails', 0 ) > $before );
	$st = $rest( 'POST', "admin/conv/$cid/status", array( 'status' => 'closed' ) );
	$ok( 'status → closed', 200 === $st->get_status() );
	$st2 = $rest( 'POST', "admin/conv/$cid/status", array( 'status' => 'hacked' ) );
	$ok( 'ongeldige status geweigerd', $st2->get_status() >= 400 );
	$ok( 'onbekend gesprek → 404', 404 === $rest( 'GET', 'admin/conv/999999' )->get_status() );
}
$ok( 'leerlijst bevat items', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wpslc_learn" ) > 0 );
$xss = $wpdb->get_var( "SELECT text FROM {$wpdb->prefix}wpslc_learn WHERE text LIKE '%alert%' LIMIT 1" );
$ok( 'HTML/script uit leerlijst gestript', null === $xss || false === strpos( $xss, '<script' ), (string) $xss );

// Beheerpagina's renderen zonder PHP-fouten.
set_current_screen( 'dashboard' );
foreach ( array( 'page_inbox', 'page_learn', 'page_faq', 'page_settings' ) as $page ) {
	ob_start();
	try {
		call_user_func( array( 'WPSLC_Admin', $page ) );
		$html = ob_get_clean();
		$ok( "beheerpagina $page rendert", strlen( $html ) > 200, strlen( $html ) . ' bytes' );
	} catch ( Throwable $e ) {
		ob_end_clean();
		$ok( "beheerpagina $page rendert", false, $e->getMessage() );
	}
}

// Telefoonnummer opgeslagen en FAQ-actie.
$ok( 'telefoonnummer opgeslagen bij gesprek', (bool) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wpslc_conv WHERE phone <> ''" ) );
$ok( 'clean_phone weigert te kort nummer', '' === WPSLC_Store::clean_phone( '1234' ) && '' !== WPSLC_Store::clean_phone( '+31 6 1234 5678' ) );
$fid = WPSLC_Store::save_faq( array( 'question' => 'Rooktest prijs bespreekbaar?', 'answer' => 'Jazeker.', 'triggers' => 'rooktest prijs', 'action' => 'contact' ) );
$ok( 'FAQ-actie contact opgeslagen', 'contact' === WPSLC_Store::get_faq( $fid )['action'] );
$fid2 = WPSLC_Store::save_faq( array( 'question' => 'Rooktest foute actie?', 'answer' => 'x', 'triggers' => 'x', 'action' => 'hack' ) );
$ok( 'onbekende FAQ-actie genegeerd', '' === WPSLC_Store::get_faq( $fid2 )['action'] );
WPSLC_Store::delete_faq( $fid ); WPSLC_Store::delete_faq( $fid2 );

// Rate limit (filter tijdelijk weg).
remove_all_filters( 'wpslc_rate_limit_enabled' );
$_SERVER['REMOTE_ADDR'] = '203.0.113.77';
$codes = array();
for ( $i = 0; $i < 8; $i++ ) {
	$codes[] = $rest( 'POST', 'handoff', array( 'email' => "rl$i@example.test", 'question' => 'rate limit test', 'website' => '' ) )->get_status();
}
$ok( 'rate limit doorverbinden: na 6 → 429', 429 === end( $codes ), implode( ',', $codes ) );

// Opschoon-cron.
$ok( 'opschoon-cron ingepland', (bool) wp_next_scheduled( 'wpslc_daily_cleanup' ) || (bool) wp_get_scheduled_event( 'wpslc_cleanup' ) );
$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}wpslc_conv SET updated_at = %s WHERE email LIKE %s", '2020-01-01 00:00:00', 'rl%@example.test' ) );
WPSLC_Store::cleanup();
$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wpslc_conv WHERE email LIKE %s", 'rl%@example.test' ) );
$ok( 'cleanup verwijdert gesprekken ouder dan bewaartermijn', 0 === $left, "$left over" );

WP_CLI::line( "\n$pass geslaagd, $fail mislukt" );
