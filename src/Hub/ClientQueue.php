<?php

declare( strict_types=1 );

namespace WPConversionHub\Hub;

/**
 * Redirect-safe buffer for client-side pixel events. Events are persisted per
 * visitor (keyed by a first-party cookie) so a conversion that finishes on a
 * later request — gateway return, order-received, AJAX redirect — still fires its
 * browser pixel exactly once, on the next full page view.
 */
final class ClientQueue {

	private const COOKIE = 'wpch_cq';
	private const TTL    = 900;

	/** @var array<int,array<string,mixed>> */
	private static array $request_buffer = array();

	/**
	 * @param array<string,mixed> $event
	 * @param string[]            $destinations
	 */
	public static function add( array $event, array $destinations ): void {
		if ( empty( $destinations ) ) {
			return;
		}

		$entry = array(
			'event'        => $event,
			'destinations' => array_values( $destinations ),
		);

		self::$request_buffer[] = $entry;

		// Mint the cookie here rather than on every init. Setting it for every
		// visitor dropped a first-party cookie before anything needed one, and
		// made responses uncacheable on proxies that refuse to cache Set-Cookie.
		self::ensure_cookie();

		$key = self::key();
		if ( '' === $key ) {
			return;
		}
		$stored   = get_transient( self::transient( $key ) );
		$stored   = is_array( $stored ) ? $stored : array();
		$stored[] = $entry;
		set_transient( self::transient( $key ), $stored, self::TTL );
	}

	/**
	 * Whether this visitor has events waiting, which makes the next full page
	 * view specific to them and unsafe for a page cache to store.
	 */
	public static function has_pending(): bool {
		$key = self::key();
		return '' !== $key && ! empty( get_transient( self::transient( $key ) ) );
	}

	/**
	 * Return everything queued for this visitor (persisted + this request) and clear it.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function flush(): array {
		$events               = self::$request_buffer;
		self::$request_buffer = array();
		$key                  = self::key();
		if ( '' !== $key ) {
			$stored = get_transient( self::transient( $key ) );
			if ( is_array( $stored ) ) {
				$events = array_merge( $stored, $events );
			}
			delete_transient( self::transient( $key ) );
		}

		return self::dedupe( $events );
	}

	public static function ensure_cookie(): void {
		if ( '' !== self::key() || headers_sent() ) {
			return;
		}
		$key  = wp_generate_password( 20, false );
		$path = defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/';
		setcookie( self::COOKIE, $key, time() + self::TTL, $path, defined( 'COOKIE_DOMAIN' ) ? COOKIE_DOMAIN : '', is_ssl(), true );
		$_COOKIE[ self::COOKIE ] = $key;
	}

	private static function key(): string {
		if ( ! isset( $_COOKIE[ self::COOKIE ] ) ) {
			return '';
		}
		$key = preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) );
		// The cookie is visitor-controlled and the key becomes part of an option
		// name, so cap it well under the column width we mint into.
		return substr( (string) $key, 0, 40 );
	}

	private static function transient( string $key ): string {
		return 'wpch_cq_' . $key;
	}

	/**
	 * @param array<int,array<string,mixed>> $events
	 * @return array<int,array<string,mixed>>
	 */
	private static function dedupe( array $events ): array {
		$seen = array();
		$out  = array();
		foreach ( $events as $entry ) {
			$event_id = (string) ( $entry['event']['event_id'] ?? '' );
			$keep     = array();
			foreach ( (array) ( $entry['destinations'] ?? array() ) as $dest ) {
				$k = $event_id . '|' . $dest;
				if ( '' !== $event_id && isset( $seen[ $k ] ) ) {
					continue;
				}
				$seen[ $k ] = true;
				$keep[]     = $dest;
			}
			if ( empty( $keep ) ) {
				continue;
			}
			$entry['destinations'] = $keep;
			$out[]                 = $entry;
		}
		return $out;
	}
}
