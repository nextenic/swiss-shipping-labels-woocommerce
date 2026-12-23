<?php
/**
 * Runs when the plugin is deleted: tells the service, then removes local data.
 * Deactivating the plugin does nothing remote.
 *
 * @package Swiss_Shipping_Labels
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/class-connector.php';

$swisslabels_connector = new Swisslabels_Connector();
// Only the original production site tells the service: a staging copy carries the same secret.
if ( $swisslabels_connector->is_original_site() ) {
	$swisslabels_connector->signed_post( '/api/woo/uninstall' );
}
$swisslabels_connector->purge();
