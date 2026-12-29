<?php
/**
 * Connect flow and signed calls to the Swiss Shipping Labels API.
 *
 * @package Swiss_Shipping_Labels
 */

defined( 'ABSPATH' ) || exit;

/**
 * Talks to the service. Holds the connector secret and signs every call.
 */
class Swisslabels_Connector {

	const DEFAULT_API = 'https://woo.app.swiss-shipping-labels.ch';
	const OPT_SECRET  = 'swisslabels_connector_secret';
	const OPT_SHOP    = 'swisslabels_shop_id';
	const OPT_HOST    = 'swisslabels_site_host';
	const OPT_ERROR   = 'swisslabels_last_error';
	const APP_NAME    = 'Swiss Shipping Labels';
	const TRANSIENT   = 'swisslabels_claim_key';

	/**
	 * The last refused answer of the service: HTTP status and decoded body.
	 *
	 * @var array|null
	 */
	private $failure = null;

	/**
	 * Shop id the service named in its last 409 answer, '' when it named none.
	 *
	 * @var string
	 */
	private $moved_to = '';

	/**
	 * API base URL, without trailing slash. Override with SWISSLABELS_API_BASE in wp-config.php.
	 *
	 * @return string
	 */
	public function api_base() {
		return defined( 'SWISSLABELS_API_BASE' ) ? rtrim( SWISSLABELS_API_BASE, '/' ) : self::DEFAULT_API;
	}

	/**
	 * The store's main address from Settings > General (the `home` option, or WP_HOME).
	 * Not home_url(): multilingual and domain-mapping plugins change home_url() per request
	 * domain, which would look like a domain change on every visit from another domain.
	 *
	 * @return string
	 */
	private function main_address() {
		return (string) get_option( 'home', '' );
	}

	/**
	 * Address of the store as the service wants it: scheme and host (and port) of the main
	 * address, no path.
	 *
	 * @return string Empty when the site lives in a subfolder or has no host.
	 */
	public function site_url() {
		$parts = wp_parse_url( $this->main_address() );
		$path  = isset( $parts['path'] ) ? trim( $parts['path'], '/' ) : '';
		if ( empty( $parts['host'] ) || '' !== $path ) {
			return '';
		}
		$scheme = isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : 'https';
		$port   = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		return $scheme . '://' . strtolower( $parts['host'] ) . $port;
	}

