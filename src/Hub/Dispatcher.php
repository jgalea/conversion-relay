<?php

declare( strict_types=1 );

namespace WPConversionHub\Hub;

use WPConversionHub\Destinations\DestinationInterface;
use WPConversionHub\Event\EventType;
use WPConversionHub\Event\NormalizedEvent;
use WPConversionHub\Storage\EventLog;
use WPConversionHub\Storage\IdentityStore;
use WPConversionHub\Support\Hashing;
use WPConversionHub\Support\Identity;
use WPConversionHub\Support\Registry;
use WPConversionHub\Support\Settings;

/**
 * The hub. Receives normalized events from sources and the JS bridge, applies
 * consent + dedup, then routes each event to enabled destinations: server
 * transports go through the durable queue, client transports through the
 * redirect-safe client buffer.
 */
final class Dispatcher {

	private Registry $registry;

	public function __construct( Registry $registry ) {
		$this->registry = $registry;
	}

	public function dispatch( NormalizedEvent $event ): void {
		if ( ! $event->is_valid() ) {
			return;
		}

		if ( ! $event->identity_resolved ) {
			$event->identity = Identity::capture();
			if ( null === $event->consent ) {
				$event->consent = Consent::snapshot();
			}
		}

		$event = apply_filters( 'wpch_event', $event );
		if ( ! $event instanceof NormalizedEvent ) {
			return;
		}

		$channel      = Settings::source_channel( $event->source );
		$client_dests = array();
		$expose       = false;

		foreach ( $this->registry->destinations() as $destination ) {
			if ( ! Settings::dest_enabled( $destination->id() ) || ! $destination->is_configured() ) {
				continue;
			}

			if ( ! Settings::dest_accepts( $destination->id(), $event->type ) ) {
				continue;
			}

			if ( ! Consent::allows( $destination, $event ) ) {
				continue;
			}

			$transports     = $destination->transports();
			$server_capable = in_array( DestinationInterface::TRANSPORT_SERVER, $transports, true );
			$client_capable = in_array( DestinationInterface::TRANSPORT_CLIENT, $transports, true );

			if ( $server_capable && 'client_only' !== $channel && self::server_allowed( $event, $destination ) ) {
				// A repeat of an event already logged (an order completed after it
				// was paid) would fire the browser copy again, in whoever's browser
				// triggered the repeat.
				$recorded = $this->route_server( $event, $destination );

				$mode = self::browser_mode( $destination );
				if ( $recorded && 'server_only' !== $channel ) {
					if ( 'relay' === $mode ) {
						$client_dests[] = $destination->id();
					} elseif ( 'site' === $mode ) {
						$expose = true;
					}
				}
				continue;
			}

			if ( $client_capable && 'server_only' !== $channel ) {
				$mode = self::browser_mode( $destination );
				if ( 'site' === $mode ) {
					$expose = true;
				} elseif ( self::pixel_runs( $destination, $mode ) ) {
					$client_dests[] = $destination->id();
				}
			}
		}

		// A client-origin event was fired by the browser that sent it. Queueing it
		// for the next page view would fire the pixel a second time, with an id Meta
		// can't match to the first.
		if ( ( ! empty( $client_dests ) || $expose ) && 'client' !== $event->origin ) {
			ClientQueue::add( $this->client_event( $event ), $client_dests, $expose );
		}
	}

	/**
	 * A destination's browser mode, falling back to auto when the saved mode is
	 * one it doesn't support (its transports or credentials changed since).
	 */
	public static function browser_mode( DestinationInterface $destination ): string {
		return Settings::dest_browser( $destination->id(), $destination );
	}

	/**
	 * Whether Conversion Relay's own pixel runs for a destination in a browser
	 * mode: never when the browser copy is off, and only in relay mode for a
	 * destination whose automatic mode is server-only.
	 */
	public static function pixel_runs( DestinationInterface $destination, string $mode ): bool {
		if ( 'off' === $mode ) {
			return false;
		}
		return 'relay' === $mode || empty( $destination->capabilities()['pixel_only_in_relay'] );
	}

	private function route_server( NormalizedEvent $event, DestinationInterface $destination ): bool {
		// The event log persists for up to 30 days, so keep raw PII and the
		// visitor's IP/UA out of it.
		$log_payload = $event->to_array();
		unset( $log_payload['user_data'], $log_payload['identity'] );

		$recorded = EventLog::record_pending(
			$event->event_id,
			$destination->id(),
			$event->type,
			$event->source,
			$event->entity_id,
			$log_payload
		);

		if ( $recorded ) {
			IdentityStore::put( $event->event_id, $event->identity );
			if ( ! Queue::enqueue( self::queue_payload( $event ), $destination->id() ) ) {
				EventLog::mark_unscheduled( $event->event_id, $destination->id(), Queue::unscheduled_message() );
			}
		}

		return $recorded;
	}

