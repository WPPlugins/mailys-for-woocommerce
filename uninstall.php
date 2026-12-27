<?php
/**
 * Uninstall: Mailys is told (a no-op when deactivation already did), and everything the plugin kept here goes.
 *
 * @package Mailys
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( ! defined( 'MAILYS_ORIGIN' ) ) {
	define( 'MAILYS_ORIGIN', 'https://marketing.mailys.app' );
}
require_once __DIR__ . '/includes/class-mailys-api.php';

Mailys_Api::post( '/api/woo/uninstall', array( 'reason' => 'uninstall' ) );

foreach ( array( 'mailys_connection', 'mailys_email_designs', 'mailys_email_counts', 'mailys_use_designs' ) as $mailys_option ) {
	delete_option( $mailys_option );
}
wp_clear_scheduled_hook( 'mailys_daily' );

global $wpdb;
$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'mailys_carts' ); // phpcs:ignore WordPress.DB
