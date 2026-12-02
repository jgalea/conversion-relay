<?php

declare( strict_types=1 );

namespace WPConversionHub\Admin;

/**
 * Looks for ad and analytics tags the site already loads by other means, so the
 * settings screen can point out destinations that would count conversions twice.
 */
final class TagScan {

	public const OPTION     = 'wpch_detected_tags';
	public const URL_OPTION = 'wpch_scan_url';

	public const PLUGINS = array(
		'pixelyoursite'                   => 'PixelYourSite',
		'duracelltomi-google-tag-manager' => 'GTM4WP',
		'google-site-kit'                 => 'Site Kit by Google',
		'facebook-for-woocommerce'        => 'Facebook for WooCommerce',
		'google-analytics-for-wordpress'  => 'MonsterInsights',
	);

	private const PLUGIN_ALIASES = array(
		'pixelyoursite-pro'        => 'pixelyoursite',
		'google-analytics-premium' => 'google-analytics-for-wordpress',
	);

	private const PATTERNS = array(
		'meta'   => array(
			'/fbq\(\s*[\'"]init[\'"]\s*,\s*[\'"]?(\d{5,20})/',
		),
		'gtag'   => array(
			'#gtag\\\\?/js\?id=([A-Za-z]{1,3}-[A-Za-z0-9-]{4,})#',
			'/gtag\(\s*[\'"]config[\'"]\s*,\s*[\'"]([A-Za-z]{1,3}-[A-Za-z0-9-]{4,})[\'"]/',
		),
		'gtm'    => array(
			'/gtm\.js\?id=(GTM-[A-Za-z0-9]{4,})/',
			'/ns\.html\?id=(GTM-[A-Za-z0-9]{4,})/',
			'/[\'"]dataLayer[\'"]\s*,\s*[\'"](GTM-[A-Za-z0-9]{4,})[\'"]/',
		),
		'tiktok' => array(
			'/ttq\.load\(\s*[\'"]([A-Za-z0-9]{8,40})[\'"]/',
		),
	);

	/**
	 * Which detected bucket each destination's own tag id would show up in.
	 */
	private const DESTINATION_TAGS = array(
		'meta'       => array( 'pixel_id', 'meta' ),
		'ga4'        => array( 'measurement_id', 'gtag' ),
		'google_ads' => array( 'conversion_id', 'gtag' ),
		'gtm'        => array( 'container_id', 'gtm' ),
		'tiktok'     => array( 'pixel_code', 'tiktok' ),
	);

	/**
	 * Scans the home page and, when given, one more page on this site, then
	 * stores what it found.
	 *
	 * @return array<string,mixed>
	 */
	public static function run( string $extra_url = '' ): array {
		$urls = array( home_url( '/' ) );
		if ( '' !== $extra_url && self::same_site( $extra_url ) ) {
			$urls[] = $extra_url;
		}

		$html = '';
		foreach ( $urls as $url ) {
			$response = wp_remote_get(
				$url,
				array(
					'timeout'             => 10,
					'redirection'         => 3,
					'limit_response_size' => 2 * 1024 * 1024,
				)
			);
			if ( is_wp_error( $response ) ) {
				continue;
			}
			$html .= (string) wp_remote_retrieve_body( $response );
		}

		$result = array( 'scanned_at' => time() ) + self::parse( $html ) + array( 'plugins' => self::active_plugins() );
		update_option( self::OPTION, $result, false );
		return $result;
	}

	public static function same_site( string $url ): bool {
		$parts = wp_parse_url( $url );
		$home  = wp_parse_url( home_url( '/' ) );
		if ( ! is_array( $parts ) || ! is_array( $home ) || empty( $parts['host'] ) || empty( $home['host'] ) ) {
			return false;
		}
		if ( ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), array( 'http', 'https' ), true ) ) {
			return false;
		}
		return strtolower( (string) $parts['host'] ) === strtolower( (string) $home['host'] );
	}

	/**
	 * @return array<string,string[]>
	 */
	public static function parse( string $html ): array {
		$found = array();
		foreach ( self::PATTERNS as $kind => $patterns ) {
			$ids = array();
			foreach ( $patterns as $pattern ) {
				if ( preg_match_all( $pattern, $html, $matches ) ) {
					foreach ( $matches[1] as $id ) {
						$id    = rtrim( (string) $id, '-' );
						$ids[] = 'meta' === $kind ? $id : strtoupper( $id );
					}
				}
			}
			$found[ $kind ] = array_values( array_unique( $ids ) );
		}
		return $found;
	}

	/**
	 * @return string[]
	 */
	public static function active_plugins(): array {
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}

		$slugs = array();
		foreach ( $active as $file ) {
			$dir  = strtok( (string) $file, '/' );
			$slug = self::PLUGIN_ALIASES[ $dir ] ?? $dir;
			if ( isset( self::PLUGINS[ $slug ] ) ) {
				$slugs[] = $slug;
			}
		}
		return array_values( array_unique( $slugs ) );
	}

	/**
	 * The destination's own tag id when the scan found it already on the site.
	 *
	 * @param array<string,mixed> $cfg
	 * @param array<string,mixed> $detected
	 */
	public static function conflict( string $dest_id, array $cfg, array $detected ): string {
		if ( ! isset( self::DESTINATION_TAGS[ $dest_id ] ) ) {
			return '';
		}
		list( $key, $kind ) = self::DESTINATION_TAGS[ $dest_id ];

		$id = isset( $cfg[ $key ] ) && is_scalar( $cfg[ $key ] ) ? trim( (string) $cfg[ $key ] ) : '';
		if ( '' === $id ) {
			return '';
		}

		$ids = isset( $detected[ $kind ] ) && is_array( $detected[ $kind ] ) ? $detected[ $kind ] : array();
		foreach ( $ids as $found ) {
			if ( 0 === strcasecmp( (string) $found, $id ) ) {
				return $id;
			}
		}
		return '';
	}
}
