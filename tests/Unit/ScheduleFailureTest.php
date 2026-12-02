<?php

declare( strict_types=1 );

namespace WPConversionHub\Tests\Unit;

use WPConversionHub\Event\NormalizedEvent;
use WPConversionHub\Hub\Queue;
use WPConversionHub\Storage\EventLog;

final class ScheduleFailureTest extends TestCase {

	public function testAFailedScheduleLeavesARowTheRetryCanRecover(): void {
		$this->configure( $this->metaServer(), array( 'consent' => array( 'ads_default' => 'granted' ) ) );
		$GLOBALS['wpch_test_schedule_fails'] = true;

		$event = NormalizedEvent::create(
			array(
				'type'   => 'form_submission',
				'source' => 'cf7',
			)
		);
		$this->dispatcher->dispatch( $event );

		$this->assertSame( array(), $GLOBALS['wpch_test_scheduled'] );
		$this->assertSame( EventLog::STATUS_FAILED, $this->logStatus( $event->event_id, 'meta' ) );
		$this->assertSame( 0, EventLog::attempts( $event->event_id, 'meta' ), 'no delivery was attempted' );

		$GLOBALS['wpch_test_schedule_fails'] = false;
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET updated_at = %s', 'wp_wpch_events', gmdate( 'Y-m-d H:i:s', time() - 6 * MINUTE_IN_SECONDS ) ) );
		$stuck = EventLog::stuck();
		$this->assertCount( 1, $stuck );
		$this->assertSame( 1, Queue::retry_rows( $stuck ) );
		$this->assertCount( 1, $GLOBALS['wpch_test_scheduled'] );
	}

	public function testARetryThatCannotBeScheduledIsNotCountedAsQueued(): void {
		EventLog::record_pending( 'a', 'meta', 'purchase', 'woocommerce', '1', array( 'type' => 'purchase', 'source' => 'woocommerce' ) );
		EventLog::mark_failed( 'a', 'meta', 'boom', EventLog::MAX_ATTEMPTS );
		$GLOBALS['wpch_test_schedule_fails'] = true;

		$this->assertSame( 0, Queue::retry_rows( EventLog::stuck() ) );
		$this->assertSame( EventLog::STATUS_FAILED, $this->logStatus( 'a', 'meta' ), 'it stays visible for the next retry' );
	}
}
