<?php
/**
 * WordPress's personal-data export and erase (Tools ▸ Export / Erase Personal Data).
 *
 * The export asks Mailys for what it holds about the person and adds this store's own kept carts; the erase
 * asks Mailys to erase the person (its erasePerson, exactly as Shopify's customers/redact) and deletes the
 * kept carts here. Mailys leaves a record of each request in Settings ▸ Account ▸ Data requests.
 *
 * @package Mailys
 */

defined( 'ABSPATH' ) || exit;

/**
 * The exporter and the eraser.
 */
class Mailys_Privacy {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'erasers' ) );
		add_action( 'admin_init', array( __CLASS__, 'policy' ) );
	}

	/**
	 * The privacy policy guide's text for this plugin.
	 */
	public static function policy() {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content(
				'Mailys',
				wp_kses_post( wpautop( __( 'This store uses Mailys for its emails, popups and onsite tracking. When you sign up, place an order, or start a checkout with your email address, your name, email address, the products in your cart and your orders are sent to Mailys. Abandoned carts are kept on this store for up to 90 days so a reminder email can bring yours back.', 'mailys-for-woocommerce' ) ) )
			);
		}
	}

	/**
	 * Registers the exporter.
	 *
	 * @param array $list The exporters.
	 * @return array
	 */
	public static function exporters( $list ) {
		$list['mailys'] = array(
			'exporter_friendly_name' => __( 'Mailys', 'mailys-for-woocommerce' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $list;
	}

	/**
	 * Registers the eraser.
	 *
	 * @param array $list The erasers.
	 * @return array
	 */
	public static function erasers( $list ) {
		$list['mailys'] = array(
			'eraser_friendly_name' => __( 'Mailys', 'mailys-for-woocommerce' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $list;
	}

	/**
	 * Mailys's export as WordPress's groups. Pure, so it is tested without WordPress.
	 *
	 * @param array $data What Mailys answered (`data`).
	 * @return array
	 */
	public static function items( $data ) {
		$items = array();
		$p     = isset( $data['profile'] ) && is_array( $data['profile'] ) ? $data['profile'] : array();
		$fields = array();
		foreach ( array( 'email' => 'Email', 'phone' => 'Phone', 'firstName' => 'First name', 'lastName' => 'Last name', 'emailStatus' => 'Email status', 'smsStatus' => 'Text message status' ) as $k => $label ) {
			if ( isset( $p[ $k ] ) && '' !== (string) $p[ $k ] ) {
				$fields[] = array( 'name' => $label, 'value' => (string) $p[ $k ] );
			}
		}
		if ( $fields ) {
			$items[] = array( 'group_id' => 'mailys-profile', 'group_label' => 'Mailys profile', 'item_id' => 'mailys-profile', 'data' => $fields );
		}
		foreach ( array_slice( isset( $data['events'] ) && is_array( $data['events'] ) ? $data['events'] : array(), 0, 2000 ) as $i => $e ) {
			$items[] = array(
				'group_id'    => 'mailys-activity',
				'group_label' => 'Mailys activity',
				'item_id'     => 'mailys-event-' . $i,
				'data'        => array(
					array( 'name' => 'What', 'value' => isset( $e['metric'] ) ? (string) $e['metric'] : '' ),
					array( 'name' => 'When', 'value' => isset( $e['at'] ) ? (string) $e['at'] : '' ),
					array( 'name' => 'Details', 'value' => isset( $e['properties'] ) ? wp_json_encode( $e['properties'] ) : '' ),
				),
			);
		}
		foreach ( isset( $data['consent'] ) && is_array( $data['consent'] ) ? $data['consent'] : array() as $i => $c ) {
			$items[] = array(
				'group_id'    => 'mailys-consent',
				'group_label' => 'Mailys consent history',
				'item_id'     => 'mailys-consent-' . $i,
				'data'        => array(
					array( 'name' => 'Channel', 'value' => isset( $c['channel'] ) ? (string) $c['channel'] : '' ),
					array( 'name' => 'Changed to', 'value' => isset( $c['to'] ) ? (string) $c['to'] : '' ),
					array( 'name' => 'When', 'value' => isset( $c['at'] ) ? (string) $c['at'] : '' ),
				),
			);
		}
		return $items;
	}

	/**
	 * The exporter: one page, Mailys's data and the carts kept here.
	 *
	 * @param string $email The person's email.
	 * @param int    $page  The page.
	 * @return array
	 */
	public static function export( $email, $page = 1 ) {
		global $wpdb;
		$items = array();
		if ( 1 === (int) $page ) {
			$out = Mailys_Api::post( '/api/woo/privacy/export', array( 'email' => $email ) );
			if ( is_array( $out ) && ! empty( $out['found'] ) && isset( $out['data'] ) ) {
				$items = self::items( $out['data'] );
			}
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT token, contents, updated_at FROM ' . Mailys_Carts::table() . ' WHERE email = %s', strtolower( $email ) ), ARRAY_A ); // phpcs:ignore WordPress.DB
			foreach ( (array) $rows as $r ) {
				$items[] = array(
					'group_id'    => 'mailys-carts',
					'group_label' => 'Saved carts',
					'item_id'     => 'mailys-cart-' . $r['token'],
					'data'        => array(
						array( 'name' => 'Products', 'value' => (string) $r['contents'] ),
						array( 'name' => 'Last changed', 'value' => (string) $r['updated_at'] ),
					),
				);
			}
		}
		return array( 'data' => $items, 'done' => true );
	}

	/**
	 * The eraser: the person in Mailys, and the carts kept here.
	 *
	 * @param string $email The person's email.
	 * @param int    $page  The page.
	 * @return array
	 */
	public static function erase( $email, $page = 1 ) {
		global $wpdb;
		unset( $page );
		$removed  = false;
		$retained = false;
		$messages = array();
		$out      = Mailys_Api::post( '/api/woo/privacy/erase', array( 'email' => $email ) );
		if ( null === $out && Mailys_Api::connected() ) {
			$retained   = true;
			$messages[] = __( 'Mailys could not be reached. Run the erasure again.', 'mailys-for-woocommerce' );
		} elseif ( is_array( $out ) ) {
			$removed  = ! empty( $out['removed'] );
			$retained = ! empty( $out['retained'] );
			if ( ! empty( $out['message'] ) ) {
				$messages[] = sanitize_text_field( $out['message'] );
			}
		}
		$n = $wpdb->delete( Mailys_Carts::table(), array( 'email' => strtolower( $email ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return array(
			'items_removed'  => $removed || $n > 0,
			'items_retained' => $retained,
			'messages'       => $messages,
			'done'           => true,
		);
	}
}
