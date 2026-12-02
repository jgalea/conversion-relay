<?php

declare( strict_types=1 );

namespace WPConversionHub\Tests\Unit;

use WPConversionHub\Hub\ClientQueue;

final class ClientQueueTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$_COOKIE['wpch_cq'] = 'visitor1';
		$GLOBALS['wpch_test_transients'] = array();
	}

	protected function tearDown(): void {
		unset( $_COOKIE['wpch_cq'] );
		parent::tearDown();
	}

	private function event( string $id ): array {
		return array( 'event_id' => $id, 'type' => 'purchase' );
	}

	public function testEventAddedAndFlushedInOneRequestIsEmittedOnce(): void {
		ClientQueue::add( $this->event( 'e1' ), array( 'meta', 'ga4' ) );

		$out = ClientQueue::flush();

		$this->assertCount( 1, $out );
		$this->assertSame( array( 'meta', 'ga4' ), $out[0]['destinations'] );
	}

	public function testDestinationsAlreadySeenAreDroppedFromLaterEntries(): void {
		ClientQueue::add( $this->event( 'e1' ), array( 'meta' ) );
		ClientQueue::add( $this->event( 'e1' ), array( 'meta', 'ga4' ) );

		$out = ClientQueue::flush();

		$this->assertCount( 2, $out );
		$this->assertSame( array( 'meta' ), $out[0]['destinations'] );
		$this->assertSame( array( 'ga4' ), $out[1]['destinations'] );
	}

	public function testFlushDoesNotReturnTheSameEntryTwice(): void {
		ClientQueue::add( $this->event( 'e1' ), array( 'meta' ) );
		ClientQueue::flush();

		$this->assertSame( array(), ClientQueue::flush() );
	}
}
