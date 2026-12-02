<?php

declare( strict_types=1 );

namespace WPConversionHub\Destinations;

use WPConversionHub\Event\EventType;
use WPConversionHub\Event\NormalizedEvent;

/**
 * Google Analytics 4. Client transport via gtag, server transport via the
 * Measurement Protocol. Shares event_id / transaction_id across both channels so
 * GA4 deduplicates the pair.
 */
final class Ga4 extends AbstractDestination {

	private const MP_ENDPOINT = 'https://www.google-analytics.com/mp/collect';
	private const MP_DEBUG    = 'https://www.google-analytics.com/debug/mp/collect';

	public const LEAD_EVENT_OPTION = 'wpch_ga4_form_event';

	public function id(): string {
		return 'ga4';
	}

	public function label(): string {
		return 'Google Analytics 4';
	}

	public function transports(): array {
		$transports = array( self::TRANSPORT_CLIENT );
		if ( '' !== $this->get( 'api_secret' ) ) {
			$transports[] = self::TRANSPORT_SERVER;
		}
		return $transports;
	}

	public function capabilities(): array {
		return array_merge(
			parent::capabilities(),
			array(
				'items'   => true,
				'revenue' => true,
				'dedup'   => true,
			)
		);
	}

	public function settings_fields(): array {
		return array(
			'measurement_id' => array(
				'label'  => __( 'Measurement ID (G-XXXXXXX)', 'conversion-relay' ),
				'type'   => 'text',
				'secret' => false,
			),
			'api_secret'     => array(
				'label'  => __( 'Measurement Protocol API secret', 'conversion-relay' ),
				'type'   => 'text',
				'secret' => true,
			),
		);
	}

	protected function required_keys(): array {
		return array( 'measurement_id' );
	}

	public function client_config(): array {
		return array( 'measurement_id' => $this->get( 'measurement_id' ) );
	}

	public function send_server( NormalizedEvent $event ): DeliveryResult {
		$api_secret = $this->get( 'api_secret' );
		if ( '' === $api_secret ) {
			return DeliveryResult::failure( __( 'No Measurement Protocol API secret configured.', 'conversion-relay' ) );
		}

		$client_id = (string) ( $event->identity['client_id'] ?? '' );
		if ( '' === $client_id ) {
			$client_id = wp_generate_uuid4();
		}

		$url = add_query_arg(
			array(
				'measurement_id' => $this->get( 'measurement_id' ),
				'api_secret'     => $api_secret,
			),
			empty( $event->meta['wpch_debug'] ) ? self::MP_ENDPOINT : self::MP_DEBUG
		);

		$body = array(
			'client_id'            => $client_id,
			'timestamp_micros'     => $event->timestamp * 1000000,
			'non_personalized_ads' => false,
			'events'               => array(
				array(
					'name'   => $this->map_event_name( $event->type ),
					'params' => $this->params( $event ),
				),
			),
		);

		if ( null !== $event->consent ) {
			$granted                      = ! empty( $event->consent['marketing'] ) ? 'GRANTED' : 'DENIED';
			$body['non_personalized_ads'] = 'GRANTED' !== $granted;
			$body['consent']              = array(
				'ad_user_data'       => $granted,
				'ad_personalization' => $granted,
			);
		}

		return $this->post_json( $url, $body );
	}

	/**
	 * The live endpoint answers 2xx whatever it receives. The debug endpoint
	 * lists what it would drop in validationMessages.
	 */
	protected function read_accepted( string $body, int $code ): DeliveryResult {
		$data     = json_decode( $body, true );
		$messages = is_array( $data ) && is_array( $data['validationMessages'] ?? null ) ? $data['validationMessages'] : array();
		if ( empty( $messages ) ) {
			return DeliveryResult::success( $body, $code );
		}

		$first = is_array( $messages[0] ?? null ) ? $messages[0] : array();
		return DeliveryResult::rejected(
			sprintf(
				/* translators: %s: GA4 validation message. */
				__( 'GA4 validation: %s', 'conversion-relay' ),
				is_scalar( $first['description'] ?? null ) ? (string) $first['description'] : ''
			),
			$code
		);
	}

	public static function lead_event(): string {
		return 'form_submission' === get_option( self::LEAD_EVENT_OPTION ) ? 'form_submission' : 'generate_lead';
	}

	private function map_event_name( string $type ): string {
		$map = array(
			EventType::PURCHASE       => 'purchase',
			EventType::ADD_TO_CART    => 'add_to_cart',
			EventType::BEGIN_CHECKOUT => 'begin_checkout',
			EventType::VIEW_ITEM      => 'view_item',
			EventType::SEARCH         => 'search',
			EventType::LOGIN          => 'login',
			EventType::REGISTER       => 'sign_up',
			EventType::REFUND         => 'refund',
			EventType::FILE_DOWNLOAD  => 'file_download',
		);
		if ( EventType::FORM_SUBMISSION === $type ) {
			return self::lead_event();
		}
		return $map[ $type ] ?? sanitize_key( $type );
	}

	/**
	 * @return array<string,mixed>
	 */
	private function params( NormalizedEvent $event ): array {
		$params = array(
			'engagement_time_msec' => 1,
			'wpch_event_id'        => $event->event_id,
		);

		if ( null !== $event->value ) {
			$params['value'] = $event->value;
		}
		if ( null !== $event->currency ) {
			$params['currency'] = $event->currency;
		}
		if ( EventType::PURCHASE === $event->type && '' !== $event->entity_id ) {
			$params['transaction_id'] = $event->entity_id;
		}
		// GA4 matches a refund to its sale by transaction_id, so it carries the
		// order's id, not the refund's.
		if ( EventType::REFUND === $event->type && ! empty( $event->meta['order_id'] ) && is_scalar( $event->meta['order_id'] ) ) {
			$params['transaction_id'] = (string) $event->meta['order_id'];
		}
		if ( ! empty( $event->identity['session_id'] ) ) {
			$params['session_id']     = (string) $event->identity['session_id'];
			$params['session_number'] = (int) ( $event->identity['session_number'] ?? 1 );
		}
		if ( ! empty( $event->items ) ) {
			$params['items'] = $event->items;
		}
		if ( isset( $event->meta['search_term'] ) ) {
			$params['search_term'] = (string) $event->meta['search_term'];
		}

		return $params;
	}
}
