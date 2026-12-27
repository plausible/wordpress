<?php
/**
 * Plausible Analytics | Uninstall script.
 *
 * @since      1.3.0
 * @package    WordPress
 * @subpackage Plausible Analytics
 */

namespace Plausible\Analytics\WP;

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * This class is run upon uninstall and cleans up any data in the database and leftover files added by this plugin.
 *
 * @package Plausible\Analytics\WP
 *
 * @codeCoverageIgnore
 */
class Uninstall {
	/**
	 * Trigger logic.
	 *
	 * @return void
	 */
	public function run() {
		if ( is_multisite() ) {
			foreach ( get_sites( [ 'fields' => 'ids', 'number' => 0 ] ) as $site_id ) {
				switch_to_blog( $site_id );

				$this->delete_cache_dir();
				$this->delete_transients();
				$this->delete_options();

				restore_current_blog();
			}
		} else {
			$this->delete_cache_dir();
			$this->delete_transients();
			$this->delete_options();
		}

		$this->delete_proxy_speed_module();
	}

	/**
	 * Delete the proxy's cached JS files and their directory in the uploads directory.
	 *
	 * @return void
	 */
	private function delete_cache_dir() {
		$resources = get_option( 'plausible_analytics_proxy_resources' );
		$folder    = '';

		if ( is_array( $resources ) ) {
			$folder = $resources['cache_folder'] ?? basename( untrailingslashit( $resources['cache_dir'] ?? '' ) );
		}

		if ( ! is_string( $folder ) || ! preg_match( '/^[A-Za-z0-9_-]+$/', $folder ) ) {
			return;
		}

		$cache_dir = trailingslashit( wp_get_upload_dir()['basedir'] ) . $folder;

		foreach ( glob( $cache_dir . '/*.js' ) ?: [] as $file ) {
			wp_delete_file( $file );
		}

		$entries = is_dir( $cache_dir ) ? scandir( $cache_dir ) : false;

		if ( is_array( $entries ) && count( $entries ) === 2 ) {
			rmdir( $cache_dir );
		}
	}

	/**
	 * Delete options.
	 *
	 * @return void
	 */
	private function delete_options() {
		delete_option( 'plausible_analytics_settings' );
		delete_option( 'plausible_analytics_version' );
		delete_option( 'plausible_analytics_proxy_resources' );
		delete_option( 'plausible_analytics_created_mu_plugins_dir' );
		delete_option( 'plausible_analytics_proxy_speed_module_installed' );
		delete_option( 'plausible_analytics_proxy_speed_module_pending' );
		delete_option( 'plausible_analytics_tracker_id' );
		delete_option( 'plausible_analytics_data_domains' );
		delete_option( 'plausible_analytics_api_token_caps' );
		delete_option( 'plausible_analytics_wizard_done' );
		delete_option( 'plausible_analytics_multilang_notice_dismissed' );
		delete_option( 'plausible_analytics_enhanced_measurements_goal_ids' );
	}

	/**
	 * Delete transients.
	 *
	 * @return void
	 */
	private function delete_transients() {
		delete_transient( 'plausible_analytics_notice_dismissed' );
		delete_transient( 'plausible_analytics_notice' );
		delete_transient( 'plausible_analytics_valid_token' );
		delete_transient( 'plausible_analytics_js_download_attempt' );

		// The dashboard widget's keys contain a hash of the shared link, and the link may have been replaced since.
		global $wpdb;

		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( '_transient_plausible_analytics_dashboard_widget_' ) . '%'
			)
		);

		foreach ( $names as $name ) {
			delete_transient( substr( $name, strlen( '_transient_' ) ) );
		}

		// A persistent object cache has no rows to find, so also delete the keys of the links in the settings.
		foreach ( (array) ( get_option( 'plausible_analytics_settings' )['shared_link'] ?? [] ) as $shared_link ) {
			foreach ( [ '7d', '30d', '91d' ] as $period ) {
				delete_transient( 'plausible_analytics_dashboard_widget_' . $period . '_' . md5( (string) $shared_link ) );
			}
		}
	}

	/**
	 * Deletes the Proxy Speed Module from the mu-plugins directory.
	 *
	 * @return void
	 */
	private function delete_proxy_speed_module() {
		$file_path = WP_CONTENT_DIR . '/mu-plugins/plausible-proxy-speed-module.php';

		if ( file_exists( $file_path ) ) {
			wp_delete_file( $file_path );
		}
	}
}
