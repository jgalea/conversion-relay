<?php

declare( strict_types=1 );

namespace WPConversionHub\Tests\Unit;

use WPConversionHub\Destinations\DeliveryResult;
use WPConversionHub\Destinations\DestinationInterface;
use WPConversionHub\Event\NormalizedEvent;
use WPConversionHub\Hub\ClientQueue;
use WPConversionHub\Hub\Dispatcher;
use WPConversionHub\Support\Registry;
use WPConversionHub\Support\Settings;

final class PairedRoutingTest extends TestCase {

	private const BOTH = array( DestinationInterface::TRANSPORT_SERVER, DestinationInterface::TRANSPORT_CLIENT );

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

	private function hub( DestinationInterface ...$destinations ): Dispatcher {
		$registry = new Registry();
		foreach ( $destinations as $destination ) {
			$registry->add_destination( $destination );
		}
		return new Dispatcher( $registry );
	}

	/**
	 * @param array<string,string> $modes destination id => browser mode
	 */
	private function enable( array $modes ): void {
		$destinations = array();
		foreach ( $modes as $id => $mode ) {
			$destinations[ $id ] = array(
				'enabled' => true,
				'browser' => $mode,
			);
		}
		$this->configure( $destinations );
	}

	private function lead( array $extra = array() ): NormalizedEvent {
		return NormalizedEvent::create(
			array_merge(
				array(
					'type'      => 'form_submission',
					'source'    => 'cf7',
					'event_id'  => 'abcdef0123456789abcdef01',
					'entity_id' => 'order-7',
				),
				$extra
			)
		);
	}

	/**
	 * @return string[]
	 */
	private function queuedDestinations(): array {
		return array_map( static fn( array $args ): string => (string) $args['destination'], $this->queued() );
	}

	public function test_browser_mode_defaults_to_auto_and_ignores_unknown_values(): void {
		$meta = $this->fake( 'meta', self::BOTH, 'event_id' );
		$this->configure( array( 'meta' => array( 'browser' => 'bogus' ) ) );
		$this->assertSame( 'auto', Settings::dest_browser( 'meta', $meta ) );
		$this->assertSame( 'auto', Settings::dest_browser( 'unset' ) );

		$this->configure( array( 'meta' => array( 'browser' => 'site' ) ) );
		$this->assertSame( 'site', Settings::dest_browser( 'meta', $meta ) );
	}

	public function test_relay_is_offered_only_with_both_transports_and_event_id_dedup(): void {
		$this->assertSame( array( 'auto', 'relay', 'site', 'off' ), Settings::dest_browser_modes( 'a', $this->fake( 'a', self::BOTH, 'event_id' ) ) );
		$this->assertSame( array( 'auto', 'site', 'off' ), Settings::dest_browser_modes( 'b', $this->fake( 'b', self::BOTH, true ) ) );
		$this->assertSame( array( 'auto', 'site', 'off' ), Settings::dest_browser_modes( 'c', $this->fake( 'c', array( DestinationInterface::TRANSPORT_SERVER ), 'event_id' ) ) );
		$this->assertSame( array( 'auto' ), Settings::dest_browser_modes( 'd', $this->fake( 'd', array( DestinationInterface::TRANSPORT_CLIENT ), 'event_id' ) ) );
	}

	public function test_browser_modes_resolve_a_registered_destination_by_id(): void {
		\WPConversionHub\Plugin::instance()->registry()->add_destination( $this->fake( 'paired_registered', self::BOTH, 'event_id' ) );
		$this->assertContains( 'relay', Settings::dest_browser_modes( 'paired_registered' ) );
		$this->assertSame( array( 'auto' ), Settings::dest_browser_modes( 'paired_missing' ) );
	}

	public function test_auto_mode_sends_server_only(): void {
		$this->enable( array( 'pair' => 'auto' ) );
		$this->hub( $this->fake( 'pair', self::BOTH, 'event_id' ) )->dispatch( $this->lead() );

		$this->assertSame( array( 'pair' ), $this->queuedDestinations() );
		$this->assertSame( array(), ClientQueue::flush() );
	}

	public function test_relay_mode_sends_server_and_browser_with_the_same_event_id(): void {
		$this->enable( array( 'pair' => 'relay' ) );
		$this->hub( $this->fake( 'pair', self::BOTH, 'event_id' ) )->dispatch( $this->lead() );

		$this->assertSame( array( 'pair' ), $this->queuedDestinations() );
		$this->assertSame( 'abcdef0123456789abcdef01', $this->queued()[0]['event']['event_id'] );

		$out = ClientQueue::flush();
		$this->assertCount( 1, $out );
		$this->assertSame( array( 'pair' ), $out[0]['destinations'] );
		$this->assertSame( 'abcdef0123456789abcdef01', $out[0]['event']['event_id'] );
		$this->assertSame( 'order-7', $out[0]['event']['entity_id'] );
		$this->assertArrayNotHasKey( 'expose', $out[0] );
	}

	public function test_relay_mode_falls_back_to_auto_where_the_destination_cannot_pair(): void {
		$this->enable( array( 'pair' => 'relay' ) );
		$this->hub( $this->fake( 'pair', self::BOTH, true ) )->dispatch( $this->lead() );

		$this->assertSame( array( 'pair' ), $this->queuedDestinations() );
		$this->assertSame( array(), ClientQueue::flush() );
	}

