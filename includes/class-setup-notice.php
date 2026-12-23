<?php
/**
 * Dismissible "connect" notice on the Plugins screen.
 *
 * @package Swiss_Shipping_Labels
 */

defined( 'ABSPATH' ) || exit;

/**
 * Standard WordPress notice, shown until the store is connected or the user dismisses it.
 */
class Swisslabels_Setup_Notice {

	const META   = 'swisslabels_setup_notice_dismissed';
	const ACTION = 'swisslabels_dismiss_notice';

	/**
	 * Connector.
	 *
	 * @var Swisslabels_Connector
	 */
	private $connector;

	/**
	 * Constructor.
	 *
	 * @param Swisslabels_Connector $connector Connector.
	 */
	public function __construct( Swisslabels_Connector $connector ) {
		$this->connector = $connector;
	}

	/**
	 * Registers the hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'dismiss' ) );
	}

	/**
	 * Prints the notice on the Plugins screen for users who can connect.
	 *
	 * @return void
	 */
	public function render() {
		$screen = get_current_screen();
		if ( ! $screen || 'plugins' !== $screen->id || ! current_user_can( Swisslabels_Admin_Page::CAP ) || $this->connector->is_connected() ) {
			return;
		}
		if ( get_user_meta( get_current_user_id(), self::META, true ) ) {
			return;
		}
		echo '<div class="notice notice-info is-dismissible swisslabels-setup-notice" data-nonce="' . esc_attr( wp_create_nonce( self::ACTION ) ) . '"><p>'
			. esc_html__( 'Connect Swiss Shipping Labels to create Swiss Post labels.', 'swiss-shipping-labels' )
			. '</p><p><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=' . Swisslabels_Admin_Page::SLUG ) ) . '">'
			. esc_html__( 'Connect', 'swiss-shipping-labels' ) . '</a></p></div>';
	}

	/**
	 * AJAX: remembers per user that the notice was dismissed.
	 *
	 * @return void
	 */
	public function dismiss() {
		check_ajax_referer( self::ACTION );
		if ( ! current_user_can( Swisslabels_Admin_Page::CAP ) ) {
			wp_send_json_error( null, 403 );
		}
		update_user_meta( get_current_user_id(), self::META, 1 );
		wp_send_json_success();
	}
}
