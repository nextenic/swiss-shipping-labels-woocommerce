<?php
/**
 * The windows that create labels and fulfill orders on the order screens, and their admin-ajax endpoints.
 *
 * @package Swiss_Shipping_Labels
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads assets/dialog.js on the order screens. The script talks to the admin-ajax actions below (nonce and
 * manage_woocommerce); this class makes the signed calls to the service on the server.
 */
class Swisslabels_Labels_Dialog {

	const NONCE      = 'swisslabels_dialog';
	const HANDLE     = 'swisslabels-dialog';
	const SCREENS    = array( 'woocommerce_page_wc-orders', 'edit-shop_order', 'shop_order' );
	const MAX_ORDERS = 100;
	// Languages of the label page, which the print and share buttons open.
	const LABEL_PAGE_LANGUAGES = array( 'de', 'en', 'fr', 'it' );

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
		add_action( 'wp_ajax_swisslabels_orders', array( $this, 'ajax_orders' ) );
		add_action( 'wp_ajax_swisslabels_order_labels', array( $this, 'ajax_labels' ) );
		add_action( 'wp_ajax_swisslabels_create_labels', array( $this, 'ajax_create' ) );
		add_action( 'wp_ajax_swisslabels_fulfill_orders', array( $this, 'ajax_fulfill' ) );
	}

	/**
	 * Loads the scripts of the windows (wp.element, no build step).
	 *
	 * @return void
	 */
	public function enqueue() {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, self::SCREENS, true ) || ! current_user_can( Swisslabels_Admin_Page::CAP ) ) {
			return;
		}
		$needs = array( 'wp-element', 'wp-api-fetch', 'wp-i18n' );
		wp_enqueue_script( self::HANDLE . '-ui', Swisslabels_Assets::url( 'dialog-ui.js' ), $needs, Swisslabels_Assets::VERSION, true );
		wp_enqueue_script( self::HANDLE . '-customs', Swisslabels_Assets::url( 'dialog-customs.js' ), $needs, Swisslabels_Assets::VERSION, true );
		wp_enqueue_script( self::HANDLE, Swisslabels_Assets::url( 'dialog.js' ), array_merge( $needs, array( self::HANDLE . '-ui', self::HANDLE . '-customs' ) ), Swisslabels_Assets::VERSION, true );
		foreach ( array( '-ui', '-customs', '' ) as $part ) {
			wp_set_script_translations( self::HANDLE . $part, 'swiss-shipping-labels' );
		}
		$language = substr( determine_locale(), 0, 2 );
		$config   = array(
			'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
			'nonce'     => wp_create_nonce( self::NONCE ),
			'icon'      => Swisslabels_Assets::url( 'icon-64.png' ),
			// A raw URL for window.open: wp_nonce_url() escapes &, which turned _wpnonce into amp;_wpnonce ("link expired").
			'appUrl'    => admin_url( 'admin-post.php?action=swisslabels_open_app&_wpnonce=' . wp_create_nonce( 'swisslabels_open_app' ) ),
			'pageUrl'   => admin_url( 'admin.php?page=' . Swisslabels_Admin_Page::SLUG ),
			'maxOrders' => self::MAX_ORDERS,
			'lang'      => in_array( $language, self::LABEL_PAGE_LANGUAGES, true ) ? $language : 'en',
		);
		wp_add_inline_script( self::HANDLE, 'window.swisslabelsDialogConfig = ' . wp_json_encode( $config ) . ';', 'before' );
	}

	/**
	 * Admin-ajax: services, products and defaults of the shop.
	 *
	 * @return void
	 */
	public function ajax_options() {
		$this->guard();
		$this->answer( $this->connector->signed_request( 'GET', '/api/woo/shipping-options' ) );
	}

	/**
	 * Admin-ajax: the selected orders with recipient, contents and labels.
	 *
	 * @return void
	 */
	public function ajax_orders() {
		$this->guard();
		$this->answer( $this->connector->signed_request( 'POST', '/api/woo/orders', array( 'orderIds' => $this->order_ids() ) ) );
	}

	/**
	 * Admin-ajax: only the labels of the orders, asked again while new ones are being created.
	 *
	 * @return void
	 */
	public function ajax_labels() {
		$this->guard();
		$this->answer( $this->connector->signed_request( 'POST', '/api/woo/orders/labels', array( 'orderIds' => $this->order_ids() ) ) );
	}

	/**
	 * Admin-ajax: queues the labels. The service decides what is allowed.
	 *
	 * @return void
	 */
	public function ajax_create() {
		$this->guard();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- the nonce is checked in guard().
		$kind = ( isset( $_POST['kind'] ) && 'letter' === $_POST['kind'] ) ? 'letter' : 'parcel';
		$body = array(
			'orderIds' => $this->order_ids(),
			'kind'     => $kind,
			'fulfill'  => isset( $_POST['fulfill'] ) && '1' === $_POST['fulfill'],
		);
		foreach ( 'letter' === $kind ? array( 'product' ) : array( 'service', 'internationalService', 'notification' ) as $field ) {
			if ( isset( $_POST[ $field ] ) && '' !== $_POST[ $field ] ) {
				$body[ $field ] = sanitize_text_field( wp_unslash( $_POST[ $field ] ) );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$declarations = array_map( array( $this, 'declaration' ), array_filter( $this->by_order( 'declarations' ), 'is_array' ) );
		if ( 'parcel' === $kind && $declarations ) {
			$body['declarations'] = (object) $declarations;
		}
		$this->answer( $this->connector->signed_request( 'POST', '/api/woo/labels', $body ) );
	}

	/**
	 * Admin-ajax: completes the orders with the chosen labels.
	 *
	 * @return void
	 */
	public function ajax_fulfill() {
		$this->guard();
		$labels = array_map( 'sanitize_text_field', array_filter( $this->by_order( 'labels' ), 'is_string' ) );
		$this->answer(
			$this->connector->signed_request(
				'POST',
				'/api/woo/fulfill',
				array(
					'orderIds' => $this->order_ids(),
					'labels'   => (object) $labels,
				)
			)
		);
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
	 * Ends the request with the service's answer, or with its refusal.
	 *
	 * @param array|null $data Answer of the service, null when it refused.
	 * @return void
	 */
	private function answer( $data ) {
		if ( null === $data ) {
			$this->fail();
		}
		wp_send_json_success( $data );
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
	 * A JSON field with one entry per order, only for the selected orders. The caller cleans the entries.
	 *
	 * @param string $field Field name.
	 * @return array<int,mixed> By order id.
	 */
	private function by_order( $field ) {
		$raw = isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ? json_decode( wp_unslash( $_POST[ $field ] ), true ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the nonce is checked in guard(); the callers sanitize every value.
		return is_array( $raw ) ? array_intersect_key( $raw, array_flip( $this->order_ids() ) ) : array();
	}

	/**
	 * A customs declaration with only the known fields, each cleaned.
	 *
	 * @param array $raw Declaration from the browser.
	 * @return array
	 */
	private function declaration( array $raw ) {
		$text  = array( 'reason', 'currency', 'iossNumber', 'ukVatNumber', 'eoriNumber' );
		$clean = $this->texts( $raw, $text );
		$items = isset( $raw['items'] ) && is_array( $raw['items'] ) ? $raw['items'] : array();

		$clean['items'] = array();
		foreach ( array_filter( $items, 'is_array' ) as $item ) {
			$row = $this->texts( $item, array( 'description', 'hsCode', 'originCountry', 'sku' ) );
			foreach ( array( 'quantity', 'unitValue', 'weight' ) as $key ) {
				$row[ $key ] = isset( $item[ $key ] ) && is_numeric( $item[ $key ] ) ? $item[ $key ] + 0 : 0;
			}
			$clean['items'][] = $row;
		}
		return $clean;
	}

	/**
	 * Text fields of an array, cleaned; a missing one is ''.
	 *
	 * @param array    $raw  Values.
	 * @param string[] $keys Field names.
	 * @return array<string,string>
	 */
	private function texts( array $raw, array $keys ) {
		$clean = array();
		foreach ( $keys as $key ) {
			$clean[ $key ] = isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ? sanitize_text_field( (string) $raw[ $key ] ) : '';
		}
		return $clean;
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
}
