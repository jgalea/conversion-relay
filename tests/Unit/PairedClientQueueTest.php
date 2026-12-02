<?php

declare( strict_types=1 );

namespace WPConversionHub\Tests\Unit;

use WPConversionHub\Hub\ClientQueue;

final class PairedClientQueueTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$_COOKIE['wpch_cq'] = 'visitor1';
	}

	private function event( string $id ): array {
		return array(
			'event_id' => $id,
			'type'     => 'form_submission',
		);
	}

	public function test_take_removes_one_event_from_the_request_and_the_stored_queue(): void {
		ClientQueue::add( $this->event( 'keep' ), array( 'meta' ) );
		ClientQueue::add( $this->event( 'mine' ), array( 'meta', 'tiktok' ) );

		$taken = ClientQueue::take( 'mine' );

		$this->assertCount( 1, $taken );
		$this->assertSame( 'mine', $taken[0]['event']['event_id'] );
		$this->assertSame( array( 'meta', 'tiktok' ), $taken[0]['destinations'] );

		$stored = get_transient( 'wpch_cq_visitor1' );
		$this->assertCount( 1, $stored );
		$this->assertSame( 'keep', $stored[0]['event']['event_id'] );

		$rest = ClientQueue::flush();
		$this->assertCount( 1, $rest );
		$this->assertSame( 'keep', $rest[0]['event']['event_id'] );
	}

	public function test_take_clears_the_stored_queue_when_nothing_else_waits(): void {
		ClientQueue::add( $this->event( 'mine' ), array( 'meta' ) );
		ClientQueue::take( 'mine' );

		$this->assertFalse( ClientQueue::has_pending() );
		$this->assertSame( array(), ClientQueue::flush() );
	}

	public function test_take_returns_nothing_for_an_unknown_event(): void {
		ClientQueue::add( $this->event( 'keep' ), array( 'meta' ) );

		$this->assertSame( array(), ClientQueue::take( 'other' ) );
		$this->assertSame( array(), ClientQueue::take( '' ) );
		$this->assertCount( 1, ClientQueue::flush() );
	}

	public function test_expose_entry_survives_dedupe_once(): void {
		ClientQueue::add( $this->event( 'e1' ), array(), true );
		ClientQueue::add( $this->event( 'e1' ), array(), true );

		$out = ClientQueue::flush();

		$this->assertCount( 1, $out );
		$this->assertSame( array(), $out[0]['destinations'] );
		$this->assertTrue( $out[0]['expose'] );
	}

	public function test_entry_without_destinations_or_expose_is_not_queued(): void {
		ClientQueue::add( $this->event( 'e1' ), array() );

		$this->assertSame( array(), ClientQueue::flush() );
	}
}
