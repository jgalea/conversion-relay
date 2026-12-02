<?php

declare( strict_types=1 );

namespace WPConversionHub\Destinations;

use WPConversionHub\Event\EventType;
use WPConversionHub\Event\NormalizedEvent;

/** Sends server-side Conversions API events to Pinterest Ads. */
final class Pinterest extends AbstractDestination {

	public function id(): string {
		return 'pinterest';
	}

	public function label(): string {
		return 'Pinterest Ads';
	}

	public function transports(): array {
		return array( self::TRANSPORT_SERVER );
	}

	public function consent_category(): string {
		return self::CONSENT_ADS;
	}

	public function capabilities(): array {
		return array_merge(
			parent::capabilities(),
			array(
				'revenue'   => true,
				'user_data' => true,
				'dedup'     => 'event_id',
			)
		);
	}

	public function settings_fields(): array {
		return array(
			'ad_account_id' => array(
				'label'  => __( 'Ad account ID', 'conversion-relay' ),
				'type'   => 'text',
				'secret' => false,
			),
			'access_token'  => array(
				'label'  => __( 'Access token', 'conversion-relay' ),
				'type'   => 'text',
				'secret' => true,
			),
		);
	}

	protected function required_keys(): array {
		return array( 'ad_account_id', 'access_token' );
	}

	public function client_config(): array {
		return array();
	}

	public function send_server( NormalizedEvent $event ): DeliveryResult {
		$access_token = $this->get( 'access_token' );
		if ( '' === $access_token ) {
			return DeliveryResult::failure( __( 'No Pinterest access token configured.', 'conversion-relay' ) );
		}

		$body = array(
			'data' => array(
				array(
					'event_name'    => $this->map( $event->type ),
					'action_source' => 'web',
					'event_time'    => $event->timestamp,
					'event_id'      => $event->event_id,
					'user_data'     => array_filter(
						array_merge(
							$this->hashed_user_data( $event ),
							array(
								'client_ip_address' => $event->identity['ip'] ?? '',
								'client_user_agent' => $event->identity['user_agent'] ?? '',
							)
						)
					),
					'custom_data'   => array_filter(
						array(
							'currency' => $event->currency,
							'value'    => null !== $event->value ? (string) $event->value : null,
						),
						static fn ( $value ): bool => null !== $value && '' !== $value
					),
				),
			),
		);

		$url = 'https://api.pinterest.com/v5/ad_accounts/' . rawurlencode( $this->get( 'ad_account_id' ) ) . '/events';

		return $this->post_json(
			$url,
			$body,
			array( 'Authorization' => 'Bearer ' . $access_token )
		);
	}

	/**
	 * Pinterest answers 200 for the batch and marks each event "processed" or
	 * "failed". A failed event was refused for its content, so it fails again.
	 */
	protected function read_accepted( string $body, int $code ): DeliveryResult {
		$data   = json_decode( $body, true );
		$events = is_array( $data ) && is_array( $data['events'] ?? null ) ? $data['events'] : array();
		foreach ( $events as $result ) {
			if ( is_array( $result ) && 'failed' === ( $result['status'] ?? '' ) ) {
				return DeliveryResult::rejected(
					sprintf(
						/* translators: %s: Pinterest error message. */
						__( 'Pinterest refused the event: %s', 'conversion-relay' ),
						is_scalar( $result['error_message'] ?? null ) ? (string) $result['error_message'] : ''
					),
					$code
				);
			}
		}
		return DeliveryResult::success( $body, $code );
	}

	private function map( string $type ): string {
		$map = array(
			EventType::PURCHASE        => 'checkout',
			EventType::ADD_TO_CART     => 'add_to_cart',
			EventType::BEGIN_CHECKOUT  => 'checkout',
			EventType::VIEW_ITEM       => 'page_visit',
			EventType::SEARCH          => 'search',
			EventType::REGISTER        => 'signup',
			EventType::FORM_SUBMISSION => 'lead',
		);

		return $map[ $type ] ?? 'custom';
	}
}
