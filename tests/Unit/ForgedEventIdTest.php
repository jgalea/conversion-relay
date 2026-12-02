<?php

declare( strict_types=1 );

namespace WPConversionHub\Tests\Unit;

use WPConversionHub\Event\NormalizedEvent;
use WPConversionHub\Sources\ContactForm7;

final class ForgedEventIdTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$_GET               = array();
		$_POST              = array();
		$_COOKIE            = array( 'wpch_cq' => 'visitor1' );
	}

	protected function tearDown(): void {
		$_GET    = array();
		$_POST   = array();
		$_COOKIE = array();
		parent::tearDown();
	}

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

	public function test_server_ids_are_24_hex_and_stable_per_entity(): void {
		$a = $this->purchase();
		$b = $this->purchase();

		$this->assertMatchesRegularExpression( '/^[0-9a-f]{24}$/', $a->event_id );
		$this->assertSame( $a->event_id, $b->event_id );
	}

	public function test_server_ids_cannot_be_derived_from_the_entity_alone(): void {
		$this->assertNotSame( substr( md5( 'woocommerce|purchase|1001' ), 0, 24 ), $this->purchase()->event_id );
	}

	/**
	 * @return array<string,array{0:bool}>
	 */
	public function postedIds(): array {
		return array(
			'guessed legacy id' => array( false ),
			'real server id'    => array( true ),
		);
	}

	/**
	 * @dataProvider postedIds
	 */
	public function test_a_form_posting_an_order_id_does_not_block_the_purchase( bool $real ): void {
		$this->configure( $this->metaServer(), array( 'consent' => array( 'require_consent' => false ) ) );

		$_POST['_wpch_eid'] = $real ? $this->purchase()->event_id : substr( md5( 'woocommerce|purchase|1001' ), 0, 24 );
		$cf7                = new ContactForm7();
		$cf7->register( $this->dispatcher );
		$cf7->on_sent(
			new class() {
				public function id(): int {
					return 12;
				}
				public function title(): string {
					return 'Contact';
				}
			}
		);
		$_POST = array();

		$purchase = $this->purchase();
		$this->dispatcher->dispatch( $purchase );

		$rows = array_filter(
			\WPConversionHub\Storage\EventLog::recent( 50 ),
			static fn( array $row ): bool => 'meta' === $row['destination'] && 'purchase' === $row['type']
		);
		$this->assertCount( 1, $rows, 'the purchase has its own log row' );
		$this->assertContains( 'purchase', array_column( array_column( $this->queued(), 'event' ), 'type' ) );

		if ( $real ) {
			$GLOBALS['wpch_test_http'] = array();
			foreach ( $this->queued() as $args ) {
				$this->dispatcher->deliver( $args );
			}
			$sent = array_map( static fn( array $call ): string => json_decode( $call['args']['body'], true )['data'][0]['event_name'], $GLOBALS['wpch_test_http'] );
			$this->assertSame( array( 'Purchase' ), $sent, 'the form queued under that id no longer sends' );
			$this->assertSame( \WPConversionHub\Storage\EventLog::STATUS_SENT, $this->logStatus( $purchase->event_id, 'meta' ) );
		}
	}
}
