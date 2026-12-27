<?php
/**
 * Carts and checkouts, once the shopper's email is known.
 *
 * WooCommerce's REST API has no carts, so the plugin tells Mailys: Added to Cart when a cart with a known
 * email changes, Started Checkout when the shopper is at the checkout with one. The email is known from
 * the classic checkout's order review update, the block checkout's Store API customer update, or a
 * signed-in customer. A post goes only when the cart's contents hash differs from the last one sent for
 * that cart, and never makes the shopper's page wait (non-blocking).
 *
 * The cart is also kept here, in this store's own database (`{prefix}mailys_carts`), so the link in an
 * abandoned-cart email (`?mailys_cart=<token>`, Started Checkout's Checkout URL) restores it in any
 * browser — what Shopify's abandoned_checkout_url does. Those rows are exported and erased with the
 * person by WordPress's privacy tools (class-mailys-privacy.php), dropped on uninstall, and gone
 * KEEP_DAYS after the cart last changed.
 *
 * A link carries a cart, never a person. Whoever opens one gets a copy of its lines in their own empty
 * cart and nothing else: the email on the row is never put in the visitor's session, and the visitor's
 * later cart is written to that row only once they are known, by their own sign-in or the email they
 * type at checkout, to be the person the row is for. So a link somebody else sends changes nothing
 * about who a shopper is, and its sender reads nothing back through it.
 *
 * @package Mailys
 */

defined( 'ABSPATH' ) || exit;

/**
 * Carts.
 */
class Mailys_Carts {

	const TOKEN = 'mailys_cart_token';

	/**
	 * The session's note of the link it came by, until the shopper's own email says whose cart it is.
	 */
	const FROM = 'mailys_cart_from';

	/**
	 * How long a cart nobody ordered is kept, and its link works: Shopify's own three months.
	 */
	const KEEP_DAYS = 90;

