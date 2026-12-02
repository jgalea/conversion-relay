<?php

declare( strict_types=1 );

namespace WPConversionHub\Tests\Unit;

use WPConversionHub\Hub\Queue;

final class QueueScheduleTest extends TestCase {

	public function test_a_delivery_already_on_wp_cron_counts_as_scheduled(): void {
		$GLOBALS['wpch_test_cron_dedupe'] = true;
		$event                            = array(
			'event_id' => 'dup-1',
			'type'     => 'purchase',
		);
		$this->assertTrue( Queue::enqueue( $event, 'meta' ) );
		$this->assertTrue( Queue::enqueue( $event, 'meta' ), 'WordPress refuses the duplicate, which is already queued' );
		$this->assertCount( 1, $GLOBALS['wpch_test_scheduled'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_action_scheduler_failures_fall_back_to_wp_cron(): void {
		eval( 'function as_enqueue_async_action( $hook, $args = array(), $group = "" ) { if ( ! empty( $GLOBALS["wpch_test_as_throws"] ) ) { throw new \RuntimeException( "db" ); } return 0; }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged

		$this->assertTrue( Queue::enqueue( array( 'event_id' => 'as-0' ), 'meta' ), 'stored 0' );
		$GLOBALS['wpch_test_as_throws'] = true;
		$this->assertTrue( Queue::enqueue( array( 'event_id' => 'as-throw' ), 'meta' ), 'threw' );
		$this->assertCount( 2, $GLOBALS['wpch_test_scheduled'] );
	}
}
