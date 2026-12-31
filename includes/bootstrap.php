<?php
/**
 * Loads the classes and registers the hooks. Required by the main plugin file
 * once, after its check for a second active copy.
 *
 * @package Swiss_Shipping_Labels
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/channel.php';
require_once __DIR__ . '/class-connector.php';
require_once __DIR__ . '/class-assets.php';
require_once __DIR__ . '/class-admin-page.php';
require_once __DIR__ . '/class-setup-notice.php';
require_once __DIR__ . '/class-order-actions.php';
require_once __DIR__ . '/class-labels-dialog.php';
require_once __DIR__ . '/class-privacy.php';
require_once __DIR__ . '/class-translations.php';

/**
 * Registers all hooks. Runs when WooCommerce has loaded, so WooCommerce is active.
 *
 * @return void
 */
function swisslabels_boot() {
	$connector = new Swisslabels_Connector();
	$page      = new Swisslabels_Admin_Page( $connector );
	$page->register();
	( new Swisslabels_Translations( dirname( __DIR__ ) . '/languages/' ) )->register();
	( new Swisslabels_Order_Actions( $connector ) )->register();
	( new Swisslabels_Labels_Dialog( $connector ) )->register();
	( new Swisslabels_Privacy( $connector ) )->register();
	( new Swisslabels_Assets( $page ) )->register();
	( new Swisslabels_Setup_Notice( $connector ) )->register();
	// Before WooCommerce 6.4 the Task class has another shape (no constructor, or an abstract parent id).
	if ( version_compare( WC_VERSION, '6.4', '>=' ) && class_exists( '\Automattic\WooCommerce\Admin\Features\OnboardingTasks\Task' ) ) {
		require_once __DIR__ . '/class-task.php';
		Swisslabels_Task::register( $connector );
	}
}

/**
 * Declares HPOS and block cart and checkout compatibility. WooCommerce before 7.1 has neither to declare.
 *
 * @return void
 */
function swisslabels_declare_compatibility() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', SWISSLABELS_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', SWISSLABELS_FILE, true );
	}
}

add_action( 'woocommerce_loaded', 'swisslabels_boot' );
add_action( 'before_woocommerce_init', 'swisslabels_declare_compatibility' );
