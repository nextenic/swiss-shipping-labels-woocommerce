<?php
/**
 * Tests for Swisslabels_Labels_Dialog.
 *
 * @package Swiss_Shipping_Labels
 */

use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/includes/class-admin-page.php';
require_once dirname( __DIR__ ) . '/includes/class-labels-dialog.php';

/**
 * Script loading and the two admin-ajax endpoints.
 */
class LabelsDialogTest extends Swisslabels_WP_Test_Case {

	/**
	 * Class under test.
	 *
	 * @var Swisslabels_Labels_Dialog
	 */
	private $dialog;

	/**
	 * What wp_send_json_success()/error() were given.
	 *
	 * @var array
	 */
	private $sent;

	/**
	 * Orders by id, returned by the wc_get_order() stub.
	 *
	 * @var array
	 */
	private $orders = array();

	/**
	 * Creates the object and stubs the JSON helpers, which end the request in WordPress.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->dialog = new Swisslabels_Labels_Dialog( new Swisslabels_Connector() );
		$this->sent   = array();
		$this->orders = array();
		$_POST        = array();
		Functions\when( 'check_ajax_referer' )->justReturn( 1 );
		Functions\when( 'wc_get_order' )->alias( fn( $id ) => $this->orders[ $id ] ?? false );
		Functions\when( 'wp_send_json_success' )->alias(
			function ( $data ) {
				$this->sent = array( 'success', $data, 200 );
				throw new RuntimeException( 'json' );
			}
		);
		Functions\when( 'wp_send_json_error' )->alias(
			function ( $data, $status = 200 ) {
				$this->sent = array( 'error', $data, $status );
				throw new RuntimeException( 'json' );
			}
		);
	}

	/**
	 * Runs an endpoint and returns what it answered.
	 *
	 * @param string $method Method of the dialog.
	 * @return array Kind (success or error), data and HTTP status.
	 */
	private function call( $method ) {
		try {
			$this->dialog->$method();
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'json', $e->getMessage() );
		}
		return $this->sent;
	}

	/**
	 * An order double with the data the checks read.
	 *
	 * @param array $over Overrides: street, country, billing_street, billing_country, status, queued_at, kind, tracking.
	 * @return \Mockery\MockInterface
	 */
	private function order( array $over = array() ) {
		$d     = array_merge(
			array(
				'street'          => 'Seestrasse 5',
				'country'         => 'CH',
				'billing_street'  => '',
				'billing_country' => 'CH',
				'status'          => '',
				'queued_at'       => gmdate( 'c' ),
				'kind'            => '',
				'tracking'        => '',
			),
			$over
		);
		$order = Mockery::mock();
		$order->shouldReceive( 'get_shipping_address_1' )->andReturn( $d['street'] );
		$order->shouldReceive( 'get_shipping_country' )->andReturn( $d['country'] );
		$order->shouldReceive( 'get_billing_address_1' )->andReturn( $d['billing_street'] );
		$order->shouldReceive( 'get_billing_country' )->andReturn( $d['billing_country'] );
		$order->shouldReceive( 'get_order_number' )->andReturn( '1042' );
		$order->shouldReceive( 'get_meta' )->with( '_swisslabels_status' )->andReturn( $d['status'] );
		$order->shouldReceive( 'get_meta' )->with( '_swisslabels_status_at' )->andReturn( $d['queued_at'] );
		$order->shouldReceive( 'get_meta' )->with( '_swisslabels_kind' )->andReturn( $d['kind'] );
		$order->shouldReceive( 'get_meta' )->with( '_swisslabels_tracking' )->andReturn( $d['tracking'] );
		return $order;
	}

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function test_register() {
		$this->dialog->register();
		$this->assertNotFalse( has_action( 'admin_enqueue_scripts', array( $this->dialog, 'enqueue' ) ) );
		$this->assertNotFalse( has_action( 'wp_ajax_swisslabels_shipping_options', array( $this->dialog, 'ajax_options' ) ) );
		$this->assertNotFalse( has_action( 'wp_ajax_swisslabels_create_labels', array( $this->dialog, 'ajax_create' ) ) );
	}

	/**
	 * The script loads on the order screens with the core components as dependencies, translations and config.
	 *
	 * @dataProvider screens
	 * @param string $id Screen id.
	 * @return void
	 */
	public function test_enqueue_on_order_screens( $id ) {
		Functions\when( 'get_current_screen' )->justReturn( (object) array( 'id' => $id ) );
		Functions\expect( 'wp_enqueue_script' )->once()->with( 'swisslabels-dialog', 'https://shop.example.ch/wp-content/plugins/swiss-shipping-labels/assets/dialog.js', array( 'wp-element', 'wp-api-fetch', 'wp-i18n' ), '1.0.1', true );
		Functions\expect( 'wp_set_script_translations' )->once()->with( 'swisslabels-dialog', 'swiss-shipping-labels', Mockery::pattern( '#/languages$#' ) );
		Functions\expect( 'wp_add_inline_script' )->once()->andReturnUsing(
			function ( $handle, $code, $position ) {
				$this->assertSame( array( 'swisslabels-dialog', 'before' ), array( $handle, $position ) );
				$this->assertStringStartsWith( 'window.swisslabelsDialogConfig = {', $code );
				$config = json_decode( substr( $code, strlen( 'window.swisslabelsDialogConfig = ' ), -1 ), true );
				$this->assertSame( 'nonce123', $config['nonce'] );
				$this->assertSame( 'https://shop.example.ch/wp-admin/admin-ajax.php', $config['ajaxUrl'] );
				// A plain & for window.open, never the HTML-escaped &amp;.
				$this->assertSame( 'https://shop.example.ch/wp-admin/admin-post.php?action=swisslabels_open_app&_wpnonce=nonce123', $config['appUrl'] );
				$this->assertStringNotContainsString( '&amp;', $config['appUrl'] );
				$this->assertSame( 'https://shop.example.ch/wp-admin/admin.php?page=swiss-shipping-labels', $config['pageUrl'] );
				$this->assertSame( 100, $config['maxOrders'] );
				return true;
			}
		);
		$this->dialog->enqueue();
	}

	/**
	 * Screens with the dialog.
	 *
	 * @return array
	 */
	public function screens() {
		return array( array( 'woocommerce_page_wc-orders' ), array( 'edit-shop_order' ), array( 'shop_order' ) );
	}

	/**
	 * Nothing on other screens, without a screen, or for a user who may not manage WooCommerce.
	 *
	 * @return void
	 */
	public function test_enqueue_elsewhere_or_without_capability() {
		Functions\expect( 'wp_enqueue_script' )->never();
		Functions\when( 'get_current_screen' )->justReturn( null );
		$this->dialog->enqueue();
		Functions\when( 'get_current_screen' )->justReturn( (object) array( 'id' => 'dashboard' ) );
		$this->dialog->enqueue();
		Functions\when( 'get_current_screen' )->justReturn( (object) array( 'id' => 'edit-shop_order' ) );
		$this->can = false;
		$this->dialog->enqueue();
		$this->assertTrue( true );
	}

	/**
	 * Every string the dialog script translates has a German, French and Italian entry in the JSON file
	 * wp_set_script_translations() loads (<domain>-<locale>-<handle>.json).
	 *
	 * @return void
	 */
	public function test_script_translations_cover_every_dialog_string() {
		$script = file_get_contents( dirname( __DIR__ ) . '/assets/dialog.js' );
		preg_match_all( "/\b__\( '((?:[^'\\\\]|\\\\.)*)'/", $script, $single );
		preg_match_all( "/\b_n\( '((?:[^'\\\\]|\\\\.)*)', '((?:[^'\\\\]|\\\\.)*)'/", $script, $plural );
		$ids = array_map( 'stripslashes', array_merge( $single[1], $plural[1] ) );
		$this->assertGreaterThan( 30, count( $ids ) );
		foreach ( array( 'de_CH', 'fr_CH', 'it_CH' ) as $locale ) {
			$file = dirname( __DIR__ ) . '/languages/swiss-shipping-labels-' . $locale . '-' . Swisslabels_Labels_Dialog::HANDLE . '.json';
			$data = json_decode( file_get_contents( $file ), true )['locale_data']['messages'];
			$this->assertSame( $locale, $data['']['lang'] );
			foreach ( $ids as $id ) {
				$this->assertArrayHasKey( $id, $data, $locale . ': ' . $id );
				$this->assertNotSame( '', $data[ $id ][0], $locale . ': ' . $id );
			}
			foreach ( $plural[1] as $id ) {
				$this->assertCount( 2, $data[ $id ], $locale . ': ' . $id );
			}
		}
	}

	/**
	 * Both endpoints refuse a user without the capability.
	 *
	 * @return void
	 */
	public function test_endpoints_need_the_capability() {
		$this->connect();
		$this->can = false;
		foreach ( array( 'ajax_options', 'ajax_create' ) as $method ) {
			$answer = $this->call( $method );
			$this->assertSame( array( 'error', 403 ), array( $answer[0], $answer[2] ) );
		}
		$this->assertSame( array(), $this->requests );
	}

	/**
	 * The options call is a signed GET, and the answer carries the selected orders that cannot be sent.
	 *
	 * @return void
	 */
	public function test_options_and_blocked_orders() {
		$this->connect();
		$_POST['orderIds'] = array( '1', '2', '2', '3', '4', '5', '6', '7', '8', '9', '10', 'abc', '0' );
		$this->orders      = array(
			1  => $this->order(),
			2  => $this->order( array( 'street' => '' ) ),
			3  => $this->order(
				array(
					'street'          => '',
					'billing_street'  => 'Hauptstr. 1',
					'billing_country' => 'DE',
				)
			),
			4  => $this->order(
				array(
					'status' => 'queued',
					'kind'   => 'parcel',
				)
			),
			5  => $this->order(
				array(
					'status' => 'created',
					'kind'   => 'parcel',
				)
			),
			6  => $this->order( array( 'tracking' => array( 'number' => '99.1' ) ) ),
			7  => $this->order(
				array(
					'status' => 'failed',
					'kind'   => 'parcel',
				)
			),
			9  => $this->order(
				array(
					'status'    => 'queued',
					'kind'      => 'parcel',
					'queued_at' => gmdate( 'c', time() - 7200 ),
				)
			),
			10 => $this->order(
				array(
					'status'    => 'queued',
					'kind'      => 'parcel',
					'queued_at' => '',
				)
			),
		);
		$this->respond(
			200,
			array(
				'parcel' => array(
					'ready'                 => true,
					'internationalServices' => array( array( 'value' => 'WB_PP_INT_PRI' ) ),
					'customsUpgrade'        => '',
				),
			)
		);

		$answer = $this->call( 'ajax_options' );

		$this->assertSame( 'success', $answer[0] );
		$this->assertTrue( $answer[1]['options']['parcel']['ready'] );
		$this->assertSame(
			array(
				array( 2, 'no_address' ),
				array( 4, 'already_queued' ),
				array( 8, 'not_found' ),
			),
			array_map( fn( $b ) => array( $b['orderId'], $b['reason'] ), $answer[1]['blocked'] )
		);
		$this->assertSame( '1042', $answer[1]['blocked'][0]['number'] );
		$this->assertSame( '8', $answer[1]['blocked'][2]['number'] );
		// Orders with a label are not skipped, only listed: a new label is created as well.
		$this->assertSame( array( 5, 6 ), array_column( $answer[1]['existing'], 'orderId' ) );
		$this->assertSame( 'https://woo.app.swiss-shipping-labels.ch/api/woo/shipping-options', $this->requests[0]['url'] );
		$this->assertSame( 'GET', $this->requests[0]['args']['method'] );
		$this->assertArrayNotHasKey( 'body', $this->requests[0]['args'] );
		$headers = $this->requests[0]['args']['headers'];
		$signed  = Swisslabels_Connector::signing_string( $headers['X-SSL-Timestamp'], $headers['X-SSL-Nonce'], 'GET', '/api/woo/shipping-options', self::SHOP, '' );
		$this->assertSame( hash_hmac( 'sha256', $signed, 'secret-abc' ), $headers['X-SSL-Signature'] );
	}

	/**
	 * An order abroad is blocked by the plan's upgrade text, or when no international service is enabled, and is fine otherwise.
	 *
	 * @return void
	 */
	public function test_orders_abroad() {
		$this->connect();
		$_POST['orderIds'] = array( '1', '2' );
		$this->orders      = array(
			1 => $this->order( array( 'country' => 'DE' ) ),
			2 => $this->order(),
		);
		$blocked           = function ( array $parcel ) {
			$this->respond( 200, array( 'parcel' => $parcel ) );
			return $this->call( 'ajax_options' )[1]['blocked'];
		};
		$this->assertSame( array(), $blocked( array( 'internationalServices' => array( array( 'value' => 'WB_PP_INT_PRI' ) ) ) ) );
		$this->assertSame( array( 'no_international_service' ), array_column( $blocked( array( 'internationalServices' => array() ) ), 'reason' ) );
		$plan = $blocked(
			array(
				'internationalServices' => array( array( 'value' => 'WB_PP_INT_PRI' ) ),
				'customsUpgrade'        => 'Customs declarations requires the Growth plan or higher.',
			)
		);
		$this->assertSame( array( array( 1, 'customs_plan', 'Customs declarations requires the Growth plan or higher.' ) ), array_map( fn( $b ) => array( $b['orderId'], $b['reason'], $b['message'] ), $plan ) );
	}

	/**
	 * Letters accept Swiss and foreign addresses and look at the letter status only.
	 *
	 * @return void
	 */
	public function test_blocked_for_letters() {
		$this->connect();
		$_POST['kind']     = 'letter';
		$_POST['orderIds'] = array( '1', '2', '3' );
		$this->orders      = array(
			1 => $this->order( array( 'country' => 'DE' ) ),
			2 => $this->order(
				array(
					'status'   => 'created',
					'kind'     => 'letter',
					'tracking' => array( 'number' => '99.1' ),
				)
			),
			3 => $this->order(
				array(
					'status'   => 'created',
					'kind'     => 'parcel',
					'tracking' => array( 'number' => '99.1' ),
				)
			),
		);
		$this->respond( 200, array() );
		$answer = $this->call( 'ajax_options' );
		$this->assertSame( array(), $answer[1]['blocked'] );
		$this->assertSame( array( 2 ), array_column( $answer[1]['existing'], 'orderId' ) );
	}

	/**
	 * Failures end with the service's text, the upgrade flag and the status.
	 *
	 * @return void
	 */
	public function test_options_failure_with_upgrade_text() {
		$this->connect();
		$this->respond(
			402,
			array(
				'error'           => 'Customs declarations requires the Growth plan or higher.',
				'requiresUpgrade' => true,
			)
		);
		$answer = $this->call( 'ajax_options' );
		$this->assertSame( 'error', $answer[0] );
		$this->assertSame( 402, $answer[2] );
		$this->assertSame(
			array(
				'message'   => 'Customs declarations requires the Growth plan or higher.',
				'upgrade'   => true,
				'connected' => true,
			),
			$answer[1]
		);
	}

	/**
	 * A message beats the error text; a store that is not connected has no answer and gets status 400, a 5xx of the service is sent as 400 too (proxies replace a 5xx body).
	 *
	 * @return void
	 */
	public function test_failure_message_and_not_connected() {
		$this->connect();
		$this->respond(
			422,
			array(
				'error'   => 'Shop not activated',
				'message' => 'Please complete all required settings.',
			)
		);
		$answer = $this->call( 'ajax_options' );
		$this->assertSame( array( 'Please complete all required settings.', false ), array( $answer[1]['message'], $answer[1]['upgrade'] ) );

		$this->options = array();
		$answer        = $this->call( 'ajax_options' );
		$this->assertSame( array( 'The store is not connected.', false, false, 400 ), array( $answer[1]['message'], $answer[1]['upgrade'], $answer[1]['connected'], $answer[2] ) );

		$this->connect();
		$this->respond( 500, array( 'error' => 'Boom' ) );
		$answer = $this->call( 'ajax_options' );
		$this->assertSame( array( 'Boom', 400 ), array( $answer[1]['message'], $answer[2] ) );
	}

	/**
	 * A parcel request sends the ids, the kind and the service, and answers with what the service said.
	 *
	 * @return void
	 */
	public function test_create_parcel() {
		$this->connect();
		$_POST = array(
			'kind'     => 'parcel',
			'service'  => 'ECO',
			'product'  => 'ignored',
			'orderIds' => array( '12', '13' ),
		);
		$this->respond(
			200,
			array(
				'queued'  => 2,
				'skipped' => array(),
			)
		);
		$answer = $this->call( 'ajax_create' );
		$this->assertSame( 'success', $answer[0] );
		$this->assertSame(
			array(
				'queued'  => 2,
				'skipped' => array(),
			),
			$answer[1]
		);
		$this->assertSame( 'https://woo.app.swiss-shipping-labels.ch/api/woo/labels', $this->requests[0]['url'] );
		$this->assertSame( '{"orderIds":[12,13],"kind":"parcel","service":"ECO"}', $this->requests[0]['args']['body'] );
	}

	/**
	 * The international service and the notification preset the dialog chose are forwarded.
	 *
	 * @return void
	 */
	public function test_create_parcel_with_international_service() {
		$this->connect();
		$_POST = array(
			'kind'                 => 'parcel',
			'service'              => 'ECO',
			'internationalService' => 'WB_GOODS_URG',
			'notification'         => 'full',
			'orderIds'             => array( '12' ),
		);
		$this->respond( 200, array( 'queued' => 1 ) );
		$this->call( 'ajax_create' );
		$this->assertSame( '{"orderIds":[12],"kind":"parcel","service":"ECO","internationalService":"WB_GOODS_URG","notification":"full"}', $this->requests[0]['args']['body'] );
	}

	/**
	 * A letter request sends product and format, and leaves out an empty format.
	 *
	 * @return void
	 */
	public function test_create_letter() {
		$this->connect();
		$_POST = array(
			'kind'     => 'letter',
			'product'  => '1646821',
			'format'   => '',
			'orderIds' => array( '12' ),
		);
		$this->respond( 200, array( 'queued' => 1 ) );
		$this->call( 'ajax_create' );
		$this->assertSame( '{"orderIds":[12],"kind":"letter","product":"1646821"}', $this->requests[0]['args']['body'] );
	}

	/**
	 * At most 100 order ids are forwarded, and a refusal is passed on.
	 *
	 * @return void
	 */
	public function test_create_limits_and_refusal() {
		$this->connect();
		$_POST = array( 'orderIds' => range( 1, 150 ) );
		$this->respond( 402, array( 'requiresUpgrade' => true ) );
		$answer = $this->call( 'ajax_create' );
		$this->assertCount( 100, json_decode( $this->requests[0]['args']['body'], true )['orderIds'] );
		$this->assertSame( array( 'error', 402 ), array( $answer[0], $answer[2] ) );
		$this->assertTrue( $answer[1]['upgrade'] );
	}

	/**
	 * A 409 with the id this store moved to is stored and the call repeats once with it.
	 *
	 * @return void
	 */
	public function test_moved_shop_is_stored_and_retried() {
		$this->connect();
		$moved = 'woo:aaaaaaaa-1b2c-4d5e-8f90-a1b2c3d4e5f6';
		$this->respond(
			409,
			array(
				'error'   => 'Shop moved',
				'movedTo' => $moved,
			)
		);
		$this->respond( 200, array( 'parcel' => array() ) );
		$answer = $this->call( 'ajax_options' );
		$this->assertSame( 'success', $answer[0] );
		$this->assertSame( $moved, $this->options[ Swisslabels_Connector::OPT_SHOP ] );
		$this->assertSame( array( self::SHOP, $moved ), array_map( fn( $r ) => $r['args']['headers']['X-SSL-Shop'], $this->requests ) );
	}
}