	/**
	 * Why this store cannot be connected, checked before any call. The service
	 * calls the store over the internet, so it needs the HTTPS root of a public
	 * domain name: no subfolder, no port, no IP address and no local name.
	 * With the permalink setting "Plain", WordPress answers /wc-auth/ (the approve
	 * page) and /wp-json/ (the REST API) with the home page, so that is refused too.
	 *
	 * @return string '' when it can connect, else subfolder, https, public or permalinks.
	 */
	public function connect_problem() {
		if ( '' === $this->site_url() ) {
			return 'subfolder';
		}
		$parts = wp_parse_url( $this->site_url() );
		if ( 'https' !== $parts['scheme'] ) {
			return 'https';
		}
		$host  = $parts['host'];
		$local = (bool) preg_match( '/(^localhost$|\.(local|localhost|internal|lan|home|corp|test|invalid|example)$)/', $host );
		if ( isset( $parts['port'] ) || false !== filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP ) || false === strpos( $host, '.' ) || $local ) {
			return 'public';
		}
		if ( '' === (string) get_option( 'permalink_structure', '' ) ) {
			return 'permalinks';
		}
		return '';
	}

	/**
	 * Shop id the service gave this store at the claim ("woo:<uuid>").
	 *
	 * @return string Empty when not connected.
	 */
	public function shop_id() {
		return (string) get_option( self::OPT_SHOP, '' );
	}

	/**
	 * Whether a connector secret is stored.
	 *
	 * @return bool
	 */
	public function is_connected() {
		return '' !== get_option( self::OPT_SECRET, '' ) && '' !== $this->shop_id();
	}

	/**
	 * The last API error message, without secrets.
	 *
	 * @return string
	 */
	public function last_error() {
		return (string) get_option( self::OPT_ERROR, '' );
	}

	/**
	 * Starts the connect flow: registers the claim hash with the service, then builds the WooCommerce authorize URL.
	 * A store that already has an id and secret signs the call, so the connect stays bound to its id.
	 * When the service refuses that signature (401), the store connects again as a new shop.
	 *
	 * @param string $return_url Admin page URL the merchant returns to.
	 * @return string The authorize URL, or '' when the site cannot be connected or the service refused.
	 */
	public function start_connect( $return_url ) {
		if ( '' !== $this->connect_problem() ) {
			return '';
		}
		$site_url   = $this->site_url();
		$claim_key  = rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64url claim key, not obfuscation.
		$claim_hash = hash( 'sha256', $claim_key );
		$body       = array(
			'siteUrl'   => $site_url,
			'claimHash' => $claim_hash,
		);
		$data       = $this->is_connected() ? $this->signed_post( '/api/woo/connect/start', $body ) : null;
		// Not connected, or the service no longer knows this store (it was disconnected in the app, or
		// linked to an earlier shop that was disconnected since): start a fresh connect. The store's
		// WooCommerce keys are checked again, and an earlier shop is linked with the email code.
		if ( null === $data && ( ! $this->is_connected() || 401 === ( $this->failure['status'] ?? 0 ) ) ) {
			$data = $this->request( '/api/woo/connect/start', wp_json_encode( $body ), array() );
		}
		if ( null === $data ) {
			return '';
		}
		set_transient( self::TRANSIENT, $claim_key, 10 * MINUTE_IN_SECONDS );
		$query = http_build_query(
			array(
				'app_name'     => self::APP_NAME,
				'scope'        => 'read_write',
				'user_id'      => $claim_hash,
				'return_url'   => $return_url,
				'callback_url' => $this->api_base() . '/api/woo/connect',
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
		return home_url( '/wc-auth/v1/authorize' ) . '?' . $query;
	}

	/**
	 * Trades the claim key for the shop id and connector secret and stores them with the current host.
	 *
	 * @return bool True when the store is connected.
	 */
	public function finish_connect() {
		$claim_key = get_transient( self::TRANSIENT );
		delete_transient( self::TRANSIENT );
		if ( ! is_string( $claim_key ) || '' === $claim_key ) {
			$this->set_error( __( 'The connection request expired. Please connect again.', 'swiss-shipping-labels' ) );
			return false;
		}
		$body = wp_json_encode(
			array(
				'claimKey' => $claim_key,
				'channel'  => SWISSLABELS_CHANNEL,
			)
		);
		$data = $this->request( '/api/woo/connect/claim', $body, array() );
		if ( null === $data ) {
			return false;
		}
		if ( empty( $data['connectorSecret'] ) || ! is_string( $data['connectorSecret'] ) || empty( $data['shop'] ) || ! is_string( $data['shop'] ) ) {
			$this->set_error( __( 'The service did not return a connector secret.', 'swiss-shipping-labels' ) );
			return false;
		}
		update_option( self::OPT_SHOP, $data['shop'], false );
		update_option( self::OPT_SECRET, $data['connectorSecret'], false );
		update_option( self::OPT_HOST, $this->current_host(), false );
		$this->revoke_keys( true );
		return true;
	}

	/**
	 * The host this store was connected on, when the main address now has another one. Never acted on
	 * without the merchant: a copy of the store (staging) looks the same and must not move the live shop.
	 *
	 * @return string '' when nothing changed, the store is not connected or this is a known staging site.
	 */
	public function moved_from() {
		$host = (string) get_option( self::OPT_HOST, '' );
		return $this->is_connected() && $this->is_production() && '' !== $this->site_url() && $host !== $this->current_host() ? $host : '';
	}

	/**
	 * Tells the service the store moved to its current address, after the merchant confirmed it.
	 *
	 * @return bool True when the service took the new address. A failure keeps the old host and the error.
	 */
	public function move_site() {
		if ( '' === $this->moved_from() || null === $this->signed_post( '/api/woo/site', array( 'siteUrl' => $this->site_url() ) ) ) {
			return false;
		}
		update_option( self::OPT_HOST, $this->current_host(), false );
		return true;
	}

	/**
	 * Whether this is the site the store was connected from: a production environment on the stored host.
	 * A staging copy of the database fails this, so it must not act on the live shop.
	 *
	 * @return bool
	 */
	public function is_original_site() {
		return $this->is_production() && get_option( self::OPT_HOST, '' ) === $this->current_host();
	}

	/**
	 * Asks for a one-time code and builds the URL that opens the web app.
	 *
	 * @param int[] $order_ids Orders to preselect in the app (`orders`, listed and selected for a bulk action).
	 * @param bool  $open_one  One order from its order page: the app opens that order's details (`id`) instead.
	 * @return string The URL, or '' when the call failed.
	 */
	public function open_app_url( array $order_ids = array(), $open_one = false ) {
		$data = $this->signed_post( '/api/woo/session' );
		if ( null === $data ) {
			return '';
		}
		if ( empty( $data['code'] ) || ! is_string( $data['code'] ) ) {
			$this->set_error( __( 'The service did not return a sign-in code.', 'swiss-shipping-labels' ) );
			return '';
		}
		$url = $this->api_base() . '/?woo_code=' . rawurlencode( $data['code'] );
		if ( $open_one && 1 === count( $order_ids ) ) {
			return $url . '&id=' . absint( reset( $order_ids ) );
		}
		if ( $order_ids ) {
			$url .= '&orders=' . implode( ',', array_map( 'absint', $order_ids ) );
		}
		return $url;
	}

	/**
	 * Signed POST. See signed_request() for the signature.
	 *
	 * @param string $path API path, e.g. /api/woo/session.
	 * @param array  $body Request data, sent as a JSON object.
	 * @return array|null Decoded answer, null on failure (see last_error()).
	 */
	public function signed_post( $path, array $body = array() ) {
		return $this->signed_request( 'POST', $path, $body );
	}

	/**
	 * The text that is signed: timestamp, nonce, method, path (with its query), shop id and raw body, one per line.
	 *
	 * @param string $timestamp Unix time in seconds.
	 * @param string $nonce     32 lowercase hex characters.
	 * @param string $method    HTTP method.
	 * @param string $path      API path as sent, with its query.
	 * @param string $shop      Shop id.
	 * @param string $body      Raw body, '' for GET.
	 * @return string
	 */
	public static function signing_string( $timestamp, $nonce, $method, $path, $shop, $body ) {
		return implode( "\n", array( $timestamp, $nonce, strtoupper( $method ), $path, $shop, $body ) );
	}

	/**
	 * Signed request with any method (a GET signs an empty body). The signature is HMAC-SHA256 of signing_string() with the connector secret,
	 * sent with a fresh nonce. When the service answers 409 with the
	 * id this store moved to (an earlier shop was linked, plan 5.2c), the new id is stored and the call
	 * is sent once more.
	 *
	 * @param string $method HTTP method, GET or POST.
	 * @param string $path   API path.
	 * @param array  $body   Request data, sent as a JSON object. Ignored for GET.
	 * @param bool   $retry  Whether a 409 with a new shop id may repeat the call.
	 * @return array|null Decoded answer, null on failure (see last_error() and last_failure()).
	 */
	public function signed_request( $method, $path, array $body = array(), $retry = true ) {
		$secret = get_option( self::OPT_SECRET, '' );
		$shop   = $this->shop_id();
		if ( '' === $secret || '' === $shop ) {
			$this->failure = null;
			$this->set_error( __( 'The store is not connected.', 'swiss-shipping-labels' ) );
			return null;
		}
		$json      = 'GET' === $method ? '' : wp_json_encode( (object) $body );
		$timestamp = (string) time();
		$nonce     = bin2hex( random_bytes( 16 ) );
		$data      = $this->request(
			$path,
			$json,
			array(
				'X-SSL-Shop'      => $shop,
				'X-SSL-Timestamp' => $timestamp,
				'X-SSL-Nonce'     => $nonce,
				'X-SSL-Signature' => hash_hmac( 'sha256', self::signing_string( $timestamp, $nonce, $method, $path, $shop, $json ), $secret ),
			),
			$method
		);
		if ( null === $data && $retry && '' !== $this->moved_to ) {
			update_option( self::OPT_SHOP, $this->moved_to, false );
			return $this->signed_request( $method, $path, $body, false );
		}
		return $data;
	}

	/**
	 * What the service answered to the last refused call.
	 *
	 * @return array|null Keys status (int) and body (array), null when the last call did not get an answer or succeeded.
	 */
	public function last_failure() {
		return $this->failure;
	}

	/**
	 * Deletes everything the plugin stored, and the WooCommerce REST keys it was given.
	 *
	 * @return void
	 */
	public function purge() {
		// So the service's access to the store ends with the connection, even if its delete fails.
		$this->revoke_keys( false );
		delete_option( self::OPT_SECRET );
		delete_option( self::OPT_SHOP );
		delete_option( self::OPT_HOST );
		delete_option( self::OPT_ERROR );
		delete_transient( self::TRANSIENT );
	}

	/**
	 * Whether this is a production site. WordPress before 5.5 has no environment type; like the
	 * default of later versions, that counts as production.
	 *
	 * @return bool
	 */
	private function is_production() {
		return ! function_exists( 'wp_get_environment_type' ) || 'production' === wp_get_environment_type();
	}

	/**
	 * Deletes the REST keys WooCommerce made for us at each connect: "Swiss Shipping Labels - API (<date>)",
	 * before WooCommerce 6.0 "Swiss Shipping Labels - API Read/Write (created on <date>)".
	 *
	 * @param bool $keep_newest Keep the key of the connect that just finished.
	 * @return void
	 */
	private function revoke_keys( $keep_newest ) {
		global $wpdb;
		$ours = $wpdb->esc_like( self::APP_NAME . ' - API ' ) . '%';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce has no function to find or delete REST keys; only the plugin's own keys match.
		$newest = $keep_newest ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(key_id) FROM {$wpdb->prefix}woocommerce_api_keys WHERE description LIKE %s", $ours ) ) : 0;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}woocommerce_api_keys WHERE description LIKE %s AND key_id <> %d", $ours, $newest ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Lowercase host of the main address.
	 *
	 * @return string
	 */
	private function current_host() {
		return strtolower( (string) wp_parse_url( $this->main_address(), PHP_URL_HOST ) );
	}

	/**
	 * Sends a JSON request and records an error message on failure. A 401 on a signed call keeps the secret: a firewall, proxy or clock skew can cause it.
	 *
	 * @param string $path    API path.
	 * @param string $json    Raw JSON body.
	 * @param array  $headers Extra headers.
	 * @param string $method  HTTP method.
	 * @return array|null Decoded JSON object, null on failure.
	 */
	private function request( $path, $json, array $headers, $method = 'POST' ) {
		$this->failure  = null;
		$this->moved_to = '';
		$args           = array(
			'method'      => $method,
			'timeout'     => 15,
			'redirection' => 0,
			'headers'     => array_merge( array( 'Content-Type' => 'application/json' ), $headers ),
		);
		if ( '' !== $json ) {
			$args['body'] = $json;
		}
		$response = wp_remote_request( $this->api_base() . $path, $args );
		if ( is_wp_error( $response ) ) {
			$this->set_error( $response->get_error_message() );
			return null;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 401 === $code && array() !== $headers ) {
			$this->failure = array(
				'status' => 401,
				'body'   => is_array( $data ) ? $data : array(),
			);
			$this->set_error( __( 'The service refused the request. If this keeps happening, click Reconnect.', 'swiss-shipping-labels' ) );
			return null;
		}
		if ( 409 === $code && array() !== $headers && is_array( $data ) && isset( $data['movedTo'] ) && is_string( $data['movedTo'] ) && 0 === strpos( $data['movedTo'], 'woo:' ) ) {
			$this->moved_to = $data['movedTo'];
			return null;
		}
		if ( $code < 200 || $code >= 300 ) {
			$detail        = ( is_array( $data ) && isset( $data['error'] ) && is_string( $data['error'] ) ) ? ': ' . $data['error'] : '';
			$this->failure = array(
				'status' => $code,
				'body'   => is_array( $data ) ? $data : array(),
			);
			/* translators: 1: HTTP status code, 2: error text from the service */
			$this->set_error( sprintf( __( 'The service answered HTTP %1$d%2$s', 'swiss-shipping-labels' ), $code, $detail ) );
			return null;
		}
		if ( ! is_array( $data ) ) {
			$this->set_error( __( 'The service sent an unreadable answer.', 'swiss-shipping-labels' ) );
			return null;
		}
		delete_option( self::OPT_ERROR );
		return $data;
	}

	/**
	 * Stores the last error message.
	 *
	 * @param string $message Message without secrets.
	 * @return void
	 */
	private function set_error( $message ) {
		update_option( self::OPT_ERROR, sanitize_text_field( $message ), false );
	}
}
