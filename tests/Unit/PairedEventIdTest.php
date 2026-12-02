<?php

declare( strict_types=1 );

namespace WPConversionHub\Tests\Unit;

use WPConversionHub\Frontend;
use WPConversionHub\Hub\ClientQueue;
use WPConversionHub\Sources\ContactForm7;
use WPConversionHub\Support\EventIdField;
use WPConversionHub\Support\Registry;

final class PairedEventIdTest extends TestCase {

	private const EID = 'a1b2c3d4e5f6a7b8c9d0e1f2';

	protected function setUp(): void {
		parent::setUp();
		$_GET    = array();
		$_POST   = array();
		$_COOKIE = array( 'wpch_cq' => 'visitor1' );
	}

	protected function tearDown(): void {
		$_GET    = array();
		$_POST   = array();
		$_COOKIE = array();
		parent::tearDown();
	}

	private function cf7(): ContactForm7 {
		$source = new ContactForm7();
		$source->register( $this->dispatcher );
		return $source;
	}

	private function form(): object {
		return new class() {
			public function id(): int {
				return 12;
			}
			public function title(): string {
				return 'Contact';
			}
		};
	}

	/**
	 * @return array<string,array{0:mixed,1:?string}>
	 */
	public function postedProvider(): array {
		return array(
			'bridge id'     => array( self::EID, self::EID ),
			'longest'       => array( str_repeat( 'a', 32 ), str_repeat( 'a', 32 ) ),
			'too short'     => array( str_repeat( 'a', 15 ), null ),
			'too long'      => array( str_repeat( 'a', 33 ), null ),
			'old limit'     => array( str_repeat( 'a', 64 ), null ),
			'bad character' => array( 'a1b2c3d4e5f6a7b8c9d0e1f2;', null ),
			'array'         => array( array( self::EID ), null ),
		);
	}

	/**
	 * @dataProvider postedProvider
	 * @param mixed $value
	 */
	public function test_posted_id_is_validated( $value, ?string $expected ): void {
		$_POST['_wpch_eid'] = $value;
		$this->assertSame( $expected, EventIdField::posted() );
	}

	public function test_posted_id_is_null_when_absent(): void {
		$this->assertNull( EventIdField::posted() );
	}

	public function test_cf7_uses_the_posted_event_id(): void {
		$_POST['_wpch_eid'] = self::EID;
		$this->cf7()->on_sent( $this->form() );

		$this->assertCount( 1, $this->events );
		$this->assertSame( self::EID, $this->events[0]->event_id );
	}

	public function test_cf7_ignores_an_invalid_posted_event_id(): void {
		$_POST['_wpch_eid'] = 'short';
		$this->cf7()->on_sent( $this->form() );

		$this->assertCount( 1, $this->events );
		$this->assertNotSame( 'short', $this->events[0]->event_id );
		$this->assertNotSame( '', $this->events[0]->event_id );
	}

	public function test_cf7_declares_its_form_selector(): void {
		$this->assertSame( array( '.wpcf7-form' ), ( new ContactForm7() )->eid_selectors() );
	}

	public function test_cf7_feedback_response_carries_and_removes_the_events_queued_for_it(): void {
		$this->configure(
			array(
				'meta' => array(
					'enabled'  => true,
					'pixel_id' => '123',
				),
			),
			array( 'consent' => array( 'require_consent' => false ) )
		);
		$_POST['_wpch_eid'] = self::EID;
		$source             = $this->cf7();

		$this->assertSame( array( 'status' => 'mail_sent' ), $source->feedback_response( array( 'status' => 'mail_sent' ) ), 'nothing added before an event' );

		$source->on_sent( $this->form() );
		$response = $source->feedback_response( array( 'status' => 'mail_sent' ) );

		$this->assertSame( 'mail_sent', $response['status'] );
		$this->assertCount( 1, $response['wpch']['events'] );
		$this->assertSame( self::EID, $response['wpch']['events'][0]['event']['event_id'] );
		$this->assertSame( array( 'meta' ), $response['wpch']['events'][0]['destinations'] );
		$this->assertArrayNotHasKey( 'wpch', $source->feedback_response( array( 'status' => 'mail_sent' ) ), 'a second response carries nothing' );
		$this->assertSame( array(), ClientQueue::flush(), 'the next page view does not fire it again' );
	}

	/**
	 * @param array<string,mixed> $params
	 */
	private function request( array $params ): object {
		return new class( $params ) {
			private array $params;
			public function __construct( array $params ) {
				$this->params = $params;
			}
			public function get_param( string $key ) {
				return $this->params[ $key ] ?? null;
			}
			public function get_header( string $key ) {
				return null;
			}
		};
	}

	public function test_rest_event_uses_a_valid_posted_event_id(): void {
		$frontend = new Frontend( new Registry(), $this->dispatcher );

		$frontend->rest_event(
			$this->request(
				array(
					'type'     => 'click',
					'event_id' => self::EID,
				)
			)
		);
		$frontend->rest_event(
			$this->request(
				array(
					'type'     => 'click',
					'event_id' => 'bad id with spaces',
				)
			)
		);

		$this->assertCount( 2, $this->events );
		$this->assertSame( self::EID, $this->events[0]->event_id );
		$this->assertNotSame( 'bad id with spaces', $this->events[1]->event_id );
	}
}
