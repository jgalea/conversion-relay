<?php

declare( strict_types=1 );

namespace WPConversionHub\Destinations;

use WPConversionHub\Event\EventType;
use WPConversionHub\Event\NormalizedEvent;

/** Sends TikTok pixel events from the browser and Events API events from the server. */
final class TikTok extends AbstractDestination {

	public function id(): string {
		return 'tiktok';
	}

	public function label(): string {
		return 'TikTok Ads';
	}

	public function transports(): array {
		return array( self::TRANSPORT_CLIENT, self::TRANSPORT_SERVER );
	}

	public function consent_category(): string {
		return self::CONSENT_ADS;
	}

	public function capabilities(): array {
		return array_merge(
			parent::capabilities(),
			array(
				'revenue'             => true,
				'user_data'           => true,
				'dedup'               => 'event_id',
				'pixel_only_in_relay' => true,
			)
		);
	}

	public function settings_fields(): array {
		return array(
			'pixel_code'      => array(
				'label'  => __( 'Pixel code', 'conversion-relay' ),
				'type'   => 'text',
				'secret' => false,
			),
			'access_token'    => array(
				'label'  => __( 'Access token', 'conversion-relay' ),
				'type'   => 'text',
				'secret' => true,
			),
			'test_event_code' => array(
				'label'  => __( 'Test event code', 'conversion-relay' ),
				'type'   => 'text',
				'secret' => false,
			),
		);
	}

	protected function required_keys(): array {
		return array( 'pixel_code', 'access_token' );
	}

	public function client_config(): array {
		return array( 'pixel_code' => $this->get( 'pixel_code' ) );
	}

	public function send_server( NormalizedEvent $event ): DeliveryResult {
		$access_token = $this->get( 'access_token' );
		if ( '' === $access_token ) {
			return DeliveryResult::failure( __( 'No TikTok access token configured.', 'conversion-relay' ) );
		}

		$body = array(
			'event_source'    => 'web',
			'event_source_id' => $this->get( 'pixel_code' ),
			'data'            => array(
				array(
					'event'      => $this->map( $event->type ),
					'event_time' => $event->timestamp,
					'event_id'   => $event->event_id,
					'user'       => array_filter(
						array_merge(
							$this->hashed_user_data( $event ),
							array(
								'ip'         => $event->identity['ip'] ?? '',
								'user_agent' => $event->identity['user_agent'] ?? '',
								'ttclid'     => $event->identity['ttclid'] ?? '',
								'ttp'        => $event->identity['ttp'] ?? '',
							)
						)
					),
					'properties' => array_filter(
						array(
							'value'    => $event->value,
							'currency' => $event->currency,
						),
						static fn ( $value ): bool => null !== $value
					),
					'page'       => array( 'url' => $event->url ),
				),
			),
		);

		$test_event_code = $this->get( 'test_event_code' );
		if ( '' !== $test_event_code ) {
			$body['test_event_code'] = $test_event_code;
		}

		return $this->post_json(
			'https://business-api.tiktok.com/open_api/v1.3/event/track/',
			$body,
			array( 'Access-Token' => $access_token )
		);
	}

	/**
	 * TikTok answers HTTP 200 and reports errors in "code", where 0 means accepted.
	 * 4xxxx codes are request errors that repeat on every attempt, apart from
	 * 40100, its rate limit.
	 */
	protected function read_accepted( string $body, int $code ): DeliveryResult {
		$data     = json_decode( $body, true );
		$api_code = is_array( $data ) && isset( $data['code'] ) ? (int) $data['code'] : 0;
		if ( 0 === $api_code ) {
			return DeliveryResult::success( $body, $code );
		}

		$message = sprintf(
			/* translators: 1: TikTok error code, 2: TikTok error message. */
			__( 'TikTok error %1$d: %2$s', 'conversion-relay' ),
			$api_code,
			is_scalar( $data['message'] ?? null ) ? (string) $data['message'] : ''
		);

		if ( $api_code >= 40000 && $api_code < 50000 && 40100 !== $api_code ) {
			return DeliveryResult::rejected( $message, $code );
		}
		return DeliveryResult::failure( $message, $code );
	}

	private function map( string $type ): string {
		$map = array(
			EventType::PURCHASE        => 'CompletePayment',
			EventType::ADD_TO_CART     => 'AddToCart',
			EventType::BEGIN_CHECKOUT  => 'InitiateCheckout',
			EventType::VIEW_ITEM       => 'ViewContent',
			EventType::SEARCH          => 'Search',
			EventType::REGISTER        => 'CompleteRegistration',
			EventType::SUBSCRIBE       => 'Subscribe',
			EventType::FORM_SUBMISSION => 'SubmitForm',
		);

		return $map[ $type ] ?? 'CustomEvent';
	}
}
