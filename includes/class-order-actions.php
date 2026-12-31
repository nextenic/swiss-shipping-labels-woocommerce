<?php
/**
 * Bulk actions, status column and tracking box on the order screens.
 *
 * @package Swiss_Shipping_Labels
 */

defined( 'ABSPATH' ) || exit;

/**
 * Order screens, both HPOS and legacy.
 */
class Swisslabels_Order_Actions {

	const ACTION = 'swisslabels_create_labels';

	/**
	 * Bulk and order action that creates labels in a window; without JavaScript it opens the app like ACTION.
	 */
	const CREATE_ACTION = 'swisslabels_create_label';

	/**
	 * Bulk and order action that completes orders with the tracking number of their label.
	 */
	const FULFILL_ACTION = 'swisslabels_fulfill';

	/**
	 * Orders per fulfill call, the service's limit.
	 */
	const MAX_FULFILL = 50;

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
	 * Registers the hooks for the HPOS and the legacy orders list.
	 *
	 * @return void
	 */
	public function register() {
		foreach ( array( 'woocommerce_page_wc-orders', 'edit-shop_order' ) as $screen ) {
			add_filter( 'bulk_actions-' . $screen, array( $this, 'add_bulk_action' ) );
			add_filter( 'handle_bulk_actions-' . $screen, array( $this, 'handle_bulk_action' ), 10, 3 );
		}
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( $this, 'add_column' ) );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this, 'render_column_hpos' ), 10, 2 );
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_column' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_column_legacy' ), 10, 2 );
		add_filter( 'woocommerce_order_actions', array( $this, 'add_order_action' ) );
		add_action( 'woocommerce_order_action_' . self::CREATE_ACTION, array( $this, 'handle_order_action' ) );
		add_action( 'woocommerce_order_action_swisslabels_open_order', array( $this, 'handle_order_action' ) );
		add_action( 'woocommerce_order_action_' . self::FULFILL_ACTION, array( $this, 'handle_fulfill_order_action' ) );
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
		add_action( 'admin_notices', array( $this, 'bulk_notice' ) );
	}

	/**
	 * Adds the Swiss Post column to the orders list.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public function add_column( $columns ) {
		$columns['swisslabels_tracking'] = __( 'Swiss Post', 'swiss-shipping-labels' );
		return $columns;
	}

	/**
	 * Cell on the HPOS list.
	 *
	 * @param string   $column Column id.
	 * @param WC_Order $order  Order.
	 * @return void
	 */
	public function render_column_hpos( $column, $order ) {
		if ( 'swisslabels_tracking' === $column ) {
			$this->render_cell( $order );
		}
	}

	/**
	 * Cell on the legacy list.
	 *
	 * @param string $column  Column id.
	 * @param int    $post_id Order id.
	 * @return void
	 */
	public function render_column_legacy( $column, $post_id ) {
		if ( 'swisslabels_tracking' === $column ) {
			$this->render_cell( wc_get_order( $post_id ) );
		}
	}

	/**
	 * Prints the status badge and tracking link, or a dash.
	 * Queued and Failed come from the status the service wrote; a failed order carries its reason in the title and for screen readers.
	 *
	 * @param WC_Order|false $order Order.
	 * @return void
	 */
	private function render_cell( $order ) {
		$tracking = $order ? $order->get_meta( '_swisslabels_tracking' ) : '';
		$number   = ( is_array( $tracking ) && ! empty( $tracking['number'] ) ) ? $tracking['number'] : '';
		$status   = $order ? (string) $order->get_meta( '_swisslabels_status' ) : '';
		if ( ! in_array( $status, array( 'queued', 'failed', 'created' ), true ) ) {
			$status = '' === $number ? '' : 'created';
		}
		if ( '' === $status ) {
			echo '<span aria-hidden="true">&ndash;</span><span class="screen-reader-text">' . esc_html__( 'No Swiss Post label yet', 'swiss-shipping-labels' ) . '</span>';
			return;
		}
		$labels = array(
			'queued'  => __( 'Queued', 'swiss-shipping-labels' ),
			'failed'  => __( 'Failed', 'swiss-shipping-labels' ),
			'created' => __( 'Label created', 'swiss-shipping-labels' ),
		);
		$reason = 'failed' === $status ? (string) $order->get_meta( '_swisslabels_status_reason' ) : '';
		echo '<span class="swisslabels-cell"><span class="swisslabels-badge swisslabels-badge--' . esc_attr( $status ) . '"' . ( '' === $reason ? '' : ' title="' . esc_attr( $reason ) . '"' ) . '>'
			. esc_html( $labels[ $status ] ) . '</span>';
		if ( '' !== $reason ) {
			echo '<span class="screen-reader-text">' . esc_html( $reason ) . '</span>';
		}
		if ( 'created' === $status && '' !== $number ) {
			$this->render_tracking( $tracking );
		}
		$menu = 'created' === $status ? self::label_menu_url( $tracking ) : '';
		if ( '' !== $menu ) {
			echo '<a class="swisslabels-open-label" href="' . esc_url( $menu ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open label', 'swiss-shipping-labels' ) . '</a>';
		}
		echo '</span>';
	}

	/**
	 * The label page with its menu (print, download, copy, share) for the newest
	 * label, from the `labelUrl` the service saves in the tracking meta.
	 * Labels made before the service saved it have none.
	 *
	 * @param mixed $tracking Tracking meta.
	 * @return string URL, or '' when there is no label page.
	 */
	public static function label_menu_url( $tracking ) {
		$url = ( is_array( $tracking ) && isset( $tracking['labelUrl'] ) && is_string( $tracking['labelUrl'] ) ) ? $tracking['labelUrl'] : '';
		if ( 0 !== strpos( $url, 'https://' ) || false === strpos( $url, '/label?token=' ) ) {
			return '';
		}
		return $url . '&menu=1';
	}

	/**
	 * Prints the tracking number, as a link when there is a URL.
	 *
	 * @param array $tracking Tracking meta with a number and maybe a url.
	 * @return void
	 */
	private function render_tracking( array $tracking ) {
		if ( empty( $tracking['url'] ) ) {
			echo '<span class="swisslabels-track-number">' . esc_html( $tracking['number'] ) . '</span>';
			return;
		}
		/* translators: %s: tracking number */
		$label = sprintf( __( 'Track parcel %s (opens in a new tab)', 'swiss-shipping-labels' ), $tracking['number'] );
		echo '<a class="swisslabels-track" href="' . esc_url( $tracking['url'] ) . '" target="_blank" rel="noopener noreferrer" aria-label="' . esc_attr( $label ) . '">' . esc_html( $tracking['number'] ) . '</a>';
	}

	/**
	 * Adds "Create Swiss Post label", "Fulfill with Swiss Post tracking" and "Open in Swiss Shipping Labels" to the order actions dropdown.
	 *
	 * @param array $actions Order actions.
	 * @return array
	 */
	public function add_order_action( $actions ) {
		$actions[ self::CREATE_ACTION ]    = __( 'Create Swiss Post label', 'swiss-shipping-labels' );
		$actions[ self::FULFILL_ACTION ]   = __( 'Fulfill with Swiss Post tracking', 'swiss-shipping-labels' );
		$actions['swisslabels_open_order'] = __( 'Open in Swiss Shipping Labels', 'swiss-shipping-labels' );
		return $actions;
	}

	/**
	 * Fulfills this order with the tracking number of its label, then returns to the order with the result.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public function handle_fulfill_order_action( $order ) {
		// The order form posts to its own address, so there is no referer: go back to the order itself.
		$this->redirect( $this->fulfill( array( $order->get_id() ), $order->get_edit_order_url() ) );
	}

	/**
	 * Asks the service to fulfill the orders with their labels' tracking numbers.
	 *
	 * @param int[]  $ids      Order ids.
	 * @param string $redirect Page to return to.
	 * @return string $redirect with the result (fulfilled and skipped counts), or with the error flag.
	 */
	private function fulfill( array $ids, $redirect ) {
		$ids  = array_slice( array_values( array_filter( array_map( 'absint', $ids ) ) ), 0, self::MAX_FULFILL );
		$data = ( current_user_can( 'manage_woocommerce' ) && $ids ) ? $this->connector->signed_post( '/api/woo/fulfill', array( 'orderIds' => $ids ) ) : null;
		if ( ! is_array( $data ) || ! isset( $data['fulfilled'], $data['skipped'] ) || ! is_array( $data['fulfilled'] ) || ! is_array( $data['skipped'] ) ) {
			return add_query_arg( 'swisslabels_fulfill_error', '1', $redirect );
		}
		$redirect = add_query_arg( 'swisslabels_fulfilled', count( $data['fulfilled'] ), $redirect );
		return add_query_arg( 'swisslabels_skipped', count( $data['skipped'] ), $redirect );
	}

	/**
	 * Opens the app for the order (the fallback when the dialog script did not take over). WooCommerce has already checked the order nonce and capability to edit orders.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public function handle_order_action( $order ) {
		$url = current_user_can( 'manage_woocommerce' ) ? $this->connector->open_app_url( array( $order->get_id() ), true ) : '';
		$this->redirect( '' === $url ? add_query_arg( 'swisslabels_error', '1', $order->get_edit_order_url() ) : $url );
	}

	/**
	 * Redirects and stops.
	 *
	 * @param string $url Target.
	 * @return void
	 */
	protected function redirect( $url ) {
		// @codeCoverageIgnoreStart
		wp_safe_redirect( $url );
		exit;
	} // @codeCoverageIgnoreEnd

	/**
	 * Adds the bulk actions: create and fulfill open a window (script), the last one opens the app.
	 *
	 * @param array $actions Bulk actions.
	 * @return array
	 */
	public function add_bulk_action( $actions ) {
		$actions[ self::CREATE_ACTION ]  = __( 'Create Swiss Post labels', 'swiss-shipping-labels' );
		$actions[ self::FULFILL_ACTION ] = __( 'Fulfill with Swiss Post tracking', 'swiss-shipping-labels' );
		$actions[ self::ACTION ]         = __( 'Open in Swiss Shipping Labels', 'swiss-shipping-labels' );
		return $actions;
	}

	/**
	 * Sends the merchant to the app with the selected orders. WordPress has already checked the bulk nonce.
	 * Create and fulfill are normally handled by the script; this is their fallback without JavaScript.
	 *
	 * @param string $redirect Redirect URL.
	 * @param string $action   Chosen bulk action.
	 * @param array  $ids      Selected order ids.
	 * @return string The app URL, or the list URL with an error flag.
	 */
	public function handle_bulk_action( $redirect, $action, $ids ) {
		if ( self::FULFILL_ACTION === $action ) {
			return $this->fulfill( $ids, $redirect );
		}
		if ( ! in_array( $action, array( self::ACTION, self::CREATE_ACTION ), true ) ) {
			return $redirect;
		}
		$url = current_user_can( 'manage_woocommerce' ) ? $this->connector->open_app_url( array_filter( array_map( 'absint', $ids ) ) ) : '';
		return '' === $url ? add_query_arg( 'swisslabels_error', '1', $redirect ) : $url;
	}

	/**
	 * Shows the last error after a failed bulk action, to users who can use the plugin.
	 *
	 * @return void
	 */
	public function bulk_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only, counts are cast to int.
		if ( isset( $_GET['swisslabels_fulfilled'], $_GET['swisslabels_skipped'] ) ) {
			$done    = absint( $_GET['swisslabels_fulfilled'] );
			$skipped = absint( $_GET['swisslabels_skipped'] );
			/* translators: %d: number of orders */
			$text = sprintf( _n( '%d order fulfilled with Swiss Post tracking.', '%d orders fulfilled with Swiss Post tracking.', $done, 'swiss-shipping-labels' ), $done );
			if ( $skipped > 0 ) {
				/* translators: %d: number of orders */
				$text .= ' ' . sprintf( _n( '%d order skipped: it has no Swiss Post label yet or could not be updated.', '%d orders skipped: they have no Swiss Post label yet or could not be updated.', $skipped, 'swiss-shipping-labels' ), $skipped );
			}
			echo '<div class="notice notice-' . ( $skipped > 0 ? 'warning' : 'success' ) . ' is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
		}
		if ( isset( $_GET['swisslabels_fulfill_error'] ) ) {
			$text = __( 'The orders could not be fulfilled.', 'swiss-shipping-labels' ) . ' ' . $this->connector->last_error();
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( trim( $text ) ) . '</p></div>';
		}
		if ( ! isset( $_GET['swisslabels_error'] ) ) {
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$text = __( 'Swiss Shipping Labels could not be opened.', 'swiss-shipping-labels' ) . ' ' . $this->connector->last_error();
		echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( trim( $text ) ) . '</p></div>';
	}

	/**
	 * Adds the tracking box to both order screens.
	 *
	 * @return void
	 */
	public function add_meta_box() {
		add_meta_box(
			'swisslabels_tracking',
			__( 'Swiss Post tracking', 'swiss-shipping-labels' ),
			array( $this, 'render_box' ),
			array( 'shop_order', 'woocommerce_page_wc-orders' ),
			'side'
		);
	}

	/**
	 * Prints the tracking box. "Create label" opens the window of the script; it is hidden without JavaScript.
	 *
	 * @param WP_Post|WC_Order $post_or_order Legacy post or order object.
	 * @return void
	 */
	public function render_box( $post_or_order ) {
		$order    = ( $post_or_order instanceof WP_Post ) ? wc_get_order( $post_or_order->ID ) : $post_or_order;
		$tracking = $order->get_meta( '_swisslabels_tracking' );
		// "Open label" is the main button of a box that has one, else "Create label".
		$has_label = false;
		if ( is_array( $tracking ) && ! empty( $tracking['number'] ) ) {
			echo '<div class="swisslabels-box"><p>' . esc_html( $tracking['number'] ) . '</p>';
			$menu = self::label_menu_url( $tracking );
			if ( '' !== $menu ) {
				$has_label = true;
				echo '<p><a class="swisslabels-box-link swisslabels-box-link--primary" href="' . esc_url( $menu ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open label (print, download)', 'swiss-shipping-labels' ) . '</a></p>';
			}
			if ( ! empty( $tracking['url'] ) ) {
				echo '<p><a class="swisslabels-box-link" href="' . esc_url( $tracking['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Track parcel', 'swiss-shipping-labels' ) . '</a></p>';
			}
		} else {
			echo '<div class="swisslabels-box"><p>' . esc_html__( 'No tracking number yet.', 'swiss-shipping-labels' ) . '</p>';
		}
		if ( current_user_can( 'manage_woocommerce' ) ) {
			echo '<p class="hide-if-no-js"><button type="button" class="swisslabels-box-link' . ( $has_label ? '' : ' swisslabels-box-link--primary' ) . '" data-swisslabels-order="' . absint( $order->get_id() ) . '">' . esc_html__( 'Create label', 'swiss-shipping-labels' ) . '</button></p>';
		}
		$link = wp_nonce_url( admin_url( 'admin-post.php?action=swisslabels_open_app&order=' . absint( $order->get_id() ) ), 'swisslabels_open_app' );
		echo '<p><a class="swisslabels-box-link" href="' . esc_url( $link ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open this order in Swiss Shipping Labels', 'swiss-shipping-labels' ) . '</a></p></div>';
	}
}
