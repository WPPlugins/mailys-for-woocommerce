<?php
/**
 * Plugin Name:          Mailys for WooCommerce
 * Description:          Connects your WooCommerce store to Mailys: popups and onsite tracking on every page, abandoned carts and checkouts, product views, WordPress privacy requests, and your Mailys designs for WooCommerce's order emails.
 * Version:              1.0.0
 * Requires at least:    6.3
 * Requires PHP:         7.4
 * Author:               Mailys
 * Author URI:           https://mailys.app/
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          mailys-for-woocommerce
 * Requires Plugins:     woocommerce
 * WC requires at least: 8.0
 * WC tested up to:      11.3
 *
 * @package Mailys
 */

defined( 'ABSPATH' ) || exit;

define( 'MAILYS_VERSION', '1.0.0' );
define( 'MAILYS_FILE', __FILE__ );
define( 'MAILYS_DIR', plugin_dir_path( __FILE__ ) );

if ( ! defined( 'MAILYS_ORIGIN' ) ) {
	// The Mailys app. A development install sets its own in wp-config.php.
	define( 'MAILYS_ORIGIN', 'https://marketing.mailys.app' );
}

require_once MAILYS_DIR . 'includes/class-mailys-api.php';
require_once MAILYS_DIR . 'includes/class-mailys-tokens.php';
require_once MAILYS_DIR . 'includes/class-mailys-admin.php';
require_once MAILYS_DIR . 'includes/class-mailys-snippet.php';
require_once MAILYS_DIR . 'includes/class-mailys-carts.php';
require_once MAILYS_DIR . 'includes/class-mailys-privacy.php';
require_once MAILYS_DIR . 'includes/class-mailys-emails.php';

register_activation_hook( __FILE__, array( 'Mailys_Carts', 'install' ) );
register_activation_hook( __FILE__, array( 'Mailys_Emails', 'schedule' ) );
register_deactivation_hook( __FILE__, 'mailys_deactivate' );

/**
 * Deactivated: Mailys is told, which ends the connection and removes its webhooks from the store, as
 * Shopify's app/uninstalled does. The plugin's secret goes with it; Connect again after reactivating.
 */
function mailys_deactivate() {
	Mailys_Api::post( '/api/woo/uninstall', array( 'reason' => 'deactivate' ) );
	Mailys_Api::forget();
	wp_clear_scheduled_hook( 'mailys_daily' );
}

add_action(
	'before_woocommerce_init',
	function () {
		// Works with WooCommerce's order tables (HPOS) and the block checkout.
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', MAILYS_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', MAILYS_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		Mailys_Admin::init();
		Mailys_Snippet::init();
		Mailys_Carts::init();
		Mailys_Privacy::init();
		Mailys_Emails::init();
	}
);
