<?php

declare( strict_types=1 );

namespace WPConversionHub;

use WPConversionHub\Admin\SettingsPage;
use WPConversionHub\Hub\Dispatcher;
use WPConversionHub\Hub\Queue;
use WPConversionHub\Storage\EventLog;
use WPConversionHub\Storage\Schema;
use WPConversionHub\Support\Registry;
use WPConversionHub\Support\Settings;

final class Plugin {

	private const SETTINGS_OPTION   = 'wpch_settings';
	private const GA4_NOTICE_OPTION = 'wpch_notice_ga4_lead';

	private static ?Plugin $instance = null;

	private Registry $registry;
	private Dispatcher $dispatcher;

	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->registry   = new Registry();
		$this->dispatcher = new Dispatcher( $this->registry );
	}

	public function boot(): void {
		Schema::maybe_upgrade();
		Settings::migrate_google_ads_events();
		Settings::migrate_click_ids();
		self::migrate_ga4_lead_event();

		$this->register_builtins();

		do_action( 'wpch_register_source', $this->registry );
		do_action( 'wpch_register_destination', $this->registry );

		$this->register_sources();

		add_action( Queue::HOOK, array( $this->dispatcher, 'deliver' ) );

		// Declare support so the WP Consent API treats this plugin as compliant
		// and surfaces it to the site's consent banner.
		if ( defined( 'WPCH_FILE' ) ) {
			add_filter( 'wp_consent_api_registered_' . plugin_basename( WPCH_FILE ), '__return_true' );
		}

		Support\Privacy::hooks();

		( new Frontend( $this->registry, $this->dispatcher ) )->hooks();

		if ( is_admin() ) {
			( new SettingsPage( $this->registry ) )->hooks();
			add_action( 'admin_notices', array( self::class, 'ga4_lead_notice' ) );
			add_action( 'admin_post_wpch_dismiss_ga4_lead', array( self::class, 'dismiss_ga4_lead_notice' ) );
		}

		if ( ! wp_next_scheduled( 'wpch_prune_log' ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'wpch_prune_log' );
		}
		add_action( 'wpch_prune_log', static fn() => EventLog::prune( 30 ) );

		do_action( 'wpch_booted', $this->registry, $this->dispatcher );
	}

	/**
	 * GA4 recommends generate_lead for form submissions. New installs use it. A
	 * site that already sent form_submission keeps that name, so its GA4 reports
	 * and key events carry on, and gets a one-time notice about the change.
	 */
	public static function migrate_ga4_lead_event(): void {
		if ( false !== get_option( Destinations\Ga4::LEAD_EVENT_OPTION ) ) {
			return;
		}

		$upgrading = false !== get_option( self::SETTINGS_OPTION ) && '' !== ( Settings::dest_config( 'ga4' )['measurement_id'] ?? '' );
		update_option( Destinations\Ga4::LEAD_EVENT_OPTION, $upgrading ? 'form_submission' : 'generate_lead', false );
		if ( $upgrading ) {
			update_option( self::GA4_NOTICE_OPTION, 1, false );
		}
	}

	public static function ga4_lead_notice(): void {
		if ( ! current_user_can( 'manage_options' ) || ! get_option( self::GA4_NOTICE_OPTION ) ) {
			return;
		}

		printf(
			'<div class="notice notice-info"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( 'New Conversion Relay installs send form submissions to Google Analytics 4 as generate_lead, the event GA4 recommends for leads. Your site keeps sending them as form_submission, so your existing GA4 reports and key events carry on unchanged.', 'conversion-relay' ),
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wpch_dismiss_ga4_lead' ), 'wpch_dismiss_ga4_lead' ) ),
			esc_html__( 'Dismiss', 'conversion-relay' )
		);
	}

	public static function dismiss_ga4_lead_notice(): void {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'wpch_dismiss_ga4_lead' ) ) {
			wp_die( esc_html__( 'Unauthorized', 'conversion-relay' ), '', array( 'response' => 403 ) );
		}
		delete_option( self::GA4_NOTICE_OPTION );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	private function register_builtins(): void {
		$sources = array(
			Sources\Core::class,
			Sources\Media::class,
			Sources\WooCommerce::class,
			Sources\Edd::class,
			Sources\GravityForms::class,
			Sources\ContactForm7::class,
			Sources\ElementorForms::class,
			Sources\WPForms::class,
			Sources\FluentForms::class,
			Sources\NinjaForms::class,
			Sources\GiveWP::class,
			Sources\LifterLMS::class,
			Sources\LearnDash::class,
			Sources\WPSimplePay::class,
			Sources\MemberPress::class,
			Sources\Formidable::class,
			Sources\AffiliateWP::class,
			Sources\TutorLMS::class,
			Sources\RestrictContentPro::class,
			Sources\WSForm::class,
			Sources\FluentCRM::class,
			Sources\SolidAffiliate::class,
			Sources\Charitable::class,
			Sources\EverestForms::class,
			Sources\SliceWP::class,
			Sources\LatePoint::class,
			Sources\FluentBooking::class,
			Sources\PaidMembershipsPro::class,
			Sources\FunnelKitAutomations::class,
			Sources\UltimateMember::class,
			Sources\SimpleMembership::class,
			Sources\FluentAffiliate::class,
			Sources\Groundhogg::class,
			Sources\DownloadMonitor::class,
			Sources\Divi::class,
			Sources\Bricks::class,
			Sources\BeaverBuilder::class,
			Sources\Kadence::class,
			Sources\Oxygen::class,
			Sources\Breakdance::class,
			Sources\Forminator::class,
			Sources\JetFormBuilder::class,
			Sources\WeForms::class,
			Sources\KaliForms::class,
			Sources\HappyForms::class,
			Sources\SureForms::class,
			Sources\MailPoet::class,
			Sources\MC4WP::class,
			Sources\TheNewsletterPlugin::class,
			Sources\Mailster::class,
		);
		foreach ( $sources as $class ) {
			if ( class_exists( $class ) ) {
				$this->registry->add_source( new $class() );
			}
		}

		$destinations = array(
			Destinations\Ga4::class,
			Destinations\Plausible::class,
			Destinations\Fathom::class,
			Destinations\Umami::class,
			Destinations\PostHog::class,
			Destinations\MetaAds::class,
			Destinations\GoogleAds::class,
			Destinations\Vireo::class,
			Destinations\Matomo::class,
			Destinations\Webhook::class,
			Destinations\TikTok::class,
			Destinations\Pinterest::class,
			Destinations\LinkedInAds::class,
			Destinations\RedditAds::class,
			Destinations\Clarity::class,
			Destinations\GoogleTagManager::class,
			Destinations\Hotjar::class,
			Destinations\SimpleAnalytics::class,
			Destinations\Pirsch::class,
			Destinations\Swetrix::class,
			Destinations\GoSquared::class,
			Destinations\Usermaven::class,
			Destinations\Rybbit::class,
			Destinations\Beam::class,
			Destinations\TinyAnalytics::class,
			Destinations\UserBird::class,
			Destinations\WideAngle::class,
			Destinations\KokoAnalytics::class,
			Destinations\MicrosoftAds::class,
			Destinations\XAds::class,
		);
		foreach ( $destinations as $class ) {
			if ( class_exists( $class ) ) {
				$this->registry->add_destination( new $class() );
			}
		}
	}

	private function register_sources(): void {
		foreach ( $this->registry->sources() as $source ) {
			if ( Settings::source_enabled( $source->id() ) && $source->is_available() ) {
				$source->register( $this->dispatcher );
			}
		}
	}

	public function registry(): Registry {
		return $this->registry;
	}

	public function dispatcher(): Dispatcher {
		return $this->dispatcher;
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( 'wpch_prune_log' );
	}
}
