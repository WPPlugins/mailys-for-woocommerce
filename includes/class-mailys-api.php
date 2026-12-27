<?php
/**
 * The plugin's calls to Mailys, signed with the store's own secret.
 *
 * Every call carries X-Mailys-Account, X-Mailys-Time (unix seconds) and X-Mailys-Signature, the hex
 * HMAC-SHA256 of "<time>.<raw body>" keyed with the secret Mailys gave this store when it connected
 * (server/routes/wooPlugin.mjs in Mailys). The WooCommerce REST key never reaches the plugin.
 *
 * @package Mailys
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings, and the signed calls.
 */
class Mailys_Api {

	const OPTION = 'mailys_connection';

	/**
	 * What the connect trade gave: account, secret, siteKey, script.
	 *
	 * @return array
	 */
	public static function connection() {
		$c = get_option( self::OPTION, array() );
		return is_array( $c ) ? $c : array();
	}

	/**
	 * Whether the store is connected to a Mailys account.
	 *
	 * @return bool
	 */
	public static function connected() {
		$c = self::connection();
		return ! empty( $c['account'] ) && ! empty( $c['secret'] );
	}

	/**
	 * Forget the connection (deactivate, Disconnect).
	 */
	public static function forget() {
		delete_option( self::OPTION );
	}

	/**
	 * The store address as Mailys knows it: https, no trailing slash.
	 *
	 * @return string
	 */
	public static function store() {
		return untrailingslashit( set_url_scheme( home_url(), 'https' ) );
	}

	/**
	 * The signature over a raw body. Pure.
	 *
	 * @param string $secret The store's secret.
	 * @param int    $time   Unix seconds.
	 * @param string $raw    The body exactly as sent.
	 * @return string
	 */
	public static function sign( $secret, $time, $raw ) {
		return hash_hmac( 'sha256', $time . '.' . $raw, $secret );
	}

	/**
	 * Whether a call from Mailys (Use in WooCommerce) is signed with this store's secret, within five minutes.
	 *
	 * @param string $raw       The raw body.
	 * @param string $time      X-Mailys-Time.
	 * @param string $signature X-Mailys-Signature.
	 * @return bool
	 */
	public static function verify( $raw, $time, $signature ) {
		$c = self::connection();
		if ( empty( $c['secret'] ) || ! ctype_digit( (string) $time ) || abs( time() - (int) $time ) > 300 ) {
			return false;
		}
		return hash_equals( self::sign( $c['secret'], (int) $time, $raw ), (string) $signature );
	}

	/**
	 * A signed POST to Mailys. Returns the decoded answer, or null.
	 *
	 * @param string $path     e.g. /api/woo/cart.
	 * @param array  $body     Sent as JSON.
	 * @param bool   $blocking False: sent without waiting (a shopper's page never waits on Mailys).
	 * @return array|null
	 */
	public static function post( $path, $body, $blocking = true ) {
		$c = self::connection();
		if ( empty( $c['account'] ) || empty( $c['secret'] ) ) {
			return null;
		}
		$raw  = wp_json_encode( $body );
		$time = time();
		$res  = wp_remote_post(
			MAILYS_ORIGIN . $path,
			array(
				'timeout'  => $blocking ? 15 : 3,
				'blocking' => $blocking,
				'headers'  => array(
					'Content-Type'       => 'application/json',
					'X-Mailys-Account'   => $c['account'],
					'X-Mailys-Time'      => (string) $time,
					'X-Mailys-Signature' => self::sign( $c['secret'], $time, $raw ),
				),
				'body'     => $raw,
			)
		);
		if ( ! $blocking || is_wp_error( $res ) ) {
			return null;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		return $code >= 200 && $code < 300 && is_array( $data ) ? $data : null;
	}

	/**
	 * The one-time code from the Connect round trip, for this store's secret and the account's site key.
	 *
	 * @param string $code The `mailys_code` Mailys put on the way back.
	 * @return true|WP_Error
	 */
	public static function trade( $code ) {
		$res = wp_remote_post(
			MAILYS_ORIGIN . '/api/woo/connect',
			array(
				'timeout' => 15,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'code'  => $code,
						'store' => self::store(),
					)
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $res ) || empty( $data['secret'] ) || empty( $data['account'] ) ) {
			return new WP_Error( 'mailys_connect', __( 'Mailys did not accept the connection. Press Connect again.', 'mailys-for-woocommerce' ) );
		}
		update_option(
			self::OPTION,
			array(
				'account'     => sanitize_text_field( $data['account'] ),
				'secret'      => sanitize_text_field( $data['secret'] ),
				'siteKey'     => isset( $data['siteKey'] ) ? sanitize_text_field( $data['siteKey'] ) : '',
				'script'      => isset( $data['script'] ) ? esc_url_raw( $data['script'] ) : MAILYS_ORIGIN . '/embed.js',
				'connectedAt' => time(),
			),
			false
		);
		return true;
	}
}
