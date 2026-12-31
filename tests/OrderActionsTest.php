<?php
/**
 * Tests for Swisslabels_Order_Actions.
 *
 * @package Swiss_Shipping_Labels
 */

use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/includes/class-order-actions.php';

/**
 * Bulk action and tracking box.
 */
class OrderActionsTest extends Swisslabels_WP_Test_Case {

	/**
	 * Class under test.
	 *
	 * @var Swisslabels_Order_Actions
	 */
	private $actions;

	/**
	 * Creates the object.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->actions = new Swisslabels_Order_Actions( new Swisslabels_Connector() );
		$_GET          = array();
	}

	/**
	 * Hooks exist for both order screens.
	 *
	 * @return void
	 */
	public function test_register_both_screens() {
		$this->actions->register();
		foreach ( array( 'woocommerce_page_wc-orders', 'edit-shop_order' ) as $screen ) {
			$this->assertNotFalse( has_filter( 'bulk_actions-' . $screen, array( $this->actions, 'add_bulk_action' ) ) );
			$this->assertNotFalse( has_filter( 'handle_bulk_actions-' . $screen, array( $this->actions, 'handle_bulk_action' ) ) );
		}
		$this->assertNotFalse( has_filter( 'manage_woocommerce_page_wc-orders_columns', array( $this->actions, 'add_column' ) ) );
		$this->assertNotFalse( has_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this->actions, 'render_column_hpos' ) ) );
		$this->assertNotFalse( has_filter( 'manage_edit-shop_order_columns', array( $this->actions, 'add_column' ) ) );
		$this->assertNotFalse( has_action( 'manage_shop_order_posts_custom_column', array( $this->actions, 'render_column_legacy' ) ) );
		$this->assertNotFalse( has_filter( 'woocommerce_order_actions', array( $this->actions, 'add_order_action' ) ) );
		$this->assertNotFalse( has_action( 'woocommerce_order_action_swisslabels_fulfill', array( $this->actions, 'handle_fulfill_order_action' ) ) );
		$this->assertNotFalse( has_action( 'woocommerce_order_action_swisslabels_create_label', array( $this->actions, 'handle_order_action' ) ) );
		$this->assertNotFalse( has_action( 'woocommerce_order_action_swisslabels_open_order', array( $this->actions, 'handle_order_action' ) ) );
		$this->assertNotFalse( has_action( 'add_meta_boxes', array( $this->actions, 'add_meta_box' ) ) );
		$this->assertNotFalse( has_action( 'admin_notices', array( $this->actions, 'bulk_notice' ) ) );
	}

	/**
	 * The bulk action is added.
	 *
	 * @return void
	 */
	public function test_add_bulk_action() {
		$this->assertSame(
			array(
				'trash'                     => 'Move to Trash',
				'swisslabels_create_label'  => 'Create Swiss Post labels',
				'swisslabels_fulfill'       => 'Fulfill with Swiss Post tracking',
				'swisslabels_create_labels' => 'Open in Swiss Shipping Labels',
			),
			$this->actions->add_bulk_action( array( 'trash' => 'Move to Trash' ) )
		);
	}

	/**
	 * Other actions pass through unchanged.
	 *
	 * @return void
	 */
	public function test_bulk_other_action_untouched() {
		$this->assertSame( 'https://x/list', $this->actions->handle_bulk_action( 'https://x/list', 'trash', array( 1 ) ) );
		$this->assertSame( array(), $this->requests );
	}

	/**
	 * Selected orders go to the app.
	 *
	 * @return void
	 */
	public function test_bulk_opens_app_with_orders() {
		$this->connect();
		$this->respond( 200, array( 'code' => 'c1' ) );
		$this->assertSame(
			'https://woo.app.swiss-shipping-labels.ch/?woo_code=c1&orders=3,9',
			$this->actions->handle_bulk_action( 'https://x/list', 'swisslabels_create_labels', array( '3', 9, 0 ) )
		);
	}

	/**
	 * A failure or a missing capability returns to the list with an error flag.
	 *
	 * @return void
	 */
	public function test_bulk_failure_and_capability() {
		$this->assertSame( 'https://x/list?swisslabels_error=1', $this->actions->handle_bulk_action( 'https://x/list', 'swisslabels_create_labels', array( 1 ) ) );
		$this->connect();
		$this->can = false;
		$this->assertSame( 'https://x/list?swisslabels_error=1', $this->actions->handle_bulk_action( 'https://x/list', 'swisslabels_create_labels', array( 1 ) ) );
		$this->assertSame( array(), $this->requests );
	}

	/**
	 * Bulk fulfill sends the selected orders (at most 50) and returns to the list with the counts.
	 *
	 * @return void
	 */
	public function test_bulk_fulfill_sends_orders_and_returns_counts() {
		$this->connect();
		$this->respond(
			200,
			array(
				'fulfilled' => array( 'woo-order:3', 'woo-order:9' ),
				'skipped'   => array(
					array(
						'orderId' => 'woo-order:4',
						'reason'  => 'no_label',
					),
				),
			)
		);
		$ids = array_merge( array( '3', 9, 0, 4 ), range( 100, 160 ) );
		$this->assertSame( 'https://x/list?swisslabels_fulfilled=2&swisslabels_skipped=1', $this->actions->handle_bulk_action( 'https://x/list', 'swisslabels_fulfill', $ids ) );
		$this->assertCount( 1, $this->requests );
		$this->assertStringEndsWith( '/api/woo/fulfill', $this->requests[0]['url'] );
		$sent = json_decode( $this->requests[0]['args']['body'], true )['orderIds'];
		$this->assertSame( array( 3, 9, 4 ), array_slice( $sent, 0, 3 ) );
		$this->assertCount( 50, $sent );
	}

	/**
	 * A failed call, a bad answer or a missing capability return with the error flag.
	 *
	 * @return void
	 */
	public function test_bulk_fulfill_errors() {
		$this->connect();
		$this->respond( 500, array( 'error' => 'down' ) );
		$this->assertSame( 'https://x/list?swisslabels_fulfill_error=1', $this->actions->handle_bulk_action( 'https://x/list', 'swisslabels_fulfill', array( 1 ) ) );
		$this->respond( 200, array( 'fulfilled' => 2 ) );
		$this->assertSame( 'https://x/list?swisslabels_fulfill_error=1', $this->actions->handle_bulk_action( 'https://x/list', 'swisslabels_fulfill', array( 1 ) ) );
		$this->can = false;
		$this->assertSame( 'https://x/list?swisslabels_fulfill_error=1', $this->actions->handle_bulk_action( 'https://x/list', 'swisslabels_fulfill', array( 1 ) ) );
		$this->assertCount( 2, $this->requests );
	}

	/**
	 * The fulfill notice shows the counts, as success or as a warning when orders were skipped, and the error.
	 *
	 * @return void
	 */
	public function test_fulfill_notices() {
		$_GET = array(
			'swisslabels_fulfilled' => '2',
			'swisslabels_skipped'   => '0',
		);
		$html = $this->capture( array( $this->actions, 'bulk_notice' ) );
		$this->assertStringContainsString( 'notice-success', $html );
		$this->assertStringContainsString( '2 orders fulfilled with Swiss Post tracking.', $html );
		$_GET = array(
			'swisslabels_fulfilled' => '1',
			'swisslabels_skipped'   => '3<script>',
		);
		$html = $this->capture( array( $this->actions, 'bulk_notice' ) );
		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( '1 order fulfilled with Swiss Post tracking. 3 orders skipped', $html );
		$this->assertStringNotContainsString( '<script>', $html );
		$_GET = array( 'swisslabels_fulfill_error' => '1' );
		$this->options[ Swisslabels_Connector::OPT_ERROR ] = 'The store is not connected.';
		$html = $this->capture( array( $this->actions, 'bulk_notice' ) );
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'The orders could not be fulfilled. The store is not connected.', $html );
	}

	/**
	 * The error notice shows only after a failed bulk action.
	 *
	 * @return void
	 */
	public function test_bulk_notice() {
		$this->assertSame( '', $this->capture( array( $this->actions, 'bulk_notice' ) ) );
		$_GET['swisslabels_error']                         = '1';
		$this->options[ Swisslabels_Connector::OPT_ERROR ] = 'The store is not connected.';
		$html = $this->capture( array( $this->actions, 'bulk_notice' ) );
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'could not be opened. The store is not connected.', $html );
		$this->can = false;
		$this->assertSame( '', $this->capture( array( $this->actions, 'bulk_notice' ) ), 'an editor does not see it' );
	}

	/**
	 * The box is added to the legacy and the HPOS screen.
	 *
	 * @return void
	 */
	public function test_add_meta_box() {
		Functions\expect( 'add_meta_box' )->once()->with( 'swisslabels_tracking', 'Swiss Post tracking', array( $this->actions, 'render_box' ), array( 'shop_order', 'woocommerce_page_wc-orders' ), 'side' );
		$this->actions->add_meta_box();
	}

	/**
	 * Builds an order double.
	 *
	 * @param mixed  $tracking Value of _swisslabels_tracking.
	 * @param string $status   Value of _swisslabels_status.
	 * @param string $reason   Value of _swisslabels_status_reason.
	 * @return \Mockery\MockInterface
	 */
	private function order( $tracking, $status = '', $reason = '' ) {
		$order = Mockery::mock();
		$order->shouldReceive( 'get_meta' )->with( '_swisslabels_tracking' )->andReturn( $tracking );
		$order->shouldReceive( 'get_meta' )->with( '_swisslabels_status' )->andReturn( $status );
		$order->shouldReceive( 'get_meta' )->with( '_swisslabels_status_reason' )->andReturn( $reason );
		$order->shouldReceive( 'get_id' )->andReturn( 55 );
		$order->shouldReceive( 'get_edit_order_url' )->andReturn( 'https://shop.example.ch/wp-admin/admin.php?page=wc-orders&action=edit&id=55' );
		return $order;
	}

	/**
	 * Tracking number, link and the open-in-app link are shown.
	 *
	 * @return void
	 */
	public function test_render_box_with_tracking() {
		$html = $this->capture(
			fn() => $this->actions->render_box(
				$this->order(
					array(
						'number' => '99.60.123',
						'url'    => 'https://www.post.ch/track?id=1',
					)
				)
			)
		);
		$this->assertStringContainsString( '<p>99.60.123</p>', $html );
		$this->assertStringContainsString( 'href="https://www.post.ch/track?id=1"', $html );
		$this->assertStringContainsString( 'action=swisslabels_open_app', $html );
		$this->assertStringContainsString( 'order=55', $html );
		$this->assertStringContainsString( '_wpnonce=nonce123', $html );
	}

	/**
	 * A number without a URL shows no link.
	 *
	 * @return void
	 */
	public function test_render_box_number_only() {
		$html = $this->capture( fn() => $this->actions->render_box( $this->order( array( 'number' => '1' ) ) ) );
		$this->assertStringContainsString( '<p>1</p>', $html );
		$this->assertStringNotContainsString( 'Track parcel', $html );
	}

	/**
	 * The legacy screen passes a post; the order is loaded from it.
	 *
	 * @return void
	 */
	public function test_render_box_legacy_post_without_tracking() {
		$post     = new WP_Post();
		$post->ID = 55;
		Functions\expect( 'wc_get_order' )->once()->with( 55 )->andReturn( $this->order( '' ) );
		$html = $this->capture( fn() => $this->actions->render_box( $post ) );
		$this->assertStringContainsString( 'No tracking number yet.', $html );
		$this->assertStringContainsString( 'Open this order in Swiss Shipping Labels', $html );
	}

	/**
	 * Column header.
	 *
	 * @return void
	 */
	public function test_add_column() {
		$this->assertSame( array( 'swisslabels_tracking' => 'Swiss Post' ), $this->actions->add_column( array() ) );
	}

	/**
	 * Badge and linked tracking number on both screens.
	 *
	 * @return void
	 */
	public function test_cell_with_tracking_hpos_and_legacy() {
		$tracking = array(
			'number' => '99.60.123',
			'url'    => 'https://www.post.ch/track?id=1',
		);
		$html     = $this->capture( fn() => $this->actions->render_column_hpos( 'swisslabels_tracking', $this->order( $tracking ) ) );
		$this->assertStringContainsString( '<span class="swisslabels-badge swisslabels-badge--created">Label created</span>', $html );
		$this->assertStringContainsString( 'class="swisslabels-track" href="https://www.post.ch/track?id=1" target="_blank" rel="noopener noreferrer" aria-label="Track parcel 99.60.123 (opens in a new tab)">99.60.123</a>', $html );

		Functions\expect( 'wc_get_order' )->once()->with( 55 )->andReturn( $this->order( $tracking ) );
		$legacy = $this->capture( fn() => $this->actions->render_column_legacy( 'swisslabels_tracking', 55 ) );
		$this->assertSame( $html, $legacy );
	}

	/**
	 * A created label with a label page gets "Open label" in the list and the box,
	 * opening the label menu (&menu=1) in a new tab. Without one, or with an
	 * address that is not our https label page, there is no link.
	 *
	 * @return void
	 */
	public function test_open_label_menu_in_list_and_box() {
		$tracking = array(
			'number'   => '99.60.123',
			'url'      => 'https://www.post.ch/track?id=1',
			'labelUrl' => 'https://swiss-shipping-labels.ch/label?token=a.b.c',
		);
		$cell     = $this->capture( fn() => $this->actions->render_column_hpos( 'swisslabels_tracking', $this->order( $tracking, 'created' ) ) );
		$this->assertStringContainsString( '<a class="swisslabels-open-label" href="https://swiss-shipping-labels.ch/label?token=a.b.c&menu=1" target="_blank" rel="noopener noreferrer">Open label</a>', $cell );
		$box = $this->capture( fn() => $this->actions->render_box( $this->order( $tracking ) ) );
		// Brand button, not the WordPress "button" style.
		$this->assertStringContainsString( '<a class="swisslabels-box-link swisslabels-box-link--primary" href="https://swiss-shipping-labels.ch/label?token=a.b.c&menu=1" target="_blank" rel="noopener noreferrer">Open label (print, download)</a>', $box );
		$this->assertStringNotContainsString( 'class="button', $box );

		$queued = $this->capture( fn() => $this->actions->render_column_hpos( 'swisslabels_tracking', $this->order( $tracking, 'queued' ) ) );
		$this->assertStringNotContainsString( 'Open label', $queued );
		foreach ( array( '', 'http://swiss-shipping-labels.ch/label?token=x', 'https://evil.example/elsewhere', 'javascript:alert(1)' ) as $bad ) {
			$this->assertSame( '', Swisslabels_Order_Actions::label_menu_url( array( 'labelUrl' => $bad ) ), $bad );
		}
		$this->assertSame( '', Swisslabels_Order_Actions::label_menu_url( 'x' ) );
		$this->assertSame( '', Swisslabels_Order_Actions::label_menu_url( array( 'labelUrl' => 5 ) ) );
	}

	/**
	 * Number without URL is plain text.
	 *
	 * @return void
	 */
	public function test_cell_number_without_url() {
		$html = $this->capture( fn() => $this->actions->render_column_hpos( 'swisslabels_tracking', $this->order( array( 'number' => '7' ) ) ) );
		$this->assertStringContainsString( '<span class="swisslabels-track-number">7</span>', $html );
		$this->assertStringNotContainsString( '<a ', $html );
	}

	/**
	 * Dash with screen-reader text when there is no tracking or no order.
	 *
	 * @return void
	 */
	public function test_cell_dash() {
		$html = $this->capture( fn() => $this->actions->render_column_hpos( 'swisslabels_tracking', $this->order( '' ) ) );
		$this->assertSame( '<span aria-hidden="true">&ndash;</span><span class="screen-reader-text">No Swiss Post label yet</span>', $html );
		Functions\expect( 'wc_get_order' )->once()->andReturn( false );
		$this->assertSame( $html, $this->capture( fn() => $this->actions->render_column_legacy( 'swisslabels_tracking', 1 ) ) );
	}

	/**
	 * Other columns print nothing and do not load orders.
	 *
	 * @return void
	 */
	public function test_other_columns_ignored() {
		Functions\expect( 'wc_get_order' )->never();
		$this->assertSame( '', $this->capture( fn() => $this->actions->render_column_hpos( 'date', null ) ) );
		$this->assertSame( '', $this->capture( fn() => $this->actions->render_column_legacy( 'date', 1 ) ) );
	}

	/**
	 * Queued and failed orders show their status, and the reason of a failure is in the title and for screen readers.
	 *
	 * @return void
	 */
	public function test_cell_queued_and_failed() {
		$queued = $this->capture( fn() => $this->actions->render_column_hpos( 'swisslabels_tracking', $this->order( '', 'queued' ) ) );
		$this->assertStringContainsString( 'swisslabels-badge--queued">Queued</span>', $queued );
		$this->assertStringContainsString( '>Queued</span>', $queued );
		$this->assertStringNotContainsString( 'screen-reader-text', $queued );

		$failed = $this->capture( fn() => $this->actions->render_column_hpos( 'swisslabels_tracking', $this->order( '', 'failed', 'No subscription found.' ) ) );
		$this->assertStringContainsString( 'swisslabels-badge--failed" title="No subscription found."', $failed );
		$this->assertStringContainsString( '>Failed</span><span class="screen-reader-text">No subscription found.</span>', $failed );

		$no_reason = $this->capture( fn() => $this->actions->render_column_hpos( 'swisslabels_tracking', $this->order( '', 'failed' ) ) );
		$this->assertStringNotContainsString( 'title=', $no_reason );
		$this->assertStringNotContainsString( 'screen-reader-text', $no_reason );
	}

	/**
	 * A new queued or failed job wins over the tracking of an older label; a created status shows the tracking.
	 *
	 * @return void
	 */
	public function test_cell_status_wins_over_older_tracking() {
		$tracking = array(
			'number' => '99.1',
			'url'    => 'https://www.post.ch/t',
		);
		$queued   = $this->capture( fn() => $this->actions->render_column_hpos( 'swisslabels_tracking', $this->order( $tracking, 'queued' ) ) );
		$this->assertStringContainsString( 'Queued', $queued );
		$this->assertStringNotContainsString( '99.1', $queued );
		$created = $this->capture( fn() => $this->actions->render_column_hpos( 'swisslabels_tracking', $this->order( $tracking, 'created' ) ) );
		$this->assertStringContainsString( 'Label created', $created );
		$this->assertStringContainsString( '>99.1</a>', $created );
	}

	/**
	 * A created stamp has no tracking number: the badge shows alone.
	 *
	 * @return void
	 */
	public function test_cell_created_without_tracking() {
		$html = $this->capture( fn() => $this->actions->render_column_hpos( 'swisslabels_tracking', $this->order( '', 'created' ) ) );
		$this->assertStringContainsString( 'Label created', $html );
		$this->assertStringNotContainsString( 'swisslabels-track', $html );
	}

	/**
	 * The create action opens the app when the script did not take over.
	 *
	 * @return void
	 */
	public function test_create_bulk_action_falls_back_to_the_app() {
		$this->connect();
		$this->respond( 200, array( 'code' => 'c1' ) );
		$this->assertSame( 'https://woo.app.swiss-shipping-labels.ch/?woo_code=c1&orders=3', $this->actions->handle_bulk_action( 'https://x/list', 'swisslabels_create_label', array( 3 ) ) );
	}

	/**
	 * "Create label" is the main button of a box without a label page, a normal one next to "Open label", and only for users who can use it.
	 *
	 * @return void
	 */
	public function test_create_label_button_in_the_box() {
		$box = fn( $tracking ) => $this->capture( fn() => $this->actions->render_box( $this->order( $tracking ) ) );
		$this->assertStringContainsString( '<p class="hide-if-no-js"><button type="button" class="swisslabels-box-link swisslabels-box-link--primary" data-swisslabels-order="55">Create label</button></p>', $box( '' ) );
		$this->assertStringContainsString(
			'<button type="button" class="swisslabels-box-link" data-swisslabels-order="55">',
			$box(
				array(
					'number'   => '1',
					'labelUrl' => 'https://swiss-shipping-labels.ch/label?token=a',
				)
			)
		);
		$this->can = false;
		$this->assertStringNotContainsString( '<button', $box( '' ) );
	}

	/**
	 * Order action label.
	 *
	 * @return void
	 */
	public function test_add_order_action() {
		$this->assertSame(
			array(
				'swisslabels_create_label' => 'Create Swiss Post label',
				'swisslabels_fulfill'      => 'Fulfill with Swiss Post tracking',
				'swisslabels_open_order'   => 'Open in Swiss Shipping Labels',
			),
			$this->actions->add_order_action( array() )
		);
	}

	/**
	 * Order action redirects to the app, or back with an error.
	 *
	 * @return void
	 */
	public function test_handle_order_action() {
		$redirects = array();
		$actions   = Mockery::mock( Swisslabels_Order_Actions::class, array( new Swisslabels_Connector() ) )->makePartial()->shouldAllowMockingProtectedMethods();
		$actions->shouldReceive( 'redirect' )->andReturnUsing(
			function ( $url ) use ( &$redirects ) {
				$redirects[] = $url;
			}
		);
		Functions\when( 'wp_get_referer' )->justReturn( 'https://x/order' );

		$this->connect();
		$this->respond( 200, array( 'code' => 'c1' ) );
		$actions->handle_order_action( $this->order( '' ) );
		$this->can = false;
		$actions->handle_order_action( $this->order( '' ) );

		$this->assertSame( array( 'https://woo.app.swiss-shipping-labels.ch/?woo_code=c1&id=55', 'https://shop.example.ch/wp-admin/admin.php?page=wc-orders&action=edit&id=55&swisslabels_error=1' ), $redirects );
		$this->assertCount( 1, $this->requests );
	}
	/**
	 * The order action fulfills this order and returns to it with the result.
	 *
	 * @return void
	 */
	public function test_handle_fulfill_order_action() {
		$redirects = array();
		$actions   = Mockery::mock( Swisslabels_Order_Actions::class, array( new Swisslabels_Connector() ) )->makePartial()->shouldAllowMockingProtectedMethods();
		$actions->shouldReceive( 'redirect' )->andReturnUsing(
			function ( $url ) use ( &$redirects ) {
				$redirects[] = $url;
			}
		);
		Functions\when( 'wp_get_referer' )->justReturn( 'https://x/order' );
		$this->connect();
		$this->respond(
			200,
			array(
				'fulfilled' => array( 'woo-order:55' ),
				'skipped'   => array(),
			)
		);
		$actions->handle_fulfill_order_action( $this->order( '' ) );
		// Back to the order itself: the order form has no referer, which sent the merchant to a blank admin.php before.
		$this->assertSame( array( 'https://shop.example.ch/wp-admin/admin.php?page=wc-orders&action=edit&id=55&swisslabels_fulfilled=1&swisslabels_skipped=0' ), $redirects );
		$this->assertSame( array( 55 ), json_decode( $this->requests[0]['args']['body'], true )['orderIds'] );
	}
}
