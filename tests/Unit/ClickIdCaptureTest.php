<?php

declare( strict_types=1 );

namespace WPConversionHub\Tests\Unit;

use WPConversionHub\Destinations\MetaAds;
use WPConversionHub\Destinations\Pinterest;
use WPConversionHub\Destinations\TikTok;
use WPConversionHub\Event\NormalizedEvent;
use WPConversionHub\Support\Identity;
use WPConversionHub\Support\Settings;

final class ClickIdCaptureTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$_GET  = array();
		$_POST = array();
	}

	protected function tearDown(): void {
		$_GET  = array();
		$_POST = array();
		parent::tearDown();
	}

	public function testGclidIsReadFromTheGoogleAdsCookie(): void {
		$_COOKIE['_gcl_aw'] = 'GCL.1700000000.Cj0KCQ-abc_123';
		$this->assertSame( 'Cj0KCQ-abc_123', Identity::capture()['gclid'] );
	}

	public function testUrlParameterBeatsCookies(): void {
		$_GET['gclid']      = 'fromurl';
		$_COOKIE['wpch_gclid'] = 'fromcookie';
		$_COOKIE['_gcl_aw'] = 'GCL.1700000000.fromgcl';
		$this->assertSame( 'fromurl', Identity::capture()['gclid'] );
	}

	public function testOwnCookieBeatsTheGoogleAdsCookie(): void {
		$_COOKIE['wpch_gclid'] = 'fromcookie';
		$_COOKIE['_gcl_aw']    = 'GCL.1700000000.fromgcl';
		$this->assertSame( 'fromcookie', Identity::capture()['gclid'] );
	}

	public function testPostedFieldIsTheLastResort(): void {
		$_POST['gclid'] = 'posted-id';
		$this->assertSame( 'posted-id', Identity::capture()['gclid'] );
		$_COOKIE['_gcl_aw'] = 'GCL.1700000000.fromgcl';
		$this->assertSame( 'fromgcl', Identity::capture()['gclid'] );
	}

	public function testFbcComesFromTheOwnCookieThenFbcThenFbclid(): void {
		$_GET['fbclid'] = 'IwAR123';
		$this->assertMatchesRegularExpression( '/^fb\.1\.\d{13}\.IwAR123$/', Identity::capture()['fbc'] );

		$_COOKIE['_fbc'] = 'fb.1.1700000000000.vendor';
		$this->assertSame( 'fb.1.1700000000000.vendor', Identity::capture()['fbc'] );

		$_COOKIE['wpch_fbc'] = 'fb.1.1700000000001.own';
		$this->assertSame( 'fb.1.1700000000001.own', Identity::capture()['fbc'] );
	}

	public function testPostedFbclidBuildsFbc(): void {
		$_POST['fbclid'] = 'posted123';
		$this->assertStringEndsWith( '.posted123', Identity::capture()['fbc'] );
	}

	public function testOwnCookiesAreIgnoredWhenRememberingIsOff(): void {
		$consent                       = Settings::defaults()['consent'];
		$consent['remember_click_ids'] = false;
		$this->configure( array(), array( 'consent' => $consent ) );

		$_COOKIE['wpch_gclid']  = 'own-gclid';
		$_COOKIE['wpch_wbraid'] = 'own-wbraid';
		$_COOKIE['wpch_ttclid'] = 'own-ttclid';
		$_COOKIE['wpch_fbc']    = 'fb.1.1700000000001.own';
		$identity               = Identity::capture();
		$this->assertArrayNotHasKey( 'gclid', $identity );
		$this->assertArrayNotHasKey( 'wbraid', $identity );
		$this->assertArrayNotHasKey( 'ttclid', $identity );
		$this->assertArrayNotHasKey( 'fbc', $identity );

		$_COOKIE['_gcl_aw'] = 'GCL.1700000000.vendor-gclid';
		$_COOKIE['_fbc']    = 'fb.1.1700000000000.vendor';
		$_GET['ttclid']     = 'url-ttclid';
		$_POST['wbraid']    = 'posted-wbraid';
		$identity           = Identity::capture();
		$this->assertSame( 'vendor-gclid', $identity['gclid'] );
		$this->assertSame( 'fb.1.1700000000000.vendor', $identity['fbc'] );
		$this->assertSame( 'url-ttclid', $identity['ttclid'] );
		$this->assertSame( 'posted-wbraid', $identity['wbraid'] );
	}

	public function testTikTokClickIdAndBrowserId(): void {
		$_COOKIE['wpch_ttclid'] = 'tt-click';
		$_COOKIE['_ttp']        = 'ttp-value';
		$identity               = Identity::capture();
		$this->assertSame( 'tt-click', $identity['ttclid'] );
		$this->assertSame( 'ttp-value', $identity['ttp'] );
	}

	public function testFilterCanAddAndOverrideClickIds(): void {
		$_COOKIE['_ttp'] = 'ttp-value';
		wpch_test_filter(
			'wpch_click_ids',
			static function ( array $ids ): array {
				$ids['gclid'] = 'from-filter';
				return $ids;
			}
		);
		$identity = Identity::capture();
		$this->assertSame( 'from-filter', $identity['gclid'] );
		$this->assertSame( 'ttp-value', $identity['ttp'] );
	}

	public function testMalformedClickIdsAreDropped(): void {
		$_GET['gclid']   = 'bad value;<x>';
		$_POST['ttclid'] = str_repeat( 'a', 300 );
		$identity        = Identity::capture();
		$this->assertArrayNotHasKey( 'gclid', $identity );
		$this->assertArrayNotHasKey( 'ttclid', $identity );
	}

	private function event(): NormalizedEvent {
		return NormalizedEvent::create(
			array(
				'type'     => 'purchase',
				'source'   => 'woocommerce',
				'event_id' => 'evt-1',
				'identity' => array(
					'fbp'        => 'fb.1.1.2',
					'fbc'        => 'fb.1.1.abc',
					'ttclid'     => 'tt-click',
					'ttp'        => 'ttp-value',
					'ip'         => '203.0.113.9',
					'user_agent' => 'UA',
				),
			)
		);
	}

	public function testMetaSendsFbcFbpAndEventId(): void {
		$this->configure( $this->metaServer() );
		$this->assertTrue( ( new MetaAds() )->send_server( $this->event() )->ok() );
		$row = json_decode( $GLOBALS['wpch_test_http'][0]['args']['body'], true )['data'][0];
		$this->assertSame( 'fb.1.1.abc', $row['user_data']['fbc'] );
		$this->assertSame( 'fb.1.1.2', $row['user_data']['fbp'] );
		$this->assertSame( 'evt-1', $row['event_id'] );
	}

	public function testTikTokSendsClickIdBrowserIdAndEventId(): void {
		$this->configure(
			array(
				'tiktok' => array(
					'enabled'      => true,
					'pixel_code'   => 'PX',
					'access_token' => 'tok',
				),
			)
		);
		$this->assertTrue( ( new TikTok() )->send_server( $this->event() )->ok() );
		$row = json_decode( $GLOBALS['wpch_test_http'][0]['args']['body'], true )['data'][0];
		$this->assertSame( 'tt-click', $row['user']['ttclid'] );
		$this->assertSame( 'ttp-value', $row['user']['ttp'] );
		$this->assertSame( 'evt-1', $row['event_id'] );
	}

	public function testEventIdDedupIsDeclared(): void {
		$this->assertSame( 'event_id', ( new MetaAds() )->capabilities()['dedup'] );
		$this->assertSame( 'event_id', ( new TikTok() )->capabilities()['dedup'] );
		$this->assertSame( 'event_id', ( new Pinterest() )->capabilities()['dedup'] );
	}
}
