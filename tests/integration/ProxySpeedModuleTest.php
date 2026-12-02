<?php
/**
 * @package Plausible Analytics Integration Tests - Proxy Speed Module
 */

namespace Plausible\Analytics\Tests\Integration;

use Plausible\Analytics\Tests\TestCase;

class ProxySpeedModuleTest extends TestCase {
	/**
	 * @var array
	 */
	private $active_plugins = [ 'plausible-analytics/plausible-analytics.php', 'two-factor/two-factor.php' ];

	/**
	 * @var string|null
	 */
	private $request_uri;

	/**
	 * @var string|null
	 */
	private $script_name;

	/**
	 * @var string
	 */
	private $permalink_structure;

	/**
	 * @return void
	 */
	protected function set_up() {
		parent::set_up();

		$this->request_uri = $_SERVER['REQUEST_URI'] ?? null;
		$this->script_name = $_SERVER['SCRIPT_NAME'] ?? null;

		$this->permalink_structure = get_option( 'permalink_structure' );

		$_SERVER['SCRIPT_NAME'] = '/index.php';

		// Another test may define WP_ADMIN, and is_admin() checks the current screen first.
		$this->setInAdmin( false );
	}

	/**
	 * Makes is_admin() return $in_admin.
	 *
	 * @param bool $in_admin
	 *
	 * @return void
	 */
	private function setInAdmin( $in_admin ) {
		$GLOBALS['current_screen'] = new class( $in_admin ) {
			private $in_admin;

			public function __construct( $in_admin ) {
				$this->in_admin = $in_admin;
			}

			public function in_admin() {
				return $this->in_admin;
			}
		};
	}

	/**
	 * @return void
	 */
	protected function tear_down() {
		if ( $this->request_uri === null ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $this->request_uri;
		}

		if ( $this->script_name === null ) {
			unset( $_SERVER['SCRIPT_NAME'] );
		} else {
			$_SERVER['SCRIPT_NAME'] = $this->script_name;
		}

		unset( $_GET['rest_route'], $_POST['rest_route'], $GLOBALS['current_screen'] );
		delete_option( 'plausible_analytics_proxy_resources' );
		update_option( 'permalink_structure', $this->permalink_structure );

		parent::tear_down();
	}

	/**
	 * Builds the module for the given request and returns the plugins it leaves active.
	 *
	 * @param string $request_uri
	 * @param array  $active_plugins
	 *
	 * @return array
	 */
	private function filterForRequest( $request_uri, $active_plugins = [] ) {
		// An installed copy of the module may already be loaded, so the bundled one is loaded under another class name.
		if ( ! class_exists( 'PlausibleProxySpeedTestable' ) ) {
			$code = file_get_contents( PLAUSIBLE_ANALYTICS_PLUGIN_DIR . 'mu-plugin/plausible-proxy-speed-module.php' );
			$code = str_replace( [ 'class PlausibleProxySpeed ', 'new PlausibleProxySpeed();' ], [ 'class PlausibleProxySpeedTestable ', '' ], $code );

			eval( '?>' . $code );
		}

		$_SERVER['REQUEST_URI'] = $request_uri;

		$module = new \PlausibleProxySpeedTestable();
		$result = $module->filter_active_plugins( $active_plugins ?: $this->active_plugins );

		remove_filter( 'option_active_plugins', [ $module, 'filter_active_plugins' ] );

		return $result;
	}

