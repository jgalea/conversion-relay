<?php

declare( strict_types=1 );

namespace WPConversionHub\Tests\Unit;

use WPConversionHub\Destinations\Ga4;
use WPConversionHub\Event\NormalizedEvent;
use WPConversionHub\Frontend;
use WPConversionHub\Plugin;
use WPConversionHub\Support\Registry;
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

	/**
	 * @return array<string,mixed>
	 */
	private function browserData(): array {
		$registry = new Registry();
		$registry->add_destination( new Ga4() );
		$this->configure( array( 'ga4' => array( 'enabled' => true, 'measurement_id' => 'G-1' ) ) );
		$GLOBALS['wpch_test_inline_scripts'] = array();
		( new Frontend( $registry, $this->dispatcher ) )->print_data();
		return json_decode( rtrim( substr( $GLOBALS['wpch_test_inline_scripts'][0], strlen( 'window.wpchData = ' ) ), "; \t\n\r" ), true );
	}

	public function testBrowserGetsTheSameLeadNameAsTheServer(): void {
		update_option( Ga4::LEAD_EVENT_OPTION, 'form_submission' );
		$this->assertSame( 'form_submission', $this->browserData()['ga4LeadEvent'] );

		update_option( Ga4::LEAD_EVENT_OPTION, 'generate_lead' );
		$this->assertSame( 'generate_lead', $this->browserData()['ga4LeadEvent'] );
	}
}
