<?php

declare( strict_types=1 );

namespace WPConversionHub\Tests\Unit;

use WPConversionHub\Admin\SettingsPage;
use WPConversionHub\Destinations\Ga4;
use WPConversionHub\Support\Registry;
use WPConversionHub\Support\Settings;
use WPConversionHub\Tests\Support\Redirected;

final class BrowserModeTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['wpch_test_caps'] = array( 'manage_options' => true );
		$_POST                     = array();
	}

	protected function tearDown(): void {
		$_POST = array();
		parent::tearDown();
	}

	public function test_a_stored_mode_the_destination_does_not_offer_reads_as_auto(): void {
		$this->configure( array( 'ga4' => array( 'browser' => 'relay', 'measurement_id' => 'G-1', 'api_secret' => 's' ) ) );
		$this->assertSame( 'auto', Settings::dest_browser( 'ga4', new Ga4() ), 'GA4 has no relay mode' );

		$this->configure( array( 'ga4' => array( 'browser' => 'site', 'measurement_id' => 'G-1', 'api_secret' => 's' ) ) );
		$this->assertSame( 'site', Settings::dest_browser( 'ga4', new Ga4() ) );
	}

	public function test_saving_an_invalid_mode_keeps_the_existing_one(): void {
		$this->configure( array( 'ga4' => array( 'browser' => 'site', 'measurement_id' => 'G-1', 'api_secret' => 's' ) ) );
		$registry = new Registry();
		$registry->add_destination( new Ga4() );

		$_POST = array(
			'tab'  => 'destinations',
			'dest' => array( 'ga4' => array( 'browser' => 'relay', 'measurement_id' => 'G-1', 'api_secret' => 's' ) ),
		);
		try {
			( new SettingsPage( $registry ) )->save();
			$this->fail( 'save() should redirect' );
		} catch ( Redirected $e ) {
			$this->assertSame( 'site', Settings::dest_config( 'ga4' )['browser'] );
		}
	}
}
