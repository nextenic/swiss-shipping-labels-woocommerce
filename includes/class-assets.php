<?php
/**
 * Admin CSS and JS, loaded only on our screens.
 *
 * @package Swiss_Shipping_Labels
 */

defined( 'ABSPATH' ) || exit;

/**
 * Enqueues assets/admin.css (our page and the orders screens) and assets/notice.js (Plugins screen).
 */
class Swisslabels_Assets {

	// shortcut: version string is typed here too, bump it with the plugin header.
	const VERSION = '1.0.1';

	/**
	 * Screens that get admin.css besides our page: HPOS orders, legacy orders, Plugins (setup notice).
	 */
	const STYLE_SCREENS = array( 'woocommerce_page_wc-orders', 'edit-shop_order', 'shop_order', 'plugins' );

	/**
	 * Our admin page.
	 *
	 * @var Swisslabels_Admin_Page
	 */
	private $page;

	/**
	 * Constructor.
	 *
	 * @param Swisslabels_Admin_Page $page Admin page, source of the hook suffix.
	 */
	public function __construct( Swisslabels_Admin_Page $page ) {
		$this->page = $page;
	}

	/**
	 * URL of a file in assets/.
	 *
	 * @param string $file File name.
	 * @return string
	 */
	public static function url( $file ) {
		return plugins_url( 'assets/' . $file, dirname( __DIR__ ) . '/swiss-shipping-labels.php' );
	}

	/**
	 * Registers the hook.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Enqueues what the current screen needs.
	 *
	 * @param string $hook_suffix Hook suffix of the current admin page.
	 * @return void
	 */
	public function enqueue( $hook_suffix ) {
		// The menu logo (128 px, sharp on every screen) is shown at 20 px in full color.
		wp_add_inline_style( 'admin-menu', '#adminmenu .toplevel_page_swiss-shipping-labels .wp-menu-image img{width:20px;height:20px;padding-top:7px;opacity:1}' );
		$screen = get_current_screen();
		$id     = $screen ? $screen->id : '';
		if ( ( '' !== $this->page->hook_suffix() && $hook_suffix === $this->page->hook_suffix() ) || in_array( $id, self::STYLE_SCREENS, true ) ) {
			wp_enqueue_style( 'swisslabels-admin', self::url( 'admin.css' ), array(), self::VERSION );
		}
		if ( 'plugins' === $id ) {
			wp_enqueue_script( 'swisslabels-notice', self::url( 'notice.js' ), array(), self::VERSION, true );
		}
	}
}
