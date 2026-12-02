<?php

declare( strict_types=1 );

namespace WPConversionHub\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WPConversionHub\Support\CheckoutSession;

final class CheckoutSessionTest extends TestCase {

	private const BROWSER = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Safari/605.1.15';

	protected function setUp(): void {
		wpch_test_reset();
		$_COOKIE                    = array( '_ga' => 'GA1.1.111111111.222222222' );
		$_SERVER['REQUEST_METHOD']  = 'GET';
		$_SERVER['HTTP_USER_AGENT'] = self::BROWSER;
	}

	protected function tearDown(): void {
		unset( $_SERVER['REQUEST_METHOD'] );
	}

	public function testRealVisitorFiresOnce(): void {
		$this->assertTrue( CheckoutSession::should_fire( 'edd', false ) );
		$this->assertFalse( CheckoutSession::should_fire( 'edd', false ) );
	}

	public function testBotUserAgentsAreSkipped(): void {
		foreach ( array( 'Googlebot/2.1 (+http://www.google.com/bot.html)', 'Mozilla/5.0 (compatible; AhrefsBot/7.0)', 'curl/8.4.0', '' ) as $ua ) {
			$_SERVER['HTTP_USER_AGENT'] = $ua;
			$this->assertFalse( CheckoutSession::should_fire( 'edd', false ), 'UA: ' . $ua );
		}
		$this->assertSame( array(), $GLOBALS['wpch_test_transients'] );
	}

	public function testPhoneBrandContainingBotIsNotABot(): void {
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Linux; Android 11; CUBOT KINGKONG) AppleWebKit/537.36 Chrome/120.0 Mobile Safari/537.36';
		$this->assertTrue( CheckoutSession::should_fire( 'edd', false ) );
	}

	public function testBotCheckIsFilterable(): void {
		$_SERVER['HTTP_USER_AGENT'] = 'Googlebot/2.1';
		wpch_test_filter( 'conversion_relay_is_bot', static fn( bool $bot ): bool => false );
		$this->assertTrue( CheckoutSession::should_fire( 'edd', false ) );
	}

	public function testHeadRequestsAreSkipped(): void {
		$_SERVER['REQUEST_METHOD'] = 'HEAD';
		$this->assertFalse( CheckoutSession::should_fire( 'edd', false ) );
	}

	public function testEmptyCartIsSkipped(): void {
		$this->assertFalse( CheckoutSession::should_fire( 'woocommerce', true ) );
		$this->assertTrue( CheckoutSession::should_fire( 'woocommerce', false ) );
	}

	public function testRepeatWithinWindowIsSkipped(): void {
		$this->assertTrue( CheckoutSession::should_fire( 'woocommerce', false ) );
		$this->assertFalse( CheckoutSession::should_fire( 'woocommerce', false ) );
		$this->assertFalse( CheckoutSession::should_fire( 'woocommerce', false ) );
	}

	public function testFiresAgainAfterWindow(): void {
		$this->assertTrue( CheckoutSession::should_fire( 'edd', false ) );
		foreach ( $GLOBALS['wpch_test_transients'] as $name => $stamp ) {
			$GLOBALS['wpch_test_transients'][ $name ] = $stamp - 1801;
		}
		$this->assertTrue( CheckoutSession::should_fire( 'edd', false ) );
	}

	public function testWindowIsFilterable(): void {
		wpch_test_filter( 'conversion_relay_checkout_session_seconds', static fn(): int => 60 );
		$this->assertTrue( CheckoutSession::should_fire( 'edd', false ) );
		foreach ( $GLOBALS['wpch_test_transients'] as $name => $stamp ) {
			$GLOBALS['wpch_test_transients'][ $name ] = $stamp - 61;
		}
		$this->assertTrue( CheckoutSession::should_fire( 'edd', false ) );
	}

	public function testDifferentVisitorsEachFire(): void {
		$this->assertTrue( CheckoutSession::should_fire( 'edd', false ) );
		$_COOKIE = array( '_ga' => 'GA1.1.333333333.444444444' );
		$this->assertTrue( CheckoutSession::should_fire( 'edd', false ) );
	}

	public function testVisitorWithoutAnalyticsCookieIsKeyedByIpAndAgentWithoutSettingACookie(): void {
		$_COOKIE                = array();
		$_SERVER['REMOTE_ADDR'] = '203.0.113.5';
		$this->assertTrue( CheckoutSession::should_fire( 'edd', false ) );
		$this->assertSame( array(), $_COOKIE );
		$this->assertFalse( CheckoutSession::should_fire( 'edd', false ) );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.6';
		$this->assertTrue( CheckoutSession::should_fire( 'edd', false ) );
	}
}
