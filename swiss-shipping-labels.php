<?php
/**
 * Plugin Name:          Labels for Swiss Post & WooCommerce
 * Plugin URI:           https://swiss-shipping-labels.ch
 * Description:          Swiss Post shipping labels for WooCommerce: parcel labels, WebStamps and tracking. Schweizerische Post: Versandetiketten, Paketetiketten, Post Labels. La Poste Suisse : étiquettes d'expédition et de colis. Posta Svizzera: etichette di spedizione e per pacchi.
 * Version:              1.0.1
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

// A second copy (for example the release and a dev build, in two folders) is
// active: its classes and functions are already loaded, so this one stays off.
if ( defined( 'SWISSLABELS_FILE' ) ) {
	add_action(
		'admin_notices',
		static function () {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Swiss Shipping Labels is active twice, for example the release and a dev build. Only the first one runs. Deactivate the other one.', 'swiss-shipping-labels' ) . '</p></div>';
		}
	);
	return;
}
define( 'SWISSLABELS_FILE', __FILE__ );

require_once __DIR__ . '/includes/bootstrap.php';
