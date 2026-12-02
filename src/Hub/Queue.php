<?php

declare( strict_types=1 );

namespace WPConversionHub\Hub;

use WPConversionHub\Storage\EventLog;

/**
 * Durable async delivery. Uses Action Scheduler when present (WooCommerce bundles
 * it), otherwise falls back to a single wp-cron event. Never blocks the request
 * that produced the conversion.
 */
final class Queue {

	public const HOOK = 'wpch_deliver_event';

	/**
	 * @param array<string,mixed> $event
	 * @return bool Whether the delivery was scheduled.
	 */
	public static function enqueue( array $event, string $destination, int $delay = 0 ): bool {
		$args = array(
			'event'       => $event,
			'destination' => $destination,
		);

		if ( self::action_scheduler( $args, $delay ) ) {
			return true;
		}

		if ( true === wp_schedule_single_event( time() + max( 1, $delay ), self::HOOK, array( $args ) ) ) {
			spawn_cron();
			return true;
		}

		// WordPress refuses an event that duplicates one it already holds within
		// ten minutes; that delivery is scheduled.
		return false !== wp_next_scheduled( self::HOOK, array( $args ) );
	}

	/**
	 * Action Scheduler returns 0 when it can't store the action, for example
	 * when called before it has initialised, and throws on a database error.
	 * Either way the caller falls back to WP-Cron.
	 *
	 * @param array<string,mixed> $args
	 */
	private static function action_scheduler( array $args, int $delay ): bool {
		try {
			if ( function_exists( 'as_enqueue_async_action' ) && 0 === $delay ) {
				return 0 !== (int) as_enqueue_async_action( self::HOOK, array( $args ), 'wpch' );
			}
			if ( function_exists( 'as_schedule_single_action' ) ) {
				return 0 !== (int) as_schedule_single_action( time() + $delay, self::HOOK, array( $args ), 'wpch' );
			}
		} catch ( \Throwable $e ) {
			return false;
		}
		return false;
	}

	/**
	 * Re-queue log rows for another round of attempts. The log keeps no customer
	 * data, so a retry carries the visitor identity only while IdentityStore
	 * still holds it, and no hashed user data.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 */
	public static function retry_rows( array $rows ): int {
		$queued = 0;
		foreach ( $rows as $row ) {
			$payload = json_decode( (string) ( $row['payload'] ?? '' ), true );
			if ( ! is_array( $payload ) ) {
				continue;
			}
			EventLog::reset_for_retry( (string) $row['event_id'], (string) $row['destination'] );
			if ( ! self::enqueue( $payload, (string) $row['destination'] ) ) {
				EventLog::mark_unscheduled( (string) $row['event_id'], (string) $row['destination'], self::unscheduled_message() );
				continue;
			}
			++$queued;
		}
		return $queued;
	}

	public static function unscheduled_message(): string {
		return __( 'Could not schedule the delivery. Re-queue it from the event log.', 'conversion-relay' );
	}

	public static function backoff_delay( int $attempts ): int {
		return (int) min( HOUR_IN_SECONDS, ( 2 ** max( 0, $attempts ) ) * MINUTE_IN_SECONDS );
	}
}
