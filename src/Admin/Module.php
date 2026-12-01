<?php
/**
 * Plausible Analytics | Module.
 *
 * @since      1.3.0
 * @package    WordPress
 * @subpackage Plausible Analytics
 */

namespace Plausible\Analytics\WP\Admin;

use Exception;
use Plausible\Analytics\WP\Helpers;
use Plausible\Analytics\WP\Proxy;

class Module {
	/**
	 * Build properties.
	 *
	 * @return void
	 */
	public function __construct() {
		$this->init();
	}

	/**
	 * Filters & Actions.
	 *
	 * @return void
	 */
	private function init() {
		add_action( 'admin_init', [ $this, 'maybe_update_module' ] );
		add_action( 'update_option_plausible_analytics_settings', [ $this, 'maybe_install_module' ], 9, 2 );
		add_filter( 'pre_update_option_plausible_analytics_settings', [ $this, 'maybe_enable_proxy' ], 10, 2 );
	}

	/**
	 * Decide whether we should install the module, or not.
	 *
	 * @param array $settings Current settings, already written to the DB.
	 *
	 * @return void
	 * @since 1.3.0
	 *
	 */
	public function maybe_install_module( $old_settings, $settings ) {
		$settings_proxy = ( is_array( $settings ) && isset( $settings['proxy_enabled'] ) ) ? $settings['proxy_enabled'] : '';
		$old_proxy      = ( is_array( $old_settings ) && isset( $old_settings['proxy_enabled'] ) ) ? $old_settings['proxy_enabled'] : '';

		if ( $settings_proxy === 'on' && $old_proxy !== 'on' ) {
			$this->install();
		} elseif ( $settings_proxy === '' && $old_proxy === 'on' ) {
			$this->uninstall();
		}
	}

	/**
	 * Reinstalls the Speed Module when the installed copy is older than the bundled one.
	 *
	 * @return void
	 */
	public function maybe_update_module() {
		if ( wp_doing_ajax() || ! current_user_can( 'install_plugins' ) ) {
			return;
		}

		$settings = Helpers::get_settings();

		if ( empty( $settings['proxy_enabled'] ) ) {
			return;
		}

		$installed_file = WPMU_PLUGIN_DIR . '/plausible-proxy-speed-module.php';

		if ( ! file_exists( $installed_file ) ) {
			// Retries an update whose replacement failed after the old module was already removed.
			if ( get_option( 'plausible_analytics_proxy_speed_module_pending' ) ) {
				$this->install();
			}

			return;
		}

		$installed_version = get_file_data( $installed_file, [ 'Version' => 'Version' ] )['Version'];
		$bundled_version   = get_file_data( PLAUSIBLE_ANALYTICS_PLUGIN_DIR . 'mu-plugin/plausible-proxy-speed-module.php', [ 'Version' => 'Version' ] )['Version'];

		if ( version_compare( $installed_version, $bundled_version, '<' ) ) {
			$this->install();
		}
	}

	/**
	 * Takes care of installing the M(ust)U(se) plugin when the Proxy is enabled.
	 *
	 * @return void.
	 * @since 1.3.0
	 */
	public function install() {
		if ( ! current_user_can( 'install_plugins' ) ) {
			return; // @codeCoverageIgnore
		}

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once( ABSPATH . 'wp-admin/includes/file.php' ); // @codeCoverageIgnore
		}

		if ( ! WP_Filesystem() ) {
			$this->show_module_not_installed_error(); // @codeCoverageIgnore

			return; // @codeCoverageIgnore
		}

		if ( ! is_dir( WPMU_PLUGIN_DIR ) ) {
			wp_mkdir_p( WPMU_PLUGIN_DIR );
			add_option( 'plausible_analytics_created_mu_plugins_dir', true );
		}

		if ( ! is_dir( WPMU_PLUGIN_DIR ) ) {
			$this->show_module_not_installed_error(); // @codeCoverageIgnore

			return; // @codeCoverageIgnore
		}

		global $wp_filesystem;

		$source = PLAUSIBLE_ANALYTICS_PLUGIN_DIR . 'mu-plugin/plausible-proxy-speed-module.php';
		$target = WPMU_PLUGIN_DIR . '/plausible-proxy-speed-module.php';
		$temp   = $target . '.' . wp_generate_password( 12, false ) . '.tmp';

