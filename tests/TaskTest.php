<?php
/**
 * Tests for Swisslabels_Task.
 *
 * @package Swiss_Shipping_Labels
 */

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Automattic\WooCommerce\Admin\Features\OnboardingTasks\TaskLists;

require_once dirname( __DIR__ ) . '/includes/class-admin-page.php';

/**
 * WooCommerce Home task.
 */
class TaskTest extends Swisslabels_WP_Test_Case {

	/**
	 * Registers on init and adds the task to the Extended list.
	 *
	 * @return void
	 */
	public function test_register_adds_task_to_extended_list() {
		require_once dirname( __DIR__ ) . '/includes/class-task.php';
		TaskLists::$added = array();
		Actions\expectAdded( 'init' )->once()->with( Mockery::type( 'Closure' ), 20 )->whenHappen(
			function ( $callback ) {
				$callback();
			}
		);
		Swisslabels_Task::register( new Swisslabels_Connector() );

		$this->assertCount( 1, TaskLists::$added );
		$this->assertSame( 'extended', TaskLists::$added[0][0] );
		$this->assertInstanceOf( Swisslabels_Task::class, TaskLists::$added[0][1] );
		$this->assertSame( 'list-extended', TaskLists::$added[0][1]->list );
	}

	/**
	 * Texts, URL and completion.
	 *
	 * @return void
	 */
	public function test_task_fields_and_completion() {
		require_once dirname( __DIR__ ) . '/includes/class-task.php';
		$task = new Swisslabels_Task( null, new Swisslabels_Connector() );
		$this->assertSame( 'swisslabels_connect', $task->get_id() );
		$this->assertSame( 'Connect Swiss Shipping Labels', $task->get_title() );
		$this->assertSame( 'Create Swiss Post labels and WebStamps for your orders.', $task->get_content() );
		$this->assertSame( '2 minutes', $task->get_time() );
		$this->assertSame( 'https://shop.example.ch/wp-admin/admin.php?page=swiss-shipping-labels', $task->get_action_url() );
		$this->assertFalse( $task->is_complete() );
		$this->connect();
		$this->assertTrue( $task->is_complete() );
	}
}
