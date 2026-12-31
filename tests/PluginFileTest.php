<?php
/**
 * Tests for the main plugin file and uninstall.php.
 *
 * @package Swiss_Shipping_Labels
 */

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

/**
 * Bootstrap functions, compatibility declarations and uninstall.
 */
class PluginFileTest extends Swisslabels_WP_Test_Case {

	/**
	 * Loads the main file and registers the hooks.
	 *
	 * @return void
	 */
	public function test_main_file_hooks_boot_and_compatibility() {
		require_once dirname( __DIR__ ) . '/swiss-shipping-labels.php';
		$this->assertNotFalse( has_action( 'woocommerce_loaded', 'swisslabels_boot' ) );
		$this->assertNotFalse( has_action( 'before_woocommerce_init', 'swisslabels_declare_compatibility' ) );

		swisslabels_boot();
		$this->assertNotFalse( has_action( 'admin_menu' ) );
		$this->assertNotFalse( has_filter( 'bulk_actions-edit-shop_order' ) );
		$this->assertNotFalse( has_filter( 'wp_privacy_personal_data_erasers' ) );
		$this->assertNotFalse( has_action( 'admin_enqueue_scripts' ) );
		$this->assertNotFalse( has_action( 'admin_notices' ) );
		$this->assertNotFalse( has_action( 'init' ) );
		$this->assertTrue( class_exists( 'Swisslabels_Task' ) );

		FeaturesUtil::$calls = array();
		swisslabels_declare_compatibility();
		$this->assertSame( array( 'custom_order_tables', 'cart_checkout_blocks' ), array_column( FeaturesUtil::$calls, 0 ) );
		$this->assertSame( array( true, true ), array_column( FeaturesUtil::$calls, 2 ) );
	}

	/**
	 * A second active copy (release and dev build) loads nothing and shows an error notice.
	 *
	 * @return void
	 */
	public function test_second_copy_stays_off_with_a_notice() {
		require_once dirname( __DIR__ ) . '/swiss-shipping-labels.php';
		$this->assertTrue( defined( 'SWISSLABELS_FILE' ) );

		$html = null;
		Actions\expectAdded( 'admin_notices' )->once()->with( Mockery::type( 'Closure' ) )->whenHappen(
			static function ( $notice ) use ( &$html ) {
				ob_start();
				$notice();
				$html = ob_get_clean();
			}
		);
		Actions\expectAdded( 'woocommerce_loaded' )->never();
		include dirname( __DIR__ ) . '/swiss-shipping-labels.php';
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'active twice', $html );
	}

	/**
	 * An update keeps the store connected: the connection stays under the option names every release used,
	 * and only deleting the plugin (uninstall.php) removes it. WordPress deactivates a plugin while it updates it.
	 *
	 * @return void
	 */
	public function test_an_update_keeps_the_connection() {
		$this->options = array(
			'swisslabels_connector_secret' => 'secret-of-1.0.0',
			'swisslabels_shop_id'          => self::SHOP,
			'swisslabels_site_host'        => 'shop.example.ch',
		);
		$connector     = new Swisslabels_Connector();
		$this->assertTrue( $connector->is_connected() );
		$this->assertTrue( $connector->is_original_site() );
		foreach ( array_merge( array( dirname( __DIR__ ) . '/swiss-shipping-labels.php' ), glob( dirname( __DIR__ ) . '/includes/*.php' ) ) as $file ) {
			$this->assertDoesNotMatchRegularExpression( '/register_(deactivation|uninstall)_hook|deactivate_/', file_get_contents( $file ), $file );
		}
	}

	/**
	 * The plugin header declares the required versions.
	 *
	 * @return void
	 */
	public function test_plugin_header() {
		$header = file_get_contents( dirname( __DIR__ ) . '/swiss-shipping-labels.php' );
		$this->assertStringContainsString( 'Requires PHP:         7.4', $header );
		$this->assertStringContainsString( 'Requires at least:    5.0', $header );
		$this->assertStringContainsString( 'WC requires at least:', $header );
		$this->assertStringContainsString( 'WC tested up to:', $header );
		$this->assertStringContainsString( 'Requires Plugins:     woocommerce', $header );
	}

	/**
	 * Uninstall posts to the service and then removes the local data.
	 *
	 * @return void
	 */
	public function test_uninstall_signed_post_then_purge() {
		define( 'WP_UNINSTALL_PLUGIN', 'swiss-shipping-labels/swiss-shipping-labels.php' );
		$this->connect();
		$this->options[ Swisslabels_Connector::OPT_ERROR ] = 'x';
		$this->respond( 202, array( 'queued' => true ) );

		require dirname( __DIR__ ) . '/uninstall.php';

		$this->assertSame( 'https://woo.app.swiss-shipping-labels.ch/api/woo/uninstall', $this->requests[0]['url'] );
		$this->assertArrayHasKey( 'X-SSL-Signature', $this->requests[0]['args']['headers'] );
		$this->assertSame( array(), $this->options );
	}

	/**
	 * A staging copy or another host removes the local data but never calls the service.
	 *
	 * @return void
	 */
	public function test_uninstall_on_staging_copy_sends_nothing() {
		defined( 'WP_UNINSTALL_PLUGIN' ) || define( 'WP_UNINSTALL_PLUGIN', 'swiss-shipping-labels/swiss-shipping-labels.php' );
		foreach ( array( 'staging', 'host' ) as $case ) {
			$this->connect();
			'staging' === $case ? $this->environment = 'staging' : $this->home = 'https://staging.example.ch';

			require dirname( __DIR__ ) . '/uninstall.php';

			$this->assertSame( array(), $this->requests, $case );
			$this->assertSame( array(), $this->options, $case );
			$this->environment = 'production';
			$this->home        = 'https://shop.example.ch';
		}
	}
}
