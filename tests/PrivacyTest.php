<?php
/**
 * Tests for Swisslabels_Privacy.
 *
 * @package Swiss_Shipping_Labels
 */

use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/includes/class-privacy.php';

/**
 * Exporter, eraser and policy text.
 */
class PrivacyTest extends Swisslabels_WP_Test_Case {

	/**
	 * Class under test.
	 *
	 * @var Swisslabels_Privacy
	 */
	private $privacy;

	/**
	 * Creates the object.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->privacy = new Swisslabels_Privacy( new Swisslabels_Connector() );
	}

	/**
	 * Hooks and registered callbacks.
	 *
	 * @return void
	 */
	public function test_register_and_lists() {
		$this->privacy->register();
		$this->assertNotFalse( has_filter( 'wp_privacy_personal_data_exporters', array( $this->privacy, 'add_exporter' ) ) );
		$this->assertNotFalse( has_filter( 'wp_privacy_personal_data_erasers', array( $this->privacy, 'add_eraser' ) ) );
		$this->assertNotFalse( has_action( 'admin_init', array( $this->privacy, 'add_policy_content' ) ) );

		$exporters = $this->privacy->add_exporter( array() );
		$this->assertSame( array( $this->privacy, 'export' ), $exporters['swiss-shipping-labels']['callback'] );
		$erasers = $this->privacy->add_eraser( array() );
		$this->assertSame( array( $this->privacy, 'erase' ), $erasers['swiss-shipping-labels']['callback'] );
	}

	/**
	 * The policy text names the service and links privacy and terms.
	 *
	 * @return void
	 */
	public function test_policy_content() {
		Functions\expect( 'wp_add_privacy_policy_content' )->once()->with(
			'Swiss Shipping Labels – Parcel Labels for Swiss Post and WooCommerce',
			Mockery::on(
				fn( $text ) => false !== strpos( $text, 'https://swiss-shipping-labels.ch/privacy' ) && false !== strpos( $text, 'https://swiss-shipping-labels.ch/terms' )
			)
		);
		$this->privacy->add_policy_content();
	}

	/**
	 * Expects one wc_get_orders() call and returns the ids.
	 *
	 * @param int[] $ids  Ids to return.
	 * @param int   $page Expected page.
	 * @return void
	 */
	private function orders( array $ids, $page = 1 ) {
		Functions\expect( 'wc_get_orders' )->once()->with(
			array(
				'customer' => 'a@b.ch',
				'limit'    => 100,
				'paged'    => $page,
				'return'   => 'ids',
			)
		)->andReturn( $ids );
	}

	/**
	 * The eraser posts the order ids and reports done on a short page.
	 *
	 * @return void
	 */
	public function test_erase_posts_order_ids() {
		$this->connect();
		$this->orders( array( 4, 5 ) );
		$this->respond( 200, array( 'queued' => 2 ) );

		$result = $this->privacy->erase( 'a@b.ch', 1 );

		$this->assertTrue( $result['done'] );
		$this->assertFalse( $result['items_retained'] );
		$this->assertSame( array(), $result['messages'] );
		$this->assertSame( 'https://woo.app.swiss-shipping-labels.ch/api/woo/privacy/erase', $this->requests[0]['url'] );
		$this->assertSame( '{"orderIds":[4,5]}', $this->requests[0]['args']['body'] );
	}

	/**
	 * A full page of 100 means another page follows; a page below 1 counts as 1.
	 *
	 * @return void
	 */
	public function test_erase_batches_of_100() {
		$this->connect();
		$this->orders( range( 1, 100 ), 2 );
		$this->respond( 200, array( 'queued' => 100 ) );
		$this->assertFalse( $this->privacy->erase( 'a@b.ch', 2 )['done'] );
		$this->assertCount( 100, json_decode( $this->requests[0]['args']['body'], true )['orderIds'] );
	}

	/**
	 * A customer without orders sends nothing.
	 *
	 * @return void
	 */
	public function test_erase_no_orders() {
		$this->connect();
		$this->orders( array(), 1 );
		$this->assertTrue( $this->privacy->erase( 'a@b.ch', 0 )['done'] );
		$this->assertSame( array(), $this->requests );
	}

	/**
	 * A failed call is reported as retained data.
	 *
	 * @return void
	 */
	public function test_erase_failure_is_reported() {
		$this->connect();
		$this->orders( array( 4 ) );
		$this->respond( 500, 'x' );
		$result = $this->privacy->erase( 'a@b.ch' );
		$this->assertTrue( $result['items_retained'] );
		$this->assertCount( 1, $result['messages'] );
		$this->assertTrue( $result['done'] );
	}

	/**
	 * Without a connection nothing is looked up or sent.
	 *
	 * @return void
	 */
	public function test_not_connected_is_a_no_op() {
		Functions\expect( 'wc_get_orders' )->never();
		$result = $this->privacy->erase( 'a@b.ch', 1 );
		$this->assertTrue( $result['done'] );
		$this->assertFalse( $result['items_retained'] );
		$this->assertSame( array(), $this->requests );
	}

	/**
	 * The exporter maps the service's items to WordPress export items.
	 *
	 * @return void
	 */
	public function test_export_maps_items() {
		$this->connect();
		$this->orders( array( 8 ) );
		$this->respond(
			200,
			array(
				'data' => array(
					array(
						'id'   => 8,
						'data' => array(
							array(
								'name'  => 'Tracking number',
								'value' => '99.00.123',
							),
						),
					),
					array( 'id' => 9 ),
				),
			)
		);
		$this->assertSame(
			array(
				'data' => array(
					array(
						'group_id'    => 'swiss-shipping-labels',
						'group_label' => 'Swiss Shipping Labels',
						'item_id'     => 'swiss-shipping-labels-8',
						'data'        => array(
							array(
								'name'  => 'Tracking number',
								'value' => '99.00.123',
							),
						),
					),
				),
				'done' => true,
			),
			$this->privacy->export( 'a@b.ch', 1 )
		);
		$this->assertSame( 'https://woo.app.swiss-shipping-labels.ch/api/woo/privacy/export', $this->requests[0]['url'] );
	}

	/**
	 * The service has no data: empty and done.
	 *
	 * @return void
	 */
	public function test_export_without_data() {
		$this->connect();
		$this->orders( array( 8 ) );
		$this->respond( 200, array( 'data' => array() ) );
		$this->assertSame(
			array(
				'data' => array(),
				'done' => true,
			),
			$this->privacy->export( 'a@b.ch', 1 )
		);
	}

	/**
	 * A failed call is a WP_Error, not an empty success.
	 *
	 * @return void
	 */
	public function test_export_failure_is_an_error() {
		$this->connect();
		$this->orders( array( 8 ) );
		$this->respond( 500, 'x' );
		$result = $this->privacy->export( 'a@b.ch', 1 );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'swisslabels_export_failed', $result->get_error_code() );
	}
}
