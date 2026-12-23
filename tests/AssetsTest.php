<?php
/**
 * Tests for Swisslabels_Assets.
 *
 * @package Swiss_Shipping_Labels
 */

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Automattic\WooCommerce\Admin\Features\OnboardingTasks\TaskLists;

/**
 * Asset loading per screen.
 */
class AssetsTest extends Swisslabels_WP_Test_Case {

	/**
	 * Assets for an admin page whose menu returned the given hook suffix.
	 *
	 * @param string $suffix Hook suffix.
	 * @return Swisslabels_Assets
	 */
	private function assets( $suffix ) {
		Functions\when( 'add_menu_page' )->justReturn( $suffix );
		Functions\when( 'add_submenu_page' )->justReturn( '' );
		$page = new Swisslabels_Admin_Page( new Swisslabels_Connector() );
		$page->add_menu();
		return new Swisslabels_Assets( $page );
	}

	/**
	 * Hook is registered.
	 *
	 * @return void
	 */
	public function test_register() {
		$assets = $this->assets( '' );
		$assets->register();
		$this->assertNotFalse( has_action( 'admin_enqueue_scripts', array( $assets, 'enqueue' ) ) );
	}

	/**
	 * Stylesheet only on our page and the two orders screens.
	 *
	 * @dataProvider style_screens
	 * @param string $id Screen id.
	 * @return void
	 */
	public function test_style_on_orders_screens( $id ) {
		Functions\when( 'get_current_screen' )->justReturn( (object) array( 'id' => $id ) );
		Functions\expect( 'wp_enqueue_style' )->once()->with( 'swisslabels-admin', 'https://shop.example.ch/wp-content/plugins/swiss-shipping-labels/assets/admin.css', array(), '1.0.1' );
		Functions\expect( 'wp_enqueue_script' )->never();
		$this->assets( 'woocommerce_page_x' )->enqueue( 'dashboard' );
	}

	/**
	 * Screen ids.
	 *
	 * @return array
	 */
	public function style_screens() {
		return array(
			array( 'woocommerce_page_wc-orders' ),
			array( 'edit-shop_order' ),
			array( 'shop_order' ),
		);
	}

	/**
	 * Our page is recognised by the hook suffix add_menu_page() returned, whatever the title.
	 *
	 * @return void
	 */
	public function test_style_on_our_page_by_hook_suffix() {
		Functions\when( 'get_current_screen' )->justReturn( (object) array( 'id' => 'woo-commerce_page_swiss-shipping-labels' ) );
		Functions\expect( 'wp_enqueue_style' )->once()->with( 'swisslabels-admin', 'https://shop.example.ch/wp-content/plugins/swiss-shipping-labels/assets/admin.css', array(), '1.0.1' );
		$this->assets( 'woo-commerce_page_swiss-shipping-labels' )->enqueue( 'woo-commerce_page_swiss-shipping-labels' );
	}

	/**
	 * Script and stylesheet on the Plugins screen.
	 *
	 * @return void
	 */
	public function test_script_on_plugins_screen() {
		Functions\when( 'get_current_screen' )->justReturn( (object) array( 'id' => 'plugins' ) );
		Functions\expect( 'wp_enqueue_style' )->once()->with( 'swisslabels-admin', 'https://shop.example.ch/wp-content/plugins/swiss-shipping-labels/assets/admin.css', array(), '1.0.1' );
		Functions\expect( 'wp_enqueue_script' )->once()->with( 'swisslabels-notice', 'https://shop.example.ch/wp-content/plugins/swiss-shipping-labels/assets/notice.js', array(), '1.0.1', true );
		$this->assets( 'woocommerce_page_x' )->enqueue( 'dashboard' );
	}

	/**
	 * The menu logo is sized to 20 px on every admin screen.
	 *
	 * @return void
	 */
	public function test_menu_logo_size_on_every_screen() {
		Functions\when( 'get_current_screen' )->justReturn( (object) array( 'id' => 'dashboard' ) );
		$calls = array();
		Functions\when( 'wp_add_inline_style' )->alias(
			static function ( $handle, $css ) use ( &$calls ) {
				$calls[] = array( $handle, $css );
			}
		);
		$this->assets( 'woocommerce_page_x' )->enqueue( 'dashboard' );
		$this->assertSame( array( array( 'admin-menu', '#adminmenu .toplevel_page_swiss-shipping-labels .wp-menu-image img{width:20px;height:20px;padding-top:7px;opacity:1}' ) ), $calls );
		$size = getimagesize( dirname( __DIR__ ) . '/assets/icon-128.png' );
		$this->assertGreaterThanOrEqual( 120, min( $size[0], $size[1] ), 'at least 6 times the 20 px it is shown at' );
	}

	/**
	 * Nothing elsewhere, also without a screen.
	 *
	 * @return void
	 */
	public function test_nothing_on_other_screens() {
		Functions\expect( 'wp_enqueue_style' )->never();
		Functions\expect( 'wp_enqueue_script' )->never();
		Functions\when( 'get_current_screen' )->justReturn( null );
		$this->assets( 'woocommerce_page_x' )->enqueue( 'dashboard' );
		Functions\when( 'get_current_screen' )->justReturn( (object) array( 'id' => 'dashboard' ) );
		$this->assets( 'woocommerce_page_x' )->enqueue( 'dashboard' );
		$this->assertTrue( true );
	}

	/**
	 * The files exist in the plugin folder.
	 *
	 * @return void
	 */
	public function test_asset_files_exist() {
		foreach ( array( 'admin.css', 'dialog.js', 'notice.js', 'icon-64.png', 'icon-128.png' ) as $file ) {
			$this->assertFileExists( dirname( __DIR__ ) . '/assets/' . $file );
		}
	}

	/**
	 * Every plural string of the dialog script is in the .pot and has both forms in each .po.
	 *
	 * @return void
	 */
	public function test_dialog_plural_strings_are_in_the_language_files() {
		$languages = dirname( __DIR__ ) . '/languages/';
		preg_match_all( "/_n\\( '([^']+)', '([^']+)'/", file_get_contents( dirname( __DIR__ ) . '/assets/dialog.js' ), $found, PREG_SET_ORDER );
		$this->assertNotEmpty( $found );
		foreach ( $found as $strings ) {
			$entry = 'msgid "' . $strings[1] . "\"\nmsgid_plural \"" . $strings[2] . '"';
			$this->assertStringContainsString( $entry, file_get_contents( $languages . 'swiss-shipping-labels.pot' ) );
			foreach ( array( 'de_CH', 'fr_CH', 'it_CH' ) as $locale ) {
				$po = file_get_contents( $languages . 'swiss-shipping-labels-' . $locale . '.po' );
				$this->assertMatchesRegularExpression( '/' . preg_quote( $entry, '/' ) . '\nmsgstr\[0\] "[^"]+"\nmsgstr\[1\] "[^"]+"/', $po );
			}
		}
	}
}
