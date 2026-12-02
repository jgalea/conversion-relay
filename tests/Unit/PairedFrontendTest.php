<?php

declare( strict_types=1 );

namespace WPConversionHub\Tests\Unit;

use WPConversionHub\Destinations\DeliveryResult;
use WPConversionHub\Destinations\DestinationInterface;
use WPConversionHub\Event\NormalizedEvent;
use WPConversionHub\Frontend;
use WPConversionHub\Sources\AbstractSource;
use WPConversionHub\Sources\ContactForm7;
use WPConversionHub\Support\Registry;
use WPConversionHub\Support\Settings;

final class PairedFrontendTest extends TestCase {

	/**
	 * @param string[] $transports
	 * @param mixed    $dedup
	 */
	private function fake( string $id, array $transports, $dedup ): DestinationInterface {
		return new class( $id, $transports, $dedup ) implements DestinationInterface {
			private string $id;
			private array $transports;
			private $dedup;
			public function __construct( string $id, array $transports, $dedup ) {
				$this->id         = $id;
				$this->transports = $transports;
				$this->dedup      = $dedup;
			}
			public function id(): string {
				return $this->id;
			}
			public function label(): string {
				return $this->id;
			}
			public function transports(): array {
				return $this->transports;
			}
			public function consent_category(): string {
				return self::CONSENT_ANALYTICS;
			}
			public function capabilities(): array {
				return array( 'dedup' => $this->dedup );
			}
			public function settings_fields(): array {
				return array();
			}
			public function is_configured(): bool {
				return true;
			}
			public function send_server( NormalizedEvent $event ): DeliveryResult {
				return DeliveryResult::success();
			}
			public function client_config(): array {
				return array( 'id' => $this->id );
			}
		};
	}

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['wpch_test_inline_scripts'] = array();
		$GLOBALS['wpch_test_caps']           = array();
	}

	private function formSource(): AbstractSource {
		return new class() extends AbstractSource {
			public function id(): string {
				return 'forms';
			}
			public function label(): string {
				return 'Forms';
			}
			public function is_available(): bool {
				return true;
			}
			public function supported_events(): array {
				return array();
			}
			protected function hooks(): void {}
			public function eid_selectors(): array {
				return array( '.a-form', '.b-form' );
			}
		};
	}

	/**
	 * @return array<string,mixed>|null
	 */
	private function printed( Registry $registry ): ?array {
		( new Frontend( $registry, $this->dispatcher ) )->print_data();
		$script = $GLOBALS['wpch_test_inline_scripts'][0] ?? null;
		if ( null === $script ) {
			return null;
		}
		return json_decode( substr( $script, strlen( 'window.wpchData = ' ), -1 ), true );
	}

	public function test_wpch_data_carries_the_paired_mode_fields(): void {
		$registry = new Registry();
		$registry->add_destination( $this->fake( 'pair', array( DestinationInterface::TRANSPORT_SERVER, DestinationInterface::TRANSPORT_CLIENT ), 'event_id' ) );
		$registry->add_destination( $this->fake( 'pix', array( DestinationInterface::TRANSPORT_CLIENT ), false ) );
		$registry->add_source( $this->formSource() );
		$registry->add_source( new ContactForm7() );

		$settings                                  = Settings::defaults();
		$settings['sources']                       = array( 'forms' => array( 'enabled' => true ) );
		$settings['destinations']                  = array(
			'pair' => array(
				'enabled' => true,
				'browser' => 'relay',
			),
			'pix'  => array(
				'enabled' => true,
				'browser' => 'relay',
			),
		);
		$settings['consent']['remember_click_ids'] = false;
		Settings::save( $settings );

		$detected = array(
			'scanned_at' => 1700000000,
			'meta'       => array( '123' ),
			'gtag'       => array(),
			'gtm'        => array(),
			'tiktok'     => array(),
			'plugins'    => array( 'pixelyoursite' ),
		);
		update_option( 'wpch_detected_tags', $detected );
		$GLOBALS['wpch_test_caps']['manage_options'] = true;

		$data = $this->printed( $registry );

		$this->assertNotNull( $data );
		$this->assertSame( array( '.a-form', '.b-form' ), $data['eidSelectors'] );
		$this->assertTrue( $data['debug'] );
		$this->assertFalse( $data['clickIds'] );
		$this->assertSame( $detected, $data['detected'] );
		$this->assertSame( 'relay', $data['rules']['pair']['browser'] );
		$this->assertSame( 'auto', $data['rules']['pix']['browser'] );
	}

	public function test_wpch_data_defaults_for_visitors(): void {
		$registry = new Registry();
		$registry->add_destination( $this->fake( 'pix', array( DestinationInterface::TRANSPORT_CLIENT ), false ) );
		$this->configure( array( 'pix' => array( 'enabled' => true ) ) );

		$data = $this->printed( $registry );

		$this->assertFalse( $data['debug'] );
		$this->assertTrue( $data['clickIds'] );
		$this->assertArrayNotHasKey( 'detected', $data );
		$this->assertSame( array(), $data['eidSelectors'] );
		$this->assertSame( 'auto', $data['rules']['pix']['browser'] );
	}

	public function test_detected_tags_reach_admins_only(): void {
		$registry = new Registry();
		$registry->add_destination( $this->fake( 'pix', array( DestinationInterface::TRANSPORT_CLIENT ), false ) );
		$this->configure( array( 'pix' => array( 'enabled' => true ) ) );
		update_option( 'wpch_detected_tags', array( 'meta' => array( '123' ) ) );

		$this->assertArrayNotHasKey( 'detected', $this->printed( $registry ) );

		$GLOBALS['wpch_test_inline_scripts']         = array();
		$GLOBALS['wpch_test_caps']['manage_options'] = true;
		$this->assertSame( array( 'meta' => array( '123' ) ), $this->printed( $registry )['detected'] );
	}

	/**
	 * @return array<string,mixed>
	 */
	private function pixelsFor( string $meta_mode, string $tiktok_mode ): array {
		$registry = new Registry();
		$registry->add_destination( new \WPConversionHub\Destinations\MetaAds() );
		$registry->add_destination( new \WPConversionHub\Destinations\TikTok() );
		$this->configure(
			array(
				'meta'   => array(
					'enabled'      => true,
					'pixel_id'     => '123',
					'access_token' => 'tok',
					'browser'      => $meta_mode,
				),
				'tiktok' => array(
					'enabled'      => true,
					'pixel_code'   => 'C4ABCDEF1234567890',
					'access_token' => 'tok',
					'browser'      => $tiktok_mode,
				),
			)
		);
		$GLOBALS['wpch_test_inline_scripts'] = array();
		return (array) ( $this->printed( $registry )['destinations'] ?? array() );
	}

	public function test_off_mode_keeps_the_relay_pixel_off_the_page(): void {
		$this->assertArrayHasKey( 'meta', $this->pixelsFor( 'auto', 'relay' ) );
		$this->assertArrayNotHasKey( 'meta', $this->pixelsFor( 'off', 'relay' ) );
		$this->assertArrayNotHasKey( 'tiktok', $this->pixelsFor( 'auto', 'off' ) );
	}

	public function test_tiktok_pixel_loads_only_in_relay_mode(): void {
		$this->assertArrayHasKey( 'tiktok', $this->pixelsFor( 'auto', 'relay' ) );
		$this->assertArrayNotHasKey( 'tiktok', $this->pixelsFor( 'auto', 'auto' ) );
		$this->assertArrayNotHasKey( 'tiktok', $this->pixelsFor( 'auto', 'site' ) );
	}

	public function test_server_only_setup_still_prints_data_for_click_ids(): void {
		$registry = new Registry();
		$registry->add_destination( $this->fake( 'srv', array( DestinationInterface::TRANSPORT_SERVER ), true ) );
		$this->configure( array( 'srv' => array( 'enabled' => true ) ) );

		$data = $this->printed( $registry );

		$this->assertNotNull( $data );
		$this->assertTrue( $data['clickIds'] );
	}
}
