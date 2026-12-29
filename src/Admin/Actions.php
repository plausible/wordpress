<?php
/**
 * Plausible Analytics | Admin Actions.
 *
 * @since      1.0.0
 * @package    WordPress
 * @subpackage Plausible Analytics
 */

namespace Plausible\Analytics\WP\Admin;

use Plausible\Analytics\WP\Cron;
use Plausible\Analytics\WP\Helpers;

class Actions {
	/**
	 * Set on activation, so the Getting Started guide opens once afterwards.
	 */
	const REDIRECT_TRANSIENT = 'plausible_analytics_redirect_to_wizard';

	/**
	 * Constructor.
	 *
	 * @since  1.0.0
	 * @access public
	 * @return void
	 */
	public function __construct() {
		add_action( 'admin_enqueue_scripts', [ $this, 'register_assets' ] );
		add_action( 'admin_init', [ $this, 'maybe_sync_self_hosted_domain' ], 9 );
		add_action( 'admin_init', [ $this, 'maybe_redirect_to_wizard' ] );
		add_action( 'admin_notices', [ $this, 'show_unconfigured_multilang_domains_notice' ] );
		add_action( 'admin_notices', [ $this, 'show_wizard_notice' ] );
		add_action( 'admin_notices', [ $this, 'show_domain_mismatch_notice' ] );
		add_action( 'update_option_plausible_analytics_settings', [ $this, 'maybe_refresh_data_domains' ], 10, 2 );
	}

	/**
	 * Store the PLAUSIBLE_SELF_HOSTED_DOMAIN constant as the Domain name setting for Plausible CE, when they differ.
	 *
	 * @return void
	 */
	public function maybe_sync_self_hosted_domain() {
		$this->sync_self_hosted_domain( Helpers::get_self_hosted_domain_constant() );
	}

	/**
	 * Store $domain as the Domain name setting for Plausible CE, when it differs.
	 *
	 * @param string $domain
	 *
	 * @return void
	 */
	public function sync_self_hosted_domain( $domain ) {
		if ( ! $domain || $domain === Helpers::get_settings()['self_hosted_domain'] ) {
			return;
		}

		Helpers::update_setting( 'self_hosted_domain', $domain );

		// The cached Tracker ID belongs to the previous instance.
		delete_option( 'plausible_analytics_tracker_id' );
	}

