<?php
/**
 * Plugin Name: Plausible Analytics - Proxy Speed Module
 * Description: Speeds up Plausible Analytics' proxy for avoiding ad blockers.
 * Plugin URI: https://plausible.io
 * Author: Plausible HQ
 * Version: 1.0.3
 * Author URI: https://plausible.io
 *
 * Text Domain: plausible-analytics
 */

class PlausibleProxySpeed {
	/**
	 * Is the current request a request to our proxy?
	 *
	 * @var bool
	 */
	private $is_proxy_request;

	/**
	 * Current request URI.
	 *
	 * @var string
	 */
	private $request_uri;

	/**
	 * Build properties.
	 *
	 * @return void
	 */
	public function __construct() {
		$this->request_uri      = $this->get_request_uri();
		$this->is_proxy_request = $this->is_proxy_request();

		$this->init();
	}

	/**
	 * Helper method to retrieve Request URI.
	 *
	 * @return string
	 */
	private function get_request_uri() {
		return $_SERVER['REQUEST_URI'] ?? '';
	}

	/**
	 * Check if the current request is a proxy request.
	 *
	 * The request must be handled by index.php. WordPress serves the route in a rest_route request parameter when
	 * present (e.g. with plain permalinks), so that route must start with the namespace. Otherwise, pretty permalinks must
	 * be enabled and the path must be the REST prefix followed by the namespace (e.g. /wp-json/<namespace>[/...]). This runs before $wp_rewrite exists, so
	 * rest_url() can't be used.
	 *
	 * @return bool
	 */
	private function is_proxy_request() {
		$namespace = trim( get_option( 'plausible_analytics_proxy_resources' )['namespace'] ?? '', '/' );

		// Admin screens (e.g. /wp-admin/index.php) are never proxy requests.
		if ( ! $namespace || is_admin() ) {
			return false;
		}

		// WordPress only serves REST requests through index.php, while e.g. /wp-json/../wp-login.php can run another script.
		if ( basename( $_SERVER['SCRIPT_NAME'] ?? '' ) !== 'index.php' ) {
			return false;
		}

		if ( isset( $_POST['rest_route'] ) || isset( $_GET['rest_route'] ) ) {
			$route = $_POST['rest_route'] ?? $_GET['rest_route'];

			return is_string( $route ) && $this->starts_with_namespace( $route, '/' . $namespace );
		}

		// Without pretty permalinks WordPress doesn't route REST paths, so index.php would serve a regular page instead.
		if ( ! get_option( 'permalink_structure' ) ) {
			return false;
		}

		$path = wp_parse_url( $this->request_uri, PHP_URL_PATH );

		if ( ! is_string( $path ) || $path === '' ) {
			return false;
		}

		$home_path = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		$prefix    = '/' . trim( rest_get_url_prefix(), '/' ) . '/' . $namespace;

		return $this->starts_with_namespace( $path, $home_path . $prefix )
		       || $this->starts_with_namespace( $path, $home_path . '/index.php' . $prefix );
	}

	/**
	 * Check if $path equals $expected or continues with a path segment after it.
	 *
	 * @param string $path
	 * @param string $expected
	 *
	 * @return bool
	 */
	private function starts_with_namespace( $path, $expected ) {
		return $path === $expected || strpos( $path, $expected . '/' ) === 0;
	}

	/**
	 * Add filters and actions.
	 *
	 * @return void
	 */
	private function init() {
		add_filter( 'option_active_plugins', [ $this, 'filter_active_plugins' ] );
	}

	/**
	 * Filter the list of active plugins for custom endpoint requests.
	 *
	 * Uses basename() exact-match comparison instead of strpos(), so a
	 * plugin file path can only match if its filename is exactly in the
	 * allowlist.
	 *
	 * @param array $active_plugins The list of active plugins.
	 *
	 * @return array The filtered list of active plugins.
	 */
	public function filter_active_plugins( $active_plugins ) {
		if ( ! $this->is_proxy_request || ! is_array( $active_plugins ) ) {
			return $active_plugins;
		}

		// Leave the plugin list alone while Plausible Analytics itself isn't active on this site or network-wide.
		$network_plugins  = get_site_option( 'active_sitewide_plugins' );
		$plausible_active = false;

		foreach ( is_array( $network_plugins ) ? array_keys( $network_plugins ) : [] as $plugin ) {
			if ( basename( $plugin ) === 'plausible-analytics.php' ) {
				$plausible_active = true;

				break;
			}
		}

		foreach ( $active_plugins as $plugin ) {
			if ( basename( $plugin ) === 'plausible-analytics.php' ) {
				$plausible_active = true;

				break;
			}
		}

		if ( ! $plausible_active ) {
			return $active_plugins;
		}

		$allowed_plugin_files = [ 'plausible-analytics.php' ];
		$filtered_plugins     = [];

		foreach ( $active_plugins as $plugin ) {
			if ( in_array( basename( $plugin ), $allowed_plugin_files, true ) ) {
				$filtered_plugins[] = $plugin;
			}
		}

		return $filtered_plugins;
	}
}

new PlausibleProxySpeed();
