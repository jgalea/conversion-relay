<?php

declare( strict_types=1 );

namespace WPConversionHub\Support;

/**
 * Captures first-party click and analytics identifiers so server-side sends can
 * be deduplicated and attributed against their client-side counterparts.
 */
final class Identity {

	private const CLICK_ID_KEYS = array( 'gclid', 'gbraid', 'wbraid', 'ttclid', 'ttp', 'fbp', 'fbc' );

	// fbc, fbclid and ttclid values run longer than the other ids.
	private const LONG_ID = 500;

	/**
	 * @return array<string,string>
	 */
	public static function capture(): array {
		$identity = array();

		$ga_client_id = self::ga_client_id();
		if ( '' !== $ga_client_id ) {
			$identity['client_id'] = $ga_client_id;
		}

		$session = self::ga_session();
		if ( array() !== $session ) {
			$identity['session_id']     = $session['id'];
			$identity['session_number'] = $session['number'];
		}

		$identity = array_merge( $identity, self::click_ids() );

		$identity['ip']         = self::ip();
		$identity['user_agent'] = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';

		return array_filter( $identity, static fn( string $v ): bool => '' !== $v );
	}

	private static function ga_client_id(): string {
		$ga = self::cookie( '_ga' );
		if ( '' === $ga ) {
			return '';
		}
		// _ga cookie: GA1.1.XXXXXXXXX.XXXXXXXXX -> client id is the last two segments.
		$parts = explode( '.', $ga );
		if ( count( $parts ) >= 4 ) {
			return $parts[2] . '.' . $parts[3];
		}
		return '';
	}

	/**
	 * Session id and number from the _ga_<container> cookie, in either the GS1
	 * (GS1.1.<id>.<n>...) or GS2 (GS2.1.s<id>$o<n>...) layout.
	 *
	 * @return array{id:string,number:string}|array{}
	 */
	private static function ga_session(): array {
		$measurement_id = (string) ( Settings::dest_config( 'ga4' )['measurement_id'] ?? '' );
		$suffix         = (string) preg_replace( '/^G-/', '', $measurement_id );
		if ( '' === $suffix ) {
			return array();
		}

		$value = self::cookie( '_ga_' . $suffix );
		if ( preg_match( '/^GS1\.\d+\.(\d+)\.(\d+)/', $value, $m ) || preg_match( '/^GS2\.\d+\.s(\d+)\$o(\d+)/', $value, $m ) ) {
			return array(
				'id'     => $m[1],
				'number' => $m[2],
			);
		}
		return array();
	}

	/**
	 * A click id in the current request (the landing URL, then a posted form
	 * field) is the latest ad click, so it beats any stored cookie.
	 *
	 * @return array<string,string>
	 */
	private static function click_ids(): array {
		$remember = self::remember();
		$ids      = array();

		foreach ( array( 'gclid', 'gbraid', 'wbraid' ) as $key ) {
			$ids[ $key ] = self::first_valid(
				self::query( $key ),
				self::posted( $key ),
				$remember ? self::cookie( 'wpch_' . $key ) : '',
				'gclid' === $key ? self::gcl_aw() : ''
			);
		}

		$ids['ttclid'] = self::valid_for(
			'ttclid',
			self::query( 'ttclid' ),
			self::posted( 'ttclid' ),
			$remember ? self::cookie( 'wpch_ttclid' ) : ''
		);
		$ids['ttp']    = self::first_valid( self::cookie( '_ttp' ) );
		$ids['fbp']    = self::first_valid( self::cookie( '_fbp' ) );

		$fbclid     = self::valid_for( 'fbclid', self::query( 'fbclid' ), self::posted( 'fbclid' ) );
		$ids['fbc'] = '' !== $fbclid
			? self::valid_for( 'fbc', 'fb.1.' . (int) round( microtime( true ) * 1000 ) . '.' . $fbclid )
			: self::valid_for( 'fbc', $remember ? self::cookie( 'wpch_fbc' ) : '', self::cookie( '_fbc' ) );

		$ids      = array_filter( $ids, static fn( string $v ): bool => '' !== $v );
		$filtered = apply_filters( 'wpch_click_ids', $ids );
		if ( ! is_array( $filtered ) ) {
			return $ids;
		}

		$out = array();
		foreach ( self::CLICK_ID_KEYS as $key ) {
			$value = isset( $filtered[ $key ] ) && is_scalar( $filtered[ $key ] ) ? self::valid_for( $key, (string) $filtered[ $key ] ) : '';
			if ( '' !== $value ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	/**
	 * The first candidate that is a valid value for this click id key.
	 */
	private static function valid_for( string $key, string ...$candidates ): string {
		foreach ( $candidates as $candidate ) {
			if ( strlen( $candidate ) > ( in_array( $key, array( 'fbc', 'fbclid', 'ttclid' ), true ) ? self::LONG_ID : 255 ) ) {
				continue;
			}
			$pattern = 'fbc' === $key ? '/^fb\.\d+\.\d+\.[A-Za-z0-9._\-]+$/' : '/^[A-Za-z0-9._\-]+$/';
			if ( 1 === preg_match( $pattern, $candidate ) ) {
				return $candidate;
			}
		}
		return '';
	}

	private static function remember(): bool {
		return Settings::remember_click_ids();
	}

	private static function first_valid( string ...$candidates ): string {
		foreach ( $candidates as $candidate ) {
			if ( 1 === preg_match( '/^[A-Za-z0-9._\-]{1,255}$/', $candidate ) ) {
				return $candidate;
			}
		}
		return '';
	}

	private static function gcl_aw(): string {
		$parts = explode( '.', self::cookie( '_gcl_aw' ), 3 );
		return 3 === count( $parts ) && 'GCL' === $parts[0] ? $parts[2] : '';
	}

	private static function query( string $param ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- inbound ad click id on a plain landing URL, no nonce is possible.
		if ( isset( $_GET[ $param ] ) && is_scalar( $_GET[ $param ] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tracking parameter, sanitized below.
			return sanitize_text_field( wp_unslash( (string) $_GET[ $param ] ) );
		}
		return '';
	}

	private static function posted( string $field ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only tracking field posted by a third-party form, sanitized below.
		if ( isset( $_POST[ $field ] ) && is_scalar( $_POST[ $field ] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only tracking field, sanitized below.
			return sanitize_text_field( wp_unslash( (string) $_POST[ $field ] ) );
		}
		return '';
	}

	private static function cookie( string $name ): string {
		return isset( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : '';
	}

	private static function ip(): string {
		if ( ! isset( $_SERVER['REMOTE_ADDR'] ) ) {
			return '';
		}
		$ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}
}
