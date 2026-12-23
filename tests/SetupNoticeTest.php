<?php
/**
 * Tests for Swisslabels_Setup_Notice.
 *
 * @package Swiss_Shipping_Labels
 */

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Automattic\WooCommerce\Admin\Features\OnboardingTasks\TaskLists;

require_once dirname( __DIR__ ) . '/includes/class-admin-page.php';
require_once dirname( __DIR__ ) . '/includes/class-setup-notice.php';

/**
 * Plugins screen notice and its dismissal.
 */
class SetupNoticeTest extends Swisslabels_WP_Test_Case {

	/**
	 * Class under test.
	 *
	 * @var Swisslabels_Setup_Notice
	 */
	private $notice;

	/**
	 * Stored user meta.
	 *
	 * @var array
	 */
	private $meta = array();

	/**
	 * Creates the object and stubs the screen and user meta.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->meta   = array();
		$this->notice = new Swisslabels_Setup_Notice( new Swisslabels_Connector() );
		Functions\when( 'get_current_screen' )->justReturn( (object) array( 'id' => 'plugins' ) );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'get_user_meta' )->alias( fn( $user, $key ) => $this->meta[ $user ][ $key ] ?? '' );
		Functions\when( 'update_user_meta' )->alias(
			function ( $user, $key, $value ) {
				$this->meta[ $user ][ $key ] = $value;
			}
		);
	}

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function test_register() {
		$this->notice->register();
		$this->assertNotFalse( has_action( 'admin_notices', array( $this->notice, 'render' ) ) );
		$this->assertNotFalse( has_action( 'wp_ajax_swisslabels_dismiss_notice', array( $this->notice, 'dismiss' ) ) );
	}

	/**
	 * Standard notice markup, no brand classes.
	 *
	 * @return void
	 */
	public function test_render_when_not_connected() {
		$html = $this->capture( array( $this->notice, 'render' ) );
		$this->assertStringContainsString( 'class="notice notice-info is-dismissible swisslabels-setup-notice"', $html );
		$this->assertStringContainsString( 'Connect Swiss Shipping Labels to create Swiss Post labels.', $html );
		$this->assertStringContainsString( 'class="button button-primary" href="https://shop.example.ch/wp-admin/admin.php?page=swiss-shipping-labels">Connect</a>', $html );
		$this->assertStringContainsString( 'data-nonce="nonce123"', $html );
		$this->assertStringNotContainsString( 'swisslabels-badge', $html );
	}

	/**
	 * Hidden when connected, dismissed, on other screens, without screen or capability.
	 *
	 * @return void
	 */
	public function test_render_hidden() {
		$this->can = false;
		$this->assertSame( '', $this->capture( array( $this->notice, 'render' ) ) );
		$this->can = true;

		Functions\when( 'get_current_screen' )->justReturn( (object) array( 'id' => 'dashboard' ) );
		$this->assertSame( '', $this->capture( array( $this->notice, 'render' ) ) );
		Functions\when( 'get_current_screen' )->justReturn( null );
		$this->assertSame( '', $this->capture( array( $this->notice, 'render' ) ) );
		Functions\when( 'get_current_screen' )->justReturn( (object) array( 'id' => 'plugins' ) );

		$this->meta[7][ Swisslabels_Setup_Notice::META ] = 1;
		$this->assertSame( '', $this->capture( array( $this->notice, 'render' ) ) );
		$this->meta = array();

		$this->connect();
		$this->assertSame( '', $this->capture( array( $this->notice, 'render' ) ) );
	}

	/**
	 * Dismissal is stored for the current user after the nonce check.
	 *
	 * @return void
	 */
	public function test_dismiss() {
		Functions\expect( 'check_ajax_referer' )->once()->with( 'swisslabels_dismiss_notice' );
		Functions\expect( 'wp_send_json_success' )->once();
		$this->notice->dismiss();
		$this->assertSame( 1, $this->meta[7][ Swisslabels_Setup_Notice::META ] );
	}

	/**
	 * Without the capability nothing is stored.
	 *
	 * @return void
	 */
	public function test_dismiss_requires_capability() {
		$this->can = false;
		Functions\when( 'check_ajax_referer' )->justReturn( 1 );
		Functions\expect( 'wp_send_json_error' )->once()->with( null, 403 )->andReturnUsing(
			function () {
				throw new RuntimeException( 'stop' );
			}
		);
		try {
			$this->notice->dismiss();
			$this->fail( 'expected stop' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( array(), $this->meta );
		}
	}
}
