<?php

declare( strict_types=1 );

namespace WPConversionHub\Tests\Unit;

use WPConversionHub\Event\NormalizedEvent;
use WPConversionHub\Storage\EventLog;

final class DeliveryRecheckTest extends TestCase {

	private function queueMetaForm(): array {
		$this->configure( $this->metaServer(), array( 'consent' => array( 'ads_default' => 'granted' ) ) );
		$this->dispatcher->dispatch(
			NormalizedEvent::create(
				array(
					'type'   => 'form_submission',
					'source' => 'cf7',
				)
			)
		);
		$queued = $this->queued();
		$this->assertCount( 1, $queued );
		return $queued[0];
	}

	/**
	 * @return array<string,array<string,mixed>>
	 */
	public function changedSettings(): array {
		return array(
			'turned off'         => array( array( 'enabled' => false ) ),
			'token removed'      => array( array( 'access_token' => '' ) ),
			'event type dropped' => array( array( 'events' => array( 'purchase' ) ) ),
		);
	}

	/**
	 * @dataProvider changedSettings
	 * @param array<string,mixed> $change
	 */
	public function testWorkerSkipsADestinationWhoseSettingsChangedAfterCapture( array $change ): void {
		$args                           = $this->queueMetaForm();
		$GLOBALS['wpch_test_scheduled'] = array();
		$GLOBALS['wpch_test_http']      = array();

		$this->configure(
			array( 'meta' => array_merge( $this->metaServer()['meta'], $change ) ),
			array( 'consent' => array( 'ads_default' => 'granted' ) )
		);
		$this->dispatcher->deliver( $args );

		$this->assertSame( array(), $GLOBALS['wpch_test_http'], 'nothing goes out' );
		$this->assertSame( array(), $GLOBALS['wpch_test_scheduled'], 'and nothing is retried' );
		$this->assertSame( EventLog::STATUS_SKIPPED, $this->logStatus( $args['event']['event_id'], 'meta' ) );
		$this->assertNotSame( '', $this->row( $args['event']['event_id'] )['response'], 'the row says why' );
	}

	/**
	 * @return array<string,mixed>
	 */
	private function row( string $event_id ): array {
		foreach ( EventLog::recent( 500 ) as $row ) {
			if ( $row['event_id'] === $event_id && 'meta' === $row['destination'] ) {
				return $row;
			}
		}
		$this->fail( 'no log row for ' . $event_id );
	}

	public function testASkippedDeliveryCanBeRequeuedFromItsLogRowOnly(): void {
		$args = $this->queueMetaForm();
		$this->configure(
			array( 'meta' => array_merge( $this->metaServer()['meta'], array( 'enabled' => false ) ) ),
			array( 'consent' => array( 'ads_default' => 'granted' ) )
		);
		$this->dispatcher->deliver( $args );
		$row = $this->row( $args['event']['event_id'] );
		$this->assertSame( EventLog::STATUS_SKIPPED, $row['status'] );

		$this->assertSame( array(), EventLog::stuck(), 'retry all leaves skipped rows alone' );

		$GLOBALS['wpch_test_scheduled'] = array();
		$this->assertSame( 1, \WPConversionHub\Hub\Queue::retry_rows( EventLog::stuck( (int) $row['id'] ) ) );
		$this->assertSame( EventLog::STATUS_PENDING, $this->logStatus( $args['event']['event_id'], 'meta' ) );
		$this->assertCount( 1, $this->queued() );
	}

	public function testWorkerStillSendsWhenSettingsAreUnchanged(): void {
		$args                      = $this->queueMetaForm();
		$GLOBALS['wpch_test_http'] = array();
		$this->dispatcher->deliver( $args );

		$this->assertCount( 1, $GLOBALS['wpch_test_http'] );
		$this->assertSame( EventLog::STATUS_SENT, $this->logStatus( $args['event']['event_id'], 'meta' ) );
	}
}
