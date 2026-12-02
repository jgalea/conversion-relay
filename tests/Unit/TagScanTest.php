<?php

declare( strict_types=1 );

namespace WPConversionHub\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WPConversionHub\Admin\TagScan;

final class TagScanTest extends TestCase {

	private const HOME = 'https://example.test/';

	protected function setUp(): void {
		wpch_test_reset();
		$GLOBALS['wpch_test_http_get']      = array();
		$GLOBALS['wpch_test_pages']         = array();
		$GLOBALS['wpch_test_redirects']     = array();
		$GLOBALS['wpch_test_http_get_args'] = array();
	}

	public function test_finds_tags_in_the_home_page(): void {
		$GLOBALS['wpch_test_pages'][ self::HOME ] = implode(
			"\n",
			array(
				"<script>!function(f,b,e,v,n,t,s){}(window, document,'script','https://connect.facebook.net/en_US/fbevents.js');fbq('init', '1234567890');fbq('track','PageView');</script>",
				'<script async src="https://www.googletagmanager.com/gtag/js?id=G-ABC123XYZ"></script>',
				"<script>gtag('config', 'AW-987654321');</script>",
				"<script>(function(w,d,s,l,i){})(window,document,'script','dataLayer','GTM-K9Z2LM');</script>",
				'<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=GTM-K9Z2LM"></iframe></noscript>',
				"<script>ttq.load('C4ABCDEF1234567890');ttq.page();</script>",
			)
		);

		$result = TagScan::run();

		$this->assertSame( array( '1234567890' ), $result['meta'] );
		$this->assertSame( array( 'G-ABC123XYZ', 'AW-987654321' ), $result['gtag'] );
		$this->assertSame( array( 'GTM-K9Z2LM' ), $result['gtm'] );
		$this->assertSame( array( 'C4ABCDEF1234567890' ), $result['tiktok'] );
		$this->assertIsInt( $result['scanned_at'] );
		$this->assertSame( $result, get_option( TagScan::OPTION ) );
	}

	public function test_reads_escaped_script_urls(): void {
		$this->assertSame( array( 'GT-PQRS77' ), TagScan::parse( '{"src":"https:\\/\\/www.googletagmanager.com\\/gtag\\/js?id=GT-PQRS77"}' )['gtag'] );
	}

	public function test_relays_own_settings_json_is_not_a_tag(): void {
		$found = TagScan::parse( 'window.wpchData = {"destinations":{"meta":{"pixel_id":"1234567890"},"gtm":{"container_id":"GTM-K9Z2LM"},"ga4":{"measurement_id":"G-ABC123XYZ"}}};' );

		$this->assertSame( array(), $found['meta'] );
		$this->assertSame( array(), $found['gtm'] );
		$this->assertSame( array(), $found['gtag'] );
	}

	public function test_scans_one_extra_page_on_the_same_site_only(): void {
		$GLOBALS['wpch_test_pages']['https://example.test/checkout/'] = "<script>fbq('init','5550001');</script>";

		$this->assertSame( array( '5550001' ), TagScan::run( 'https://example.test/checkout/' )['meta'] );
		$this->assertSame( array( self::HOME, 'https://example.test/checkout/' ), $GLOBALS['wpch_test_http_get'] );

		$GLOBALS['wpch_test_http_get'] = array();
		TagScan::run( 'https://elsewhere.test/page/' );
		$this->assertSame( array( self::HOME ), $GLOBALS['wpch_test_http_get'] );
	}

	public function test_same_site_check(): void {
		$this->assertTrue( TagScan::same_site( 'https://EXAMPLE.test/shop/' ) );
		$this->assertTrue( TagScan::same_site( 'http://example.test/' ) );
		$this->assertFalse( TagScan::same_site( 'https://example.test.evil.test/' ) );
		$this->assertFalse( TagScan::same_site( 'https://other.test/?u=example.test' ) );
		$this->assertFalse( TagScan::same_site( 'ftp://example.test/' ) );
		$this->assertFalse( TagScan::same_site( '/relative/path' ) );
	}

	public function test_same_site_check_compares_the_port(): void {
		$this->assertTrue( TagScan::same_site( 'https://example.test:443/' ) );
		$this->assertFalse( TagScan::same_site( 'https://example.test:8443/' ) );
		$this->assertFalse( TagScan::same_site( 'http://example.test:6379/' ) );
		$this->assertFalse( TagScan::same_site( 'http://example.test:443/' ) );
	}

