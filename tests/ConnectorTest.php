<?php
/**
 * Tests for Swisslabels_Connector.
 *
 * @package Swiss_Shipping_Labels
 */

/**
 * Connect flow, signed calls, errors.
 */
class ConnectorTest extends Swisslabels_WP_Test_Case {

	/**
	 * Connector under test.
	 *
	 * @var Swisslabels_Connector
	 */
	private $connector;

	/**
	 * Creates the connector.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->connector = new Swisslabels_Connector();
	}

	/**
	 * Default API base.
	 *
	 * @return void
	 */
	public function test_api_base_default() {
		$this->assertSame( 'https://woo.app.swiss-shipping-labels.ch', $this->connector->api_base() );
	}

	/**
	 * SWISSLABELS_API_BASE overrides the base and loses its trailing slash.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @return void
	 */
	public function test_api_base_constant() {
		define( 'SWISSLABELS_API_BASE', 'https://dev.example.com/' );
		$this->assertSame( 'https://dev.example.com', ( new Swisslabels_Connector() )->api_base() );
	}

	/**
	 * The site URL is scheme and lowercase host, with the port and without a path.
	 *
	 * @return void
	 */
	public function test_site_url() {
		$this->assertSame( 'https://shop.example.ch', $this->connector->site_url() );
		$this->home = 'https://shop.example.ch/';
		$this->assertSame( 'https://shop.example.ch', $this->connector->site_url() );
		$this->home = 'HTTP://Shop.example.ch:8080';
		$this->assertSame( 'http://shop.example.ch:8080', $this->connector->site_url() );
		$this->home = '//shop.example.ch';
		$this->assertSame( 'https://shop.example.ch', $this->connector->site_url() );
	}

	/**
	 * Subfolder sites and sites without a host are refused.
	 *
	 * @return void
	 */
	public function test_site_url_refuses_subfolder_and_missing_host() {
		$this->home = 'https://example.ch/shop';
		$this->assertSame( '', $this->connector->site_url() );
		$this->home = '/relative';
		$this->assertSame( '', $this->connector->site_url() );
	}

	/**
	 * The shop id is only what the claim stored, never derived from the URL.
	 *
	 * @return void
	 */
	public function test_shop_id_comes_from_option() {
		$this->assertSame( '', $this->connector->shop_id() );
		$this->connect();
		$this->assertSame( self::SHOP, $this->connector->shop_id() );
	}

	/**
	 * Connected state and last error come from options.
	 *
	 * @return void
	 */
	public function test_state_getters() {
		$this->assertFalse( $this->connector->is_connected() );
		$this->assertSame( '', $this->connector->last_error() );
		$this->connect();
		$this->options[ Swisslabels_Connector::OPT_ERROR ] = 'boom';
		$this->assertTrue( $this->connector->is_connected() );
		$this->assertSame( 'boom', $this->connector->last_error() );
		unset( $this->options[ Swisslabels_Connector::OPT_SHOP ] );
		$this->assertFalse( $this->connector->is_connected() );
	}

	/**
	 * New store: unsigned start with siteUrl and the claim hash; the authorize URL carries the hash only.
	 *
	 * @return void
	 */
	public function test_start_connect_new_shop_is_unsigned() {
		$this->respond( 200, array( 'ok' => true ) );
		$url = $this->connector->start_connect( 'https://shop.example.ch/wp-admin/admin.php?page=swiss-shipping-labels&swisslabels_nonce=n1' );

		$claim = $this->transients[ Swisslabels_Connector::TRANSIENT ];
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{43}$/', $claim );
		$this->assertSame( 'https://woo.app.swiss-shipping-labels.ch/api/woo/connect/start', $this->requests[0]['url'] );
		$this->assertSame(
			array(
				'siteUrl'   => 'https://shop.example.ch',
				'claimHash' => hash( 'sha256', $claim ),
			),
			json_decode( $this->requests[0]['args']['body'], true )
		);
		$this->assertSame( array( 'Content-Type' => 'application/json' ), $this->requests[0]['args']['headers'] );

		$this->assertStringStartsWith( 'https://Shop.Example.ch/wc-auth/v1/authorize?', $url );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame( 'Swiss Shipping Labels', $query['app_name'] );
		$this->assertSame( 'read_write', $query['scope'] );
		$this->assertSame( hash( 'sha256', $claim ), $query['user_id'] );
		$this->assertSame( 'https://shop.example.ch/wp-admin/admin.php?page=swiss-shipping-labels&swisslabels_nonce=n1', $query['return_url'] );
		$this->assertSame( 'https://woo.app.swiss-shipping-labels.ch/api/woo/connect', $query['callback_url'] );
		$this->assertStringNotContainsString( $claim, $url );
	}

