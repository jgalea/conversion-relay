<?php

declare( strict_types=1 );

namespace WPConversionHub\Tests\Unit;

use WPConversionHub\Sources\WooCommerce;

final class AddToCartDedupeTest extends TestCase {

	private function fakeCart( string $key, int $quantity ): void {
		$GLOBALS['wpch_test_wc'] = (object) array(
			'cart' => new class( $key, $quantity ) {
				private string $key;
				private int $quantity;
				public function __construct( string $key, int $quantity ) {
					$this->key      = $key;
					$this->quantity = $quantity;
				}
				public function get_cart_item( $key ): array {
					return $key === $this->key ? array( 'quantity' => $this->quantity ) : array();
				}
			},
		);
	}

	public function testTwoAddsOfTheSameLineInOneRequestAreTwoEvents(): void {
		$woo = new WooCommerce();
		$woo->register( $this->dispatcher );

		$this->fakeCart( 'line', 1 );
		$woo->on_add_to_cart( 'line', 5, 1, 0, null, null );
		$this->fakeCart( 'line', 2 );
		$woo->on_add_to_cart( 'line', 5, 1, 0, null, null );

		$this->assertCount( 2, $this->events );
		$this->assertNotSame( $this->events[0]->event_id, $this->events[1]->event_id );
	}

	public function testReaddingALineInALaterRequestIsANewEvent(): void {
		$woo = new WooCommerce();
		$woo->register( $this->dispatcher );
		$this->fakeCart( 'line', 1 );

		$_SERVER['REQUEST_TIME_FLOAT'] = 1700000000.25;
		$woo->on_add_to_cart( 'line', 5, 1, 0, null, null );
		// Removed from the cart, then added again on a later page.
		$_SERVER['REQUEST_TIME_FLOAT'] = 1700000090.5;
		$woo->on_add_to_cart( 'line', 5, 1, 0, null, null );

		$this->assertCount( 2, $this->events );
	}

	public function testARefiredAddToCartHookIsStillOneEvent(): void {
		$woo = new WooCommerce();
		$woo->register( $this->dispatcher );
		$this->fakeCart( 'line', 3 );

		$woo->on_add_to_cart( 'line', 5, 1, 0, null, null );
		$woo->on_add_to_cart( 'line', 5, 1, 0, null, null );

		$this->assertCount( 1, $this->events );
	}
}
