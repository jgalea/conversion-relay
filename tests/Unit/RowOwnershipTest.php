<?php

declare( strict_types=1 );

namespace WPConversionHub\Tests\Unit;

use WPConversionHub\Destinations\DeliveryResult;
use WPConversionHub\Destinations\DestinationInterface;
use WPConversionHub\Event\NormalizedEvent;
use WPConversionHub\Hub\Dispatcher;
use WPConversionHub\Storage\EventLog;
use WPConversionHub\Support\Registry;

final class RowOwnershipTest extends TestCase {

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

	private function swapRow( string $event_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE wp_wpch_events SET source = %s, entity_id = %s WHERE event_id = %s', 'contact-form-7', '12', $event_id ) );
	}

	private function dispatcherWithSend( callable $send ): Dispatcher {
		$registry = new Registry();
		$registry->add_destination(
			new class( $send ) implements DestinationInterface {
				private $send;
				public function __construct( callable $send ) {
					$this->send = $send;
				}
				public function id(): string {
					return 'meta';
				}
				public function label(): string {
					return 'Meta';
				}
				public function transports(): array {
					return array( self::TRANSPORT_SERVER );
				}
				public function consent_category(): string {
					return 'marketing';
				}
				public function capabilities(): array {
					return array();
				}
				public function settings_fields(): array {
					return array();
				}
				public function is_configured(): bool {
					return true;
				}
				public function send_server( NormalizedEvent $event ): DeliveryResult {
					return ( $this->send )( $event );
				}
				public function client_config(): array {
					return array();
				}
			}
		);
		return new Dispatcher( $registry );
	}

	public function test_a_row_with_the_same_type_but_another_source_counts_as_taken(): void {
		$event = $this->purchase();
		EventLog::record_pending( $event->event_id, 'meta', 'purchase', 'contact-form-7', '12', array() );

		$this->assertTrue( EventLog::taken_by_other( $event->event_id, 'meta', 'purchase', $event->source, $event->entity_id ) );
		$this->assertFalse( EventLog::taken_by_other( $event->event_id, 'meta', 'purchase', 'contact-form-7', '12' ) );
	}

	public function test_delivery_leaves_a_row_that_belongs_to_another_event_of_the_same_type(): void {
		$this->configure( $this->metaServer() );
		$event = $this->purchase();
		EventLog::record_pending( $event->event_id, 'meta', 'purchase', 'contact-form-7', '12', array() );

		$GLOBALS['wpch_test_http'] = array();
		$this->dispatcher->deliver( array( 'event' => $event->to_array(), 'destination' => 'meta' ) );

		$this->assertSame( array(), $GLOBALS['wpch_test_http'] );
		$this->assertSame( EventLog::STATUS_PENDING, $this->logStatus( $event->event_id, 'meta' ) );
	}

	/**
	 * @return array<string,array{0:bool,1:bool}>
	 */
	public function outcomes(): array {
		return array(
			'sent'      => array( true, true ),
			'retryable' => array( false, true ),
			'rejected'  => array( false, false ),
		);
	}

	/**
	 * @dataProvider outcomes
	 */
	public function test_a_row_taken_while_sending_is_not_overwritten_or_retried( bool $ok, bool $retryable ): void {
		$this->configure( $this->metaServer() );
		$event = $this->purchase();
		EventLog::record_pending( $event->event_id, 'meta', 'purchase', 'woocommerce', '1001', array() );
		$scheduled = count( $GLOBALS['wpch_test_scheduled'] );

		$dispatcher = $this->dispatcherWithSend(
			function () use ( $event, $ok, $retryable ): DeliveryResult {
				$this->swapRow( $event->event_id );
				if ( $ok ) {
					return DeliveryResult::success();
				}
				return $retryable ? DeliveryResult::failure( 'timeout' ) : DeliveryResult::rejected( 'refused' );
			}
		);
		$dispatcher->deliver( array( 'event' => $event->to_array(), 'destination' => 'meta' ) );

		$this->assertSame( EventLog::STATUS_PENDING, $this->logStatus( $event->event_id, 'meta' ) );
		$this->assertSame( 0, EventLog::attempts( $event->event_id, 'meta' ) );
		$this->assertCount( $scheduled, $GLOBALS['wpch_test_scheduled'], 'no retry is queued' );
	}

	public function test_a_row_that_still_belongs_to_the_event_is_updated(): void {
		$this->configure( $this->metaServer() );
		$event = $this->purchase();
		EventLog::record_pending( $event->event_id, 'meta', 'purchase', 'woocommerce', '1001', array() );

		$this->dispatcherWithSend( static fn(): DeliveryResult => DeliveryResult::success() )->deliver( array( 'event' => $event->to_array(), 'destination' => 'meta' ) );

		$this->assertSame( EventLog::STATUS_SENT, $this->logStatus( $event->event_id, 'meta' ) );
	}
}
