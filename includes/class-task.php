<?php
/**
 * WooCommerce Home task list entry. Loaded only when WooCommerce provides the Task class.
 *
 * @package Swiss_Shipping_Labels
 */

use Automattic\WooCommerce\Admin\Features\OnboardingTasks\Task;
use Automattic\WooCommerce\Admin\Features\OnboardingTasks\TaskLists;

defined( 'ABSPATH' ) || exit;

/**
 * "Connect Swiss Shipping Labels" in the Extended task list.
 */
class Swisslabels_Task extends Task {

	/**
	 * Connector.
	 *
	 * @var Swisslabels_Connector
	 */
	private $connector;

	/**
	 * Constructor.
	 *
	 * @param mixed                 $task_list WooCommerce task list.
	 * @param Swisslabels_Connector $connector Connector.
	 */
	public function __construct( $task_list, Swisslabels_Connector $connector ) {
		parent::__construct( $task_list );
		$this->connector = $connector;
	}

	/**
	 * Adds the task to the Extended list once WooCommerce has built its lists.
	 *
	 * @param Swisslabels_Connector $connector Connector.
	 * @return void
	 */
	public static function register( Swisslabels_Connector $connector ) {
		add_action(
			'init',
			static function () use ( $connector ) {
				TaskLists::add_task( 'extended', new self( TaskLists::get_list( 'extended' ), $connector ) );
			},
			20
		);
	}

	/**
	 * Task id.
	 *
	 * @return string
	 */
	public function get_id() {
		return 'swisslabels_connect';
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function get_title() {
		return __( 'Connect Swiss Shipping Labels', 'swiss-shipping-labels' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function get_content() {
		return __( 'Create Swiss Post labels and WebStamps for your orders.', 'swiss-shipping-labels' );
	}

	/**
	 * Time estimate.
	 *
	 * @return string
	 */
	public function get_time() {
		return __( '2 minutes', 'swiss-shipping-labels' );
	}

	/**
	 * Done when the store is connected.
	 *
	 * @return bool
	 */
	public function is_complete() {
		return $this->connector->is_connected();
	}

	/**
	 * Our admin page.
	 *
	 * @return string
	 */
	public function get_action_url() {
		return admin_url( 'admin.php?page=' . Swisslabels_Admin_Page::SLUG );
	}
}
