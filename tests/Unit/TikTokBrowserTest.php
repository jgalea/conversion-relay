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

	public function test_auto_mode_queues_no_browser_copy_from_a_browser_only_source(): void {
		$settings                           = array_merge( Settings::defaults(), array( 'sources' => array( 'cf7' => array( 'channel' => 'client_only' ) ) ) );
		$settings['consent']['ads_default'] = 'granted';
		$settings['destinations']['tiktok'] = array(
			'enabled'      => true,
			'pixel_code'   => 'C4ABCDEF1234567890',
			'access_token' => 'tok',
			'browser'      => 'auto',
		);
		Settings::save( $settings );
		$registry = new \WPConversionHub\Support\Registry();
		$registry->add_destination( new TikTok() );
		( new \WPConversionHub\Hub\Dispatcher( $registry ) )->dispatch(
			\WPConversionHub\Event\NormalizedEvent::create(
				array(
					'type'   => 'form_submission',
					'source' => 'cf7',
				)
			)
		);

		$this->assertSame( array(), \WPConversionHub\Hub\ClientQueue::flush() );
	}

	public function test_keeps_a_saved_relay_mode(): void {
		$this->assertSame( 'relay', \WPConversionHub\Hub\Dispatcher::browser_mode( new TikTok() ) );
	}
}
