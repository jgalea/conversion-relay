<?php

declare( strict_types=1 );

namespace WPConversionHub\Tests\Unit;

use WPConversionHub\Destinations\Ga4;
use WPConversionHub\Destinations\Pinterest;
use WPConversionHub\Destinations\TikTok;
use WPConversionHub\Event\NormalizedEvent;
use WPConversionHub\Hub\Dispatcher;
use WPConversionHub\Storage\EventLog;
use WPConversionHub\Support\Registry;

final class VendorRejectionTest extends TestCase {

	public function testTikTokErrorCodeInA200IsARejection(): void {
		$this->configure(
			array(
				'tiktok' => array(
					'enabled'      => true,
					'pixel_code'   => 'P1',
					'access_token' => 'tok',
				),
			),
			array( 'consent' => array( 'ads_default' => 'granted' ) )
		);
		$GLOBALS['wpch_test_http_body'] = '{"code":40002,"message":"Invalid parameters","request_id":"r","data":{}}';

		$registry = new Registry();
		$registry->add_destination( new TikTok() );
		$dispatcher = new Dispatcher( $registry );
		$event      = NormalizedEvent::create(
			array(
				'type'      => 'purchase',
				'source'    => 'woocommerce',
				'entity_id' => '5',
			)
		);
		$dispatcher->dispatch( $event );
		$dispatcher->deliver( $this->queued()[0] );

		$this->assertCount( 1, $GLOBALS['wpch_test_http'] );
		$this->assertCount( 1, $GLOBALS['wpch_test_scheduled'], 'a rejected event is not retried' );
		$this->assertSame( EventLog::STATUS_DEAD, $this->logStatus( $event->event_id, 'tiktok' ) );
		$this->assertStringContainsString( 'Invalid parameters', EventLog::recent( 1 )[0]['response'] );
	}

	public function testTikTokRateLimitAndServerErrorsStillRetry(): void {
		$this->configure( array( 'tiktok' => array( 'enabled' => true, 'pixel_code' => 'P1', 'access_token' => 'tok' ) ) );
		$event = NormalizedEvent::create( array( 'type' => 'purchase', 'source' => 'woocommerce', 'entity_id' => '5' ) );

		foreach ( array( 40100, 50000 ) as $code ) {
			$GLOBALS['wpch_test_http_body'] = '{"code":' . $code . ',"message":"busy"}';
			$result                         = ( new TikTok() )->send_server( $event );
			$this->assertFalse( $result->ok() );
			$this->assertTrue( $result->retryable(), (string) $code );
		}

		$GLOBALS['wpch_test_http_body'] = '{"code":0,"message":"OK"}';
		$this->assertTrue( ( new TikTok() )->send_server( $event )->ok() );
	}

	public function testPinterestFailedEventInA200IsARejection(): void {
		$this->configure( array( 'pinterest' => array( 'enabled' => true, 'ad_account_id' => '1', 'access_token' => 'tok' ) ) );
		$event = NormalizedEvent::create( array( 'type' => 'purchase', 'source' => 'woocommerce', 'entity_id' => '5' ) );

		$GLOBALS['wpch_test_http_body'] = '{"num_events_received":1,"num_events_processed":0,"events":[{"status":"failed","error_message":"Invalid event name","warning_message":""}]}';
		$result                         = ( new Pinterest() )->send_server( $event );
		$this->assertFalse( $result->ok() );
		$this->assertFalse( $result->retryable() );
		$this->assertStringContainsString( 'Invalid event name', $result->message() );

		$GLOBALS['wpch_test_http_body'] = '{"num_events_received":1,"num_events_processed":1,"events":[{"status":"processed","error_message":"","warning_message":""}]}';
		$this->assertTrue( ( new Pinterest() )->send_server( $event )->ok() );
	}

	public function testGa4DebugValidationMessagesAreARejection(): void {
		$this->configure( array( 'ga4' => array( 'enabled' => true, 'measurement_id' => 'G-1', 'api_secret' => 'secret' ) ) );
		$event = NormalizedEvent::create(
			array(
				'type'   => 'purchase',
				'source' => 'woocommerce',
				'meta'   => array( 'wpch_debug' => 1 ),
			)
		);

		$GLOBALS['wpch_test_http_body'] = '{"validationMessages":[{"fieldPath":"events","description":"Event name is reserved.","validationCode":"NAME_RESERVED"}]}';
		$result                         = ( new Ga4() )->send_server( $event );
		$this->assertFalse( $result->ok() );
		$this->assertFalse( $result->retryable() );
		$this->assertStringContainsString( 'Event name is reserved.', $result->message() );

		$GLOBALS['wpch_test_http_body'] = '{"validationMessages":[]}';
		$this->assertTrue( ( new Ga4() )->send_server( $event )->ok() );
	}
}