	/**
	 * Reconnect: the start call is signed with the stored id and secret.
	 *
	 * @return void
	 */
	public function test_start_connect_reconnect_is_signed() {
		$this->connect();
		$this->respond( 200, array( 'ok' => true ) );
		$url = $this->connector->start_connect( 'r' );

		$this->assertNotSame( '', $url );
		$request = $this->requests[0];
		$this->assertSame( 'https://woo.app.swiss-shipping-labels.ch/api/woo/connect/start', $request['url'] );
		$headers = $request['args']['headers'];
		$this->assertSame( self::SHOP, $headers['X-SSL-Shop'] );
		$signed = Swisslabels_Connector::signing_string( $headers['X-SSL-Timestamp'], $headers['X-SSL-Nonce'], 'POST', '/api/woo/connect/start', self::SHOP, $request['args']['body'] );
		$this->assertSame( hash_hmac( 'sha256', $signed, 'secret-abc' ), $headers['X-SSL-Signature'] );
		$this->assertSame( 'https://shop.example.ch', json_decode( $request['args']['body'], true )['siteUrl'] );
	}

	/**
	 * A reconnect the service refuses with 401 (the store was disconnected in the app) starts a fresh, unsigned connect.
	 *
	 * @return void
	 */
	public function test_start_connect_falls_back_to_a_fresh_connect_after_401() {
		$this->connect();
		$this->respond( 401, array( 'error' => 'Invalid signature' ) );
		$this->respond( 200, array( 'expiresIn' => 600 ) );
		$url = $this->connector->start_connect( 'r' );

		$this->assertStringContainsString( '/wc-auth/v1/authorize?', $url );
		$this->assertCount( 2, $this->requests );
		$this->assertArrayHasKey( 'X-SSL-Signature', $this->requests[0]['args']['headers'] );
		$this->assertArrayNotHasKey( 'X-SSL-Shop', $this->requests[1]['args']['headers'], 'the fresh connect is not signed' );
		$this->assertSame( json_decode( $this->requests[0]['args']['body'], true ), json_decode( $this->requests[1]['args']['body'], true ) );
	}

	/**
	 * Any other refusal of a signed reconnect does not fall back.
	 *
	 * @return void
	 */
	public function test_start_connect_no_fallback_on_other_errors() {
		$this->connect();
		$this->respond( 500, array( 'error' => 'down' ) );
		$this->assertSame( '', $this->connector->start_connect( 'r' ) );
		$this->assertCount( 1, $this->requests );
	}

	/**
	 * A refused start gives no URL and stores no claim key.
	 *
	 * @return void
	 */
	public function test_start_connect_service_refuses() {
		$this->respond( 400, array( 'error' => 'siteUrl must be public' ) );
		$this->assertSame( '', $this->connector->start_connect( 'r' ) );
		$this->assertSame( array(), $this->transients );
		$this->assertSame( 'The service answered HTTP 400: siteUrl must be public', $this->connector->last_error() );
	}

	/**
	 * Only the HTTPS root of a public domain name can connect.
	 *
	 * @return void
	 */
	public function test_connect_problem() {
		$cases = array(
			'https://shop.example.ch'      => '',
			'https://Shop.Example.CH/'     => '',
			'https://xn--bcher-kva.ch'     => '',
			'https://example.ch/shop'      => 'subfolder',
			'/relative'                    => 'subfolder',
			'http://shop.example.ch'       => 'https',
			'http://localhost'             => 'https',
			'https://shop.example.ch:8443' => 'public',
			'https://localhost'            => 'public',
			'https://intranet'             => 'public',
			'https://192.168.1.20'         => 'public',
			'https://[::1]'                => 'public',
			'https://shop.local'           => 'public',
			'https://wp.test'              => 'public',
			'https://shop.localhost'       => 'public',
			'https://store.internal'       => 'public',
		);
		foreach ( $cases as $home => $problem ) {
			$this->home = $home;
			$this->assertSame( $problem, $this->connector->connect_problem(), $home );
		}
	}

