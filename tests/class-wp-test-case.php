<?php
/**
 * Base test case: Brain Monkey plus in-memory options, transients and common WordPress functions.
 *
 * @package Swiss_Shipping_Labels
 */

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/includes/class-connector.php';
require_once dirname( __DIR__ ) . '/includes/class-assets.php';

/**
 * Base class for the plugin tests.
 */
abstract class Swisslabels_WP_Test_Case extends TestCase {

	use MockeryPHPUnitIntegration;

	const SHOP = 'woo:6f1c2a3e-1b2c-4d5e-8f90-a1b2c3d4e5f6';

	/**
	 * Options store.
	 *
	 * @var array
	 */
	protected $options = array();

	/**
	 * Transients store.
	 *
	 * @var array
	 */
	protected $transients = array();

	/**
	 * Home URL used by the stubs.
	 *
	 * @var string
	 */
	protected $home = 'https://Shop.Example.ch';

	/**
	 * Permalink structure ('' is the setting "Plain").
	 *
	 * @var string
	 */
	protected $permalinks = '/%postname%/';

	/**
	 * Environment type returned by wp_get_environment_type().
	 *
	 * @var string
	 */
	protected $environment = 'production';

	/**
	 * Admin locale returned by get_user_locale().
	 *
	 * @var string
	 */
	protected $locale = 'en_US';

	/**
	 * Whether the user has the capability.
	 *
	 * @var bool
	 */
	protected $can = true;

	/**
	 * HTTP requests sent: url and args.
	 *
	 * @var array
	 */
	protected $requests = array();

	/**
	 * Queued HTTP responses.
	 *
	 * @var array
	 */
	protected $responses = array();

	/**
	 * SQL statements sent through the fake $wpdb.
	 *
	 * @var string[]
	 */
	protected $queries = array();

	/**
	 * Starts Brain Monkey and stubs the WordPress functions the plugin uses.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__ ) . '/includes/channel.php';
		Monkey\setUp();
		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		Functions\when( 'wp_add_inline_style' )->justReturn( true );
		$this->options     = array();
		$this->transients  = array();
		$this->requests    = array();
		$this->queries     = array();
		$GLOBALS['wpdb']   = new Swisslabels_Fake_Wpdb( $this->queries );
		$this->responses   = array();
		$this->can         = true;
		$this->environment = 'production';
		$this->home        = 'https://Shop.Example.ch';

		Functions\when( 'get_option' )->alias(
			function ( $key, $default = false ) {
				if ( 'home' === $key ) {
					return $this->home;
				}
				if ( 'permalink_structure' === $key ) {
					return $this->permalinks;
				}
				return $this->options[ $key ] ?? $default;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( $key, $value ) {
				$this->options[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( $key ) {
				unset( $this->options[ $key ] );
				return true;
			}
		);
		Functions\when( 'get_transient' )->alias( fn( $key ) => $this->transients[ $key ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( $key, $value ) {
				$this->transients[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $key ) {
				unset( $this->transients[ $key ] );
				return true;
			}
		);
		Functions\when( 'wp_get_environment_type' )->alias( fn() => $this->environment );
		Functions\when( 'home_url' )->alias( fn( $path = '' ) => $this->home . $path );
		// As on a site that switched automatic updates off; the tests about them turn it on.
		Functions\when( 'wp_is_auto_update_enabled_for_type' )->justReturn( false );
		Functions\when( 'plugin_basename' )->alias( fn( $file ) => 'swiss-shipping-labels/' . basename( $file ) );
		Functions\when( 'admin_url' )->alias( fn( $path = '' ) => 'https://shop.example.ch/wp-admin/' . $path );
		Functions\when( 'plugins_url' )->alias( fn( $path ) => 'https://shop.example.ch/wp-content/plugins/swiss-shipping-labels/' . $path );
		Functions\when( 'get_bloginfo' )->justReturn( '7.2' );
		Functions\when( 'get_user_locale' )->alias( fn() => $this->locale );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( 'trim' );
		Functions\when( 'sanitize_key' )->alias( 'strtolower' );
		Functions\when( 'absint' )->alias( fn( $value ) => abs( (int) $value ) );
		Functions\when( 'current_user_can' )->alias( fn() => $this->can );
		Functions\when( 'add_query_arg' )->alias( fn( $key, $value, $url ) => $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . $key . '=' . $value );
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce123' );
		Functions\when( 'wp_verify_nonce' )->alias( fn( $nonce ) => 'nonce123' === $nonce ? 1 : false );
		Functions\when( 'wp_nonce_url' )->alias( fn( $url ) => $url . '&_wpnonce=nonce123' );
		Functions\when( 'wp_nonce_field' )->alias(
			function ( $action ) {
				echo '<input type="hidden" name="_wpnonce" value="nonce123" data-action="' . $action . '">';
			}
		);
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'wp_die' )->alias(
			function ( $message ) {
				throw new RuntimeException( 'wp_die: ' . $message );
			}
		);
		Functions\when( 'is_wp_error' )->alias( fn( $thing ) => $thing instanceof WP_Error );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( fn( $response ) => $response['code'] );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $response ) => $response['body'] );
		Functions\when( 'wp_remote_request' )->alias(
			function ( $url, $args ) {
				$this->requests[] = array(
					'url'  => $url,
					'args' => $args,
				);
				return array_shift( $this->responses );
			}
		);
	}

	/**
	 * Stops Brain Monkey.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Queues an HTTP answer.
	 *
	 * @param int          $code HTTP status.
	 * @param array|string $body Array (JSON encoded) or raw string.
	 * @return void
	 */
	protected function respond( $code, $body ) {
		$this->responses[] = array(
			'code' => $code,
			'body' => is_array( $body ) ? wp_json_encode( $body ) : $body,
		);
	}

