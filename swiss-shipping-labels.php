<?php
/**
 * Plugin Name:          Swiss Shipping Labels – Parcel Labels for Swiss Post and WooCommerce
 * Plugin URI:           https://swiss-shipping-labels.ch
 * Description:          Connects WooCommerce to the Swiss Shipping Labels service to create Swiss Post parcel labels and WebStamps.
 * Version:              1.0.0
 * Requires at least:    7.0
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 10.0
 * WC tested up to:      11.4
 * Author:               Nextenic GmbH
 * Author URI:           https://www.nextenic.com
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          swiss-shipping-labels
 * Domain Path:          /languages
 *
 * @package Swiss_Shipping_Labels
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/includes/channel.php';
require_once __DIR__ . '/includes/class-connector.php';
require_once __DIR__ . '/includes/class-assets.php';
require_once __DIR__ . '/includes/class-admin-page.php';
require_once __DIR__ . '/includes/class-setup-notice.php';
require_once __DIR__ . '/includes/class-order-actions.php';
require_once __DIR__ . '/includes/class-labels-dialog.php';
require_once __DIR__ . '/includes/class-privacy.php';

/**
 * Registers all hooks. Runs when WooCommerce has loaded, so WooCommerce is active.
 *
 * @return void
 */
function swisslabels_boot() {
	$connector = new Swisslabels_Connector();
	$page      = new Swisslabels_Admin_Page( $connector );
	$page->register();
	( new Swisslabels_Order_Actions( $connector ) )->register();
	( new Swisslabels_Labels_Dialog( $connector ) )->register();
	( new Swisslabels_Privacy( $connector ) )->register();
	( new Swisslabels_Assets( $page ) )->register();
	( new Swisslabels_Setup_Notice( $connector ) )->register();
	if ( class_exists( '\Automattic\WooCommerce\Admin\Features\OnboardingTasks\Task' ) ) {
		require_once __DIR__ . '/includes/class-task.php';
		Swisslabels_Task::register( $connector );
	}
}

/**
 * Declares HPOS and block cart and checkout compatibility.
 *
 * @return void
 */
function swisslabels_declare_compatibility() {
	\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
	\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
}

add_action( 'woocommerce_loaded', 'swisslabels_boot' );
add_action( 'before_woocommerce_init', 'swisslabels_declare_compatibility' );
