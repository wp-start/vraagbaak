<?php
/**
 * Plugin Name: Vraagbaak loadtest-hulp (ALLEEN testomgeving)
 * Description: Zet rate limiting en uitgaande e-mail uit voor loadtests. Doet niets als WP_ENVIRONMENT_TYPE 'production' is.
 *
 * Plaats in wp-content/mu-plugins/ van de TESTomgeving en verwijder na de test.
 */

defined( 'ABSPATH' ) || exit;

if ( 'production' === wp_get_environment_type() ) {
	return;
}

add_filter( 'wpslc_rate_limit_enabled', '__return_false' );

// Geen echte mails versturen tijdens loadtests; wel tellen.
add_filter(
	'pre_wp_mail',
	static function () {
		update_option( 'wpslc_loadtest_mails', (int) get_option( 'wpslc_loadtest_mails', 0 ) + 1, false );
		return true;
	}
);
