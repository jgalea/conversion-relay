<?php

declare( strict_types=1 );

namespace WPConversionHub\Tests\Unit;

use WPConversionHub\Admin\SettingsPage;
use WPConversionHub\Support\Registry;
use WPConversionHub\Support\Settings;
use WPConversionHub\Tests\Support\Redirected;

final class SettingsSaveTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['wpch_test_caps'] = array( 'manage_options' => true );
		$_POST                     = array();
	}

	protected function tearDown(): void {
		$_POST = array();
		parent::tearDown();
	}

	/**
	 * @param array<string,mixed> $post
	 */
	private function save( array $post ): void {
		$_POST = $post;
		try {
			( new SettingsPage( new Registry() ) )->save();
			$this->fail( 'save() should redirect' );
		} catch ( Redirected $e ) {
			$this->assertStringContainsString( 'updated=1', $e->getMessage() );
		}
	}

	public function test_consent_tab_saves_remember_click_ids(): void {
		$this->save(
			array(
				'tab'     => 'consent',
				'consent' => array(
					'require_consent'    => '1',
					'remember_click_ids' => '1',
				),
			)
		);
		$this->assertTrue( Settings::remember_click_ids() );

		$this->save(
			array(
				'tab'     => 'consent',
				'consent' => array( 'require_consent' => '1' ),
			)
		);
		$this->assertFalse( Settings::remember_click_ids() );
	}

	public function test_other_tabs_keep_remember_click_ids(): void {
		$consent                       = Settings::defaults()['consent'];
		$consent['remember_click_ids'] = false;
		$this->configure( array(), array( 'consent' => $consent ) );

		$this->save( array( 'tab' => 'sources' ) );

		$this->assertFalse( Settings::remember_click_ids() );
	}
}
