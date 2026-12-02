<?php

declare( strict_types=1 );

namespace WPConversionHub\Support;

final class CheckoutSession {

	private const COOKIE = 'wpch_co';

	private const DEFAULT_SECONDS = 1800;

	private const BOT_PATTERN = '/(?<!cu)bot|crawl|spider|slurp|facebookexternalhit|bingpreview|headless|lighthouse|pingdom|uptime|monitor|curl\/|wget|python-requests|python-urllib|go-http-client|java\/|libwww|httpclient|okhttp|scrapy|phantomjs|axios|node-fetch|guzzle|postman|preview/i';

	public static function should_fire( string $source, bool $cart_empty ): bool {
		if ( $cart_empty ) {
			return false;
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'GET' !== $method ) {
			return false;
		}

		if ( self::is_bot() ) {
			return false;
		}

		$seconds = (int) apply_filters( 'conversion_relay_checkout_session_seconds', self::DEFAULT_SECONDS, $source );
		if ( $seconds <= 0 ) {
			return true;
		}

		$name = 'wpch_cs_' . md5( $source . '|' . self::visitor_key( $seconds ) );
		$last = get_transient( $name );
		if ( is_numeric( $last ) && time() - (int) $last < $seconds ) {
			return false;
		}

		set_transient( $name, time(), $seconds );

		return true;
	}

	private static function is_bot(): bool {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) ) : '';

		$bot = '' === $ua || 1 === preg_match( self::BOT_PATTERN, $ua );

		return (bool) apply_filters( 'conversion_relay_is_bot', $bot, $ua );
	}

	private static function visitor_key( int $seconds ): string {
		$ga = self::cookie( '_ga' );
		if ( '' !== $ga ) {
			return $ga;
		}

		$cq = self::cookie( 'wpch_cq' );
		if ( '' !== $cq ) {
			return $cq;
		}

		$own = self::cookie( self::COOKIE );
		if ( '' === $own ) {
			$own = wp_generate_password( 20, false );
			if ( ! headers_sent() ) {
				$path = defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/';
				setcookie( self::COOKIE, $own, time() + $seconds, $path, defined( 'COOKIE_DOMAIN' ) ? COOKIE_DOMAIN : '', is_ssl(), true );
			}
			$_COOKIE[ self::COOKIE ] = $own;
		}

		return $own;
	}

	private static function cookie( string $name ): string {
		return isset( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : '';
	}
}
