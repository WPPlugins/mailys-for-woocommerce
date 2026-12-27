<?php
/**
 * The onsite script on every page, with the account's site key, and the product behind a product page.
 *
 * The script is the one docs/INSTALL.md describes, enqueued here instead of pasted into header.php, with
 * the store's cart page and add-to-cart endpoint for a quiz's picks (`attrs`). On a
 * product page the product is printed as `window.MailysProduct` under the property names of Mailys's
 * Ordered Product, so the script's Viewed Product joins it (src/runtime/wooProduct.ts in Mailys).
 *
 * @package Mailys
 */

defined( 'ABSPATH' ) || exit;

/**
 * The script tag and the product.
 */
class Mailys_Snippet {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'script_loader_tag', array( __CLASS__, 'tag' ), 10, 2 );
		add_action( 'wp_head', array( __CLASS__, 'product' ), 1 );
	}

	/**
	 * The script, async, on every storefront page.
	 */
	public static function enqueue() {
		$c = Mailys_Api::connection();
		if ( empty( $c['siteKey'] ) ) {
			return;
		}
		$src = ! empty( $c['script'] ) ? $c['script'] : MAILYS_ORIGIN . '/embed.js';
		wp_enqueue_script( 'mailys-embed', $src, array(), null, array( 'strategy' => 'async', 'in_footer' => false ) ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
	}

	/**
	 * `data-account` on our tag, as the pasted snippet has it.
	 *
	 * @param string $tag    The tag WordPress built.
	 * @param string $handle Its handle.
	 * @return string
	 */
	public static function tag( $tag, $handle ) {
		if ( 'mailys-embed' !== $handle ) {
			return $tag;
		}
		$c    = Mailys_Api::connection();
		$cart = function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : '';
		$add  = class_exists( 'WC_AJAX' ) ? WC_AJAX::get_endpoint( 'add_to_cart' ) : '';
		return str_replace( ' src=', self::attrs( (string) $c['siteKey'], $cart, $add ) . ' src=', $tag );
	}

	/**
	 * Our tag's attributes: the site key, the platform, and where a quiz's picks are added and the
	 * cart is (WooCommerce's own add-to-cart endpoint and cart page, so src/runtime/storeCart.ts in
	 * Mailys adds them as the store's own buttons do). Pure, so it is tested without WordPress.
	 *
	 * @param string $site_key The account's site key.
	 * @param string $cart     The cart page's address.
	 * @param string $add      WooCommerce's add_to_cart endpoint.
	 * @return string
	 */
	public static function attrs( $site_key, $cart, $add ) {
		$out = ' data-account="' . esc_attr( $site_key ) . '" data-platform="woocommerce"';
		if ( '' !== $cart ) {
			$out .= ' data-wc-cart="' . esc_url( $cart ) . '"';
		}
		if ( '' !== $add ) {
			$out .= ' data-wc-add="' . esc_url( $add ) . '"';
		}
		return $out;
	}

	/**
	 * The product's fields, as Ordered Product names them. Pure, so it is tested without WordPress.
	 *
	 * @param array $p id, name, price, slug, sku, categories.
	 * @return array
	 */
	public static function fields( $p ) {
		$out = array(
			'Product ID'   => (string) $p['id'],
			'Product Name' => (string) $p['name'],
			'Handle'       => (string) $p['slug'],
		);
		if ( '' !== (string) $p['price'] && is_numeric( $p['price'] ) ) {
			$out['Price'] = round( (float) $p['price'], 2 );
		}
		if ( ! empty( $p['sku'] ) ) {
			$out['SKU'] = (string) $p['sku'];
		}
		if ( ! empty( $p['categories'] ) ) {
			$out['Categories'] = array_values( array_map( 'strval', $p['categories'] ) );
		}
		return $out;
	}

	/**
	 * `window.MailysProduct` on a product page.
	 */
	public static function product() {
		if ( ! Mailys_Api::connected() || ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}
		$product = wc_get_product( get_queried_object_id() );
		if ( ! $product ) {
			return;
		}
		$cats = wp_get_post_terms( $product->get_id(), 'product_cat', array( 'fields' => 'names' ) );
		$data = self::fields(
			array(
				'id'         => $product->get_id(),
				'name'       => $product->get_name(),
				'price'      => $product->get_price(),
				'slug'       => $product->get_slug(),
				'sku'        => $product->get_sku(),
				'categories' => is_wp_error( $cats ) ? array() : $cats,
			)
		);
		wp_print_inline_script_tag( 'window.MailysProduct=' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';' );
	}
}