	/**
	 * The table.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'mailys_carts';
	}

	/**
	 * Activation: the table.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(
			'CREATE TABLE ' . self::table() . " (
				token varchar(32) NOT NULL,
				email varchar(200) NOT NULL DEFAULT '',
				customer_id bigint(20) unsigned NOT NULL DEFAULT 0,
				contents longtext NOT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (token),
				KEY email (email)
			) " . $wpdb->get_charset_collate() . ';'
		);
	}

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_cart_updated', array( __CLASS__, 'cart_changed' ) );
		add_action( 'woocommerce_checkout_update_order_review', array( __CLASS__, 'classic_review' ) );
		add_action( 'woocommerce_store_api_cart_update_customer_from_request', array( __CLASS__, 'block_customer' ), 10, 2 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'ordered' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'ordered' ) );
		add_action( 'template_redirect', array( __CLASS__, 'restore' ), 5 );
		add_action( 'mailys_daily', array( __CLASS__, 'purge' ) );
	}

	/**
	 * This shopper's cart token, made on first use. Null without a WooCommerce session.
	 *
	 * A session that came by a recovery link takes that cart's token, so Mailys's Started Checkout keeps
	 * its id, only when the shopper's own email is the one the cart was kept for. Anybody else starts a
	 * cart of their own.
	 *
	 * @param string $email The shopper's email, as this session knows it.
	 * @return array|null [ token, created ]
	 */
	private static function token( $email ) {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return null;
		}
		$t = WC()->session->get( self::TOKEN );
		if ( is_array( $t ) && ! empty( $t[0] ) ) {
			return $t;
		}
		$t    = null;
		$from = WC()->session->get( self::FROM );
		if ( $from ) {
			WC()->session->set( self::FROM, null );
			$row = self::row( (string) $from );
			if ( $row && self::same_person( $row['email'], $email ) ) {
				$t = array( $row['token'], strtotime( $row['created_at'] . ' UTC' ) );
			}
		}
		if ( ! $t ) {
			$t = array( wp_generate_password( 20, false, false ), time() );
		}
		WC()->session->set( self::TOKEN, $t );
		return $t;
	}

	/**
	 * Whether a kept cart's email and a session's are one person's. Pure.
	 *
	 * @param string $kept  The email on the row.
	 * @param string $known The email this session knows.
	 * @return bool
	 */
	public static function same_person( $kept, $known ) {
		$kept  = strtolower( trim( (string) $kept ) );
		$known = strtolower( trim( (string) $known ) );
		return '' !== $kept && hash_equals( $kept, $known );
	}

	/**
	 * Whether a cart last changed at `$updated` (a UTC `Y-m-d H:i:s`) is still kept at `$now`. Pure.
	 *
	 * @param string $updated The row's updated_at.
	 * @param int    $now     Unix seconds.
	 * @return bool
	 */
	public static function kept( $updated, $now ) {
		$at = strtotime( (string) $updated . ' UTC' );
		return false !== $at && $now - $at <= self::KEEP_DAYS * 86400;
	}

	/**
	 * Whether a request is a person opening a link: the page itself, not a picture, a frame or a script
	 * another site made the browser fetch. A browser that does not say (an older one) is let through. Pure.
	 *
	 * @param string $dest Sec-Fetch-Dest.
	 * @param string $mode Sec-Fetch-Mode.
	 * @return bool
	 */
	public static function opened( $dest, $mode ) {
		return ( '' === (string) $dest || 'document' === $dest ) && ( '' === (string) $mode || 'navigate' === $mode );
	}

	/**
	 * A kept cart by its token, while it is kept.
	 *
	 * @param string $token The token.
	 * @return array|null
	 */
	private static function row( $token ) {
		global $wpdb;
		$token = preg_replace( '/[^A-Za-z0-9]/', '', (string) $token );
		if ( '' === $token ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE token = %s', $token ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return is_array( $row ) && self::kept( $row['updated_at'], time() ) ? $row : null;
	}

	/**
	 * Once a day: the carts nobody ordered or came back to in KEEP_DAYS go, and their links with them.
	 */
	public static function purge() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE updated_at < %s', gmdate( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * The shopper's email, when known: the one they typed at checkout, or a signed-in customer's.
	 *
	 * @return string
	 */
	private static function email() {
		$e = WC()->session ? (string) WC()->session->get( 'mailys_email' ) : '';
		if ( ! $e && WC()->customer ) {
			$e = (string) WC()->customer->get_billing_email();
		}
		if ( ! $e && is_user_logged_in() ) {
			$e = (string) wp_get_current_user()->user_email;
		}
		return is_email( $e ) ? strtolower( $e ) : '';
	}

	/**
	 * The cart's lines. Pure over WooCommerce's cart contents array, so it is tested without WordPress.
	 *
	 * @param array $contents WC()->cart->get_cart() shaped: [ product_id, variation_id, quantity, line_total, data ].
	 * @return array
	 */
	public static function lines( $contents ) {
		$out = array();
		foreach ( (array) $contents as $item ) {
			$product = isset( $item['data'] ) ? $item['data'] : null;
			$variant = array();
			foreach ( (array) ( isset( $item['variation'] ) ? $item['variation'] : array() ) as $v ) {
				if ( '' !== (string) $v ) {
					$variant[] = (string) $v;
				}
			}
			$out[] = array(
				'product_id'   => (int) $item['product_id'],
				'variation_id' => isset( $item['variation_id'] ) ? (int) $item['variation_id'] : 0,
				'name'         => $product && method_exists( $product, 'get_title' ) ? $product->get_title() : ( isset( $item['name'] ) ? (string) $item['name'] : '' ),
				'variant'      => $variant ? implode( ', ', $variant ) : null,
				'sku'          => $product && method_exists( $product, 'get_sku' ) ? $product->get_sku() : ( isset( $item['sku'] ) ? (string) $item['sku'] : '' ),
				'quantity'     => (int) $item['quantity'],
				'line_total'   => isset( $item['line_total'] ) ? wc_format_decimal( $item['line_total'], 2 ) : '0',
			);
		}
		return $out;
	}

	/**
	 * What decides whether to post again: the kind, the email and what is in the cart. Pure.
	 *
	 * @param string $kind  cart | checkout.
	 * @param string $email The email.
	 * @param array  $lines The lines.
	 * @return string
	 */
	public static function hash( $kind, $email, $lines ) {
		$key = array();
		foreach ( $lines as $l ) {
			$key[] = array( $l['product_id'], $l['variation_id'], $l['quantity'] );
		}
		return md5( wp_json_encode( array( $kind, $email, $key ) ) );
	}

	/**
	 * The body Mailys maps (server/connectors/woocommerce.mjs `mapCart` in Mailys).
	 *
	 * @param array  $t     The token.
	 * @param string $email The email.
	 * @param array  $lines The lines.
	 * @return array
	 */
	private static function payload( $t, $email, $lines ) {
		$c = WC()->customer;
		return array(
			'token'        => $t[0],
			'created_at'   => gmdate( 'c', (int) $t[1] ),
			'updated_at'   => gmdate( 'c' ),
			'email'        => $email,
			'customer_id'  => get_current_user_id(),
			'first_name'   => $c ? $c->get_billing_first_name() : '',
			'last_name'    => $c ? $c->get_billing_last_name() : '',
			'currency'     => get_woocommerce_currency(),
			'total'        => wc_format_decimal( WC()->cart->get_total( 'edit' ), 2 ),
			'coupons'      => array_values( WC()->cart->get_applied_coupons() ),
			'recovery_url' => add_query_arg( 'mailys_cart', $t[0], set_url_scheme( wc_get_checkout_url(), 'https' ) ),
			'lines'        => $lines,
		);
	}

	/**
	 * Post when the email is known and the cart moved since the last post of this kind.
	 *
	 * @param string $kind cart | checkout.
	 */
	public static function maybe_post( $kind ) {
		if ( ! Mailys_Api::connected() || ! function_exists( 'WC' ) || ! WC()->cart || ! WC()->session ) {
			return;
		}
		$email = self::email();
		$lines = self::lines( WC()->cart->get_cart() );
		$t     = $email && $lines ? self::token( $email ) : null;
		if ( ! $email || ! $lines || ! $t ) {
			return;
		}
		$hash = self::hash( $kind, $email, $lines );
		if ( WC()->session->get( 'mailys_posted_' . $kind ) === $hash ) {
			return;
		}
		WC()->session->set( 'mailys_posted_' . $kind, $hash );
		$body = self::payload( $t, $email, $lines );
		self::keep( $t, $email, $lines );
		Mailys_Api::post( '/api/woo/cart', array( 'kind' => $kind, 'cart' => $body ), false );
	}

	/**
	 * The cart, kept for its recovery link.
	 *
	 * @param array  $t     The token.
	 * @param string $email The email.
	 * @param array  $lines The lines.
	 */
	private static function keep( $t, $email, $lines ) {
		global $wpdb;
		$wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			array(
				'token'       => $t[0],
				'email'       => $email,
				'customer_id' => get_current_user_id(),
				'contents'    => wp_json_encode( $lines ),
				'created_at'  => gmdate( 'Y-m-d H:i:s', (int) $t[1] ),
				'updated_at'  => gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}

	/**
	 * The cart changed.
	 */
	public static function cart_changed() {
		self::maybe_post( is_checkout() ? 'checkout' : 'cart' );
	}

	/**
	 * The classic checkout's order review update: the billing email typed so far.
	 *
	 * @param string $posted The form, URL-encoded.
	 */
	public static function classic_review( $posted ) {
		parse_str( (string) $posted, $fields );
		if ( ! empty( $fields['billing_email'] ) && is_email( $fields['billing_email'] ) && WC()->session ) {
			WC()->session->set( 'mailys_email', sanitize_email( $fields['billing_email'] ) );
		}
		self::maybe_post( 'cart' );
		self::maybe_post( 'checkout' );
	}

	/**
	 * The block checkout's customer update (Store API).
	 *
	 * @param WC_Customer     $customer The customer.
	 * @param WP_REST_Request $request  The request.
	 */
	public static function block_customer( $customer, $request ) {
		unset( $request );
		$e = $customer ? $customer->get_billing_email() : '';
		if ( $e && is_email( $e ) && WC()->session ) {
			WC()->session->set( 'mailys_email', sanitize_email( $e ) );
		}
		self::maybe_post( 'cart' );
		self::maybe_post( 'checkout' );
	}

	/**
	 * Ordered: the next cart is a new one, and this one's recovery row goes.
	 */
	public static function ordered() {
		global $wpdb;
		if ( ! WC()->session ) {
			return;
		}
		$t = WC()->session->get( self::TOKEN );
		if ( is_array( $t ) && ! empty( $t[0] ) ) {
			$wpdb->delete( self::table(), array( 'token' => $t[0] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		WC()->session->set( self::TOKEN, null );
		WC()->session->set( self::FROM, null );
		WC()->session->set( 'mailys_posted_cart', null );
		WC()->session->set( 'mailys_posted_checkout', null );
	}

	/**
	 * `?mailys_cart=<token>`: a copy of the kept cart's lines in the visitor's cart, when theirs is empty.
	 *
	 * The link is opened from an email, in a browser that may never have seen this store, so there is no
	 * session a WordPress nonce could have been made for. What stands in for one is what the link can do,
	 * which is no more than WooCommerce's own `?add-to-cart=` links: it reads one row by a 20-character
	 * random token and fills an empty cart with that row's products. It never says who the visitor is
	 * (see the top of this file), it changes nothing in a cart that has something in it, and it answers
	 * only a person opening the link, not a request another site's page made.
	 */
	public static function restore() {
		if ( empty( $_GET['mailys_cart'] ) || ! function_exists( 'WC' ) || ! WC()->cart ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$dest = isset( $_SERVER['HTTP_SEC_FETCH_DEST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_FETCH_DEST'] ) ) : '';
		$mode = isset( $_SERVER['HTTP_SEC_FETCH_MODE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_FETCH_MODE'] ) ) : '';
		if ( ! self::opened( $dest, $mode ) ) {
			return;
		}
		$row = self::row( sanitize_text_field( wp_unslash( $_GET['mailys_cart'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $row ) {
			$lines = json_decode( $row['contents'], true );
			if ( is_array( $lines ) && WC()->cart->is_empty() ) {
				$own = WC()->session ? WC()->session->get( self::TOKEN ) : null;
				if ( WC()->session && ! ( is_array( $own ) && ! empty( $own[0] ) ) ) {
					// Noted before the lines go in: the first post of this cart already knows where it came from.
					WC()->session->set( self::FROM, $row['token'] );
				}
				foreach ( $lines as $l ) {
					if ( is_array( $l ) && ! empty( $l['product_id'] ) ) {
						WC()->cart->add_to_cart( (int) $l['product_id'], max( 1, isset( $l['quantity'] ) ? (int) $l['quantity'] : 1 ), isset( $l['variation_id'] ) ? (int) $l['variation_id'] : 0 );
					}
				}
			}
		}
		nocache_headers();
		wp_safe_redirect( remove_query_arg( 'mailys_cart' ) );
		exit;
	}
}
