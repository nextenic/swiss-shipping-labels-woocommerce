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
 * Script loading and the admin-ajax endpoints.
 */
class LabelsDialogTest extends Swisslabels_WP_Test_Case {

	const ENDPOINTS = array(
		'swisslabels_shipping_options' => 'ajax_options',
		'swisslabels_orders'           => 'ajax_orders',
		'swisslabels_order_labels'     => 'ajax_labels',
		'swisslabels_create_labels'    => 'ajax_create',
		'swisslabels_fulfill_orders'   => 'ajax_fulfill',
	);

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
	 * Creates the object and stubs the JSON helpers, which end the request in WordPress.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->dialog = new Swisslabels_Labels_Dialog( new Swisslabels_Connector() );
		$this->sent   = array();
		$_POST        = array();
		Functions\when( 'check_ajax_referer' )->justReturn( 1 );
		Functions\when( 'determine_locale' )->alias( fn() => $this->locale );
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
	 * Runs an endpoint of a connected store and returns the body the service got.
	 *
	 * @param string $method Method of the dialog.
	 * @param array  $post   Fields of the browser.
	 * @return string JSON.
	 */
	private function body_of( $method, array $post ) {
		$this->connect();
		$_POST = $post;
		$this->respond( 200, array() );
		$this->call( $method );
		return end( $this->requests )['args']['body'];
	}

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function test_register() {
		$this->dialog->register();
		$this->assertNotFalse( has_action( 'admin_enqueue_scripts', array( $this->dialog, 'enqueue' ) ) );
		foreach ( self::ENDPOINTS as $action => $method ) {
			$this->assertNotFalse( has_action( 'wp_ajax_' . $action, array( $this->dialog, $method ) ), $action );
		}
	}

	/**
	 * The three scripts load on the order screens, the windows after their parts, with translations and config.
	 *
	 * @dataProvider screens
	 * @param string $id Screen id.
	 * @return void
	 */
	public function test_enqueue_on_order_screens( $id ) {
		$assets       = 'https://shop.example.ch/wp-content/plugins/swiss-shipping-labels/assets/';
		$core         = array( 'wp-element', 'wp-api-fetch', 'wp-i18n' );
		$scripts      = array();
		$this->locale = 'fr_CH';
		Functions\when( 'get_current_screen' )->justReturn( (object) array( 'id' => $id ) );
		Functions\when( 'wp_enqueue_script' )->alias(
			function ( ...$args ) use ( &$scripts ) {
				$scripts[] = $args;
			}
		);
		foreach ( array( 'swisslabels-dialog-ui', 'swisslabels-dialog-customs', 'swisslabels-dialog' ) as $handle ) {
			Functions\expect( 'wp_set_script_translations' )->once()->with( $handle, 'swiss-shipping-labels' );
		}
		Functions\expect( 'wp_add_inline_script' )->once()->andReturnUsing(
			function ( $handle, $code, $position ) {
				$this->assertSame( array( 'swisslabels-dialog', 'before' ), array( $handle, $position ) );
				$this->assertStringStartsWith( 'window.swisslabelsDialogConfig = {', $code );
				$this->assertSame(
					array(
						'ajaxUrl'   => 'https://shop.example.ch/wp-admin/admin-ajax.php',
						'nonce'     => 'nonce123',
						'icon'      => 'https://shop.example.ch/wp-content/plugins/swiss-shipping-labels/assets/icon-64.png',
						// A plain & for window.open, never the HTML-escaped &amp;.
						'appUrl'    => 'https://shop.example.ch/wp-admin/admin-post.php?action=swisslabels_open_app&_wpnonce=nonce123',
						'pageUrl'   => 'https://shop.example.ch/wp-admin/admin.php?page=swiss-shipping-labels',
						'maxOrders' => 100,
						'lang'      => 'fr',
					),
					json_decode( substr( $code, strlen( 'window.swisslabelsDialogConfig = ' ), -1 ), true )
				);
				return true;
			}
		);
		$this->dialog->enqueue();
		$this->assertSame(
			array(
				array( 'swisslabels-dialog-ui', $assets . 'dialog-ui.js', $core, Swisslabels_Assets::VERSION, true ),
				array( 'swisslabels-dialog-customs', $assets . 'dialog-customs.js', $core, Swisslabels_Assets::VERSION, true ),
				array( 'swisslabels-dialog', $assets . 'dialog.js', array_merge( $core, array( 'swisslabels-dialog-ui', 'swisslabels-dialog-customs' ) ), Swisslabels_Assets::VERSION, true ),
			),
			$scripts
		);
	}

	/**
	 * Screens with the windows.
	 *
	 * @return array
	 */
	public function screens() {
		return array( array( 'woocommerce_page_wc-orders' ), array( 'edit-shop_order' ), array( 'shop_order' ) );
	}

