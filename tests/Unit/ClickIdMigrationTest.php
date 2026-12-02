<?php

declare( strict_types=1 );

namespace WPConversionHub\Tests\Unit;

use WPConversionHub\Support\Settings;

final class ClickIdMigrationTest extends TestCase {

	private const STORED_032 = array(
		'consent' => array(
			'require_consent' => true,
			'ads_default'     => 'denied',
		),
	);

	public function test_an_upgrade_reads_the_stored_settings_not_this_requests_copy(): void {
		// The request already holds settings with the key, as after a save earlier on.
		$GLOBALS['wpch_test_options']['wpch_settings'] = self::STORED_032;

		Settings::migrate_click_ids();

		$this->assertFalse( Settings::remember_click_ids() );
		$this->assertFalse( get_option( 'wpch_settings' )['consent']['remember_click_ids'] );
	}

	public function test_the_migration_runs_again_when_its_save_failed(): void {
		$GLOBALS['wpch_test_options']['wpch_settings']           = self::STORED_032;
		$GLOBALS['wpch_test_option_write_fails']['wpch_settings'] = true;

		Settings::migrate_click_ids();
		$this->assertFalse( get_option( 'wpch_click_ids_migrated' ), 'not marked done' );

		$GLOBALS['wpch_test_option_write_fails'] = array();
		Settings::migrate_click_ids();
		$this->assertFalse( get_option( 'wpch_settings' )['consent']['remember_click_ids'] );
		$this->assertSame( 1, get_option( 'wpch_click_ids_migrated' ) );
	}
}