	public function test_follows_redirects_itself_and_only_on_the_same_site(): void {
		$GLOBALS['wpch_test_redirects'][ self::HOME ]                  = '/en/';
		$GLOBALS['wpch_test_pages']['https://example.test/en/']        = "<script>fbq('init','1112223');</script>";
		$GLOBALS['wpch_test_redirects']['https://example.test/promo/'] = 'https://elsewhere.test/landing/';
		$GLOBALS['wpch_test_pages']['https://elsewhere.test/landing/'] = "<script>fbq('init','9998887');</script>";

		$result = TagScan::run( 'https://example.test/promo/' );

		$this->assertSame( array( '1112223' ), $result['meta'] );
		$this->assertSame( array( self::HOME, 'https://example.test/en/', 'https://example.test/promo/' ), $GLOBALS['wpch_test_http_get'] );
		foreach ( $GLOBALS['wpch_test_http_get_args'] as $args ) {
			$this->assertSame( 0, $args['redirection'] );
		}
	}

	public function test_stops_after_three_redirects(): void {
		$GLOBALS['wpch_test_redirects']                        = array(
			self::HOME                => '/a/',
			'https://example.test/a/' => '/b/',
			'https://example.test/b/' => '/c/',
			'https://example.test/c/' => '/d/',
		);
		$GLOBALS['wpch_test_pages']['https://example.test/d/'] = "<script>fbq('init','4445556');</script>";

		$this->assertSame( array(), TagScan::run(), 'no page was read' );
		$this->assertCount( 4, $GLOBALS['wpch_test_http_get'] );
	}

	public function test_lists_known_tracking_plugins(): void {
		update_option(
			'active_plugins',
			array(
				'pixelyoursite-pro/pixelyoursite-pro.php',
				'duracelltomi-google-tag-manager/duracelltomi-google-tag-manager-for-wordpress.php',
				'google-site-kit/google-site-kit.php',
				'facebook-for-woocommerce/facebook-for-woocommerce.php',
				'google-analytics-for-wordpress/googleanalytics.php',
				'woocommerce/woocommerce.php',
			)
		);

		$this->assertSame(
			array( 'pixelyoursite', 'duracelltomi-google-tag-manager', 'google-site-kit', 'facebook-for-woocommerce', 'google-analytics-for-wordpress' ),
			TagScan::run()['plugins']
		);
	}

	public function test_flags_a_destination_whose_tag_is_already_on_the_site(): void {
		$detected = array(
			'meta'   => array( '1234567890' ),
			'gtag'   => array( 'G-ABC123XYZ' ),
			'gtm'    => array(),
			'tiktok' => array( 'C4ABCDEF1234567890' ),
		);

		$this->assertSame( '1234567890', TagScan::conflict( 'meta', array( 'pixel_id' => ' 1234567890 ' ), $detected ) );
		$this->assertSame( 'g-abc123xyz', TagScan::conflict( 'ga4', array( 'measurement_id' => 'g-abc123xyz' ), $detected ) );
		$this->assertSame( 'C4ABCDEF1234567890', TagScan::conflict( 'tiktok', array( 'pixel_code' => 'C4ABCDEF1234567890' ), $detected ) );
		$this->assertSame( '', TagScan::conflict( 'meta', array( 'pixel_id' => '999' ), $detected ) );
		$this->assertSame( '', TagScan::conflict( 'gtm', array( 'container_id' => 'GTM-OTHER' ), $detected ) );
		$this->assertSame( '', TagScan::conflict( 'plausible', array(), $detected ) );
		$this->assertSame( '', TagScan::conflict( 'meta', array( 'pixel_id' => '1234567890' ), array() ) );
	}

	public function test_a_scan_that_reads_no_page_keeps_the_last_result(): void {
		$GLOBALS['wpch_test_pages'][ self::HOME ] = "<script>fbq('init', '1234567890');</script>";
		$good                                    = TagScan::run();
		$this->assertSame( array( '1234567890' ), $good['meta'] );

		$GLOBALS['wpch_test_http_get_codes'] = array( self::HOME => 503 );
		$this->assertSame( array(), TagScan::run(), 'the failed scan reports nothing' );
		$this->assertSame( $good, get_option( TagScan::OPTION ), 'and the good result stays stored' );
		$GLOBALS['wpch_test_http_get_codes'] = array();
	}

	public function test_tiktok_pixel_ids_keep_their_case(): void {
		$this->assertSame( array( 'C4abcDEF12345678' ), TagScan::parse( "ttq.load('C4abcDEF12345678');" )['tiktok'] );
	}
}
