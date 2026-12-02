<?php

declare( strict_types=1 );

namespace WPConversionHub\Tests\Unit;

use WPConversionHub\Destinations\Ga4;
use WPConversionHub\Event\NormalizedEvent;
use WPConversionHub\Sources\Edd;
use WPConversionHub\Sources\WooCommerce;

final class Ga4RefundTest extends TestCase {

	/**
	 * @return array<string,mixed>
	 */
	private function ga4Params( NormalizedEvent $event ): array {
		$this->configure(
			array(
				'ga4' => array(
					'enabled'        => true,
					'measurement_id' => 'G-1',
					'api_secret'     => 'secret',
				),
			)
		);
		$this->assertTrue( ( new Ga4() )->send_server( $event )->ok() );
		$body = json_decode( $GLOBALS['wpch_test_http'][0]['args']['body'], true );
		return $body['events'][0]['params'];
	}

	public function testGa4RefundFromWooCommerceNamesTheOriginalOrder(): void {
		$order  = new class() {
			public function get_currency(): string {
				return 'EUR';
			}
			public function get_meta( $key ) {
				return '';
			}
		};
		$refund = new class() {
			public function get_amount(): string {
				return '4.50';
			}
		};
		$GLOBALS['wpch_test_orders'] = array(
			42 => $order,
			43 => $refund,
		);

		$woo = new WooCommerce();
		$woo->register( $this->dispatcher );
		$woo->on_refund( 42, 43 );

		$this->assertCount( 1, $this->events );
		$params = $this->ga4Params( $this->events[0] );
		$this->assertSame( '42', $params['transaction_id'] );
		$this->assertSame( 4.5, $params['value'], 'a partial refund keeps the refunded amount' );
	}

	public function testGa4RefundFromEddNamesTheOriginalOrder(): void {
		$edd = new Edd();
		$edd->register( $this->dispatcher );
		$edd->on_refund( 7, 8 );

		$this->assertCount( 1, $this->events );
		$this->assertSame( '7', $this->ga4Params( $this->events[0] )['transaction_id'] );
	}

	public function testGa4PurchaseStillUsesItsOwnOrderId(): void {
		$params = $this->ga4Params(
			NormalizedEvent::create(
				array(
					'type'      => 'purchase',
					'source'    => 'woocommerce',
					'entity_id' => '42',
					'meta'      => array( 'order_id' => 99 ),
				)
			)
		);
		$this->assertSame( '42', $params['transaction_id'] );
	}
}
