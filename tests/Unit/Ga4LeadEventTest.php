<?php

declare( strict_types=1 );

namespace WPConversionHub\Tests\Unit;

use WPConversionHub\Destinations\Ga4;
use WPConversionHub\Event\NormalizedEvent;
use WPConversionHub\Plugin;
use WPConversionHub\Support\Settings;

final class Ga4LeadEventTest extends TestCase {

	private function sentEvent( string $type, array $extra = array() ): array {
		$this->configure(
			array(
				'ga4' => array(
					'enabled'        => true,
					'measurement_id' => 'G-1',
					'api_secret'     => 'secret',
				),
			)
		);
		$GLOBALS['wpch_test_http'] = array();
		$event                     = NormalizedEvent::create( array_merge( array( 'type' => $type, 'source' => 'cf7' ), $extra ) );
		$this->assertTrue( ( new Ga4() )->send_server( $event )->ok() );
		return json_decode( $GLOBALS['wpch_test_http'][0]['args']['body'], true )['events'][0];
	}

	public function testNewInstallSendsFormSubmissionAsGenerateLead(): void {
		Plugin::migrate_ga4_lead_event();
		$this->assertSame( 'generate_lead', $this->sentEvent( 'form_submission' )['name'] );
		$this->assertFalse( get_option( 'wpch_notice_ga4_lead' ) );
	}

	public function testUpgradedSiteKeepsFormSubmissionAndGetsOneNotice(): void {
		$this->configure(
			array(
				'ga4' => array(
					'enabled'        => true,
					'measurement_id' => 'G-1',
				),
			)
		);
		update_option( 'wpch_settings', Settings::all() );
		Plugin::migrate_ga4_lead_event();

		$this->assertSame( 'form_submission', $this->sentEvent( 'form_submission' )['name'] );
		$this->assertSame( 1, get_option( 'wpch_notice_ga4_lead' ) );

		delete_option( 'wpch_notice_ga4_lead' );
		Plugin::migrate_ga4_lead_event();
		$this->assertFalse( get_option( 'wpch_notice_ga4_lead' ), 'the notice is raised once' );
	}

	public function testChoiceStaysFixedAfterFirstRun(): void {
		Plugin::migrate_ga4_lead_event();
		$this->configure( array( 'ga4' => array( 'enabled' => true, 'measurement_id' => 'G-1' ) ) );
		update_option( 'wpch_settings', Settings::all() );
		Plugin::migrate_ga4_lead_event();
		$this->assertSame( 'generate_lead', $this->sentEvent( 'form_submission' )['name'] );
	}

	public function testPurchaseKeepsTheOrderIdAsTransactionId(): void {
		Plugin::migrate_ga4_lead_event();
		$params = $this->sentEvent( 'purchase', array( 'entity_id' => '42', 'event_id' => 'evt-9' ) )['params'];
		$this->assertSame( '42', $params['transaction_id'] );
	}
}