	/**
	 * Whether an event may fan out to a server transport.
	 *
	 * Client-origin events arrive on a public REST route that any visitor can
	 * call, and each one that reaches a server destination costs a log row, a
	 * queue row and an outbound request against the site owner's vendor quota.
	 * None of the built-in destinations need scroll or time-on-page server-side,
	 * since the client transport already carries them, so client-origin events
	 * stay client-side unless a site explicitly opts a destination back in.
	 */
	private static function server_allowed( NormalizedEvent $event, DestinationInterface $destination ): bool {
		if ( 'client' !== $event->origin ) {
			return true;
		}

		// A browser-reported form submission is only worth a server copy where the
		// browser pixel fires too and the platform pairs the two on the event id.
		// It is anonymous input, so a site has to opt in to accepting it.
		if ( EventType::FORM_SUBMISSION === $event->type ) {
			return 'relay' === self::browser_mode( $destination )
				&& (bool) apply_filters( 'wpch_accept_client_event_ids', false, $destination->id(), $event );
		}

		return (bool) apply_filters( 'wpch_route_client_origin_to_server', false, $destination->id(), $event );
	}

	/**
	 * The payload handed to the delivery worker.
	 *
	 * Action Scheduler keeps a completed action's args for a month and a failed
	 * one's for three, so the queue is long-lived storage, not a hand-off. Raw
	 * customer data must not be written into it: hash it here when enhanced
	 * conversions are on, and drop it entirely when they are off, so what lands
	 * in wp_actionscheduler_actions matches what the site was actually opted in
	 * to send. Hashing::user_data passes through values that are already hashed,
	 * which keeps the retry path idempotent.
	 *
	 * @return array<string,mixed>
	 */
	private static function queue_payload( NormalizedEvent $event ): array {
		$payload = $event->to_array();

		$payload['user_data'] = Settings::enhanced_conversions_enabled()
			? Hashing::user_data( $event->user_data )
			: array();

		// IP, user agent and click ids live in IdentityStore, keyed by event id.
		$payload['identity'] = array();

		return $payload;
	}

	/**
	 * The worker: deliver one event to one destination, with retry + dead-letter.
	 *
	 * @param array<string,mixed> $args
	 */
	public function deliver( array $args ): void {
		$event_data  = isset( $args['event'] ) && is_array( $args['event'] ) ? $args['event'] : array();
		$destination = (string) ( $args['destination'] ?? '' );

		$dest = $this->registry->destination( $destination );
		if ( null === $dest ) {
			return;
		}

		$event           = NormalizedEvent::from_array( $event_data );
		$event->identity = IdentityStore::get( $event->event_id );

		if ( EventLog::already_sent( $event->event_id, $destination ) || EventLog::taken_by_other( $event->event_id, $destination, $event->type, $event->source, $event->entity_id ) ) {
			return;
		}

		// Settings can change between capture and delivery. Consent is not
		// re-evaluated here: it was decided from the visitor's own request at
		// capture, and the worker runs without one.
		$skip = self::skip_reason( $dest, $event->type );
		if ( '' !== $skip ) {
			if ( ! EventLog::mark_skipped( $event->event_id, $destination, $skip, $event ) ) {
				return;
			}
			if ( 0 === EventLog::unsent_count( $event->event_id ) ) {
				IdentityStore::forget( $event->event_id );
			}
			return;
		}

		try {
			$result = $dest->send_server( $event );
		} catch ( \Throwable $e ) {
			$result = \WPConversionHub\Destinations\DeliveryResult::failure( $e->getMessage() );
		}

		if ( $result->ok() ) {
			if ( ! EventLog::mark_sent( $event->event_id, $destination, $result->message(), $event ) ) {
				return;
			}
			if ( 0 === EventLog::unsent_count( $event->event_id ) ) {
				IdentityStore::forget( $event->event_id );
			}
			return;
		}

		if ( ! $result->retryable() ) {
			if ( ! EventLog::mark_rejected( $event->event_id, $destination, $result->message(), $event ) ) {
				return;
			}
			if ( 0 === EventLog::unsent_count( $event->event_id ) ) {
				IdentityStore::forget( $event->event_id );
			}
			return;
		}

		$attempts = EventLog::attempts( $event->event_id, $destination ) + 1;
		if ( ! EventLog::mark_failed( $event->event_id, $destination, $result->message(), $attempts, $event ) ) {
			return;
		}

		if ( $attempts < EventLog::MAX_ATTEMPTS ) {
			Queue::enqueue( self::queue_payload( $event ), $destination, Queue::backoff_delay( $attempts ) );
		}
	}

	/**
	 * Why a queued delivery should no longer go out, or '' when it should.
	 */
	private static function skip_reason( DestinationInterface $destination, string $type ): string {
		if ( ! Settings::dest_enabled( $destination->id() ) ) {
			return __( 'Not sent: the destination was turned off before delivery.', 'conversion-relay' );
		}
		if ( ! $destination->is_configured() || ! in_array( DestinationInterface::TRANSPORT_SERVER, $destination->transports(), true ) ) {
			return __( 'Not sent: the destination settings were incomplete at delivery time.', 'conversion-relay' );
		}
		if ( ! Settings::dest_accepts( $destination->id(), $type ) ) {
			return __( 'Not sent: the destination no longer takes this event type.', 'conversion-relay' );
		}
		return '';
	}

	/**
	 * @return array<string,mixed>
	 */
	private function client_event( NormalizedEvent $event ): array {
		return array(
			'event_id'  => $event->event_id,
			'entity_id' => $event->entity_id,
			'type'      => $event->type,
			'value'     => $event->value,
			'currency'  => $event->currency,
			'items'     => $event->items,
			'url'       => $event->url,
		);
	}

	public function registry(): Registry {
		return $this->registry;
	}
}