	public function test_site_mode_sends_server_and_one_expose_entry(): void {
		$this->enable(
			array(
				'pair'  => 'site',
				'other' => 'site',
			)
		);
		$this->hub(
			$this->fake( 'pair', self::BOTH, 'event_id' ),
			$this->fake( 'other', array( DestinationInterface::TRANSPORT_SERVER ), true )
		)->dispatch( $this->lead() );

		$this->assertSame( array( 'pair', 'other' ), $this->queuedDestinations() );

		$out = ClientQueue::flush();
		$this->assertCount( 1, $out );
		$this->assertSame( array(), $out[0]['destinations'] );
		$this->assertTrue( $out[0]['expose'] );
		$this->assertSame( 'abcdef0123456789abcdef01', $out[0]['event']['event_id'] );
	}

	public function test_a_repeat_of_a_recorded_event_queues_no_second_browser_copy(): void {
		$this->enable(
			array(
				'pair' => 'relay',
				'own'  => 'site',
			)
		);
		$hub = $this->hub( $this->fake( 'pair', self::BOTH, 'event_id' ), $this->fake( 'own', self::BOTH, 'event_id' ) );

		$hub->dispatch( $this->lead() );
		$this->assertCount( 1, ClientQueue::flush() );

		$GLOBALS['wpch_test_scheduled'] = array();
		$hub->dispatch( $this->lead() );

		$this->assertSame( array(), $this->queued(), 'the server copy is deduplicated' );
		$this->assertSame( array(), ClientQueue::flush(), 'and so is the browser copy' );
	}

	public function test_off_mode_sends_server_only(): void {
		$this->enable( array( 'pair' => 'off' ) );
		$this->hub( $this->fake( 'pair', self::BOTH, 'event_id' ) )->dispatch( $this->lead() );

		$this->assertSame( array( 'pair' ), $this->queuedDestinations() );
		$this->assertSame( array(), ClientQueue::flush() );
	}

	public function test_client_only_destination_is_unaffected_by_a_mode(): void {
		$this->enable( array( 'pix' => 'off' ) );
		$this->hub( $this->fake( 'pix', array( DestinationInterface::TRANSPORT_CLIENT ), false ) )->dispatch( $this->lead() );

		$this->assertSame( array(), $this->queued() );
		$out = ClientQueue::flush();
		$this->assertSame( array( 'pix' ), $out[0]['destinations'] );
	}

	public function test_server_only_source_channel_keeps_relay_out_of_the_browser(): void {
		$settings                       = array_merge( Settings::defaults(), array( 'sources' => array( 'cf7' => array( 'channel' => 'server_only' ) ) ) );
		$settings['destinations']['pair'] = array(
			'enabled' => true,
			'browser' => 'relay',
		);
		Settings::save( $settings );
		$this->hub( $this->fake( 'pair', self::BOTH, 'event_id' ) )->dispatch( $this->lead() );

		$this->assertSame( array( 'pair' ), $this->queuedDestinations() );
		$this->assertSame( array(), ClientQueue::flush() );
	}

	public function test_client_form_submission_reaches_the_server_only_in_relay_mode_with_opt_in(): void {
		$client = array(
			'source' => 'client',
			'origin' => 'client',
		);

		$this->enable( array( 'pair' => 'relay' ) );
		$this->hub( $this->fake( 'pair', self::BOTH, 'event_id' ) )->dispatch( $this->lead( $client ) );
		$this->assertSame( array(), $this->queued(), 'no server copy without the opt-in filter' );

		wpch_test_filter( 'wpch_accept_client_event_ids', static fn() => true );
		$this->hub( $this->fake( 'pair', self::BOTH, 'event_id' ) )->dispatch( $this->lead( $client ) );
		$this->assertSame( array( 'pair' ), $this->queuedDestinations() );
		$this->assertSame( array(), ClientQueue::flush(), 'the browser already fired its own copy' );

		$GLOBALS['wpch_test_scheduled'] = array();
		$this->enable( array( 'pair' => 'auto' ) );
		$this->hub( $this->fake( 'pair', self::BOTH, 'event_id' ) )->dispatch( $this->lead( $client + array( 'event_id' => 'zzzzzzzzzzzzzzzzzzzzzzzz' ) ) );
		$this->assertSame( array(), $this->queued(), 'opt-in alone is not enough outside relay mode' );
	}

	public function test_remember_click_ids_defaults_on_for_new_installs(): void {
		$GLOBALS['wpch_test_options'] = array();
		$this->resetSettingsCache();

		Settings::migrate_click_ids();

		$this->assertTrue( Settings::remember_click_ids() );
	}

	public function test_remember_click_ids_defaults_off_for_upgraded_sites(): void {
		$GLOBALS['wpch_test_options'] = array(
			'wpch_settings' => array(
				'consent' => array( 'require_consent' => true ),
			),
		);
		$this->resetSettingsCache();

		Settings::migrate_click_ids();
		$this->assertFalse( Settings::remember_click_ids() );

		$all                                  = Settings::all();
		$all['consent']['remember_click_ids'] = true;
		Settings::save( $all );
		Settings::migrate_click_ids();
		$this->assertTrue( Settings::remember_click_ids(), 'the migration runs once' );
	}

	private function resetSettingsCache(): void {
		$ref = new \ReflectionProperty( Settings::class, 'cache' );
		if ( PHP_VERSION_ID < 80100 ) {
			$ref->setAccessible( true );
		}
		$ref->setValue( null, null );
	}
}
