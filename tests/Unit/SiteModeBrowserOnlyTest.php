<?php

declare( strict_types=1 );

namespace WPConversionHub\Tests\Unit;

use WPConversionHub\Event\NormalizedEvent;
use WPConversionHub\Hub\ClientQueue;
use WPConversionHub\Support\Settings;

final class SiteModeBrowserOnlyTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$_COOKIE['wpch_cq'] = 'visitor1';
	}

	public function test_a_browser_only_event_is_exposed_not_queued_for_relays_pixel(): void {
		$settings                         = array_merge( Settings::defaults(), array( 'sources' => array( 'cf7' => array( 'channel' => 'client_only' ) ) ) );
		$settings['consent']['ads_default'] = 'granted';
		$settings['destinations']['meta'] = array_merge( $this->metaServer()['meta'], array( 'browser' => 'site' ) );
		Settings::save( $settings );

		$this->dispatcher->dispatch(
			NormalizedEvent::create(
				array(
					'type'   => 'form_submission',
					'source' => 'cf7',
				)
			)
		);

		$out = ClientQueue::flush();
		$this->assertCount( 1, $out );
		$this->assertSame( array(), $out[0]['destinations'], 'no Relay pixel' );
		$this->assertTrue( $out[0]['expose'], 'the site tag still gets it' );
	}
}
