<?php

declare( strict_types=1 );

namespace WPConversionHub\Tests\Unit;

use WPConversionHub\Storage\EventLog;

final class StuckRowsTest extends TestCase {

	private function age( string $event_id, int $seconds ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET updated_at = %s WHERE event_id = %s', 'wp_wpch_events', gmdate( 'Y-m-d H:i:s', time() - $seconds ), $event_id ) );
	}

	public function test_an_unscheduled_row_waits_a_few_minutes_before_retry_all_picks_it_up(): void {
		EventLog::record_pending( 'u1', 'meta', 'purchase', 'woocommerce', '1', array( 'type' => 'purchase' ) );
		EventLog::mark_unscheduled( 'u1', 'meta', 'could not schedule' );

		$this->assertSame( array(), EventLog::stuck(), 'fresh unscheduled rows are left for a moment' );
		$id = (int) EventLog::recent( 1 )[0]['id'];
		$this->assertCount( 1, EventLog::stuck( $id ), 'but a retry by id takes it straight away' );

		$this->age( 'u1', 6 * MINUTE_IN_SECONDS );
		$this->assertCount( 1, EventLog::stuck() );
	}
}
