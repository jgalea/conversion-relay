<?php

declare( strict_types=1 );

namespace WPConversionHub\Tests\Unit;

use WPConversionHub\Destinations\MetaAds;
use WPConversionHub\Frontend;
use WPConversionHub\Hub\ClientQueue;
use WPConversionHub\Support\Registry;

final class FrontendDataTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$_COOKIE['wpch_cq']                  = 'visitor1';
		$GLOBALS['wpch_test_inline_scripts'] = array();
		$GLOBALS['wpch_test_caps']           = array();
		$GLOBALS['wpch_test_logged_in']      = false;
		update_option( 'wpch_detected_tags', array( 'meta' => array( '999' ) ) );
		$this->configure(
			array(
				'meta' => array(
					'enabled'  => true,
					'pixel_id' => '123',
				),
			)
		);
	}

	protected function tearDown(): void {
		$GLOBALS['wpch_test_caps']      = array();
		$GLOBALS['wpch_test_logged_in'] = false;
		parent::tearDown();
	}

	private function frontend(): Frontend {
		$registry = new Registry();
		$registry->add_destination( new MetaAds() );
		return new Frontend( $registry, $this->dispatcher );
	}

	/**
	 * @return array<string,mixed>|null
	 */
	private function printed(): ?array {
		$js = $GLOBALS['wpch_test_inline_scripts'][0] ?? null;
		if ( null === $js ) {
			return null;
		}
		return json_decode( substr( $js, strlen( 'window.wpchData = ' ), -1 ), true );
	}

	public function test_page_data_carries_no_scan_results_and_debug_only_for_logged_in_admins(): void {
		$GLOBALS['wpch_test_caps']      = array( 'manage_options' => true );
		$GLOBALS['wpch_test_logged_in'] = true;
		$this->frontend()->print_data();
		$data = $this->printed();
		$this->assertArrayNotHasKey( 'detected', $data );
		$this->assertTrue( $data['debug'] );

		$GLOBALS['wpch_test_inline_scripts'] = array();
		$GLOBALS['wpch_test_logged_in']      = false;
		$this->frontend()->print_data();
		$this->assertFalse( $this->printed()['debug'] );
	}

	private function queueEvent( array $event ): void {
		ClientQueue::add( array_merge( array( 'event_id' => 'e-1', 'type' => 'purchase' ), $event ), array( 'meta' ) );
	}

	public function test_invalid_utf8_in_an_event_is_substituted_not_dropped(): void {
		$this->queueEvent( array( 'items' => array( array( 'name' => "Caf\xE9" ) ) ) );
		$this->frontend()->print_data();
		$data = $this->printed();
		$this->assertIsArray( $data );
		$this->assertCount( 1, $data['events'] );
	}

	public function test_events_that_cannot_be_encoded_wait_for_the_next_page(): void {
		$this->queueEvent( array( 'value' => INF ) );
		$this->frontend()->print_data();
		$this->assertSame( array(), $GLOBALS['wpch_test_inline_scripts'], 'no broken script is printed' );
		$this->assertCount( 1, ClientQueue::flush(), 'the event is still queued' );
	}
}
