<?php
/**
 * WooCommerce > Swiss Shipping Labels admin page.
 *
 * @package Swiss_Shipping_Labels
 */

defined( 'ABSPATH' ) || exit;

/**
 * Connect, open the app, delete the stored data and show the status of the connection.
 */
class Swisslabels_Admin_Page {

	/**
	 * Orders the app can be opened with at once.
	 */
	const MAX_OPEN_ORDERS = 100;

	const SLUG          = 'swiss-shipping-labels';
	const CAP           = 'manage_woocommerce';
	const SUPPORT_EMAIL = 'contact@swiss-shipping-labels.ch';

	/**
	 * Connector.
	 *
	 * @var Swisslabels_Connector
	 */
	private $connector;

	/**
	 * Hook suffix returned by add_submenu_page(), empty until the menu is added.
	 *
	 * @var string
	 */
	private $hook_suffix = '';

	/**
	 * Constructor.
	 *
	 * @param Swisslabels_Connector $connector Connector.
	 */
	public function __construct( Swisslabels_Connector $connector ) {
		$this->connector = $connector;
	}

	/**
	 * Registers the hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'maybe_finish_connect' ) );
		add_action( 'admin_notices', array( $this, 'moved_notice' ) );
		add_action( 'admin_post_swisslabels_move_site', array( $this, 'handle_move_site' ) );
		add_action( 'admin_post_swisslabels_connect', array( $this, 'handle_connect' ) );
		add_action( 'admin_post_swisslabels_open_app', array( $this, 'handle_open_app' ) );
		add_action( 'admin_post_swisslabels_delete_now', array( $this, 'handle_delete_now' ) );
		add_action( 'admin_post_swisslabels_auto_update', array( $this, 'handle_auto_update' ) );
		add_filter( 'allowed_redirect_hosts', array( $this, 'allow_api_host' ) );
	}

	/**
	 * Menu and page title, with the build label of a test build ("Swiss Shipping Labels (DEV)").
	 *
	 * @param string $build Build label, SWISSLABELS_BUILD.
	 * @return string
	 */
	public static function title( $build = SWISSLABELS_BUILD ) {
		$name = __( 'Swiss Shipping Labels', 'swiss-shipping-labels' );
		return '' === $build ? $name : $name . ' (' . strtoupper( $build ) . ')';
	}

	/**
	 * Label shown as a red badge after the page heading of a test build ("DEV"), empty for the release.
	 *
	 * @param string $build Build label, SWISSLABELS_BUILD.
	 * @return string
	 */
	public static function build_label( $build = SWISSLABELS_BUILD ) {
		return strtoupper( $build );
	}

	/**
	 * Adds the page as its own menu after Marketing, and a link to it under WooCommerce.
	 *
	 * @return void
	 */
	public function add_menu() {
		$this->hook_suffix = (string) add_menu_page(
			self::title(),
			self::title(),
			self::CAP,
			self::SLUG,
			array( $this, 'render' ),
			Swisslabels_Assets::url( 'icon-128.png' ),
			'58.6'
		);
		add_submenu_page( 'woocommerce', self::title(), self::title(), self::CAP, 'admin.php?page=' . self::SLUG );
	}

	/**
	 * Hook suffix of our page, for admin_enqueue_scripts.
	 *
	 * @return string
	 */
	public function hook_suffix() {
		return $this->hook_suffix;
	}

	/**
	 * Lets wp_safe_redirect() send the browser to the service.
	 *
	 * @param string[] $hosts Allowed redirect hosts.
	 * @return string[]
	 */
	public function allow_api_host( $hosts ) {
		$hosts[] = wp_parse_url( $this->connector->api_base(), PHP_URL_HOST );
		return $hosts;
	}

	/**
	 * Connect button: sends the merchant to the WooCommerce authorize page.
	 *
	 * @return void
	 */
	public function handle_connect() {
		$this->guard( 'swisslabels_connect' );
		$return_url = add_query_arg( 'swisslabels_nonce', wp_create_nonce( 'swisslabels_return' ), $this->page_url() );
		$url        = $this->connector->start_connect( $return_url );
		$this->redirect( '' === $url ? add_query_arg( 'swisslabels_notice', $this->start_failure(), $this->page_url() ) : $url );
	}

