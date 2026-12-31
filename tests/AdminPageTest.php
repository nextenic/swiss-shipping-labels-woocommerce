<?php
/**
 * Tests for Swisslabels_Admin_Page.
 *
 * @package Swiss_Shipping_Labels
 */

use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/includes/class-admin-page.php';

/**
 * Admin page, connect, open app and return handling.
 */
class AdminPageTest extends Swisslabels_WP_Test_Case {

	/**
	 * Page with redirect() replaced by a recorder.
	 *
	 * @var Swisslabels_Admin_Page|\Mockery\MockInterface
	 */
	private $page;

	/**
	 * Redirect targets.
	 *
	 * @var string[]
	 */
	private $redirects = array();

	/**
	 * Creates the page.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->redirects = array();
		$this->page      = Mockery::mock( Swisslabels_Admin_Page::class, array( new Swisslabels_Connector() ) )->makePartial()->shouldAllowMockingProtectedMethods();
		$this->page->shouldReceive( 'redirect' )->andReturnUsing(
			function ( $url ) {
				$this->redirects[] = $url;
			}
		);
		$_GET     = array();
		$_REQUEST = array();
	}

	/**
	 * Registers the hooks.
	 *
	 * @return void
	 */
	public function test_register() {
		$this->page->register();
		$this->assertNotFalse( has_action( 'admin_menu', array( $this->page, 'add_menu' ) ) );
		$this->assertNotFalse( has_action( 'admin_init', array( $this->page, 'maybe_finish_connect' ) ) );
		$this->assertNotFalse( has_action( 'admin_notices', array( $this->page, 'moved_notice' ) ) );
		$this->assertNotFalse( has_action( 'admin_post_swisslabels_connect', array( $this->page, 'handle_connect' ) ) );
		$this->assertNotFalse( has_action( 'admin_post_swisslabels_open_app', array( $this->page, 'handle_open_app' ) ) );
		$this->assertNotFalse( has_action( 'admin_post_swisslabels_delete_now', array( $this->page, 'handle_delete_now' ) ) );
		$this->assertNotFalse( has_action( 'admin_post_swisslabels_auto_update', array( $this->page, 'handle_auto_update' ) ) );
		$this->assertNotFalse( has_filter( 'allowed_redirect_hosts', array( $this->page, 'allow_api_host' ) ) );
	}

	/**
	 * Off: a card with a button and "Off" in the status. The button adds the plugin to WordPress' own list
	 * once and keeps the other plugins; then the card is gone.
	 *
	 * @return void
	 */
	public function test_automatic_updates_can_be_turned_on() {
		$ours  = 'swiss-shipping-labels/swiss-shipping-labels.php';
		$saved = array( 'akismet/akismet.php' );
		$this->assertNotFalse( strpos( $this->capture( array( $this->page, 'render' ) ), '<th scope="row">Automatic updates</th><td>Not available</td>' ), 'switched off on the site' );
		Functions\when( 'wp_is_auto_update_enabled_for_type' )->alias( fn( $type ) => 'plugin' === $type );
		Functions\when( 'get_site_option' )->alias(
			function ( $key, $fallback ) use ( &$saved ) {
				return 'auto_update_plugins' === $key ? $saved : $fallback;
			}
		);
		Functions\when( 'update_site_option' )->alias(
			function ( $key, $value ) use ( &$saved ) {
				$saved = 'auto_update_plugins' === $key ? $value : $saved;
			}
		);
		$html = $this->capture( array( $this->page, 'render' ) );
		$this->assertStringContainsString( '<th scope="row">Automatic updates</th><td>Off</td>', $html );
		$this->assertStringContainsString( 'data-action="swisslabels_auto_update"', $html );

		$this->page->handle_auto_update();
		$this->page->handle_auto_update();
		$this->assertSame( array( 'akismet/akismet.php', $ours ), $saved );
		$this->assertStringEndsWith( 'swisslabels_notice=auto_update_on', $this->redirects[0] );
		$html = $this->capture( array( $this->page, 'render' ) );
		$this->assertStringContainsString( '<th scope="row">Automatic updates</th><td>On</td>', $html );
		$this->assertStringNotContainsString( 'swisslabels_auto_update', $html );
	}

