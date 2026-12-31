<?php
/**
 * Test bootstrap: Composer autoload and the few WordPress/WooCommerce symbols that are not functions.
 *
 * @package Swiss_Shipping_Labels
 */

namespace Automattic\WooCommerce\Utilities {
	/**
	 * Records declare_compatibility() calls.
	 */
	class FeaturesUtil {
		/**
		 * Calls made.
		 *
		 * @var array
		 */
		public static $calls = array();

		/**
		 * Stub.
		 *
		 * @param string $feature Feature id.
		 * @param string $file    Plugin file.
		 * @param bool   $compat  Compatible.
		 * @return void
		 */
		public static function declare_compatibility( $feature, $file, $compat ) {
			self::$calls[] = array( $feature, $file, $compat );
		}
	}
}

namespace Automattic\WooCommerce\Admin\Features\OnboardingTasks {
	/** Stand-in for the WooCommerce task base class. */
	abstract class Task {
		/**
		 * List.
		 *
		 * @var mixed
		 */
		public $list;

		/**
		 * Constructor.
		 *
		 * @param mixed $list Task list.
		 */
		public function __construct( $list = null ) {
			$this->list = $list;
		}
	}

	/** Stand-in that records added tasks. */
	class TaskLists {
		/**
		 * Added tasks: list id and task.
		 *
		 * @var array
		 */
		public static $added = array();

		/**
		 * Stub.
		 *
		 * @param string $id List id.
		 * @return string
		 */
		public static function get_list( $id ) {
			return 'list-' . $id;
		}

		/**
		 * Stub.
		 *
		 * @param string $list_id List id.
		 * @param object $task    Task.
		 * @return void
		 */
		public static function add_task( $list_id, $task ) {
			self::$added[] = array( $list_id, $task );
		}
	}
}

namespace {
	require_once dirname( __DIR__ ) . '/vendor/autoload.php';

	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
	define( 'MINUTE_IN_SECONDS', 60 );
	define( 'HOUR_IN_SECONDS', 3600 );
	define( 'WC_VERSION', '11.4.0' );
	define( 'WP_LANG_DIR', sys_get_temp_dir() . '/swisslabels-lang-' . getmypid() );

	/** WP_Post stub. */
	class WP_Post { // phpcs:ignore
		/** @var int */
		public $ID = 0;
	}

	/** WP_Error stub. */
	class WP_Error { // phpcs:ignore
		/** @var string */
		private $code;

		/** @var string */
		private $message;

		/**
		 * Constructor.
		 *
		 * @param string $code    Code.
		 * @param string $message Message.
		 */
		public function __construct( $code = '', $message = 'cURL error 28: timeout' ) {
			$this->code    = $code;
			$this->message = $message;
		}

		/** @return string */
		public function get_error_code() {
			return $this->code;
		}

		/** @return string */
		public function get_error_message() {
			return $this->message;
		}
	}

	require_once __DIR__ . '/class-wp-test-case.php';
}
