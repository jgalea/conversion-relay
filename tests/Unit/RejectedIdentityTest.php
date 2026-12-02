<?php

declare( strict_types=1 );

namespace WPConversionHub\Tests\Unit;

use WPConversionHub\Destinations\TikTok;
use WPConversionHub\Event\NormalizedEvent;
use WPConversionHub\Hub\Dispatcher;
use WPConversionHub\Storage\EventLog;
use WPConversionHub\Storage\IdentityStore;
use WPConversionHub\Support\Registry;

final class RejectedIdentityTest extends TestCase {

	public function test_a_rejected_delivery_forgets_the_visitor_identity(): void {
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
		$this->assertNotSame( array(), IdentityStore::get( $event->event_id ), 'identity held while the delivery waits' );

		$GLOBALS['wpch_test_http_body'] = '{"code":40002,"message":"Invalid parameters","request_id":"r","data":{}}';
		$dispatcher->deliver( $this->queued()[0] );

		$this->assertSame( EventLog::STATUS_DEAD, $this->logStatus( $event->event_id, 'tiktok' ) );
		$this->assertSame( array(), IdentityStore::get( $event->event_id ) );
	}
}
