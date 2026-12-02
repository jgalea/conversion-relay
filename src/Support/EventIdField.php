<?php

declare( strict_types=1 );

namespace WPConversionHub\Support;

/**
 * The hidden form field the bridge fills with a browser-minted event id, so a
 * server-side copy of a form conversion carries the same id as the browser one.
 */
final class EventIdField {

	public const NAME = '_wpch_eid';

	// The event log's event_id column holds 32 characters.
	private const PATTERN = '/^[A-Za-z0-9_-]{16,32}$/';

	/**
	 * @param mixed $id
	 */
	public static function is_valid( $id ): bool {
		return is_string( $id ) && 1 === preg_match( self::PATTERN, $id );
	}

	/** @var string|null The posted id already given to an event in this request. */
	private static ?string $taken = null;

	/**
	 * The posted id, once per request: a form submission is one browser event,
	 * so a second event from the same request gets its own id.
	 */
	public static function take(): ?string {
		$posted = self::posted();
		if ( null === $posted || $posted === self::$taken ) {
			return null;
		}
		self::$taken = $posted;
		return $posted;
	}

	public static function posted(): ?string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- read inside the form plugin's own submission handling, and only a validated id is used.
		if ( ! isset( $_POST[ self::NAME ] ) || ! is_string( $_POST[ self::NAME ] ) ) {
			return null;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$id = sanitize_text_field( wp_unslash( $_POST[ self::NAME ] ) );
		return self::is_valid( $id ) ? $id : null;
	}
}
