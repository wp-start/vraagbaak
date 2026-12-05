<?php
/**
 * Plugin Name:       Vraagbaak
 * Plugin URI:        https://wp-start.nl/tools/vraagbaak/
 * Description:       Live chat met FAQ-bot op triggerwoorden, doorverbinden naar een medewerker, e-mailmelding en een leerlijst om de bot steeds slimmer te maken.
 * Version:           1.1.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            WP-Start
 * Author URI:        https://wp-start.nl/
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * License:           GPL-2.0-or-later
 * Text Domain:       vraagbaak
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WPSLC_VERSION', '1.1.0' );
define( 'WPSLC_FILE', __FILE__ );
define( 'WPSLC_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPSLC_URL', plugin_dir_url( __FILE__ ) );

require_once WPSLC_DIR . 'includes/class-wpslc-store.php';
require_once WPSLC_DIR . 'includes/class-wpslc-rest.php';
require_once WPSLC_DIR . 'includes/class-wpslc-admin.php';

register_activation_hook( __FILE__, array( 'WPSLC_Store', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'WPSLC_Store', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'WPSLC_Store', 'maybe_upgrade' ) );
WPSLC_Store::register_privacy();
add_action( 'rest_api_init', array( 'WPSLC_Rest', 'register_routes' ) );
add_action( 'wpslc_daily_cleanup', array( 'WPSLC_Store', 'cleanup' ) );

if ( is_admin() ) {
	WPSLC_Admin::init();
}

/**
 * Widget op de voorkant laden.
 */
add_action( 'wp_enqueue_scripts', 'wpslc_enqueue_widget' );
function wpslc_enqueue_widget() {
	$s = WPSLC_Store::settings();
	if ( empty( $s['enabled'] ) ) {
		return;
	}
	if ( ! empty( $s['hide_on_checkout'] ) && function_exists( 'is_checkout' ) && is_checkout() ) {
		return;
	}

	wp_enqueue_style( 'wpslc-chat', WPSLC_URL . 'assets/chat.css', array(), WPSLC_VERSION );
	wp_enqueue_script( 'wpslc-matcher', WPSLC_URL . 'assets/matcher.js', array(), WPSLC_VERSION, true );
	wp_enqueue_script( 'wpslc-chat', WPSLC_URL . 'assets/chat.js', array( 'wpslc-matcher' ), WPSLC_VERSION, true );

	wp_localize_script(
		'wpslc-chat',
		'WPSLC_CFG',
		array(
			'api'        => esc_url_raw( rest_url( 'wpslc/v1/' ) ),
			'botName'    => $s['bot_name'],
			'welcome'    => $s['welcome'],
			'offline'    => $s['offline_text'],
			'online'     => $s['online_text'],
			'accent'     => $s['color'],
			'header'     => $s['header_color'],
			'threshold'  => (float) $s['threshold'],
			'privacyUrl' => $s['privacy_url'],
			'contactEmail' => WPSLC_Store::contact_email(),
			'formal'       => (int) $s['formal'],
			'popular'    => WPSLC_Store::popular_questions( 4 ),
		)
	);
}