	/**
	 * A language the label page does not have opens it in English.
	 *
	 * @return void
	 */
	public function test_label_page_language_falls_back_to_english() {
		$this->locale = 'es_ES';
		Functions\when( 'get_current_screen' )->justReturn( (object) array( 'id' => 'shop_order' ) );
		Functions\when( 'wp_enqueue_script' )->justReturn( true );
		Functions\when( 'wp_set_script_translations' )->justReturn( true );
		Functions\expect( 'wp_add_inline_script' )->once()->with( 'swisslabels-dialog', Mockery::pattern( '/"lang":"en"/' ), 'before' );
		$this->dialog->enqueue();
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
	 * Every endpoint checks the nonce and refuses a user without the capability.
	 *
	 * @return void
	 */
	public function test_endpoints_need_nonce_and_capability() {
		$this->connect();
		$this->can = false;
		$checks    = array();
		Functions\when( 'check_ajax_referer' )->alias(
			function ( ...$args ) use ( &$checks ) {
				$checks[] = $args;
			}
		);
		foreach ( self::ENDPOINTS as $method ) {
			$answer = $this->call( $method );
			$this->assertSame( array( 'error', 403 ), array( $answer[0], $answer[2] ), $method );
		}
		$this->assertSame( array_fill( 0, count( self::ENDPOINTS ), array( 'swisslabels_dialog', 'nonce' ) ), $checks );
		$this->assertSame( array(), $this->requests );
	}

	/**
	 * The options call is a signed GET, and its answer goes to the browser as it is.
	 *
	 * @return void
	 */
	public function test_options() {
		$this->connect();
		$options = array( 'parcel' => array( 'ready' => true ) );
		$this->respond( 200, $options );
		$this->assertSame( array( 'success', $options, 200 ), $this->call( 'ajax_options' ) );
		$this->assertSame( 'https://woo.app.swiss-shipping-labels.ch/api/woo/shipping-options', $this->requests[0]['url'] );
		$this->assertSame( 'GET', $this->requests[0]['args']['method'] );
		$this->assertArrayNotHasKey( 'body', $this->requests[0]['args'] );
		$headers = $this->requests[0]['args']['headers'];
		$signed  = Swisslabels_Connector::signing_string( $headers['X-SSL-Timestamp'], $headers['X-SSL-Nonce'], 'GET', '/api/woo/shipping-options', self::SHOP, '' );
		$this->assertSame( hash_hmac( 'sha256', $signed, 'secret-abc' ), $headers['X-SSL-Signature'] );
	}

	/**
	 * Orders and their labels are asked for with clean ids: whole numbers, no repeats, at most 100.
	 *
	 * @return void
	 */
	public function test_orders_and_labels() {
		foreach ( array(
			'ajax_orders' => '/api/woo/orders',
			'ajax_labels' => '/api/woo/orders/labels',
		) as $method => $path ) {
			$this->assertSame( '{"orderIds":[1,2]}', $this->body_of( $method, array( 'orderIds' => array( '1', '2', '2', 'abc', '0' ) ) ) );
			$this->assertSame( 'https://woo.app.swiss-shipping-labels.ch' . $path, end( $this->requests )['url'] );
			$this->assertSame( 'POST', end( $this->requests )['args']['method'] );
			$this->assertCount( 100, json_decode( $this->body_of( $method, array( 'orderIds' => range( 1, 150 ) ) ), true )['orderIds'] );
			$this->assertSame( '{"orderIds":[]}', $this->body_of( $method, array( 'orderIds' => '5' ) ) );
		}
	}

	/**
	 * Failures end with the service's text, the upgrade flag and the status.
	 *
	 * @return void
	 */
	public function test_failure_with_upgrade_text() {
		$this->connect();
		$this->respond(
			402,
			array(
				'error'           => 'Customs declarations requires the Growth plan or higher.',
				'requiresUpgrade' => true,
			)
		);
		$this->assertSame(
			array(
				'error',
				array(
					'message'   => 'Customs declarations requires the Growth plan or higher.',
					'upgrade'   => true,
					'connected' => true,
				),
				402,
			),
			$this->call( 'ajax_create' )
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
	 * A parcel request sends only what belongs to parcels, and answers with what the service said.
	 *
	 * @return void
	 */
	public function test_create_parcel() {
		$this->connect();
		$_POST  = array(
			'kind'                 => 'parcel',
			'service'              => 'ECO',
			'internationalService' => 'WB_GOODS_URG',
			'notification'         => 'full',
			'product'              => 'ignored',
			'fulfill'              => '1',
			'orderIds'             => array( '12', '13' ),
		);
		$result = array(
			'queued'  => 2,
			'skipped' => array(),
		);
		$this->respond( 200, $result );
		$this->assertSame( array( 'success', $result, 200 ), $this->call( 'ajax_create' ) );
		$this->assertSame( 'https://woo.app.swiss-shipping-labels.ch/api/woo/labels', $this->requests[0]['url'] );
		$this->assertSame( '{"orderIds":[12,13],"kind":"parcel","fulfill":true,"service":"ECO","internationalService":"WB_GOODS_URG","notification":"full"}', $this->requests[0]['args']['body'] );
	}

	/**
	 * A letter request sends the product and no customs data; an empty field is left out, and an unknown kind is a parcel.
	 *
	 * @return void
	 */
	public function test_create_letter_and_defaults() {
		$letter = array(
			'kind'         => 'letter',
			'product'      => '1646821',
			'service'      => 'ECO',
			'declarations' => '{"12":{"reason":"gift"}}',
			'orderIds'     => array( '12' ),
		);
		$this->assertSame( '{"orderIds":[12],"kind":"letter","fulfill":false,"product":"1646821"}', $this->body_of( 'ajax_create', $letter ) );
		$other = array(
			'kind'     => 'stamp',
			'service'  => '',
			'fulfill'  => 'yes',
			'orderIds' => array( '12' ),
		);
		$this->assertSame( '{"orderIds":[12],"kind":"parcel","fulfill":false}', $this->body_of( 'ajax_create', $other ) );
	}

	/**
	 * Customs declarations keep only known fields and real numbers, and only for the selected orders.
	 *
	 * @return void
	 */
	public function test_create_with_customs_declarations() {
		$declarations = array(
			12 => array(
				'reason'     => ' gift ',
				'currency'   => 'CHF',
				'iossNumber' => array( 'x' ),
				'extra'      => 'x',
				'items'      => array(
					array(
						'description' => ' Mug ',
						'quantity'    => 2,
						'unitValue'   => 10.5,
						'weight'      => '300',
						'hsCode'      => '6912',
						'extra'       => 'x',
					),
					array( 'quantity' => 'many' ),
					'text',
				),
			),
			13 => 'text',
			14 => array( 'items' => 'text' ),
			99 => array( 'reason' => 'gift' ),
		);
		$empty        = array(
			'iossNumber'  => '',
			'ukVatNumber' => '',
			'eoriNumber'  => '',
		);
		$post         = array(
			'orderIds'     => array( '12', '13', '14' ),
			'declarations' => json_encode( $declarations ),
		);
		$this->assertSame(
			array(
				12 => array(
					'reason'   => 'gift',
					'currency' => 'CHF',
				) + $empty + array(
					'items' => array(
						array(
							'description'   => 'Mug',
							'hsCode'        => '6912',
							'originCountry' => '',
							'sku'           => '',
							'quantity'      => 2,
							'unitValue'     => 10.5,
							'weight'        => 300,
						),
						array(
							'description'   => '',
							'hsCode'        => '',
							'originCountry' => '',
							'sku'           => '',
							'quantity'      => 0,
							'unitValue'     => 0,
							'weight'        => 0,
						),
					),
				),
				14 => array(
					'reason'   => '',
					'currency' => '',
				) + $empty + array( 'items' => array() ),
			),
			json_decode( $this->body_of( 'ajax_create', $post ), true )['declarations']
		);
		foreach ( array( 'no json', '"text"', array( 'x' ) ) as $bad ) {
			$post['declarations'] = $bad;
			$this->assertStringNotContainsString( 'declarations', $this->body_of( 'ajax_create', $post ) );
		}
	}

	/**
	 * Fulfilling sends the chosen label per order; without a choice the service picks one.
	 *
	 * @return void
	 */
	public function test_fulfill() {
		$post = array(
			'orderIds' => array( '1', '2' ),
			'labels'   => '{"1":" a ","2":["x"],"9":"other"}',
		);
		$this->assertSame( '{"orderIds":[1,2],"labels":{"1":"a"}}', $this->body_of( 'ajax_fulfill', $post ) );
		$this->assertSame( 'https://woo.app.swiss-shipping-labels.ch/api/woo/fulfill', $this->requests[0]['url'] );
		$this->assertSame( '{"orderIds":[1],"labels":{}}', $this->body_of( 'ajax_fulfill', array( 'orderIds' => array( '1' ) ) ) );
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
		$this->assertSame( 'success', $this->call( 'ajax_options' )[0] );
		$this->assertSame( $moved, $this->options[ Swisslabels_Connector::OPT_SHOP ] );
		$this->assertSame( array( self::SHOP, $moved ), array_map( fn( $r ) => $r['args']['headers']['X-SSL-Shop'], $this->requests ) );
	}
}
