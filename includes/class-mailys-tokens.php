<?php
/**
 * The `{mailys:name|default}` tokens of a Mailys design, filled from a WooCommerce order.
 *
 * Mailys writes them (src/email/wooEmail.ts in Mailys); this is the only place that reads them. The
 * replacement is pure over an array of values, so it is tested without WordPress (tests/run.php).
 *
 * @package Mailys
 */

defined( 'ABSPATH' ) || exit;

/**
 * Token values and their replacement.
 */
class Mailys_Tokens {

	/**
	 * Every token Mailys may write. Anything else is left out of the email.
	 */
	const TOKENS = array(
		'first_name', 'last_name', 'email', 'order_number', 'order_id', 'total', 'subtotal', 'shipping',
		'tracking_number', 'tracking_url', 'carrier', 'refund_reason', 'site_name', 'site_url',
		'shipping_address', 'shipping_address_1', 'shipping_address_2', 'shipping_city', 'shipping_postcode',
		'shipping_state', 'shipping_country', 'date', 'year', 'item_names', 'items', 'tracking',
	);

	/**
	 * Fill the tokens. `items` and `tracking` are HTML the plugin built; every other value is text and is escaped.
	 *
	 * @param string $html   The design.
	 * @param array  $values Token => value.
	 * @return string
	 */
	public static function fill( $html, $values ) {
		return preg_replace_callback(
			'/\{mailys:([a-z_0-9]+)(?:\|([^{}|]*))?\}/',
			function ( $m ) use ( $values ) {
				$name = $m[1];
				$fallback = isset( $m[2] ) ? $m[2] : '';
				if ( ! in_array( $name, self::TOKENS, true ) ) {
					return '';
				}
				$v = isset( $values[ $name ] ) ? (string) $values[ $name ] : '';
				if ( '' === $v ) {
					$v = $fallback;
					return htmlspecialchars( $v, ENT_QUOTES, 'UTF-8' );
				}
				if ( 'items' === $name || 'tracking' === $name || 'shipping_address' === $name ) {
					return $v;
				}
				// A token inside an address (tracking_url, site_url, order_id) is URL-safe text all the same.
				return htmlspecialchars( $v, ENT_QUOTES, 'UTF-8' );
			},
			(string) $html
		);
	}

	/**
	 * The tracking items both tracking plugins keep on the order (`_wc_shipment_tracking_items`).
	 *
	 * @param WC_Order $order The order.
	 * @return array
	 */
	public static function tracking_items( $order ) {
		$items = $order->get_meta( '_wc_shipment_tracking_items', true );
		return is_array( $items ) ? array_values( array_filter( $items, function ( $t ) {
			return is_array( $t ) && ! empty( $t['tracking_number'] );
		} ) ) : array();
	}

	/**
	 * Every token's value for one order.
	 *
	 * @param WC_Order $order The order.
	 * @return array
	 */
	public static function values( $order ) {
		$tracking = self::tracking_items( $order );
		$last     = $tracking ? end( $tracking ) : array();
		$items    = array();
		$rows     = '';
		foreach ( $order->get_items() as $item ) {
			$items[] = $item->get_name();
			$product = $item->get_product();
			$image   = $product ? wp_get_attachment_image_url( $product->get_image_id(), 'thumbnail' ) : '';
			$rows   .= '<tr>'
				. '<td width="64" style="padding:6px 12px 6px 0;vertical-align:middle">' . ( $image ? '<img src="' . esc_url( $image ) . '" width="56" height="56" alt="" style="display:block;border:0;border-radius:6px">' : '' ) . '</td>'
				. '<td style="padding:6px 0;vertical-align:middle">' . esc_html( $item->get_name() ) . ' &times; ' . (int) $item->get_quantity() . '</td>'
				. '<td align="right" style="padding:6px 0 6px 12px;vertical-align:middle;white-space:nowrap">' . wp_kses_post( wc_price( $order->get_line_total( $item, true ), array( 'currency' => $order->get_currency() ) ) ) . '</td>'
				. '</tr>';
		}
		$track_html = '';
		foreach ( $tracking as $t ) {
			$carrier = ! empty( $t['custom_tracking_provider'] ) ? $t['custom_tracking_provider'] : ( isset( $t['tracking_provider'] ) ? $t['tracking_provider'] : '' );
			$url     = ! empty( $t['custom_tracking_link'] ) ? $t['custom_tracking_link'] : ( isset( $t['formatted_tracking_link'] ) ? $t['formatted_tracking_link'] : '' );
			$track_html .= '<p style="margin:0 0 10px">' . esc_html( trim( $carrier . ' · ' . $t['tracking_number'], ' ·' ) ) . '</p>';
			if ( $url ) {
				$track_html .= '<p style="margin:0 0 10px"><a href="' . esc_url( $url ) . '">' . esc_html__( 'Track your order', 'mailys-for-woocommerce' ) . '</a></p>';
			}
		}
		$refunds = $order->get_refunds();
		return array(
			'first_name'         => $order->get_billing_first_name(),
			'last_name'          => $order->get_billing_last_name(),
			'email'              => $order->get_billing_email(),
			'order_number'       => $order->get_order_number(),
			'order_id'           => (string) $order->get_id(),
			'total'              => html_entity_decode( wp_strip_all_tags( wc_price( $order->get_total(), array( 'currency' => $order->get_currency() ) ) ) ),
			'subtotal'           => html_entity_decode( wp_strip_all_tags( wc_price( $order->get_subtotal(), array( 'currency' => $order->get_currency() ) ) ) ),
			'shipping'           => html_entity_decode( wp_strip_all_tags( wc_price( $order->get_shipping_total(), array( 'currency' => $order->get_currency() ) ) ) ),
			'tracking_number'    => isset( $last['tracking_number'] ) ? $last['tracking_number'] : '',
			'tracking_url'       => ! empty( $last['custom_tracking_link'] ) ? $last['custom_tracking_link'] : '',
			'carrier'            => ! empty( $last['custom_tracking_provider'] ) ? $last['custom_tracking_provider'] : ( isset( $last['tracking_provider'] ) ? $last['tracking_provider'] : '' ),
			'refund_reason'      => $refunds ? $refunds[0]->get_reason() : '',
			'site_name'          => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'site_url'           => home_url( '/' ),
			'shipping_address'   => wp_kses_post( $order->get_formatted_shipping_address() ),
			'shipping_address_1' => $order->get_shipping_address_1(),
			'shipping_address_2' => $order->get_shipping_address_2(),
			'shipping_city'      => $order->get_shipping_city(),
			'shipping_postcode'  => $order->get_shipping_postcode(),
			'shipping_state'     => $order->get_shipping_state(),
			'shipping_country'   => $order->get_shipping_country(),
			'date'               => wc_format_datetime( $order->get_date_created() ),
			'year'               => gmdate( 'Y' ),
			'item_names'         => implode( ', ', $items ),
			'items'              => '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse">' . $rows . '</table>',
			'tracking'           => $track_html,
		);
	}
}
