<?php

declare( strict_types=1 );

namespace WPConversionHub\Storage;

use WPConversionHub\Event\NormalizedEvent;

final class EventLog {

	public const STATUS_PENDING = 'pending';
	public const STATUS_SENT    = 'sent';
	public const STATUS_FAILED  = 'failed';
	public const STATUS_DEAD    = 'dead';
	public const STATUS_SKIPPED = 'skipped';

	public const MAX_ATTEMPTS = 5;

	/**
	 * Record an intent to deliver an event to a destination. Returns false when a
	 * successful (or in-flight) row already exists — the dedup guard.
	 *
	 * @param array<string,mixed> $payload
	 */
	public static function record_pending( string $event_id, string $destination, string $type, string $source, string $entity_id, array $payload ): bool {
		global $wpdb;
		$table = Schema::table();
		$now   = current_time( 'mysql', true );

		self::evict_impostor( $event_id, $destination, $type, $source, $entity_id );

		if ( self::already_sent( $event_id, $destination ) || self::recorded_under_legacy_id( $event_id, $destination, $type, $source, $entity_id ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$inserted = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (event_id, destination, type, source, entity_id, status, attempts, payload, created_at, updated_at)
				 VALUES (%s, %s, %s, %s, %s, %s, 0, %s, %s, %s)
				 ON DUPLICATE KEY UPDATE updated_at = VALUES(updated_at)',
				$table,
				$event_id,
				$destination,
				$type,
				$source,
				$entity_id,
				self::STATUS_PENDING,
				(string) wp_json_encode( $payload ),
				$now,
				$now
			)
		);

		// ON DUPLICATE KEY reports 2 when it updated an existing row. Only a fresh
		// insert may queue a delivery, or a re-fired hook queues a second one while
		// the first is still pending or backing off.
		return 1 === (int) $inserted;
	}

