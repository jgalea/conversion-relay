<?php

declare( strict_types=1 );

namespace WPConversionHub\Tests\Unit;

use WPConversionHub\Admin\SettingsPage;
use WPConversionHub\Admin\TagScan;
use WPConversionHub\Support\Registry;
use WPConversionHub\Tests\Support\Redirected;

final class ScanUrlTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['wpch_test_caps']      = array( 'manage_options' => true );
		$GLOBALS['wpch_test_http_get']  = array();
		$GLOBALS['wpch_test_pages']     = array();
		$GLOBALS['wpch_test_redirects'] = array();
		$_POST                          = array();
	}

	protected function tearDown(): void {
		$_POST = array();
		parent::tearDown();
	}

	public function test_a_percent_encoded_scan_url_is_kept_intact(): void {
		$url                   = 'https://example.test/caf%C3%A9/?ref=a%20b';
		$_POST['wpch_scan_url'] = $url;
		try {
			( new SettingsPage( new Registry() ) )->scan_action();
			$this->fail( 'scan_action() should redirect' );
		} catch ( Redirected $e ) {
			$this->assertSame( $url, get_option( TagScan::URL_OPTION ) );
			$this->assertContains( $url, $GLOBALS['wpch_test_http_get'] );
		}
	}
}