	/**
	 * The notice for a refused connect start: the service says when the store does not answer over HTTPS.
	 *
	 * @return string certificate, unreachable or failed.
	 */
	private function start_failure() {
		$failure = $this->connector->last_failure();
		$code    = isset( $failure['body']['code'] ) ? $failure['body']['code'] : '';
		$notices = array(
			'store_certificate' => 'certificate',
			'store_unreachable' => 'unreachable',
		);
		return isset( $notices[ $code ] ) ? $notices[ $code ] : 'failed';
	}

	/**
	 * Open button, order links and the bulk action: sends the merchant to the web app with a fresh code.
	 *
	 * @return void
	 */
	public function handle_open_app() {
		$this->guard( 'swisslabels_open_app' );
		// One order (`order`, the order page) or several (`orders`, comma separated, the bulk action in a new tab).
		$raw = isset( $_REQUEST['orders'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['orders'] ) ) : ( isset( $_REQUEST['order'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['order'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked in guard().
		$ids = array_slice( array_values( array_filter( array_map( 'absint', explode( ',', $raw ) ) ) ), 0, self::MAX_OPEN_ORDERS );
		$url = $this->connector->open_app_url( $ids, ! isset( $_REQUEST['orders'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked in guard().
		$this->redirect( '' === $url ? add_query_arg( 'swisslabels_notice', 'open_failed', $this->page_url() ) : $url );
	}

	/**
	 * Confirmed "Delete my data now": the service deletes the shop's data (plan 5.2c), then the plugin forgets the connection.
	 *
	 * @return void
	 */
	public function handle_delete_now() {
		$this->guard( 'swisslabels_delete_now' );
		$done = null !== $this->connector->signed_post( '/api/woo/delete-now' );
		if ( $done ) {
			$this->connector->purge();
		}
		$this->redirect( add_query_arg( 'swisslabels_notice', $done ? 'deleted' : 'delete_failed', $this->page_url() ) );
	}

	/**
	 * Handles the return from WooCommerce's authorize page, then redirects to a clean URL.
	 *
	 * @return void
	 */
	public function maybe_finish_connect() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the nonce is verified below.
		if ( ! isset( $_GET['page'], $_GET['success'] ) || self::SLUG !== $_GET['page'] || ! current_user_can( self::CAP ) ) {
			return;
		}
		$nonce = isset( $_GET['swisslabels_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['swisslabels_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'swisslabels_return' ) ) {
			$notice = 'failed';
		} elseif ( '1' !== $_GET['success'] ) {
			$notice = 'denied';
		} else {
			$notice = $this->connector->finish_connect() ? 'connected' : 'failed';
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$this->redirect( add_query_arg( 'swisslabels_notice', $notice, $this->page_url() ) );
	}

	/**
	 * Confirmed "Move to this address": tells the service the store's new address.
	 *
	 * @return void
	 */
	public function handle_move_site() {
		$this->guard( 'swisslabels_move_site' );
		$this->redirect( add_query_arg( 'swisslabels_notice', $this->connector->move_site() ? 'moved' : 'move_failed', $this->page_url() ) );
	}

	/**
	 * "Turn on automatic updates": adds the plugin to the list that "Enable auto-updates" on the Plugins screen fills.
	 * WordPress then updates it from WordPress.org by itself.
	 *
	 * @return void
	 */
	public function handle_auto_update() {
		$this->guard( 'swisslabels_auto_update', 'update_plugins' );
		$plugins   = (array) get_site_option( 'auto_update_plugins', array() );
		$plugins[] = $this->plugin_name();
		update_site_option( 'auto_update_plugins', array_values( array_unique( $plugins ) ) );
		$this->redirect( add_query_arg( 'swisslabels_notice', 'auto_update_on', $this->page_url() ) );
	}

	/**
	 * Whether WordPress updates this plugin by itself.
	 *
	 * @return bool|null Null when it cannot: before WordPress 5.5, when the site switched automatic updates off, or in a test build.
	 */
	private function auto_update_enabled() {
		if ( '' !== self::build_label() || ! function_exists( 'wp_is_auto_update_enabled_for_type' ) || ! wp_is_auto_update_enabled_for_type( 'plugin' ) ) {
			return null;
		}
		return in_array( $this->plugin_name(), (array) get_site_option( 'auto_update_plugins', array() ), true );
	}

	/**
	 * How WordPress names this plugin in its lists: folder and main file.
	 *
	 * @return string
	 */
	private function plugin_name() {
		return plugin_basename( dirname( __DIR__ ) . '/swiss-shipping-labels.php' );
	}

	/**
	 * On the orders and Plugins screens: says that the address changed and links to the page, where the merchant decides.
	 *
	 * @return void
	 */
	public function moved_notice() {
		$screen = get_current_screen();
		if ( $screen && in_array( $screen->id, Swisslabels_Assets::STYLE_SCREENS, true ) && current_user_can( self::CAP ) && '' !== $this->connector->moved_from() ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'The address of your store changed. Swiss Shipping Labels still uses the old one.', 'swiss-shipping-labels' ) . ' <a href="' . esc_url( $this->page_url() ) . '">' . esc_html__( 'Check the address', 'swiss-shipping-labels' ) . '</a></p></div>';
		}
	}

	/**
	 * Prints the page.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'swiss-shipping-labels' ), '', array( 'response' => 403 ) );
		}
		$connected = $this->connector->is_connected();
		$problem   = $this->connector->connect_problem();
		$supported = '' === $problem;
		echo '<div class="wrap swisslabels-wrap"><div class="swisslabels-app"><header class="swisslabels-header"><h1 class="swisslabels-title"><img class="swisslabels-logo" src="' . esc_url( Swisslabels_Assets::url( 'icon-128.png' ) ) . '" alt="" width="44" height="44"><span>' . esc_html__( 'Swiss Shipping Labels', 'swiss-shipping-labels' ) . '</span>' . ( '' === self::build_label() ? '' : '<span class="swisslabels-build">' . esc_html( self::build_label() ) . '</span>' ) . '</h1></header><main class="swisslabels-main">';
		$this->render_notices( $problem );
		if ( '' !== $this->connector->moved_from() ) {
			$this->render_moved();
		}
		echo '<section class="swisslabels-card"><div class="swisslabels-card__body"><p>' . esc_html__( 'Create Swiss Post labels and WebStamps for your orders in the Swiss Shipping Labels app.', 'swiss-shipping-labels' ) . '</p>';
		if ( $connected && $supported && isset( $_GET['swisslabels_confirm_reconnect'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only shows the confirm step; the reconnect itself checks its nonce.
			$this->render_reconnect_confirm();
		} else {
			echo '<div class="swisslabels-actions">';
			if ( $connected ) {
				$this->render_button( 'swisslabels_open_app', __( 'Open Swiss Shipping Labels', 'swiss-shipping-labels' ), 'primary', ' target="_blank"' );
				if ( $supported ) {
					echo '<a class="swisslabels-btn swisslabels-btn--secondary" href="' . esc_url( add_query_arg( 'swisslabels_confirm_reconnect', '1', $this->page_url() ) ) . '">' . esc_html__( 'Reconnect', 'swiss-shipping-labels' ) . '</a>';
				}
			} elseif ( $supported ) {
				$this->render_button( 'swisslabels_connect', __( 'Connect', 'swiss-shipping-labels' ), 'primary', '' );
			}
			echo '</div>';
		}
		echo '</div></section>';
		if ( false === $this->auto_update_enabled() && current_user_can( 'update_plugins' ) ) {
			$this->render_auto_update();
		}
		$this->render_status( $connected );
		// The destructive card comes last, below the status.
		if ( $connected ) {
			$this->render_delete_card();
		}
		echo '</main></div></div>';
	}

	/**
	 * Prints admin notices for the current state.
	 *
	 * @param string $problem Why the site cannot be connected, '' when it can (see Swisslabels_Connector::connect_problem()).
	 * @return void
	 */
	private function render_notices( $problem ) {
		$address  = $this->connector->site_url();
		$problems = array(
			'subfolder'  => __( 'This site is installed in a subfolder or has no host name. Swiss Shipping Labels needs a store at the root of its own domain.', 'swiss-shipping-labels' ),
			/* translators: %s: the store address, e.g. http://shop.example.ch */
			'https'      => sprintf( __( 'Your store address %s does not use HTTPS. Swiss Shipping Labels can only connect a store that runs on HTTPS with a valid SSL certificate. Install a certificate, then change the address to https:// under Settings > General.', 'swiss-shipping-labels' ), $address ),
			/* translators: %s: the store address, e.g. https://localhost:8080 */
			'public'     => sprintf( __( 'Your store address %s is not a public domain. Swiss Shipping Labels connects to your store over the internet, so it needs a public domain name with HTTPS and no port. Local addresses such as localhost, IP addresses and .local domains cannot be connected.', 'swiss-shipping-labels' ), $address ),
			'permalinks' => __( 'Your store uses the permalink setting "Plain". WooCommerce cannot show its approve page or answer Swiss Shipping Labels with it. Open Settings > Permalinks, choose another structure, for example "Post name", save, then come back and click Connect.', 'swiss-shipping-labels' ),
		);
		if ( isset( $problems[ $problem ] ) ) {
			// Only administrators can open the permalink settings, a shop manager cannot.
			$link = 'permalinks' === $problem && current_user_can( 'manage_options' ) ? admin_url( 'options-permalink.php' ) : '';
			$this->render_notice( 'error', $problems[ $problem ], $link, __( 'Open permalink settings', 'swiss-shipping-labels' ) );
		}
		$messages = array(
			/* translators: %s: the store address, e.g. https://shop.example.ch */
			'certificate'    => array( 'error', sprintf( __( 'The SSL certificate of %s is not valid. It may be expired, self-signed or issued for another domain. Install a valid certificate, for example a free one from Let\'s Encrypt, then click Connect again.', 'swiss-shipping-labels' ), $address ) ),
			/* translators: %s: the store address, e.g. https://shop.example.ch */
			'unreachable'    => array( 'error', sprintf( __( 'Swiss Shipping Labels could not reach %s from the internet. Check that the domain points to this server, that HTTPS is running and that no firewall blocks access from the internet, then click Connect again.', 'swiss-shipping-labels' ), $address ) ),
			'connected'      => array( 'success', __( 'Your store is connected.', 'swiss-shipping-labels' ) ),
			'denied'         => array( 'warning', __( 'The connection was not approved. Click Connect to try again.', 'swiss-shipping-labels' ) ),
			'failed'         => array( 'error', __( 'Connecting failed. Click Reconnect to try again.', 'swiss-shipping-labels' ) ),
			'open_failed'    => array( 'error', __( 'The app could not be opened. Click Reconnect if this keeps happening.', 'swiss-shipping-labels' ) ),
			'moved'          => array( 'success', __( 'Swiss Shipping Labels now uses the new address.', 'swiss-shipping-labels' ) ),
			'move_failed'    => array( 'error', __( 'The new address could not be saved. Please try again, or click Reconnect.', 'swiss-shipping-labels' ) ),
			'auto_update_on' => array( 'success', __( 'WordPress now updates this plugin automatically.', 'swiss-shipping-labels' ) ),
			'deleted'        => array( 'success', __( 'Your data is being deleted and the store is disconnected.', 'swiss-shipping-labels' ) ),
			'delete_failed'  => array( 'error', __( 'Your data could not be deleted. Please try again.', 'swiss-shipping-labels' ) ),
		);
		$key = isset( $_GET['swisslabels_notice'] ) ? sanitize_key( wp_unslash( $_GET['swisslabels_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks a fixed message.
		if ( isset( $messages[ $key ] ) ) {
			$this->render_notice( $messages[ $key ][0], $messages[ $key ][1] );
		}
	}

	/**
	 * Prints the card that asks whether the store really moved, or is a copy.
	 *
	 * @return void
	 */
	private function render_moved() {
		echo '<section class="swisslabels-card"><header class="swisslabels-card__head"><h2>' . esc_html__( 'Did your store move?', 'swiss-shipping-labels' ) . '</h2></header><div class="swisslabels-card__body"><p>'
			/* translators: 1: old host, e.g. shop.example.ch, 2: new address, e.g. https://new.example.ch */
			. esc_html( sprintf( __( 'This store was connected on %1$s and now runs on %2$s. If it moved for good, confirm the new address, so your orders keep syncing.', 'swiss-shipping-labels' ), $this->connector->moved_from(), $this->connector->site_url() ) ) . '</p><p>'
			. esc_html__( 'If this is a copy for testing (staging), do not confirm: Swiss Shipping Labels would read the orders of the copy instead of your live store.', 'swiss-shipping-labels' ) . '</p><div class="swisslabels-actions">';
		$this->render_button( 'swisslabels_move_site', __( 'Move to this address', 'swiss-shipping-labels' ), 'secondary', '' );
		echo '</div></div></section>';
	}

	/**
	 * Prints the card that offers automatic updates.
	 *
	 * @return void
	 */
	private function render_auto_update() {
		echo '<section class="swisslabels-card"><header class="swisslabels-card__head"><h2>' . esc_html__( 'Automatic updates', 'swiss-shipping-labels' ) . '</h2></header><div class="swisslabels-card__body"><p>'
			. esc_html__( 'WordPress can install new versions of this plugin by itself. Your connection, settings and labels stay as they are.', 'swiss-shipping-labels' ) . '</p><div class="swisslabels-actions">';
		$this->render_button( 'swisslabels_auto_update', __( 'Turn on automatic updates', 'swiss-shipping-labels' ), 'secondary', '' );
		echo '</div></div></section>';
	}

	/**
	 * Prints the "Delete my data now" card: a button, then a confirm step before anything is sent.
	 *
	 * @return void
	 */
	private function render_delete_card() {
		echo '<section class="swisslabels-card swisslabels-delete"><header class="swisslabels-card__head"><h2>' . esc_html__( 'Delete my data', 'swiss-shipping-labels' ) . '</h2></header><div class="swisslabels-card__body"><p>'
			. esc_html__( 'Your labels and settings are deleted 30 days after you uninstall the plugin, or right away with Delete my data now. A customer record is kept.', 'swiss-shipping-labels' ) . '</p>';
		if ( isset( $_GET['swisslabels_confirm_delete'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only shows the confirm step; the delete itself checks its nonce.
			echo '<p class="swisslabels-confirm">' . esc_html__( 'Delete all labels, settings and connection data of this store now? This cannot be undone.', 'swiss-shipping-labels' ) . '</p><div class="swisslabels-actions">';
			$this->render_button( 'swisslabels_delete_now', __( 'Yes, delete my data now', 'swiss-shipping-labels' ), 'danger-solid', '' );
			echo '<a class="swisslabels-btn swisslabels-btn--secondary" href="' . esc_url( $this->page_url() ) . '">' . esc_html__( 'Cancel', 'swiss-shipping-labels' ) . '</a></div></div></section>';
			return;
		}
		echo '<div class="swisslabels-actions"><a class="swisslabels-btn swisslabels-btn--danger" href="' . esc_url( add_query_arg( 'swisslabels_confirm_delete', '1', $this->page_url() ) ) . '">' . esc_html__( 'Delete my data now', 'swiss-shipping-labels' ) . '</a></div></div></section>';
	}

	/**
	 * Prints the reconnect confirm step: what happens, when to do it, and the buttons.
	 *
	 * @return void
	 */
	private function render_reconnect_confirm() {
		echo '<div class="swisslabels-reconnect"><p><strong>' . esc_html__( 'Reconnect this store?', 'swiss-shipping-labels' ) . '</strong></p><p>'
			. esc_html__( 'WooCommerce asks you to approve the access again. Swiss Shipping Labels then gets new access keys for this store. Your shop, labels, settings and plan stay as they are.', 'swiss-shipping-labels' ) . '</p><p>'
			. esc_html__( 'Only reconnect when something is wrong: the app cannot be opened, the status shows an API error, orders or tracking numbers no longer sync, or you changed the address of your store.', 'swiss-shipping-labels' ) . '</p></div><div class="swisslabels-actions">';
		$this->render_button( 'swisslabels_connect', __( 'Yes, reconnect', 'swiss-shipping-labels' ), 'primary', '' );
		echo '<a class="swisslabels-btn swisslabels-btn--secondary" href="' . esc_url( $this->page_url() ) . '">' . esc_html__( 'Cancel', 'swiss-shipping-labels' ) . '</a></div>';
	}

	/**
	 * Prints one admin notice.
	 *
	 * @param string $type    error, warning or success.
	 * @param string $message Text.
	 * @param string $link    URL of the link after the text, '' for none.
	 * @param string $label   Link text.
	 * @return void
	 */
	private function render_notice( $type, $message, $link = '', $label = '' ) {
		echo '<div class="notice inline notice-' . esc_attr( $type ) . '"><p>' . esc_html( $message ) . ( '' === $link ? '' : ' <a href="' . esc_url( $link ) . '">' . esc_html( $label ) . '</a>' ) . '</p></div>';
	}

	/**
	 * Prints a button that posts to admin-post.php with a nonce.
	 *
	 * @param string $action  admin-post action, also the nonce action.
	 * @param string $label   Button text.
	 * @param string $variant primary, secondary, danger or danger-solid.
	 * @param string $attrs   Extra form attributes.
	 * @return void
	 */
	private function render_button( $action, $label, $variant, $attrs ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . $attrs . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $attrs is a fixed string from this class.
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		wp_nonce_field( $action );
		echo '<button type="submit" class="swisslabels-btn swisslabels-btn--' . esc_attr( $variant ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * Prints the status table.
	 *
	 * @param bool $connected Connection state.
	 * @return void
	 */
	private function render_status( $connected ) {
		$error = $this->connector->last_error();
		$auto  = $this->auto_update_enabled();
		$rows  = array(
			array( __( 'Store URL', 'swiss-shipping-labels' ), esc_html( $this->connector->site_url() ) . ( '' === $this->connector->shop_id() ? '' : ' <small>' . esc_html( $this->connector->shop_id() ) . '</small>' ) ),
			array( __( 'PHP', 'swiss-shipping-labels' ), esc_html( PHP_VERSION ) ),
			array( __( 'WordPress', 'swiss-shipping-labels' ), esc_html( get_bloginfo( 'version' ) ) ),
			array( __( 'WooCommerce', 'swiss-shipping-labels' ), esc_html( defined( 'WC_VERSION' ) ? WC_VERSION : '' ) ),
			array( __( 'Edition', 'swiss-shipping-labels' ), esc_html( SWISSLABELS_CHANNEL ) ),
			array( __( 'Plugin version', 'swiss-shipping-labels' ), esc_html( Swisslabels_Assets::VERSION ) ),
			array( __( 'Automatic updates', 'swiss-shipping-labels' ), esc_html( null === $auto ? __( 'Not available', 'swiss-shipping-labels' ) : ( $auto ? __( 'On', 'swiss-shipping-labels' ) : __( 'Off', 'swiss-shipping-labels' ) ) ) ),
			array( __( 'API endpoint', 'swiss-shipping-labels' ), '<code>' . esc_html( $this->connector->api_base() ) . '</code>' ),
			array( __( 'Last API error', 'swiss-shipping-labels' ), esc_html( '' === $error ? __( 'None', 'swiss-shipping-labels' ) : $error ) ),
			array( __( 'Help', 'swiss-shipping-labels' ), $this->help_links( $connected ) ),
		);
		echo '<section class="swisslabels-card"><header class="swisslabels-card__head"><h2>' . esc_html__( 'Status', 'swiss-shipping-labels' ) . '</h2></header><div class="swisslabels-card__body"><p>' . ( $connected
			? '<span class="swisslabels-badge">' . esc_html__( 'Connected', 'swiss-shipping-labels' ) . '</span>'
			: '<span class="swisslabels-badge swisslabels-badge--off">' . esc_html__( 'Not connected', 'swiss-shipping-labels' ) . '</span>' ) . '</p><table class="swisslabels-status"><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><th scope="row">' . esc_html( $row[0] ) . '</th><td>' . $row[1] . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every value is escaped where the rows are built.
		}
		echo '</tbody></table></div></section>';
	}

	/**
	 * Links to the setup guide and to support, both opening in a new tab.
	 * The guide is /docs/woocommerce on the API host (the app hosts redirect it
	 * to the main site), in the admin's language. Support is the app's support
	 * page once connected, the support email before.
	 *
	 * @param bool $connected Connection state.
	 * @return string HTML, escaped.
	 */
	private function help_links( $connected ) {
		$lang    = substr( get_user_locale(), 0, 2 );
		$lang    = in_array( $lang, array( 'de', 'fr', 'it' ), true ) ? $lang : 'en';
		$docs    = $this->connector->api_base() . '/docs/woocommerce?lang=' . $lang;
		$support = $connected ? $this->connector->api_base() . '/support' : 'mailto:' . self::SUPPORT_EMAIL;
		$link    = static function ( $url, $label ) {
			return '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $label ) . '</a>';
		};
		return $link( $docs, __( 'Setup guide', 'swiss-shipping-labels' ) ) . ' &middot; ' . $link( $support, __( 'Support', 'swiss-shipping-labels' ) );
	}

	/**
	 * Checks capability and nonce for an admin-post action.
	 *
	 * @param string $action     Nonce action.
	 * @param string $capability Needed capability.
	 * @return void
	 */
	private function guard( $action, $capability = self::CAP ) {
		if ( ! current_user_can( $capability ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'swiss-shipping-labels' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * URL of this page.
	 *
	 * @return string
	 */
	private function page_url() {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	/**
	 * Redirects and stops.
	 *
	 * @param string $url Target.
	 * @return void
	 */
	protected function redirect( $url ) {
		// @codeCoverageIgnoreStart
		wp_safe_redirect( $url );
		exit;
	} // @codeCoverageIgnoreEnd
}
