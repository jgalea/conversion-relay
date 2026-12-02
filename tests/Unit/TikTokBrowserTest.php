<?php

declare( strict_types=1 );

namespace WPConversionHub\Tests\Unit;

use WPConversionHub\Destinations\TikTok;
use WPConversionHub\Support\Settings;

final class TikTokBrowserTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->configure(
			array(
				'tiktok' => array(
					'enabled'      => true,
					'pixel_code'   => 'C4ABCDEF1234567890',
					'access_token' => 'tok',
					'browser'      => 'relay',
				),
			)
		);
	}

	public function test_offers_relay_and_site_browser_modes(): void {
		$modes = Settings::dest_browser_modes( 'tiktok', new TikTok() );

		$this->assertContains( 'relay', $modes );
		$this->assertContains( 'site', $modes );
	}

	public function test_hands_the_pixel_code_to_the_bridge(): void {
		$this->assertSame( array( 'pixel_code' => 'C4ABCDEF1234567890' ), ( new TikTok() )->client_config() );
	}

	public function test_keeps_a_saved_relay_mode(): void {
		$this->assertSame( 'relay', \WPConversionHub\Hub\Dispatcher::browser_mode( new TikTok() ) );
	}
}