		// Copies to a unique file name WordPress doesn't load and only replaces the module once the copy is complete.
		if ( ! $wp_filesystem->copy( $source, $temp, true ) || (int) $wp_filesystem->size( $temp ) !== filesize( $source ) ) {
			$wp_filesystem->delete( $temp ); // @codeCoverageIgnore
			$this->show_module_not_installed_error(); // @codeCoverageIgnore

			return; // @codeCoverageIgnore
		}

		// Some transports delete the old module before renaming, so this stays set until the replacement succeeds.
		update_option( 'plausible_analytics_proxy_speed_module_pending', true, false );

		if ( ! $this->replace_file( $temp, $target ) ) {
			$wp_filesystem->delete( $temp ); // @codeCoverageIgnore
			$this->show_module_not_installed_error(); // @codeCoverageIgnore

			return; // @codeCoverageIgnore
		}

		// Makes PHP load the new module, also when OPcache doesn't check file timestamps.
		wp_opcache_invalidate( $target, true );
		delete_option( 'plausible_analytics_proxy_speed_module_pending' );
		add_option( 'plausible_analytics_proxy_speed_module_installed', true );
	}

	/**
	 * Moves $temp over $target by renaming it, so $target is never a partially written file.
	 *
	 * @param string $temp
	 * @param string $target
	 *
	 * @return bool
	 */
	private function replace_file( $temp, $target ) {
		global $wp_filesystem;

		// The direct transport's move() falls back to copying, so rename() is used instead.
		if ( $wp_filesystem->method === 'direct' ) {
			return @rename( $temp, $target );
		}

		return $wp_filesystem->move( $temp, $target, true ); // @codeCoverageIgnore
	}

	/**
	 * @return void
	 *
	 * @codeCoverageIgnore
	 * @since 1.3.0
	 */
	private function show_module_not_installed_error() {
		$message = sprintf(
			wp_kses(
				// translators: %s: URL to manual proxy speed module installation instructions.
				__(
					'The proxy is enabled, but the proxy\'s speed module failed to install. Try <a href="%s" target="_blank">installing it manually</a>.',
					'plausible-analytics'
				),
				'post'
			),
			'https://plausible.io/docs/troubleshoot-integration#proxy-script-is-slow'
		);

		Messages::set_error( $message );
	}

	/**
	 * Uninstall the Speed Module, generates JS files and all related settings when the proxy is disabled.
	 *
	 * @return void.
	 * @throws Exception
	 * @since 1.3.0
	 */
	public function uninstall() {
		if ( ! current_user_can( 'install_plugins' ) ) {
			return; // @codeCoverageIgnore
		}

		/**
		 * Clean up MU plugin.
		 */
		$file_path = WP_CONTENT_DIR . '/mu-plugins/plausible-proxy-speed-module.php';

		if ( file_exists( $file_path ) ) {
			wp_delete_file( $file_path );
		}

		if ( get_option( 'plausible_analytics_created_mu_plugins_dir' ) && $this->dir_is_empty( WPMU_PLUGIN_DIR ) ) {
			rmdir( WPMU_PLUGIN_DIR );
		}

		/**
		 * Clean up generated JS files in /uploads dir.
		 */
		$cache_dir = Helpers::get_proxy_resource( 'cache_dir' );
		$js_file   = $this->get_filename();

		if ( Helpers::is_valid_filename( $js_file ) && file_exists( $cache_dir . $js_file . '.js' ) ) {
			wp_delete_file( $cache_dir . $js_file . '.js' ); // @codeCoverageIgnore
		}

		if ( $this->dir_is_empty( $cache_dir ) ) {
			rmdir( $cache_dir );
		}

		/**
		 * Clean up related DB entries.
		 */
		delete_option( 'plausible_analytics_created_mu_plugins_dir' );
		delete_option( 'plausible_analytics_proxy_speed_module_installed' );
		delete_option( 'plausible_analytics_proxy_speed_module_pending' );
		delete_option( 'plausible_analytics_proxy_resources' );
	}

	/**
	 * Check if a directory is empty.
	 * This works because a new FilesystemIterator will initially point to the first file in the folder -
	 * if there are no files in the folder, valid() will return false.
	 *
	 * @see   https://www.php.net/manual/en/directoryiterator.valid.php
	 * @since 1.3.0
	 *
	 * @param mixed $dir
	 *
	 * @return bool
	 *
	 * @codeCoverageIgnore Because we don't want to test the filesystem.
	 */
	protected function dir_is_empty( $dir ) {
		$iterator = new \FilesystemIterator( $dir );

		return ! $iterator->valid();
	}

	/**
	 * @throws Exception
	 *
	 * @codeCoverageIgnore because Helpers are tested elsewhere.
	 */
	protected function get_filename() {
		return Helpers::get_filename();
	}

	/**
	 * Test the proxy before enabling the option.
	 *
	 * @param mixed $settings
	 *
	 * @return mixed
	 * @throws Exception
	 * @since 1.3.0
	 *
	 */
	public function maybe_enable_proxy( $settings, $old_settings ) {
		/**
		 * No need to run this on each update run, or when the proxy is disabled.
		 */
		$new_proxy_setting = ( is_array( $settings ) && isset( $settings['proxy_enabled'] ) ) ? $settings['proxy_enabled'] : '';
		$old_proxy_setting = ( is_array( $old_settings ) && isset( $old_settings['proxy_enabled'] ) ) ? $old_settings['proxy_enabled'] : '';

		if ( empty( $new_proxy_setting ) || ( $new_proxy_setting === 'on' && $old_proxy_setting === 'on' ) ) {
			return $settings;
		}

		$is_ssl = $this->is_ssl();

		if ( ! $is_ssl ) {
			Messages::set_notice(
				sprintf(
					// translators: %s: URL to list of potential proxy solutions.
					__(
						'Please check that your proxy is functioning correctly. If you encounter any issues with tracking, <a href="%s" target="_blank">click here</a> for a list of potential solutions',
						'plausible-analytics'
					),
					'https://plausible.io/docs/troubleshoot-integration#proxy-not-recording-stats-after-setup'
				)
			);
		}

		$test_succeeded = $this->test_proxy( Helpers::proxy_enabled( $settings ) && wp_doing_ajax() );

		if ( ! $test_succeeded ) {
			// @codeCoverageIgnoreStart
			Messages::set_error(
				sprintf(
					wp_kses(
						// translators: 1: Proxy endpoint URL, 2: URL to Plausible support.
						__(
							'Plausible\'s proxy couldn\'t be enabled, because the WordPress API is inaccessible. This might be due to a conflicting setting in a (security) plugin or server firewall. Make sure you whitelist requests to the Proxy\'s endpoint: <code>%1$s</code>. <a href="%2$s" target="_blank">Contact support</a> if you need help locating the issue.',
							'plausible-analytics'
						),
						'post'
					),
					Helpers::get_rest_endpoint( false ),
					'https://plausible.io/contact'
				)
			);

			// Disable the proxy.
			return $old_settings;
			// @codeCoverageIgnoreEnd
		}

		return $settings;
	}

	/**
	 * is_ssl() only checks the current scheme that is used, which fails in a Nginx Reverse Proxy configuration (where the scheme is HTTP behind the
	 * proxy), this function is a custom wrapper which also checks the WordPress configuration for the presence of "https" in the configured Home
	 * URL.
	 *
	 * @return bool
	 */
	private function is_ssl() {
		return strpos( get_home_url(), 'https' ) !== false || is_ssl();
	}

	/**
	 * Runs a quick internal call to the WordPress API to make sure it's accessible.
	 *
	 * @return bool
	 * @throws Exception
	 * @since 1.3.0
	 */
	private function test_proxy( $run = true ) {
		// Always succeed if this is a CI environment.
		if ( defined( 'PLAUSIBLE_CI' ) ) {
			return true;
		}

		// Should we run the test?
		if ( ! apply_filters( 'plausible_analytics_module_run_test_proxy', $run ) ) {
			return false; // @codeCoverageIgnore
		}

		$proxy  = new Proxy( false );
		$result = $proxy->do_request( 'pageview', 'plausible.test', 'https://plausible.test/test' );

		return wp_remote_retrieve_response_code( $result ) === 202;
	}
}