	/**
	 * @see \PlausibleProxySpeed::filter_active_plugins() (loaded as \PlausibleProxySpeedTestable)
	 * @return void
	 */
	public function testFilterActivePlugins() {
		update_option( 'plausible_analytics_proxy_resources', [ 'namespace' => 'abc123', 'cache_folder' => 'def456' ] );
		update_option( 'permalink_structure', '/%postname%/' );

		$home_path = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		$only_us   = [ 'plausible-analytics/plausible-analytics.php' ];

		// Proxy requests.
		$this->assertEquals( $only_us, $this->filterForRequest( "$home_path/wp-json/abc123/v1/event" ) );
		$this->assertEquals( $only_us, $this->filterForRequest( "$home_path/index.php/wp-json/abc123/v1/event" ) );

		$_GET['rest_route'] = '/abc123/v1/event';
		$this->assertEquals( $only_us, $this->filterForRequest( "$home_path/" ) );
		unset( $_GET['rest_route'] );

		// Other requests.
		$this->assertEquals( $this->active_plugins, $this->filterForRequest( "$home_path/wp-login.php?x=abc123" ) );
		$this->assertEquals( $this->active_plugins, $this->filterForRequest( "$home_path/wp-json/abc1234/v1/event" ) );
		$this->assertEquals( $this->active_plugins, $this->filterForRequest( "$home_path/blog/wp-json/abc123/v1/event" ) );

		// A rest_route parameter decides which route WordPress serves, regardless of the path.
		$_GET['rest_route'] = '/wp/v2/users';
		$this->assertEquals( $this->active_plugins, $this->filterForRequest( "$home_path/wp-json/abc123/v1/event" ) );
		unset( $_GET['rest_route'] );

		// rest_route is only served through index.php, e.g. not by wp-login.php.
		$_POST['rest_route']    = '/abc123/v1/event';
		$_SERVER['SCRIPT_NAME'] = '/wp-login.php';
		$this->assertEquals( $this->active_plugins, $this->filterForRequest( "$home_path/wp-login.php?rest_route=/abc123/v1/event" ) );
		$_SERVER['SCRIPT_NAME'] = '/index.php';
		unset( $_POST['rest_route'] );

		// Plain permalinks only serve REST requests through rest_route, so the path is a regular page request.
		update_option( 'permalink_structure', '' );
		$this->assertEquals( $this->active_plugins, $this->filterForRequest( "$home_path/index.php/wp-json/abc123/v1/event?page_id=123" ) );
		$_GET['rest_route'] = '/abc123/v1/event';
		$this->assertEquals( $only_us, $this->filterForRequest( "$home_path/" ) );
		unset( $_GET['rest_route'] );
		update_option( 'permalink_structure', '/%postname%/' );

		// A path that only looks like a proxy route but runs another script (e.g. normalized by Nginx).
		$_SERVER['SCRIPT_NAME'] = '/wp-login.php';
		$this->assertEquals( $this->active_plugins, $this->filterForRequest( "$home_path/wp-json/abc123/../../wp-login.php" ) );
		$_SERVER['SCRIPT_NAME'] = '/index.php';

		// Admin screens are never proxy requests.
		$_GET['rest_route']     = '/abc123/v1/event';
		$_SERVER['SCRIPT_NAME'] = '/wp-admin/index.php';
		$this->setInAdmin( true );
		$this->assertEquals( $this->active_plugins, $this->filterForRequest( "$home_path/wp-admin/index.php?rest_route=/abc123/v1/event" ) );
		$this->setInAdmin( false );
		$_SERVER['SCRIPT_NAME'] = '/index.php';
		unset( $_GET['rest_route'] );

		$_POST['rest_route'] = '/wp/v2/users';
		$_GET['rest_route']  = '/abc123/v1/event';
		$this->assertEquals( $this->active_plugins, $this->filterForRequest( "$home_path/" ) );
		unset( $_GET['rest_route'], $_POST['rest_route'] );

		// Plugins are left alone while Plausible Analytics isn't active.
		$this->assertEquals( [ 'two-factor/two-factor.php' ], $this->filterForRequest( "$home_path/wp-json/abc123/v1/event", [ 'two-factor/two-factor.php' ] ) );

		// A network-active Plausible Analytics is loaded separately, so all site plugins are skipped.
		$network_active = function () {
			return [ 'plausible-analytics/plausible-analytics.php' => time() ];
		};
		add_filter( 'pre_site_option_active_sitewide_plugins', $network_active );
		$this->assertEquals( [], $this->filterForRequest( "$home_path/wp-json/abc123/v1/event", [ 'two-factor/two-factor.php' ] ) );
		remove_filter( 'pre_site_option_active_sitewide_plugins', $network_active );
	}
}
