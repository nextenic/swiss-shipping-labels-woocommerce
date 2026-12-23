<?php
/**
 * Build channel: 'wporg' (WordPress.org zip, Stripe billing) or 'woocommerce'
 * (WooCommerce Marketplace zip). SWISSLABELS_BUILD is '' for the release zips
 * and a label such as 'dev' for a test build (bin/build-zip.py --label), which
 * the admin page shows. bin/build-zip.py rewrites both values below.
 *
 * @package Swiss_Shipping_Labels
 */

defined( 'ABSPATH' ) || exit;

define( 'SWISSLABELS_CHANNEL', 'wporg' );
define( 'SWISSLABELS_BUILD', '' );
