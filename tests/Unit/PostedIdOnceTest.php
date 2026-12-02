<?php

declare( strict_types=1 );

namespace WPConversionHub\Tests\Unit;

use WPConversionHub\Sources\AbstractSource;

final class PostedIdOnceTest extends TestCase {

	private const EID = 'a1b2c3d4e5f6a7b8c9d0e1f2';

	protected function setUp(): void {
		parent::setUp();
		$_POST = array();
	}

	protected function tearDown(): void {
		$_POST = array();
		parent::tearDown();
	}

	public function test_the_posted_event_id_goes_to_the_first_event_only(): void {
		$source = new class() extends AbstractSource {
			public function id(): string {
				return 'forms';
			}
			public function label(): string {
				return 'Forms';
			}
			public function is_available(): bool {
				return true;
			}
			public function supported_events(): array {
				return array( 'form_submission', 'subscribe' );
			}
			public function eid_selectors(): array {
				return array( '.f' );
			}
			protected function hooks(): void {}
			public function fire( string $type ): void {
				$this->emit( array( 'type' => $type ) );
			}
		};
		$source->register( $this->dispatcher );

		$_POST['_wpch_eid'] = self::EID;
		$source->fire( 'form_submission' );
		$source->fire( 'subscribe' );

		$this->assertCount( 2, $this->events );
		$this->assertSame( self::EID, $this->events[0]->event_id );
		$this->assertNotSame( self::EID, $this->events[1]->event_id );
	}
}