	/**
	 * Turning automatic updates on needs update_plugins; a shop manager neither sees the button nor can post it.
	 *
	 * @return void
	 */
	public function test_automatic_updates_need_the_update_capability() {
		Functions\when( 'wp_is_auto_update_enabled_for_type' )->justReturn( true );
		Functions\when( 'get_site_option' )->justReturn( array() );
		Functions\when( 'current_user_can' )->alias( fn( $capability ) => 'manage_woocommerce' === $capability );
		Functions\expect( 'update_site_option' )->never();
		$this->assertStringNotContainsString( 'swisslabels_auto_update', $this->capture( array( $this->page, 'render' ) ) );
		$this->expectExceptionMessage( 'You do not have permission to do this.' );
		$this->page->handle_auto_update();
	}

	/**
	 * The menu entry needs manage_woocommerce.
	 *
	 * @return void
	 */
	public function test_add_menu() {
		Functions\expect( 'add_menu_page' )->once()->with( 'Swiss Shipping Labels', 'Swiss Shipping Labels', 'manage_woocommerce', 'swiss-shipping-labels', array( $this->page, 'render' ), 'https://shop.example.ch/wp-content/plugins/swiss-shipping-labels/assets/icon-128.png', '58.6' )->andReturn( 'toplevel_page_swiss-shipping-labels' );
		Functions\expect( 'add_submenu_page' )->once()->with( 'woocommerce', 'Swiss Shipping Labels', 'Swiss Shipping Labels', 'manage_woocommerce', 'admin.php?page=swiss-shipping-labels' );
		$this->assertSame( '', $this->page->hook_suffix() );
		$this->page->add_menu();
		$this->assertSame( 'toplevel_page_swiss-shipping-labels', $this->page->hook_suffix() );
	}

	/**
	 * A test build shows its label in the title and as a badge; the release shows neither.
	 *
	 * @return void
	 */
	public function test_build_label_in_title_and_badge() {
		$this->assertSame( '', SWISSLABELS_BUILD );
		$this->assertSame( 'Swiss Shipping Labels', Swisslabels_Admin_Page::title() );
		$this->assertSame( '', Swisslabels_Admin_Page::build_label() );
		$this->assertSame( 'Swiss Shipping Labels (DEV)', Swisslabels_Admin_Page::title( 'dev' ) );
		$this->assertSame( 'DEV', Swisslabels_Admin_Page::build_label( 'dev' ) );
	}

	/**
	 * The API host is allowed for redirects.
	 *
	 * @return void
	 */
	public function test_allow_api_host() {
		$this->assertSame( array( 'a.test', 'woo.app.swiss-shipping-labels.ch' ), $this->page->allow_api_host( array( 'a.test' ) ) );
	}

	/**
	 * Connect redirects to the authorize URL and the return URL holds a nonce.
	 *
	 * @return void
	 */
	public function test_handle_connect() {
		$this->respond( 200, array() );
		$this->page->handle_connect();
		$this->assertStringStartsWith( 'https://Shop.Example.ch/wc-auth/v1/authorize?', $this->redirects[0] );
		parse_str( (string) wp_parse_url( $this->redirects[0], PHP_URL_QUERY ), $query );
		$this->assertSame( 'https://shop.example.ch/wp-admin/admin.php?page=swiss-shipping-labels&swisslabels_nonce=nonce123', $query['return_url'] );
	}

	/**
	 * A subfolder site, or a refused start, goes back to the page with the failed notice.
	 *
	 * @return void
	 */
	public function test_handle_connect_subfolder() {
		$this->home = 'https://example.ch/shop';
		$this->page->handle_connect();
		$this->assertSame( array( 'https://shop.example.ch/wp-admin/admin.php?page=swiss-shipping-labels&swisslabels_notice=failed' ), $this->redirects );
	}

