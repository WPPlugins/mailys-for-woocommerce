<?php
/**
 * WooCommerce ▸ Mailys: one Connect button, the connection's state, and the order-email switch.
 *
 * Connect opens Mailys (signed in there), which runs WooCommerce's own key approval (wc-auth) and comes back
 * here with a one-time code; the plugin trades it, server to server, for its own secret. The REST key that
 * approval makes goes to Mailys only.
 *
 * @package Mailys
 */

defined( 'ABSPATH' ) || exit;

/**
 * The settings page.
 */
class Mailys_Admin {

	const PAGE = 'mailys';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_init', array( __CLASS__, 'back_from_mailys' ) );
		add_action( 'admin_post_mailys_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_mailys_disconnect', array( __CLASS__, 'disconnect' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( MAILYS_FILE ), array( __CLASS__, 'links' ) );
	}

	/**
	 * Under WooCommerce in the admin menu.
	 */
	public static function menu() {
		add_submenu_page( 'woocommerce', 'Mailys', 'Mailys', 'manage_woocommerce', self::PAGE, array( __CLASS__, 'render' ) );
	}

	/**
	 * Settings beside Deactivate on the Plugins page.
	 *
	 * @param array $links The plugin's links.
	 * @return array
	 */
	public static function links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'mailys-for-woocommerce' ) . '</a>' );
		return $links;
	}

	/**
	 * This page's address.
	 *
	 * @return string
	 */
	public static function url() {
		return admin_url( 'admin.php?page=' . self::PAGE );
	}

	/**
	 * Where the Connect button goes: Mailys's start, with this store and this page as the way back.
	 *
	 * @return string
	 */
	public static function connect_url() {
		$back = set_url_scheme( add_query_arg( 'mailys_nonce', wp_create_nonce( 'mailys_back' ), self::url() ), 'https' );
		return MAILYS_ORIGIN . '/api/woo/start?' . http_build_query(
			array(
				'store' => Mailys_Api::store(),
				'back'  => $back,
			)
		);
	}

	/**
	 * Back from Mailys with `mailys_code`: trade it once, for this store's secret.
	 */
	public static function back_from_mailys() {
		if ( empty( $_GET['page'] ) || self::PAGE !== sanitize_key( wp_unslash( $_GET['page'] ) ) || ! current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( empty( $_GET['mailys_code'] ) && empty( $_GET['mailys'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$nonce = isset( $_GET['mailys_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['mailys_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'mailys_back' ) ) {
			self::flash( 'error', __( 'That link has expired. Press Connect again.', 'mailys-for-woocommerce' ) );
		} elseif ( ! empty( $_GET['mailys_code'] ) ) {
			$out = Mailys_Api::trade( sanitize_text_field( wp_unslash( $_GET['mailys_code'] ) ) );
			if ( is_wp_error( $out ) ) {
				self::flash( 'error', $out->get_error_message() );
			} else {
				Mailys_Emails::schedule();
				self::flash( 'success', __( 'Connected to Mailys.', 'mailys-for-woocommerce' ) );
			}
		} else {
			self::flash( 'error', __( 'The connection was not approved.', 'mailys-for-woocommerce' ) );
		}
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * One line on the next view of the page.
	 *
	 * @param string $kind    success | error.
	 * @param string $message The line.
	 */
	private static function flash( $kind, $message ) {
		set_transient( 'mailys_flash_' . get_current_user_id(), array( $kind, $message ), 60 );
	}

	/**
	 * The order-email switch.
	 */
	public static function save() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You cannot change these settings.', 'mailys-for-woocommerce' ) );
		}
		check_admin_referer( 'mailys_save' );
		update_option( 'mailys_use_designs', empty( $_POST['mailys_use_designs'] ) ? 'no' : 'yes' );
		self::flash( 'success', __( 'Saved.', 'mailys-for-woocommerce' ) );
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * Disconnect: Mailys ends the connection and removes its webhooks, as on deactivation.
	 */
	public static function disconnect() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You cannot change these settings.', 'mailys-for-woocommerce' ) );
		}
		check_admin_referer( 'mailys_disconnect' );
		Mailys_Api::post( '/api/woo/uninstall', array( 'reason' => 'deactivate' ) );
		Mailys_Api::forget();
		self::flash( 'success', __( 'Disconnected.', 'mailys-for-woocommerce' ) );
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * The page.
	 */
	public static function render() {
		$flash = get_transient( 'mailys_flash_' . get_current_user_id() );
		delete_transient( 'mailys_flash_' . get_current_user_id() );
		$c       = Mailys_Api::connection();
		$designs = Mailys_Emails::designs();
		?>
		<div class="wrap">
			<h1>Mailys</h1>
			<?php if ( is_array( $flash ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( $flash[0] ); ?>"><p><?php echo esc_html( $flash[1] ); ?></p></div>
			<?php endif; ?>
			<?php if ( Mailys_Api::connected() ) : ?>
				<p>
					<?php
					/* translators: %s: when the store was connected. */
					printf( esc_html__( 'Connected since %s.', 'mailys-for-woocommerce' ), esc_html( wp_date( get_option( 'date_format' ), (int) $c['connectedAt'] ) ) );
					?>
				</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'mailys_save' ); ?>
					<input type="hidden" name="action" value="mailys_save">
					<p><label><input type="checkbox" name="mailys_use_designs" value="1" <?php checked( 'yes', get_option( 'mailys_use_designs', 'no' ) ); ?>> <?php esc_html_e( 'Use Mailys designs for WooCommerce emails', 'mailys-for-woocommerce' ); ?></label></p>
					<?php if ( $designs ) : ?>
						<ul>
							<?php foreach ( $designs as $d ) : ?>
								<li><?php echo esc_html( $d['title'] ); ?> &middot; <?php echo esc_html( wp_date( get_option( 'date_format' ), (int) $d['at'] ) ); ?></li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
					<?php submit_button( __( 'Save', 'mailys-for-woocommerce' ), 'primary', 'submit', false ); ?>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:24px">
					<?php wp_nonce_field( 'mailys_disconnect' ); ?>
					<input type="hidden" name="action" value="mailys_disconnect">
					<?php submit_button( __( 'Disconnect', 'mailys-for-woocommerce' ), 'secondary', 'submit', false ); ?>
				</form>
			<?php else : ?>
				<p><a class="button button-primary" href="<?php echo esc_url( self::connect_url() ); ?>"><?php esc_html_e( 'Connect', 'mailys-for-woocommerce' ); ?></a></p>
			<?php endif; ?>
		</div>
		<?php
	}
}
