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
	 * Bulk actions the dialog script handles; without JavaScript they open the app like ACTION.
	 */
	const DIALOG_ACTIONS = array( 'swisslabels_parcel_labels', 'swisslabels_webstamps' );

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
		add_action( 'woocommerce_order_action_swisslabels_create_label', array( $this, 'handle_order_action' ) );
		add_action( 'woocommerce_order_action_swisslabels_create_webstamp', array( $this, 'handle_order_action' ) );
		add_action( 'woocommerce_order_action_swisslabels_open_order', array( $this, 'handle_order_action' ) );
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
	 * Adds "Create Swiss Post label", "Create WebStamp" and "Open in Swiss Shipping Labels" to the order actions dropdown.
	 *
	 * @param array $actions Order actions.
	 * @return array
	 */
	public function add_order_action( $actions ) {
		$actions['swisslabels_create_label']    = __( 'Create Swiss Post label', 'swiss-shipping-labels' );
		$actions['swisslabels_create_webstamp'] = __( 'Create WebStamp', 'swiss-shipping-labels' );
		$actions['swisslabels_open_order']      = __( 'Open in Swiss Shipping Labels', 'swiss-shipping-labels' );
		return $actions;
	}

	/**
	 * Opens the app for the order (the fallback when the dialog script did not take over). WooCommerce has already checked the order nonce and capability to edit orders.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public function handle_order_action( $order ) {
		$url = current_user_can( 'manage_woocommerce' ) ? $this->connector->open_app_url( array( $order->get_id() ) ) : '';
		$this->redirect( '' === $url ? add_query_arg( 'swisslabels_error', '1', (string) wp_get_referer() ) : $url );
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
	 * Adds the bulk actions: two open the dialog (script), one opens the app.
	 *
	 * @param array $actions Bulk actions.
	 * @return array
	 */
	public function add_bulk_action( $actions ) {
		$actions['swisslabels_parcel_labels'] = __( 'Create Swiss Post parcel labels', 'swiss-shipping-labels' );
		$actions['swisslabels_webstamps']     = __( 'Create WebStamps', 'swiss-shipping-labels' );
		$actions[ self::ACTION ]              = __( 'Open in Swiss Shipping Labels', 'swiss-shipping-labels' );
		return $actions;
	}

	/**
	 * Sends the merchant to the app with the selected orders. WordPress has already checked the bulk nonce.
	 * The two dialog actions are normally handled by the script; this is their fallback without JavaScript.
	 *
	 * @param string $redirect Redirect URL.
	 * @param string $action   Chosen bulk action.
	 * @param array  $ids      Selected order ids.
	 * @return string The app URL, or the list URL with an error flag.
	 */
	public function handle_bulk_action( $redirect, $action, $ids ) {
		if ( self::ACTION !== $action && ! in_array( $action, self::DIALOG_ACTIONS, true ) ) {
			return $redirect;
		}
		$url = current_user_can( 'manage_woocommerce' ) ? $this->connector->open_app_url( array_filter( array_map( 'absint', $ids ) ) ) : '';
		return '' === $url ? add_query_arg( 'swisslabels_error', '1', $redirect ) : $url;
	}

	/**
	 * Shows the last error after a failed bulk action.
	 *
	 * @return void
	 */
	public function bulk_notice() {
		if ( ! isset( $_GET['swisslabels_error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
			return;
		}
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
	 * Prints the tracking box.
	 *
	 * @param WP_Post|WC_Order $post_or_order Legacy post or order object.
	 * @return void
	 */
	public function render_box( $post_or_order ) {
		$order    = ( $post_or_order instanceof WP_Post ) ? wc_get_order( $post_or_order->ID ) : $post_or_order;
		$tracking = $order->get_meta( '_swisslabels_tracking' );
		if ( is_array( $tracking ) && ! empty( $tracking['number'] ) ) {
			echo '<div class="swisslabels-box"><p>' . esc_html( $tracking['number'] ) . '</p>';
			$menu = self::label_menu_url( $tracking );
			if ( '' !== $menu ) {
				echo '<p><a class="button swisslabels-box-link" href="' . esc_url( $menu ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open label (print, download)', 'swiss-shipping-labels' ) . '</a></p>';
			}
			if ( ! empty( $tracking['url'] ) ) {
				echo '<p><a class="swisslabels-box-link" href="' . esc_url( $tracking['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Track parcel', 'swiss-shipping-labels' ) . '</a></p>';
			}
		} else {
			echo '<div class="swisslabels-box"><p>' . esc_html__( 'No tracking number yet.', 'swiss-shipping-labels' ) . '</p>';
		}
		$link = wp_nonce_url( admin_url( 'admin-post.php?action=swisslabels_open_app&order=' . absint( $order->get_id() ) ), 'swisslabels_open_app' );
		echo '<p><a class="swisslabels-box-link" href="' . esc_url( $link ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open this order in Swiss Shipping Labels', 'swiss-shipping-labels' ) . '</a></p></div>';
	}
}