	/**
	 * Stores a connector secret as if the store were connected.
	 *
	 * @return void
	 */
	protected function connect() {
		$this->options[ Swisslabels_Connector::OPT_SECRET ] = 'secret-abc';
		$this->options[ Swisslabels_Connector::OPT_SHOP ]   = self::SHOP;
		$this->options[ Swisslabels_Connector::OPT_HOST ]   = 'shop.example.ch';
	}

	/**
	 * Calls $fn and returns what it printed.
	 *
	 * @param callable $fn Callback.
	 * @return string
	 */
	protected function capture( callable $fn ) {
		ob_start();
		$fn();
		return ob_get_clean();
	}
}

/**
 * Minimal $wpdb: prepare() fills %s with quoted values, query() records the SQL.
 */
class Swisslabels_Fake_Wpdb {
	/**
	 * Table prefix.
	 *
	 * @var string
	 */
	public $prefix = 'wp_';

	/**
	 * Where query() records the SQL.
	 *
	 * @var string[]
	 */
	private $log;

	/**
	 * @param string[] $log Array the SQL is recorded in.
	 */
	public function __construct( array &$log ) {
		$this->log = &$log;
	}

	/**
	 * @param string $text Text for a LIKE pattern.
	 * @return string
	 */
	public function esc_like( $text ) {
		return addcslashes( $text, '_%\\' );
	}

	/**
	 * @param string $sql  SQL with %s placeholders.
	 * @param mixed  ...$args Values.
	 * @return string
	 */
	public function prepare( $sql, ...$args ) {
		return vsprintf( str_replace( '%s', "'%s'", $sql ), $args );
	}

	/**
	 * @param string $sql SQL.
	 * @return string|null 7 as the newest key id.
	 */
	public function get_var( $sql ) {
		return false !== strpos( $sql, 'MAX(key_id)' ) ? '7' : null;
	}

	/**
	 * @param string $sql SQL.
	 * @return int Rows affected.
	 */
	public function query( $sql ) {
		$this->log[] = $sql;
		return 1;
	}
}