	/**
	 * No call and no claim for a store without HTTPS or a public domain.
	 *
	 * @return void
	 */
	public function test_start_connect_refuses_http_and_local() {
		foreach ( array( 'http://shop.example.ch', 'https://localhost:8080' ) as $home ) {
			$this->home = $home;
			$this->assertSame( '', $this->connector->start_connect( 'x' ) );
		}
		$this->assertSame( array(), $this->transients );
		$this->assertSame( array(), $this->requests );
	}

	/**
	 * No call and no claim for a subfolder site.
	 *
	 * @return void
	 */
	public function test_start_connect_refuses_subfolder() {
		$this->home = 'https://example.ch/shop';
		$this->assertSame( '', $this->connector->start_connect( 'x' ) );
		$this->assertSame( array(), $this->transients );
		$this->assertSame( array(), $this->requests );
	}

	/**
	 * The claim posts claim key and channel, and stores id, secret and host.
	 *
	 * @return void
	 */
	public function test_finish_connect_stores_shop_secret_and_host() {
		$this->transients[ Swisslabels_Connector::TRANSIENT ] = 'claim-key';
		$this->respond(
			200,
			array(
				'shop'            => self::SHOP,
				'connectorSecret' => 'sec',
			)
		);

		$this->assertTrue( $this->connector->finish_connect() );

		$this->assertSame( 'sec', $this->options[ Swisslabels_Connector::OPT_SECRET ] );
		$this->assertSame( self::SHOP, $this->options[ Swisslabels_Connector::OPT_SHOP ] );
		$this->assertSame( 'shop.example.ch', $this->options[ Swisslabels_Connector::OPT_HOST ] );
		$this->assertArrayNotHasKey( Swisslabels_Connector::TRANSIENT, $this->transients );
		$this->assertSame( 'https://woo.app.swiss-shipping-labels.ch/api/woo/connect/claim', $this->requests[0]['url'] );
		$this->assertSame(
			array(
				'claimKey' => 'claim-key',
				'channel'  => 'wporg',
			),
			json_decode( $this->requests[0]['args']['body'], true )
		);
		$this->assertSame( 15, $this->requests[0]['args']['timeout'] );
		$this->assertSame( 'application/json', $this->requests[0]['args']['headers']['Content-Type'] );
	}

	/**
	 * An expired or missing claim key is an error and no request is sent.
	 *
	 * @return void
	 */
	public function test_finish_connect_without_claim() {
		$this->assertFalse( $this->connector->finish_connect() );
		$this->assertSame( array(), $this->requests );
		$this->assertStringContainsString( 'expired', $this->connector->last_error() );
	}

	/**
	 * A failed claim keeps the HTTP error and stores no secret.
	 *
	 * @return void
	 */
	public function test_finish_connect_http_error() {
		$this->transients[ Swisslabels_Connector::TRANSIENT ] = 'claim-key';
		$this->respond( 401, array( 'error' => 'The claim is invalid or expired' ) );

		$this->assertFalse( $this->connector->finish_connect() );
		$this->assertFalse( $this->connector->is_connected() );
		$this->assertSame( 'The service answered HTTP 401: The claim is invalid or expired', $this->connector->last_error() );
	}

	/**
	 * A 200 answer without a secret is refused.
	 *
	 * @return void
	 */
	public function test_finish_connect_without_secret_in_answer() {
		$this->transients[ Swisslabels_Connector::TRANSIENT ] = 'claim-key';
		$this->respond( 200, array( 'connectorSecret' => 5 ) );

		$this->assertFalse( $this->connector->finish_connect() );
		$this->assertFalse( $this->connector->is_connected() );
		$this->assertStringContainsString( 'connector secret', $this->connector->last_error() );

		$this->transients[ Swisslabels_Connector::TRANSIENT ] = 'claim-key';
		$this->respond( 200, array( 'connectorSecret' => 'sec' ) );
		$this->assertFalse( $this->connector->finish_connect() );
		$this->assertArrayNotHasKey( Swisslabels_Connector::OPT_SECRET, $this->options );
	}