	/**
	 * Redirect to the Configuration Wizard once, right after activation.
	 *
	 * @return void
	 */
	public function maybe_redirect_to_wizard() {
		// Make sure it only runs when requested by (an admin in) a browser.
		if ( wp_doing_ajax() || wp_doing_cron() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( ! get_transient( self::REDIRECT_TRANSIENT ) ) {
			return;
		}

		delete_transient( self::REDIRECT_TRANSIENT );

		// Don't interrupt bulk activations or redirect to the Settings page if we're already on it.
		if ( isset( $_GET['activate-multi'] ) || ( isset( $_GET['page'] ) && $_GET['page'] === 'plausible_analytics' ) ) {
			return;
		}

		if ( self::is_wizard_done() ) {
			return;
		}

		wp_safe_redirect( admin_url( 'options-general.php?page=plausible_analytics#welcome_slide' ) );

		exit;
	}

	/**
	 * Whether the Configuration Wizard was finished or skipped.
	 *
	 * @return bool
	 */
	public static function is_wizard_done() {
		// Self-hosters never see the wizard.
		return get_option( 'plausible_analytics_wizard_done', false ) || ! empty( Helpers::get_settings()['self_hosted_domain'] );
	}

	/**
	 * Links to the Configuration Wizard on other admin pages until it's finished or skipped.
	 *
	 * @return void
	 */
	public function show_wizard_notice() {
		if ( ! current_user_can( 'manage_options' ) || self::is_wizard_done() ) {
			return;
		}

		if ( isset( $_GET['page'] ) && $_GET['page'] === 'plausible_analytics' ) {
			return;
		}

		$wizard_url = admin_url( 'options-general.php?page=plausible_analytics#welcome_slide' );

		Messages::render_notice(
			sprintf(
			/* translators: %s: URL to the Getting Started guide. */
				__( 'Plausible Analytics isn\'t set up yet. <a href="%s">Finish setting up Plausible Analytics</a>.', 'plausible-analytics' ),
				esc_url( $wizard_url )
			)
		);
	}

	/**
	 * Register Assets.
	 *
	 * @since  v1.0.0
	 * @since  v2.6.0 Notice.js is loaded on all Admin-pages. All other assets are only loaded on Plausible Analytics related pages.
	 *
	 * @return void
	 */
	public function register_assets( $current_page ) {
		wp_enqueue_script(
			'plausible-admin-notice',
			PLAUSIBLE_ANALYTICS_PLUGIN_URL . 'assets/dist/js/plausible-admin-notice.js',
			[],
			filemtime( PLAUSIBLE_ANALYTICS_PLUGIN_DIR . 'assets/dist/js/plausible-admin-notice.js' ),
			[ 'in_footer' => true ]
		);

		wp_localize_script(
			'plausible-admin-notice',
			'plausible_analytics_notice',
			[
				'nonce' => wp_create_nonce( 'plausible_analytics_dismiss_multilang_notice' ),
			]
		);

		if ( $current_page !== 'settings_page_plausible_analytics' && $current_page !== 'dashboard_page_plausible_analytics_statistics' ) {
			return;
		}

		wp_enqueue_style(
			'plausible-admin',
			PLAUSIBLE_ANALYTICS_PLUGIN_URL . 'assets/dist/css/plausible-admin.css',
			'',
			filemtime( PLAUSIBLE_ANALYTICS_PLUGIN_DIR . 'assets/dist/css/plausible-admin.css' ),
		);

		wp_register_script(
			'plausible-admin',
			PLAUSIBLE_ANALYTICS_PLUGIN_URL . 'assets/dist/js/plausible-admin.js',
			'',
			filemtime( PLAUSIBLE_ANALYTICS_PLUGIN_DIR . 'assets/dist/js/plausible-admin.js' ),
			[ 'in_footer' => true ]
		);

		wp_localize_script(
			'plausible-admin',
			'plausible_analytics_i18n',
			[
				'connected' => __( 'Connected', 'plausible-analytics' ),
				'connect'   => __( 'Connect', 'plausible-analytics' ),
			]
		);

		wp_enqueue_script( 'plausible-admin' );

		wp_add_inline_script( 'plausible-admin', 'var plausible_analytics_hosted_domain = "' . Helpers::get_hosted_domain_url() . '";' );
	}

	/**
	 * Show a notice when multilang domain-per-language mode is active.
	 *
	 * @return void
	 */
	public function show_unconfigured_multilang_domains_notice() {
		if ( ! Helpers::is_language_per_domain_mode() ) {
			return;
		}

		$multilang_plugin = Helpers::get_multilang_plugin_name();

		if ( empty( $multilang_plugin ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( get_option( 'plausible_analytics_multilang_notice_dismissed' ) ) {
			return;
		}

		$settings_url = admin_url( 'options-general.php?page=plausible_analytics' );

		Messages::render_notice(
			sprintf(
			/* translators: 1: Multilang plugin name (e.g. WPML), 2: URL to settings page. */
				__( 'Plausible Analytics now supports %1$s! Connect each domain in %1$s to its own Plausible Analytics dashboard on the <a href="%2$s">settings screen</a>.', 'plausible-analytics' ),
				esc_html( $multilang_plugin ),
				esc_url( $settings_url )
			),
			'info',
			'is-dismissible plausible-analytics-multilang-notice'
		);
	}

	/**
	 * Shows a notice when the Domain Name setting doesn't match the domain of the site the API token belongs to, e.g.
	 * after the site was renamed in Plausible.
	 *
	 * @return void
	 */
	public function show_domain_mismatch_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$data_domains = Cron::get_data_domains();

		if ( empty( $data_domains ) ) {
			return;
		}

		$domain_names = Helpers::get_settings()['domain_name'];

		foreach ( $data_domains as $key => $data_domain ) {
			$domain_name = $domain_names[ $key ] ?? '';

			if ( empty( $domain_name ) || Helpers::normalize_domain( $domain_name ) === Helpers::normalize_domain( $data_domain ) ) {
				continue;
			}

			// One notice covers all language domains, since its text doesn't name them.
			Messages::render_notice(
				sprintf(
				/* translators: %s: URL to the settings page. */
					__( 'Your Plausible Analytics API token is for a different site than your Domain Name. Please update the <a href="%1$s">Domain Name</a> or the <a href="%1$s">API token</a> so they match.', 'plausible-analytics' ),
					esc_url( admin_url( 'options-general.php?page=plausible_analytics' ) )
				),
				'warning'
			);

			return;
		}
	}

	/**
	 * Has the cron fetch the Plausible domains again when an API token changes.
	 *
	 * @param mixed $old_settings
	 * @param mixed $settings
	 *
	 * @return void
	 */
	public function maybe_refresh_data_domains( $old_settings, $settings ) {
		if ( ( ( (array) $old_settings )['api_token'] ?? '' ) === ( ( (array) $settings )['api_token'] ?? '' ) ) {
			return;
		}

		// WordPress skips this if the cron is already due within 10 minutes.
		wp_schedule_single_event( time(), Cron::TASK_NAME );
	}
}