	/**
	 * A browser can post any well-formed id with a form. When that id is the one
	 * this site mints for a different event, the form's row would hold the slot
	 * and the real event could never be recorded, so the minted event takes it.
	 */
	private static function evict_impostor( string $event_id, string $destination, string $type, string $source, string $entity_id ): void {
		if ( '' === $entity_id || NormalizedEvent::mint_id( $source, $type, $entity_id ) !== $event_id ) {
			return;
		}

		global $wpdb;
		$table = Schema::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE event_id = %s AND destination = %s AND NOT (type = %s AND source = %s AND entity_id = %s)',
				$table,
				$event_id,
				$destination,
				$type,
				$source,
				$entity_id
			)
		);
	}

	/**
	 * Before 0.3.3 a server-minted id was an unkeyed md5 of the same parts, so an
	 * order logged before the upgrade and fired again after it (processing, then
	 * completed) would get a new id and go out twice. Only ids this site minted
	 * are checked, and the old row must be for the same source, type and entity,
	 * so a browser-supplied id equal to an old one can't suppress a real event.
	 */
	private static function recorded_under_legacy_id( string $event_id, string $destination, string $type, string $source, string $entity_id ): bool {
		if ( '' === $entity_id || NormalizedEvent::mint_id( $source, $type, $entity_id ) !== $event_id ) {
			return false;
		}

		global $wpdb;
		$table = Schema::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return null !== $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE event_id = %s AND destination = %s AND source = %s AND type = %s AND entity_id = %s',
				$table,
				substr( md5( $source . '|' . $type . '|' . $entity_id ), 0, 24 ),
				$destination,
				$source,
				$type,
				$entity_id
			)
		);
	}

	public static function attempts( string $event_id, string $destination ): int {
		global $wpdb;
		$table = Schema::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT attempts FROM %i WHERE event_id = %s AND destination = %s',
				$table,
				$event_id,
				$destination
			)
		);
	}

	/**
	 * Rows of an event still waiting on a delivery attempt. Sent, skipped and
	 * dead rows are settled: nothing retries them on its own.
	 */
	public static function unsent_count( string $event_id ): int {
		global $wpdb;
		$table = Schema::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE event_id = %s AND status NOT IN (%s, %s, %s)',
				$table,
				$event_id,
				self::STATUS_SENT,
				self::STATUS_SKIPPED,
				self::STATUS_DEAD
			)
		);
	}

	public static function already_sent( string $event_id, string $destination ): bool {
		global $wpdb;
		$table = Schema::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$status = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT status FROM %i WHERE event_id = %s AND destination = %s',
				$table,
				$event_id,
				$destination
			)
		);
		return self::STATUS_SENT === $status;
	}

	/**
	 * Whether the event's log row now belongs to a different event, after a
	 * server-minted event took an id a form had posted.
	 */
	public static function taken_by_other( string $event_id, string $destination, string $type, string $source, string $entity_id ): bool {
		global $wpdb;
		$table = Schema::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$other = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE event_id = %s AND destination = %s AND NOT (type = %s AND source = %s AND entity_id = %s)',
				$table,
				$event_id,
				$destination,
				$type,
				$source,
				$entity_id
			)
		);
		return null !== $other;
	}

	/**
	 * When $owner is given, the row is only updated while it still belongs to that
	 * event, and false means it no longer does.
	 */
	public static function mark_sent( string $event_id, string $destination, string $response = '', ?NormalizedEvent $owner = null ): bool {
		return self::update_status( $event_id, $destination, self::STATUS_SENT, $response, true, $owner );
	}

	public static function mark_failed( string $event_id, string $destination, string $response, int $attempts, ?NormalizedEvent $owner = null ): bool {
		$status = $attempts >= self::MAX_ATTEMPTS ? self::STATUS_DEAD : self::STATUS_FAILED;
		return self::update_status( $event_id, $destination, $status, $response, true, $owner );
	}

	/**
	 * The platform refused the event outright, so it goes straight to the
	 * dead-letter state instead of using up the remaining retries.
	 */
	public static function mark_rejected( string $event_id, string $destination, string $response, ?NormalizedEvent $owner = null ): bool {
		return self::update_status( $event_id, $destination, self::STATUS_DEAD, $response, true, $owner );
	}

	/**
	 * Not sent because the destination changed after capture. Nothing retries it.
	 */
	public static function mark_skipped( string $event_id, string $destination, string $response, ?NormalizedEvent $owner = null ): bool {
		return self::update_status( $event_id, $destination, self::STATUS_SKIPPED, $response, false, $owner );
	}

	/**
	 * The delivery could not be scheduled. Marked failed, without counting an
	 * attempt, so it surfaces in stuck() for a retry instead of waiting forever.
	 */
	public static function mark_unscheduled( string $event_id, string $destination, string $response ): void {
		self::update_status( $event_id, $destination, self::STATUS_FAILED, $response, false );
	}

	private static function update_status( string $event_id, string $destination, string $status, string $response, bool $count_attempt = true, ?NormalizedEvent $owner = null ): bool {
		global $wpdb;
		$table = Schema::table();
		$now   = current_time( 'mysql', true );
		$args  = array( $table, $status, mb_substr( $response, 0, 500 ), $now, $count_attempt ? 1 : 0, $event_id, $destination );
		$sql   = 'UPDATE %i SET status = %s, response = %s, updated_at = %s, attempts = attempts + %d WHERE event_id = %s AND destination = %s';
		if ( null !== $owner ) {
			$sql   .= ' AND type = %s AND source = %s AND entity_id = %s';
			$args[] = $owner->type;
			$args[] = $owner->source;
			$args[] = $owner->entity_id;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$affected = $wpdb->query( $wpdb->prepare( $sql, $args ) );
		return null === $owner || (int) $affected > 0;
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public static function recent( int $limit = 50, ?string $status = null ): array {
		global $wpdb;
		$table = Schema::table();
		$limit = max( 1, min( 500, $limit ) );

		if ( null !== $status ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE status = %s ORDER BY id DESC LIMIT %d',
					$table,
					$status,
					$limit
				),
				ARRAY_A
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d', $table, $limit ),
				ARRAY_A
			);
		}

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * A filtered page of the log, newest first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function page( string $status, string $destination, int $per_page, int $offset ): array {
		global $wpdb;
		$table = Schema::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE (%s = \'\' OR status = %s) AND (%s = \'\' OR destination = %s) ORDER BY id DESC LIMIT %d OFFSET %d',
				$table,
				$status,
				$status,
				$destination,
				$destination,
				$per_page,
				$offset
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	public static function count( string $status, string $destination ): int {
		global $wpdb;
		$table = Schema::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE (%s = \'\' OR status = %s) AND (%s = \'\' OR destination = %s)',
				$table,
				$status,
				$status,
				$destination,
				$destination
			)
		);
	}

	/**
	 * Rows that are not coming back on their own: dead-lettered ones, failed
	 * ones that have outlived the longest retry backoff without being re-queued,
	 * and failed ones with no attempt, whose delivery could never be scheduled.
	 * Those last ones wait a few minutes before a bulk retry takes them, so a
	 * burst of them can't crowd out older rows. A skipped row is included only
	 * when asked for by id, once its destination has been fixed.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function stuck( int $id = 0 ): array {
		global $wpdb;
		$table  = Schema::table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
		$settle = gmdate( 'Y-m-d H:i:s', time() - 5 * MINUTE_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE (%d = 0 OR id = %d) AND (status = %s OR (status = %s AND (updated_at < %s OR (attempts = 0 AND (%d > 0 OR updated_at < %s)))) OR (%d > 0 AND status = %s)) ORDER BY id ASC LIMIT 500',
				$table,
				$id,
				$id,
				self::STATUS_DEAD,
				self::STATUS_FAILED,
				$cutoff,
				$id,
				$settle,
				$id,
				self::STATUS_SKIPPED
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	public static function reset_for_retry( string $event_id, string $destination ): void {
		global $wpdb;
		$table = Schema::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = %s, attempts = 0, updated_at = %s WHERE event_id = %s AND destination = %s',
				$table,
				self::STATUS_PENDING,
				current_time( 'mysql', true ),
				$event_id,
				$destination
			)
		);
	}

	public static function clear(): void {
		global $wpdb;
		$table = Schema::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $table ) );
	}

	public static function prune( int $keep_days = 30 ): void {
		global $wpdb;
		$table  = Schema::table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $keep_days * DAY_IN_SECONDS ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE created_at < %s',
				$table,
				$cutoff
			)
		);
	}
}
