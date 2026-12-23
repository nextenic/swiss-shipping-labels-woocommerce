<?php
/**
 * The dialog that creates labels and WebStamps from the orders list (plan 5.10b), and its admin-ajax endpoints.
 *
 * @package Swiss_Shipping_Labels
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads assets/dialog.js on the order screens. The script talks to two admin-ajax actions (nonce and
 * manage_woocommerce); this class makes the signed calls to the service on the server.
 */
class Swisslabels_Labels_Dialog {

	const NONCE      = 'swisslabels_dialog';
	const HANDLE     = 'swisslabels-dialog';
	const SCREENS    = array( 'woocommerce_page_wc-orders', 'edit-shop_order', 'shop_order' );
	const MAX_ORDERS = 100;
	// A queued order older than this lost its message and may be sent again, as in the service.
	const QUEUED_RETRY_SECONDS = 3600;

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
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'wp_ajax_swisslabels_shipping_options', array( $this, 'ajax_options' ) );
		add_action( 'wp_ajax_swisslabels_create_labels', array( $this, 'ajax_create' ) );
	}

	/**
	 * Loads the dialog script (wp.element, no build step).
	 *
	 * @return void
	 */
	public function enqueue() {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, self::SCREENS, true ) || ! current_user_can( Swisslabels_Admin_Page::CAP ) ) {
			return;
		}
		wp_enqueue_script( self::HANDLE, Swisslabels_Assets::url( 'dialog.js' ), array( 'wp-element', 'wp-api-fetch', 'wp-i18n' ), Swisslabels_Assets::VERSION, true );
		wp_set_script_translations( self::HANDLE, 'swiss-shipping-labels', dirname( __DIR__ ) . '/languages' );
		$config = array(
			'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
			'nonce'     => wp_create_nonce( self::NONCE ),
			'icon'      => Swisslabels_Assets::url( 'icon-64.png' ),
			// A raw URL for window.open: wp_nonce_url() escapes &, which turned _wpnonce into amp;_wpnonce ("link expired").
			'appUrl'    => admin_url( 'admin-post.php?action=swisslabels_open_app&_wpnonce=' . wp_create_nonce( 'swisslabels_open_app' ) ),
			'pageUrl'   => admin_url( 'admin.php?page=' . Swisslabels_Admin_Page::SLUG ),
			'maxOrders' => self::MAX_ORDERS,
		);
		wp_add_inline_script( self::HANDLE, 'window.swisslabelsDialogConfig = ' . wp_json_encode( $config ) . ';', 'before' );
	}

	/**
	 * Admin-ajax: what the dialog shows, from the service, plus the selected orders that cannot get a label.
	 *
	 * @return void
	 */
	public function ajax_options() {
		$this->guard();
		$kind = $this->kind();
		$data = $this->connector->signed_request( 'GET', '/api/woo/shipping-options' );
		if ( null === $data ) {
			$this->fail();
		}
		wp_send_json_success(
			array(
				'options'  => $data,
				'blocked'  => $this->blocked( $this->order_ids(), $kind, isset( $data['parcel'] ) && is_array( $data['parcel'] ) ? $data['parcel'] : array() ),
				'existing' => $this->existing( $this->order_ids(), $kind ),
			)
		);
	}

	/**
	 * Admin-ajax: queues the labels. The service decides what is allowed.
	 *
	 * @return void
	 */
	public function ajax_create() {
		$this->guard();
		$kind = $this->kind();
		$body = array(
			'orderIds' => $this->order_ids(),
			'kind'     => $kind,
		);
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- the nonce is checked in guard().
		foreach ( 'letter' === $kind ? array( 'product', 'format' ) : array( 'service', 'internationalService', 'notification' ) as $field ) {
			if ( isset( $_POST[ $field ] ) && '' !== $_POST[ $field ] ) {
				$body[ $field ] = sanitize_text_field( wp_unslash( $_POST[ $field ] ) );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$data = $this->connector->signed_request( 'POST', '/api/woo/labels', $body );
		if ( null === $data ) {
			$this->fail();
		}
		wp_send_json_success( $data );
	}

	/**
	 * Checks the nonce and the capability. Both end the request on failure.
	 *
	 * @return void
	 */
	private function guard() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( Swisslabels_Admin_Page::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'swiss-shipping-labels' ) ), 403 );
		}
	}

	/**
	 * The requested kind, parcel unless letter.
	 *
	 * @return string parcel or letter.
	 */
	private function kind() {
		return ( isset( $_POST['kind'] ) && 'letter' === $_POST['kind'] ) ? 'letter' : 'parcel'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is checked in guard().
	}

	/**
	 * The selected order ids: whole numbers, no repeats, at most MAX_ORDERS.
	 *
	 * @return int[]
	 */
	private function order_ids() {
		$raw = isset( $_POST['orderIds'] ) && is_array( $_POST['orderIds'] ) ? wp_unslash( $_POST['orderIds'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the nonce is checked in guard(); every value goes through absint().
		return array_slice( array_values( array_unique( array_filter( array_map( 'absint', $raw ) ) ) ), 0, self::MAX_ORDERS );
	}

	/**
	 * Ends the request with the service's refusal: its text, and flags the dialog uses to link to the plans or the setup.
	 *
	 * @return void
	 */
	private function fail() {
		$failure = $this->connector->last_failure();
		$body    = $failure ? $failure['body'] : array();
		$message = '';
		foreach ( array( 'message', 'error' ) as $key ) {
			if ( '' === $message && isset( $body[ $key ] ) && is_string( $body[ $key ] ) ) {
				$message = $body[ $key ];
			}
		}
		// shortcut: a 5xx is sent as 400, because Cloudflare and other proxies replace a 5xx body with their own error page, which hides the message. Revisit if a client needs the real status.
		$status = ( $failure && $failure['status'] < 500 ) ? $failure['status'] : 400;
		wp_send_json_error(
			array(
				'message'   => '' === $message ? $this->connector->last_error() : $message,
				'upgrade'   => ! empty( $body['requiresUpgrade'] ),
				'connected' => $this->connector->is_connected(),
			),
			$status
		);
	}

	/**
	 * The selected orders that cannot get a label of this kind, for the summary in the dialog.
	 * The service decides again when the labels are queued.
	 *
	 * @param int[]  $ids    Order ids.
	 * @param string $kind   parcel or letter.
	 * @param array  $parcel The parcel part of the service's options.
	 * @return array[] Each: orderId, number, reason (not_found, no_address, customs_plan, no_international_service, already_queued) and, for customs_plan, the plan text as message.
	 */
	private function blocked( array $ids, $kind, array $parcel ) {
		$blocked = array();
		foreach ( $ids as $id ) {
			$order  = wc_get_order( $id );
			$reason = $order ? $this->reason( $order, $kind, $parcel ) : 'not_found';
			if ( '' !== $reason ) {
				$entry = array(
					'orderId' => $id,
					'number'  => $order ? (string) $order->get_order_number() : (string) $id,
					'reason'  => $reason,
				);
				if ( 'customs_plan' === $reason ) {
					$entry['message'] = (string) $parcel['customsUpgrade'];
				}
				$blocked[] = $entry;
			}
		}
		return $blocked;
	}

	/**
	 * Why one order cannot get a label of this kind.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $kind   parcel or letter.
	 * @param array    $parcel The parcel part of the service's options.
	 * @return string Reason code, '' when it can.
	 */
	private function reason( $order, $kind, array $parcel ) {
		$street  = $order->get_shipping_address_1();
		$country = $order->get_shipping_country();
		if ( '' === $street ) {
			$street  = $order->get_billing_address_1();
			$country = $order->get_billing_country();
		}
		$status = (string) $order->get_meta( '_swisslabels_status' );
		$same   = $kind === $order->get_meta( '_swisslabels_kind' );
		if ( '' === $street ) {
			return 'no_address';
		}
		if ( 'parcel' === $kind && ! in_array( $country, array( 'CH', 'LI' ), true ) ) {
			if ( ! empty( $parcel['customsUpgrade'] ) ) {
				return 'customs_plan';
			}
			if ( empty( $parcel['internationalServices'] ) ) {
				return 'no_international_service';
			}
		}
		$queued_at = strtotime( (string) $order->get_meta( '_swisslabels_status_at' ) );
		if ( 'queued' === $status && $same && false !== $queued_at && time() - $queued_at < self::QUEUED_RETRY_SECONDS ) {
			return 'already_queued';
		}
		return '';
	}

	/**
	 * The selected orders that already have a label of this kind. They are not skipped: the dialog
	 * only says so, and a new label is created as well.
	 *
	 * @param int[]  $ids  Order ids.
	 * @param string $kind parcel or letter.
	 * @return array[] Each: orderId, number.
	 */
	private function existing( array $ids, $kind ) {
		$existing = array();
		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			if ( ! $order ) {
				continue;
			}
			$tracking = $order->get_meta( '_swisslabels_tracking' );
			$created  = 'created' === (string) $order->get_meta( '_swisslabels_status' ) && $kind === $order->get_meta( '_swisslabels_kind' );
			if ( $created || ( 'parcel' === $kind && is_array( $tracking ) && ! empty( $tracking['number'] ) ) ) {
				$existing[] = array(
					'orderId' => $id,
					'number'  => (string) $order->get_order_number(),
				);
			}
		}
		return $existing;
	}
}