	/**
	 * Signed calls carry the exact headers and HMAC over "{timestamp}.{body}".
	 *
	 * @return void
	 */
	public function test_signed_post_signature() {
		$this->connect();
		$this->options[ Swisslabels_Connector::OPT_ERROR ] = 'old error';
		$this->respond( 200, array( 'queued' => true ) );

		$answer = $this->connector->signed_post( '/api/woo/privacy/erase', array( 'orderIds' => array( 1, 2 ) ) );

		$this->assertSame( array( 'queued' => true ), $answer );
		$this->assertSame( '', $this->connector->last_error() );
		$request = $this->requests[0];
		$this->assertSame( 'https://woo.app.swiss-shipping-labels.ch/api/woo/privacy/erase', $request['url'] );
		$this->assertSame( '{"orderIds":[1,2]}', $request['args']['body'] );
		$headers = $request['args']['headers'];
		$this->assertSame( self::SHOP, $headers['X-SSL-Shop'] );
		$this->assertEqualsWithDelta( time(), (int) $headers['X-SSL-Timestamp'], 5 );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $headers['X-SSL-Nonce'] );
		$signed = Swisslabels_Connector::signing_string( $headers['X-SSL-Timestamp'], $headers['X-SSL-Nonce'], 'POST', '/api/woo/privacy/erase', self::SHOP, '{"orderIds":[1,2]}' );
		$this->assertSame( hash_hmac( 'sha256', $signed, 'secret-abc' ), $headers['X-SSL-Signature'] );
	}

	/**
	 * An empty body is sent as a JSON object.
	 *
	 * @return void
	 */
	public function test_signed_post_empty_body_is_object() {
		$this->connect();
		$this->respond( 202, array( 'queued' => true ) );
		$this->connector->signed_post( '/api/woo/uninstall' );
		$this->assertSame( '{}', $this->requests[0]['args']['body'] );
	}

	/**
	 * Without a secret or id nothing is sent.
	 *
	 * @return void
	 */
	public function test_signed_post_requires_connection() {
		$this->assertNull( $this->connector->signed_post( '/api/woo/session' ) );
		$this->connect();
		unset( $this->options[ Swisslabels_Connector::OPT_SHOP ] );
		$this->assertNull( $this->connector->signed_post( '/api/woo/session' ) );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( 'The store is not connected.', $this->connector->last_error() );
	}

	/**
	 * A 401 on a signed call keeps the secret (a firewall, proxy or clock skew can cause it) and sets a clear error.
	 *
	 * @return void
	 */
	public function test_signed_call_401_keeps_connection() {
		$this->connect();
		$this->respond( 401, array( 'error' => 'Bad signature' ) );

		$this->assertNull( $this->connector->signed_post( '/api/woo/session' ) );
		$this->assertTrue( $this->connector->is_connected() );
		$this->assertSame( 'The service refused the request. If this keeps happening, click Reconnect.', $this->connector->last_error() );
	}

	/**
	 * The signing string is fixed: the API tests use the same vector.
	 *
	 * @return void
	 */
	public function test_signing_string_vector() {
		$string = Swisslabels_Connector::signing_string( '1800000000', '0123456789abcdef0123456789abcdef', 'post', '/api/woo/session', 'woo:6f1c2a3e-1b2c-4d5e-8f90-a1b2c3d4e5f6', '{}' );
		$this->assertSame( 'a9f18c0283b603d7bf1554bec91445e55fae03047ebeac5259000f492eb686b3', hash_hmac( 'sha256', $string, 'vector-secret' ) );
	}

	/**
	 * Every signed request has a fresh nonce; the signature depends on method and path (with query).
	 *
	 * @return void
	 */
	public function test_signed_requests_use_fresh_nonce_and_sign_method_and_path() {
		$this->connect();
		for ( $i = 0; $i < 4; $i++ ) {
			$this->respond( 200, array( 'ok' => true ) );
		}
		$this->connector->signed_request( 'POST', '/api/woo/a' );
		$this->connector->signed_request( 'POST', '/api/woo/a' );
		$this->connector->signed_request( 'GET', '/api/woo/a' );
		$this->connector->signed_request( 'GET', '/api/woo/a?x=1' );

		$headers = array_column( array_column( $this->requests, 'args' ), 'headers' );
		$nonces  = array_column( $headers, 'X-SSL-Nonce' );
		$this->assertCount( 4, array_unique( $nonces ) );
		foreach ( $nonces as $nonce ) {
			$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $nonce );
		}
		$sign = fn( $request, $method, $path ) => hash_hmac( 'sha256', Swisslabels_Connector::signing_string( $request['X-SSL-Timestamp'], $request['X-SSL-Nonce'], $method, $path, self::SHOP, '' ), 'secret-abc' );
		$this->assertSame( $sign( $headers[3], 'GET', '/api/woo/a?x=1' ), $headers[3]['X-SSL-Signature'] );
		$this->assertNotSame( $sign( $headers[3], 'GET', '/api/woo/a' ), $headers[3]['X-SSL-Signature'] );
		$this->assertNotSame( $sign( $headers[3], 'POST', '/api/woo/a?x=1' ), $headers[3]['X-SSL-Signature'] );
		$this->assertSame( 'https://woo.app.swiss-shipping-labels.ch/api/woo/a?x=1', $this->requests[3]['url'] );
	}

	/**
	 * Network errors are recorded.
	 *
	 * @return void
	 */
	public function test_request_wp_error() {
		$this->connect();
		$this->responses[] = new WP_Error();
		$this->assertNull( $this->connector->signed_post( '/api/woo/session' ) );
		$this->assertSame( 'cURL error 28: timeout', $this->connector->last_error() );
	}

	/**
	 * HTTP errors without a JSON body, and non-object answers, are recorded.
	 *
	 * @return void
	 */
	public function test_request_bad_answers() {
		$this->connect();
		$this->respond( 500, 'oops' );
		$this->assertNull( $this->connector->signed_post( '/x' ) );
		$this->assertSame( 'The service answered HTTP 500', $this->connector->last_error() );

		$this->respond( 200, 'not json' );
		$this->assertNull( $this->connector->signed_post( '/x' ) );
		$this->assertSame( 'The service sent an unreadable answer.', $this->connector->last_error() );
	}

	/**
	 * The app URL carries the code, and the orders when given.
	 *
	 * @return void
	 */
	public function test_open_app_url() {
		$this->connect();
		$this->respond( 200, array( 'code' => 'a b' ) );
		$this->assertSame( 'https://woo.app.swiss-shipping-labels.ch/?woo_code=a%20b', $this->connector->open_app_url() );
		$this->assertSame( 'https://woo.app.swiss-shipping-labels.ch/api/woo/session', $this->requests[0]['url'] );

		$this->respond( 200, array( 'code' => 'c1' ) );
		$this->assertSame( 'https://woo.app.swiss-shipping-labels.ch/?woo_code=c1&orders=5,7', $this->connector->open_app_url( array( 5, '7' ) ) );
	}

	/**
	 * A failed call or an answer without a code gives an empty URL.
	 *
	 * @return void
	 */
	public function test_open_app_url_failures() {
		$this->assertSame( '', $this->connector->open_app_url() );
		$this->connect();
		$this->respond( 200, array( 'other' => 1 ) );
		$this->assertSame( '', $this->connector->open_app_url() );
		$this->assertStringContainsString( 'sign-in code', $this->connector->last_error() );
	}

	/**
	 * Same host as stored: nothing is sent, but the hour is used up.
	 *
	 * @return void
	 */
	public function test_sync_site_same_host() {
		$this->connect();
		$this->connector->sync_site();
		$this->assertSame( array(), $this->requests );
		$this->assertArrayHasKey( Swisslabels_Connector::SITE_CHECK, $this->transients );
	}

	/**
	 * A staging or development copy never moves the live shop, and the hour is not used up.
	 *
	 * @return void
	 */
	public function test_sync_site_only_in_production() {
		$this->connect();
		$this->home = 'https://staging.example.ch';
		foreach ( array( 'staging', 'development', 'local' ) as $environment ) {
			$this->environment = $environment;
			$this->connector->sync_site();
		}
		$this->assertSame( array(), $this->requests );
		$this->assertSame( array(), $this->transients );
		$this->assertSame( 'shop.example.ch', $this->options[ Swisslabels_Connector::OPT_HOST ] );
	}

	/**
	 * Only the production site on the stored host counts as the original site.
	 *
	 * @return void
	 */
	public function test_is_original_site() {
		$this->connect();
		$this->assertTrue( $this->connector->is_original_site() );
		$this->environment = 'staging';
		$this->assertFalse( $this->connector->is_original_site() );
		$this->environment = 'production';
		$this->home        = 'https://staging.example.ch';
		$this->assertFalse( $this->connector->is_original_site() );
	}

	/**
	 * Not connected: no check at all.
	 *
	 * @return void
	 */
	public function test_sync_site_not_connected() {
		$this->home = 'https://new.example.ch';
		$this->connector->sync_site();
		$this->assertSame( array(), $this->requests );
		$this->assertSame( array(), $this->transients );
	}

	/**
	 * A new host sends the signed site call once and stores the new host.
	 *
	 * @return void
	 */
	public function test_sync_site_domain_change_success() {
		$this->connect();
		$this->home = 'https://New.Example.ch';
		$this->respond( 200, array( 'ok' => true ) );

		$this->connector->sync_site();

		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'https://woo.app.swiss-shipping-labels.ch/api/woo/site', $this->requests[0]['url'] );
		$this->assertSame( array( 'siteUrl' => 'https://new.example.ch' ), json_decode( $this->requests[0]['args']['body'], true ) );
		$this->assertSame( self::SHOP, $this->requests[0]['args']['headers']['X-SSL-Shop'] );
		$this->assertSame( 'new.example.ch', $this->options[ Swisslabels_Connector::OPT_HOST ] );

		$this->connector->sync_site();
		$this->assertCount( 1, $this->requests );
	}

	/**
	 * A failed call keeps the old host and the error, and is not retried within the hour.
	 *
	 * @return void
	 */
	public function test_sync_site_failure_is_throttled() {
		$this->connect();
		$this->home = 'https://new.example.ch';
		$this->respond( 400, array( 'error' => 'keys do not work at the new URL' ) );

		$this->connector->sync_site();
		$this->connector->sync_site();

		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'shop.example.ch', $this->options[ Swisslabels_Connector::OPT_HOST ] );
		$this->assertStringContainsString( 'keys do not work', $this->connector->last_error() );

		unset( $this->transients[ Swisslabels_Connector::SITE_CHECK ] );
		$this->respond( 200, array( 'ok' => true ) );
		$this->connector->sync_site();
		$this->assertSame( 'new.example.ch', $this->options[ Swisslabels_Connector::OPT_HOST ] );
	}

	/**
	 * A plugin that changes home_url() per request domain (WPML, Polylang, domain mapping) is not a
	 * domain change: only the saved main address counts.
	 *
	 * @return void
	 */
	public function test_sync_site_ignores_per_domain_home_url() {
		$this->connect();
		\Brain\Monkey\Functions\when( 'home_url' )->alias( fn( $path = '' ) => 'https://shop.example.de' . $path );

		$this->connector->sync_site();

		$this->assertSame( array(), $this->requests );
		$this->assertSame( 'https://shop.example.ch', $this->connector->site_url() );
	}

	/**
	 * A move into a subfolder sends nothing.
	 *
	 * @return void
	 */
	public function test_sync_site_subfolder() {
		$this->connect();
		$this->home = 'https://new.example.ch/shop';
		$this->connector->sync_site();
		$this->assertSame( array(), $this->requests );
	}

	/**
	 * Purge removes id, secret, host, error, claim and throttle, and revokes our WooCommerce REST keys.
	 *
	 * @return void
	 */
	public function test_purge() {
		$this->connect();
		$this->options[ Swisslabels_Connector::OPT_ERROR ]     = 'e';
		$this->transients[ Swisslabels_Connector::TRANSIENT ]  = 'c';
		$this->transients[ Swisslabels_Connector::SITE_CHECK ] = '1';
		$this->connector->purge();
		$this->assertSame( array(), $this->options );
		$this->assertSame( array(), $this->transients );
		$this->assertSame( array( "DELETE FROM wp_woocommerce_api_keys WHERE description LIKE 'Swiss Shipping Labels - API (%'" ), $this->queries, 'the REST key WooCommerce made for the connect is revoked' );
	}

	/**
	 * A signed GET signs an empty body and sends none.
	 *
	 * @return void
	 */
	public function test_signed_get_signs_an_empty_body() {
		$this->connect();
		$this->respond( 200, array( 'ok' => true ) );
		$this->assertSame( array( 'ok' => true ), $this->connector->signed_request( 'GET', '/api/woo/shipping-options', array( 'ignored' => 1 ) ) );
		$args = $this->requests[0]['args'];
		$this->assertSame( 'GET', $args['method'] );
		$this->assertArrayNotHasKey( 'body', $args );
		$this->assertSame( hash_hmac( 'sha256', Swisslabels_Connector::signing_string( $args['headers']['X-SSL-Timestamp'], $args['headers']['X-SSL-Nonce'], 'GET', '/api/woo/shipping-options', self::SHOP, '' ), 'secret-abc' ), $args['headers']['X-SSL-Signature'] );
	}

	/**
	 * A refusal keeps its status and body for the caller; a success or a missing connection clears them.
	 *
	 * @return void
	 */
	public function test_last_failure() {
		$this->connect();
		$this->respond( 402, array( 'requiresUpgrade' => true ) );
		$this->assertNull( $this->connector->signed_post( '/api/woo/labels' ) );
		$this->assertSame(
			array(
				'status' => 402,
				'body'   => array( 'requiresUpgrade' => true ),
			),
			$this->connector->last_failure()
		);
		$this->respond( 502, 'not json' );
		$this->connector->signed_post( '/api/woo/labels' );
		$this->assertSame(
			array(
				'status' => 502,
				'body'   => array(),
			),
			$this->connector->last_failure()
		); // phpcs:ignore Universal.Arrays.MultipleArraysAndShortArrays
		$this->respond( 200, array() );
		$this->connector->signed_post( '/api/woo/labels' );
		$this->assertNull( $this->connector->last_failure() );
	}

	/**
	 * A 409 with a new shop id is stored and the call repeats once, signed for the new id.
	 *
	 * @return void
	 */
	public function test_moved_shop_retries_once() {
		$this->connect();
		$moved = 'woo:aaaaaaaa-1b2c-4d5e-8f90-a1b2c3d4e5f6';
		$this->respond( 409, array( 'movedTo' => $moved ) );
		$this->respond( 200, array( 'code' => 'c' ) );
		$this->assertSame( array( 'code' => 'c' ), $this->connector->signed_post( '/api/woo/session' ) );
		$this->assertSame( $moved, $this->connector->shop_id() );
		$this->assertSame( array( self::SHOP, $moved ), array_map( fn( $r ) => $r['args']['headers']['X-SSL-Shop'], $this->requests ) );
	}

	/**
	 * A second 409 is not followed, and a 409 without a woo id or on an unsigned call is an ordinary error.
	 *
	 * @return void
	 */
	public function test_moved_shop_is_followed_once_and_only_when_valid() {
		$this->connect();
		$this->respond( 409, array( 'movedTo' => 'woo:bbbbbbbb-1b2c-4d5e-8f90-a1b2c3d4e5f6' ) );
		$this->respond( 409, array( 'movedTo' => 'woo:cccccccc-1b2c-4d5e-8f90-a1b2c3d4e5f6' ) );
		$this->assertNull( $this->connector->signed_post( '/api/woo/session' ) );
		$this->assertCount( 2, $this->requests );

		$this->requests = array();
		$this->respond( 409, array( 'movedTo' => 'evil' ) );
		$this->assertNull( $this->connector->signed_post( '/api/woo/session' ) );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'woo:bbbbbbbb-1b2c-4d5e-8f90-a1b2c3d4e5f6', $this->connector->shop_id() );
	}
}
