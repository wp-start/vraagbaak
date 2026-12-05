<?php
/**
 * Verwijdert alle gegevens van Vraagbaak bij het verwijderen van de plugin (AVG).
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
global $wpdb;
foreach ( array( 'msg', 'learn', 'conv', 'faq' ) as $t ) {
	$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'wpslc_' . $t ); // phpcs:ignore WordPress.DB
}
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'wpslc\\_%' OR option_name LIKE '\\_transient\\_wpslc\\_%' OR option_name LIKE '\\_transient\\_timeout\\_wpslc\\_%'" ); // phpcs:ignore WordPress.DB
wp_clear_scheduled_hook( 'wpslc_daily_cleanup' );