	/**
	 * A store the service cannot reach over HTTPS gets its own notice; any other refusal the failed one.
	 *
	 * @return void
	 */
	public function test_handle_connect_store_not_reachable() {
		$this->respond(
			422,
			array(
				'error' => 'x',
				'code'  => 'store_certificate',
			)
		);
		$this->respond(
			422,
			array(
				'error' => 'x',
				'code'  => 'store_unreachable',
			)
		);
		$this->respond(
			422,
			array(
				'error' => 'x',
				'code'  => 'other',
			)
		);
		$this->respond( 400, 'not json' );
		for ( $i = 0; $i < 4; $i++ ) {
			$this->page->handle_connect();
		}
		$notices = array_map(
			function ( $url ) {
				parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
				return $query['swisslabels_notice'];
			},
			$this->redirects
		);
		$this->assertSame( array( 'certificate', 'unreachable', 'failed', 'failed' ), $notices );
	}

	/**
	 * The certificate and unreachable notices name the store address and say what to fix.
	 *
	 * @return void
	 */
	public function test_render_store_not_reachable_notices() {
		$_GET['swisslabels_notice'] = 'certificate';
		$html                       = $this->capture( array( $this->page, 'render' ) );
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'The SSL certificate of https://shop.example.ch is not valid', $html );
		$_GET['swisslabels_notice'] = 'unreachable';
		$html                       = $this->capture( array( $this->page, 'render' ) );
		$this->assertStringContainsString( 'could not reach https://shop.example.ch from the internet', $html );
		$this->assertStringContainsString( 'value="swisslabels_connect"', $html, 'Connect stays so the merchant can try again' );
	}

	/**
	 * A store without HTTPS or a public domain gets an error notice and no Connect button.
	 *
	 * @return void
	 */
	public function test_render_https_and_public_problems() {
		$this->home = 'http://shop.example.ch';
		$html       = $this->capture( array( $this->page, 'render' ) );
		$this->assertStringContainsString( 'Your store address http://shop.example.ch does not use HTTPS', $html );
		$this->assertStringNotContainsString( 'value="swisslabels_connect"', $html );
		$this->home = 'https://localhost:8080';
		$html       = $this->capture( array( $this->page, 'render' ) );
		$this->assertStringContainsString( 'Your store address https://localhost:8080 is not a public domain', $html );
		$this->assertStringNotContainsString( 'value="swisslabels_connect"', $html );
	}

	/**
	 * Plain permalinks: an error notice with a link to the setting and no Connect button.
	 *
	 * @return void
	 */
	public function test_render_plain_permalinks() {
		$this->permalinks = '';
		$html             = $this->capture( array( $this->page, 'render' ) );
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'Settings &gt; Permalinks', $html );
		$this->assertStringContainsString( 'href="https://shop.example.ch/wp-admin/options-permalink.php"', $html );
		$this->assertStringNotContainsString( 'value="swisslabels_connect"', $html );
	}

	/**
	 * Users without the capability are stopped before anything happens.
	 *
	 * @return void
	 */
	public function test_handlers_require_capability() {
		$this->can = false;
		foreach ( array( 'handle_connect', 'handle_open_app', 'handle_move_site' ) as $method ) {
			try {
				$this->page->$method();
				$this->fail( 'wp_die expected' );
			} catch ( RuntimeException $e ) {
				$this->assertStringContainsString( 'permission', $e->getMessage() );
			}
		}
		$this->assertSame( array(), $this->redirects );
		$this->assertSame( array(), $this->requests );
	}

	/**
	 * The nonce is checked with the action name.
	 *
	 * @return void
	 */
	public function test_handlers_check_nonce() {
		$checked = array();
		Functions\when( 'check_admin_referer' )->alias(
			function ( $action ) use ( &$checked ) {
				$checked[] = $action;
				return 1;
			}
		);
		$this->connect();
		$this->respond( 200, array( 'code' => 'c1' ) );
		$this->page->handle_open_app();
		$this->assertSame( array( 'swisslabels_open_app' ), $checked );
		$this->assertSame( array( 'https://woo.app.swiss-shipping-labels.ch/?woo_code=c1' ), $this->redirects );
	}

	/**
	 * An order id opens that order in the app.
	 *
	 * @return void
	 */
	public function test_handle_open_app_with_order() {
		$this->connect();
		$this->respond( 200, array( 'code' => 'c1' ) );
		$_REQUEST['order'] = '42';
		$this->page->handle_open_app();
		// One order opens its details in the app (id), not the pinned list (orders).
		$this->assertSame( array( 'https://woo.app.swiss-shipping-labels.ch/?woo_code=c1&id=42' ), $this->redirects );
	}

	/**
	 * Several orders (the bulk action in a new tab) open together; bad ids are dropped, at most 100 are sent.
	 *
	 * @return void
	 */
	public function test_handle_open_app_with_several_orders() {
		$this->connect();
		$this->respond( 200, array( 'code' => 'c1' ) );
		$_REQUEST['orders'] = '3,9,0,x,' . implode( ',', range( 100, 210 ) );
		$this->page->handle_open_app();
		$this->assertStringStartsWith( 'https://woo.app.swiss-shipping-labels.ch/?woo_code=c1&orders=3,9,100,101,', $this->redirects[0] );
		$this->assertCount( 100, explode( ',', explode( 'orders=', $this->redirects[0] )[1] ) );
		unset( $_REQUEST['orders'] );
	}

	/**
	 * A failed code request goes back to the page with a notice.
	 *
	 * @return void
	 */
	public function test_handle_open_app_failure() {
		$this->page->handle_open_app();
		$this->assertSame( array( 'https://shop.example.ch/wp-admin/admin.php?page=swiss-shipping-labels&swisslabels_notice=open_failed' ), $this->redirects );
	}

	/**
	 * Other admin pages are ignored.
	 *
	 * @return void
	 */
	public function test_return_ignored_on_other_requests() {
		$this->page->maybe_finish_connect();
		$_GET = array(
			'page'    => 'other',
			'success' => '1',
		);
		$this->page->maybe_finish_connect();
		$_GET['page'] = 'swiss-shipping-labels';
		$this->can    = false;
		$this->page->maybe_finish_connect();
		$this->assertSame( array(), $this->redirects );
		$this->assertSame( array(), $this->requests );
	}

	/**
	 * A valid return with success=1 claims the secret.
	 *
	 * @return void
	 */
	public function test_return_success() {
		$this->transients[ Swisslabels_Connector::TRANSIENT ] = 'claim-key';
		$this->respond(
			200,
			array(
				'shop'            => self::SHOP,
				'connectorSecret' => 'sec',
			)
		);
		$_GET = array(
			'page'              => 'swiss-shipping-labels',
			'success'           => '1',
			'swisslabels_nonce' => 'nonce123',
		);
		$this->page->maybe_finish_connect();
		$this->assertSame( 'sec', $this->options[ Swisslabels_Connector::OPT_SECRET ] );
		$this->assertSame( array( 'https://shop.example.ch/wp-admin/admin.php?page=swiss-shipping-labels&swisslabels_notice=connected' ), $this->redirects );
	}

	/**
	 * A failing claim ends in the failed notice.
	 *
	 * @return void
	 */
	public function test_return_claim_fails() {
		$_GET = array(
			'page'              => 'swiss-shipping-labels',
			'success'           => '1',
			'swisslabels_nonce' => 'nonce123',
		);
		$this->page->maybe_finish_connect();
		$this->assertStringEndsWith( 'swisslabels_notice=failed', $this->redirects[0] );
	}

	/**
	 * A denied approval and a bad nonce never claim.
	 *
	 * @return void
	 */
	public function test_return_denied_and_bad_nonce() {
		$_GET = array(
			'page'              => 'swiss-shipping-labels',
			'success'           => '0',
			'swisslabels_nonce' => 'nonce123',
		);
		$this->page->maybe_finish_connect();
		$_GET['swisslabels_nonce'] = 'forged';
		$this->page->maybe_finish_connect();
		unset( $_GET['swisslabels_nonce'] );
		$this->page->maybe_finish_connect();
		$this->assertStringEndsWith( 'swisslabels_notice=denied', $this->redirects[0] );
		$this->assertStringEndsWith( 'swisslabels_notice=failed', $this->redirects[1] );
		$this->assertStringEndsWith( 'swisslabels_notice=failed', $this->redirects[2] );
		$this->assertSame( array(), $this->requests );
	}

	/**
	 * The page needs the capability.
	 *
	 * @return void
	 */
	public function test_render_requires_capability() {
		$this->can = false;
		$this->expectException( RuntimeException::class );
		$this->page->render();
	}

	/**
	 * A changed address: the page asks, the orders screen points to it, and only the button tells the service.
	 *
	 * @return void
	 */
	public function test_moved_store_needs_a_confirmation() {
		Functions\when( 'get_current_screen' )->justReturn( (object) array( 'id' => 'edit-shop_order' ) );
		$this->connect();
		$this->assertSame( '', $this->capture( array( $this->page, 'moved_notice' ) ) );
		$this->home = 'https://new.example.ch';
		$html       = $this->capture( array( $this->page, 'render' ) );
		$this->assertStringContainsString( 'connected on shop.example.ch and now runs on https://new.example.ch', $html );
		$this->assertStringContainsString( 'data-action="swisslabels_move_site"', $html );
		$this->assertStringContainsString( 'Check the address', $this->capture( array( $this->page, 'moved_notice' ) ) );
		$this->can = false;
		$this->assertSame( '', $this->capture( array( $this->page, 'moved_notice' ) ) );
		$this->can = true;
		$this->assertSame( array(), $this->requests, 'nothing is sent before the merchant confirms' );

		$this->respond( 409, array( 'error' => 'x' ) );
		$this->page->handle_move_site();
		$this->respond( 200, array() );
		$this->page->handle_move_site();
		$this->assertStringEndsWith( 'swisslabels_notice=move_failed', $this->redirects[0] );
		$this->assertStringEndsWith( 'swisslabels_notice=moved', $this->redirects[1] );
		$this->assertStringNotContainsString( 'swisslabels_move_site', $this->capture( array( $this->page, 'render' ) ) );
	}

	/**
	 * Not connected: Connect button, no open button, status "No".
	 *
	 * @return void
	 */
	public function test_render_not_connected() {
		$html = $this->capture( array( $this->page, 'render' ) );
		$this->assertStringContainsString( '<div class="wrap swisslabels-wrap"><div class="swisslabels-app"><header class="swisslabels-header"><h1 class="swisslabels-title"><img class="swisslabels-logo" src="https://shop.example.ch/wp-content/plugins/swiss-shipping-labels/assets/icon-128.png" alt="" width="44" height="44"><span>Swiss Shipping Labels</span></h1></header>', $html );
		$this->assertStringContainsString( '<section class="swisslabels-card">', $html );
		$this->assertStringNotContainsString( 'style=', $html );
		$this->assertStringContainsString( '>Connect</button>', $html );
		$this->assertStringContainsString( 'value="swisslabels_connect"', $html );
		$this->assertStringContainsString( 'data-action="swisslabels_connect"', $html );
		$this->assertStringNotContainsString( 'Open Swiss Shipping Labels', $html );
		$this->assertStringContainsString( '<span class="swisslabels-badge swisslabels-badge--off">Not connected</span>', $html );
		$this->assertStringContainsString( '<th scope="row">Store URL</th><td>https://shop.example.ch</td>', $html );
		$this->assertStringContainsString( '<td>' . PHP_VERSION . '</td>', $html );
		$this->assertStringContainsString( '<td>11.4.0</td>', $html );
		$this->assertStringContainsString( '<th scope="row">Edition</th><td>wporg</td>', $html );
		$this->assertStringContainsString( '<td>None</td>', $html );
		$this->assertStringContainsString( '<th scope="row">Plugin version</th><td>' . Swisslabels_Assets::VERSION . '</td>', $html );
		$this->assertStringContainsString( '<th scope="row">API endpoint</th><td><code>' . Swisslabels_Connector::DEFAULT_API . '</code></td>', $html );
		$this->assertStringContainsString( '<a href="' . Swisslabels_Connector::DEFAULT_API . '/docs/woocommerce?lang=en" target="_blank" rel="noopener noreferrer">Setup guide</a>', $html );
		$this->assertStringContainsString( '<a href="mailto:contact@swiss-shipping-labels.ch" target="_blank" rel="noopener noreferrer">Support</a>', $html );
		$this->assertStringNotContainsString( 'months free', $html );
	}

	/**
	 * The guide opens in the admin's language when the site has it, else English.
	 *
	 * @return void
	 */
	public function test_help_links_follow_the_admin_language() {
		$this->locale = 'de_CH';
		$this->assertStringContainsString( '/docs/woocommerce?lang=de"', $this->capture( array( $this->page, 'render' ) ) );
		$this->locale = 'it_IT';
		$this->assertStringContainsString( '/docs/woocommerce?lang=it"', $this->capture( array( $this->page, 'render' ) ) );
		$this->locale = 'es_ES';
		$this->assertStringContainsString( '/docs/woocommerce?lang=en"', $this->capture( array( $this->page, 'render' ) ) );
	}

	/**
	 * Connected: Reconnect and Open buttons, the last error, a notice.
	 *
	 * @return void
	 */
	public function test_render_connected_with_error_and_notice() {
		$this->connect();
		$this->options[ Swisslabels_Connector::OPT_ERROR ] = 'The service answered HTTP 500';
		$_GET['swisslabels_notice']                        = 'connected';
		$html = $this->capture( array( $this->page, 'render' ) );
		$this->assertStringContainsString( 'swisslabels_confirm_reconnect=1">Reconnect</a>', $html );
		$this->assertStringNotContainsString( 'value="swisslabels_connect"', $html );
		$this->assertLessThan( strpos( $html, '>Reconnect</a>' ), strpos( $html, 'Open Swiss Shipping Labels</button>' ), 'Open comes first' );
		$this->assertStringContainsString( 'target="_blank"', $html );
		$this->assertStringContainsString( 'notice-success', $html );
		$this->assertStringContainsString( '<span class="swisslabels-badge">Connected</span>', $html );
		$this->assertStringContainsString( '<td>https://shop.example.ch <small>' . self::SHOP . '</small></td>', $html );
		$this->assertStringContainsString( '<td>7.2</td>', $html );
		$this->assertStringContainsString( 'The service answered HTTP 500', $html );
		$this->assertStringContainsString( '<a href="' . Swisslabels_Connector::DEFAULT_API . '/support" target="_blank" rel="noopener noreferrer">Support</a>', $html );
	}

	/**
	 * Reconnect first asks: it says what happens and when to do it, then offers
	 * "Yes, reconnect" (the real connect form) and Cancel, without the Open button.
	 *
	 * @return void
	 */
	public function test_reconnect_asks_first() {
		$this->connect();
		$_GET['swisslabels_confirm_reconnect'] = '1';
		$html                                  = $this->capture( array( $this->page, 'render' ) );
		unset( $_GET['swisslabels_confirm_reconnect'] );
		$this->assertStringContainsString( '<div class="swisslabels-reconnect"><p><strong>Reconnect this store?</strong></p>', $html );
		$this->assertStringContainsString( 'Your shop, labels, settings and plan stay as they are.', $html );
		$this->assertStringContainsString( 'Only reconnect when something is wrong', $html );
		$this->assertStringContainsString( 'value="swisslabels_connect"', $html );
		$this->assertStringContainsString( '>Yes, reconnect</button>', $html );
		$this->assertStringContainsString( 'href="https://shop.example.ch/wp-admin/admin.php?page=swiss-shipping-labels">Cancel</a>', $html );
		$this->assertStringNotContainsString( 'Open Swiss Shipping Labels</button>', $html );
	}

	/**
	 * Without a connection the confirm flag is ignored and Connect shows directly.
	 *
	 * @return void
	 */
	public function test_reconnect_confirm_needs_a_connection() {
		$_GET['swisslabels_confirm_reconnect'] = '1';
		$html                                  = $this->capture( array( $this->page, 'render' ) );
		unset( $_GET['swisslabels_confirm_reconnect'] );
		$this->assertStringNotContainsString( 'Reconnect this store?', $html );
		$this->assertStringContainsString( '>Connect</button>', $html );
	}

	/**
	 * A subfolder site gets an error notice and no Connect button.
	 *
	 * @return void
	 */
	public function test_render_subfolder() {
		$this->home = 'https://example.ch/shop';
		$html       = $this->capture( array( $this->page, 'render' ) );
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'subfolder', $html );
		$this->assertStringNotContainsString( 'value="swisslabels_connect"', $html );
	}

	/**
	 * An unknown notice key prints nothing.
	 *
	 * @return void
	 */
	public function test_render_unknown_notice() {
		$_GET['swisslabels_notice'] = 'whatever';
		$html                       = $this->capture( array( $this->page, 'render' ) );
		$this->assertStringNotContainsString( 'class="notice', $html );
	}

	/**
	 * The connected page offers Delete my data now as a link to a confirm step; nothing is sent from there.
	 *
	 * @return void
	 */
	public function test_delete_card_asks_first() {
		$this->connect();
		$html = $this->capture( array( $this->page, 'render' ) );
		$this->assertStringContainsString( 'deleted 30 days after you uninstall the plugin, or right away with Delete my data now. A customer record is kept.', $html );
		$this->assertStringContainsString( 'href="https://shop.example.ch/wp-admin/admin.php?page=swiss-shipping-labels&swisslabels_confirm_delete=1">Delete my data now</a>', $html );
		$this->assertLessThan( strpos( $html, 'Delete my data now' ), strpos( $html, '>Status<' ), 'the delete card comes after the status' );
		$this->assertStringNotContainsString( 'value="swisslabels_delete_now"', $html );
		$this->assertSame( array(), $this->requests );
	}

	/**
	 * The confirm step has the nonce form and a way back; a disconnected store has no delete card at all.
	 *
	 * @return void
	 */
	public function test_delete_confirm_step_and_not_connected() {
		$this->connect();
		$_GET['swisslabels_confirm_delete'] = '1';
		$html                               = $this->capture( array( $this->page, 'render' ) );
		$this->assertStringContainsString( 'Delete all labels, settings and connection data of this store now? This cannot be undone.', $html );
		$this->assertStringContainsString( 'value="swisslabels_delete_now"', $html );
		$this->assertStringContainsString( 'data-action="swisslabels_delete_now"', $html );
		$this->assertStringContainsString( '>Yes, delete my data now</button>', $html );
		$this->assertStringContainsString( '>Cancel</a>', $html );

		$this->options = array();
		$this->assertStringNotContainsString( 'swisslabels-delete', $this->capture( array( $this->page, 'render' ) ) );
	}

	/**
	 * The confirmed delete calls the service, then forgets the connection.
	 *
	 * @return void
	 */
	public function test_handle_delete_now() {
		$this->connect();
		$this->respond( 202, array( 'queued' => true ) );
		$this->page->handle_delete_now();
		$this->assertSame( 'https://woo.app.swiss-shipping-labels.ch/api/woo/delete-now', $this->requests[0]['url'] );
		$this->assertArrayHasKey( 'X-SSL-Signature', $this->requests[0]['args']['headers'] );
		$this->assertSame( array(), $this->options );
		$this->assertSame( array( 'https://shop.example.ch/wp-admin/admin.php?page=swiss-shipping-labels&swisslabels_notice=deleted' ), $this->redirects );
	}

	/**
	 * A refused delete keeps the connection so the merchant can try again.
	 *
	 * @return void
	 */
	public function test_handle_delete_now_failure_keeps_the_connection() {
		$this->connect();
		$this->respond( 500, array( 'error' => 'down' ) );
		$this->page->handle_delete_now();
		$this->assertSame( self::SHOP, $this->options[ Swisslabels_Connector::OPT_SHOP ] );
		$this->assertSame( array( 'https://shop.example.ch/wp-admin/admin.php?page=swiss-shipping-labels&swisslabels_notice=delete_failed' ), $this->redirects );
	}

	/**
	 * The delete needs the capability.
	 *
	 * @return void
	 */
	public function test_handle_delete_now_requires_capability() {
		$this->connect();
		$this->can = false;
		$this->expectExceptionMessage( 'wp_die' );
		$this->page->handle_delete_now();
	}

	/**
	 * Notices after the delete.
	 *
	 * @return void
	 */
	public function test_delete_notices() {
		$_GET['swisslabels_notice'] = 'deleted';
		$this->assertStringContainsString( 'notice-success', $this->capture( array( $this->page, 'render' ) ) );
		$_GET['swisslabels_notice'] = 'delete_failed';
		$this->assertStringContainsString( 'could not be deleted', $this->capture( array( $this->page, 'render' ) ) );
	}
}
