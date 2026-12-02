<?php

declare( strict_types=1 );

namespace WPConversionHub\Tests\Unit;

use WPConversionHub\Event\NormalizedEvent;
use WPConversionHub\Storage\EventLog;

final class LegacyEventIdTest extends TestCase {

	private function purchase(): NormalizedEvent {
		return NormalizedEvent::create(
			array(
				'type'      => 'purchase',
				'source'    => 'woocommerce',
				'entity_id' => '1001',
				'value'     => 50.0,
				'currency'  => 'EUR',
			)
		);
	}

	private function legacy_id(): string {
		return substr( md5( 'woocommerce|purchase|1001' ), 0, 24 );
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private function purchaseRows( string $destination ): array {
		return array_values(
			array_filter(
				EventLog::recent( 50 ),
				static fn( array $row ): bool => $destination === $row['destination'] && 'purchase' === $row['type']
			)
		);
	}

	public function test_an_order_sent_before_the_upgrade_is_not_sent_again_under_the_new_id(): void {
		$this->configure( $this->metaServer(), array( 'consent' => array( 'require_consent' => false ) ) );

		EventLog::record_pending( $this->legacy_id(), 'meta', 'purchase', 'woocommerce', '1001', array() );
		EventLog::mark_sent( $this->legacy_id(), 'meta' );

		$this->dispatcher->dispatch( $this->purchase() );

		$this->assertCount( 1, $this->purchaseRows( 'meta' ), 'no second row for the same order' );
		$this->assertSame( array(), $this->queued() );
	}

	public function test_an_order_still_retrying_under_the_old_id_is_not_queued_again(): void {
		$this->configure( $this->metaServer(), array( 'consent' => array( 'require_consent' => false ) ) );

		EventLog::record_pending( $this->legacy_id(), 'meta', 'purchase', 'woocommerce', '1001', array() );
		EventLog::mark_failed( $this->legacy_id(), 'meta', 'timeout', 1 );

		$this->dispatcher->dispatch( $this->purchase() );

		$this->assertCount( 1, $this->purchaseRows( 'meta' ) );
		$this->assertSame( array(), $this->queued() );
	}

	public function test_a_legacy_row_for_another_destination_does_not_block_this_one(): void {
		$this->configure( $this->metaServer(), array( 'consent' => array( 'require_consent' => false ) ) );

		EventLog::record_pending( $this->legacy_id(), 'webhook', 'purchase', 'woocommerce', '1001', array() );
		EventLog::mark_sent( $this->legacy_id(), 'webhook' );

		$this->dispatcher->dispatch( $this->purchase() );

		$this->assertCount( 1, $this->purchaseRows( 'meta' ) );
		$this->assertCount( 1, $this->queued() );
	}

	public function test_a_row_under_the_old_id_for_a_different_entity_does_not_block_the_order(): void {
		$this->configure( $this->metaServer(), array( 'consent' => array( 'require_consent' => false ) ) );

		EventLog::record_pending( $this->legacy_id(), 'meta', 'form_submission', 'contact_form_7', '', array() );

		$this->dispatcher->dispatch( $this->purchase() );

		$this->assertCount( 1, $this->purchaseRows( 'meta' ) );
		$this->assertCount( 1, $this->queued() );
	}

	public function test_a_supplied_event_id_is_never_matched_to_a_legacy_row(): void {
		$this->configure( $this->metaServer(), array( 'consent' => array( 'require_consent' => false ) ) );

		EventLog::record_pending( $this->legacy_id(), 'meta', 'purchase', 'woocommerce', '1001', array() );
		EventLog::mark_sent( $this->legacy_id(), 'meta' );

		$this->assertTrue( EventLog::record_pending( 'supplied-id-0000000001', 'meta', 'purchase', 'woocommerce', '1001', array() ) );
	}
}
