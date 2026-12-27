<?php
/**
 * Mailys designs for WooCommerce's order emails, and the daily count of what was sent with them.
 *
 * Pressing Use in WooCommerce in Mailys sends one design here (`POST /wp-json/mailys/v1/emails`, signed with
 * this store's secret). With "Use Mailys designs for WooCommerce emails" on, the plugin puts it in place of
 * WooCommerce's own body for that email, its `{mailys:…}` tokens filled from the order; WooCommerce still
 * sends it. Each such send is counted per email and day, and once a day the past days' counts go to Mailys,
 * only when there is one: a count, no order, no person (Mailys's ShopifyMailDay twin).
 *
 * @package Mailys
 */

defined( 'ABSPATH' ) || exit;

/**
 * Designs and counts.
 */
class Mailys_Emails {

	const DESIGNS = 'mailys_email_designs';
	const COUNTS  = 'mailys_email_counts';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_filter( 'woocommerce_mail_callback_params', array( __CLASS__, 'swap' ), 10, 2 );
		add_action( 'mailys_daily', array( __CLASS__, 'post_counts' ) );
	}

	/**
	 * The daily post of the counts (WordPress's own cron, on this store).
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( 'mailys_daily' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'mailys_daily' );
		}
	}

	/**
	 * The designs held: email id => [ title, subject, html, hash, at ].
	 *
	 * @return array
	 */
	public static function designs() {
		$d = get_option( self::DESIGNS, array() );
		return is_array( $d ) ? $d : array();
	}

	/**
	 * `POST /wp-json/mailys/v1/emails`, from Mailys only.
	 */
	public static function routes() {
		register_rest_route(
			'mailys/v1',
			'/emails',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'receive' ),
				'permission_callback' => function ( $request ) {
					return Mailys_Api::verify( $request->get_body(), $request->get_header( 'x-mailys-time' ), $request->get_header( 'x-mailys-signature' ) );
				},
			)
		);
	}

	/**
	 * One design, kept.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response
	 */
	public static function receive( $request ) {
		$b  = json_decode( $request->get_body(), true );
		$id = isset( $b['email'] ) ? sanitize_key( $b['email'] ) : '';
		if ( ! $id || empty( $b['html'] ) || ! is_string( $b['html'] ) ) {
			return new WP_REST_Response( array( 'error' => 'email and html' ), 400 );
		}
		$designs        = self::designs();
		$designs[ $id ] = array(
			'title'   => isset( $b['title'] ) ? sanitize_text_field( $b['title'] ) : $id,
			'subject' => isset( $b['subject'] ) ? sanitize_text_field( $b['subject'] ) : '',
			// Our own compiled email, from Mailys over a signed call: kept as it came.
			'html'    => $b['html'],
			'hash'    => isset( $b['hash'] ) ? sanitize_text_field( $b['hash'] ) : '',
			'at'      => time(),
		);
		update_option( self::DESIGNS, $designs, false );
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * At send time: WooCommerce's body swapped for the design, when there is one for this email and the switch is on.
	 *
	 * @param array    $params [ to, subject, message, headers, attachments ].
	 * @param WC_Email $email  The email being sent.
	 * @return array
	 */
	public static function swap( $params, $email ) {
		if ( 'yes' !== get_option( 'mailys_use_designs', 'no' ) || ! is_object( $email ) || empty( $email->id ) ) {
			return $params;
		}
		$designs = self::designs();
		if ( empty( $designs[ $email->id ] ) || ! ( $email->object instanceof WC_Order ) ) {
			return $params;
		}
		$d         = $designs[ $email->id ];
		$values    = Mailys_Tokens::values( $email->object );
		$params[2] = Mailys_Tokens::fill( $d['html'], $values );
		if ( '' !== $d['subject'] ) {
			$params[1] = wp_strip_all_tags( Mailys_Tokens::fill( $d['subject'], $values ) );
		}
		// It is HTML whatever the email's own setting says.
		if ( is_array( $params[3] ) ) {
			$params[3][] = 'Content-Type: text/html; charset=UTF-8';
		} else {
			$params[3] = preg_replace( '/^Content-Type:.*$/mi', '', (string) $params[3] ) . "Content-Type: text/html; charset=UTF-8\r\n";
		}
		self::count( $d['title'] );
		return $params;
	}

	/**
	 * One send counted, under today's date (UTC).
	 *
	 * @param string $title The email's name.
	 */
	public static function count( $title ) {
		$c   = get_option( self::COUNTS, array() );
		$c   = is_array( $c ) ? $c : array();
		$day = gmdate( 'Y-m-d' );
		$c[ $day ][ $title ] = ( isset( $c[ $day ][ $title ] ) ? (int) $c[ $day ][ $title ] : 0 ) + 1;
		update_option( self::COUNTS, $c, false );
	}

	/**
	 * The days before today that have counts, as Mailys takes them. Pure.
	 *
	 * @param array  $counts day => [ title => n ].
	 * @param string $today  Y-m-d.
	 * @return array [ [ title, day, n ] ]
	 */
	public static function due( $counts, $today ) {
		$out = array();
		foreach ( (array) $counts as $day => $titles ) {
			if ( $day >= $today ) {
				continue;
			}
			foreach ( (array) $titles as $title => $n ) {
				if ( (int) $n > 0 ) {
					$out[] = array( 'title' => (string) $title, 'day' => (string) $day, 'n' => (int) $n );
				}
			}
		}
		return $out;
	}

	/**
	 * Once a day: the finished days' counts to Mailys, and only when there is one. A day Mailys took is dropped here.
	 */
	public static function post_counts() {
		$c     = get_option( self::COUNTS, array() );
		$today = gmdate( 'Y-m-d' );
		$due   = self::due( $c, $today );
		if ( ! $due || ! Mailys_Api::connected() ) {
			return;
		}
		$out = Mailys_Api::post( '/api/woo/mail-counts', array( 'counts' => $due ) );
		if ( is_array( $out ) && ! empty( $out['ok'] ) ) {
			$keep = array();
			foreach ( (array) $c as $day => $titles ) {
				if ( $day >= $today ) {
					$keep[ $day ] = $titles;
				}
			}
			update_option( self::COUNTS, $keep, false );
		}
	}
}
