<?php
/**
 * @package Plausible Analytics Integration Tests - Settings Page
 */

namespace Plausible\Analytics\Tests\Integration\Admin\Settings;

use Plausible\Analytics\Tests\TestCase;
use Plausible\Analytics\WP\Admin\Settings\Page;

class PageTest extends TestCase {
	/**
	 * @see Page::register_menu()
	 */
	public function testAnalyticsMenuItemOnMultisite() {
		$menu = [
			0 => [ 'Home', 'read', 'index.php' ],
			5 => [ 'My Sites', 'read', 'my-sites.php' ],
		];

		$this->assertEquals(
			[ 'index.php', 'plausible_analytics_statistics', 'my-sites.php' ],
			$this->registerMenu( $menu )
		);
	}

	/**
	 * @see Page::register_menu()
	 */
	public function testAnalyticsMenuItemOnSingleSite() {
		$menu = [
			0  => [ 'Home', 'read', 'index.php' ],
			10 => [ 'Updates', 'update_core', 'update-core.php' ],
		];

		$this->assertEquals(
			[ 'index.php', 'plausible_analytics_statistics', 'update-core.php' ],
			$this->registerMenu( $menu )
		);
	}

	/**
	 * Users who can't update core only have Home in the Dashboard menu.
	 *
	 * @see Page::register_menu()
	 */
	public function testAnalyticsMenuItemWithOnlyHome() {
		$this->assertEquals(
			[ 'index.php', 'plausible_analytics_statistics' ],
			$this->registerMenu( [ 0 => [ 'Home', 'read', 'index.php' ] ] )
		);
	}

	/**
	 * The Domain name field for Plausible CE can be edited when the PLAUSIBLE_SELF_HOSTED_DOMAIN constant isn't set.
	 *
	 * @see Page::__construct()
	 */
	public function testSelfHostedDomainFieldWithoutConstant() {
		$get = $_GET;

		unset( $_GET['plausible_proxy'] );
		add_filter( 'plausible_analytics_settings', [ $this, 'disableProxy' ] );

		try {
			$field = $this->getField( ( new Page() )->fields, 'self_hosted_domain' );

			$this->assertEmpty( $field['disabled'] );
		} finally {
			remove_filter( 'plausible_analytics_settings', [ $this, 'disableProxy' ] );
			$_GET = $get;
		}
	}

	/**
	 * The proxy can't be enabled for Plausible CE, but an enabled proxy can still be turned off.
	 *
	 * @see Page::__construct()
	 */
	public function testProxyFieldForPlausibleCE() {
		$get = $_GET;

		unset( $_GET['plausible_proxy'] );
		add_filter( 'plausible_analytics_settings', [ $this, 'enableSelfHosted' ] );
		add_filter( 'plausible_analytics_settings', [ $this, 'disableProxy' ] );

		try {
			$this->assertTrue( $this->getField( ( new Page() )->fields, 'proxy_enabled', 'checkbox' )['disabled'] );

			// Testing the proxy through the URL doesn't make the checkbox available.
			$_GET['plausible_proxy'] = 1;

			$this->assertTrue( $this->getField( ( new Page() )->fields, 'proxy_enabled', 'checkbox' )['disabled'] );

			unset( $_GET['plausible_proxy'] );
			remove_filter( 'plausible_analytics_settings', [ $this, 'disableProxy' ] );
			add_filter( 'plausible_analytics_settings', [ $this, 'enableProxy' ] );

			$this->assertFalse( $this->getField( ( new Page() )->fields, 'proxy_enabled', 'checkbox' )['disabled'] );
		} finally {
			remove_filter( 'plausible_analytics_settings', [ $this, 'enableSelfHosted' ] );
			remove_filter( 'plausible_analytics_settings', [ $this, 'disableProxy' ] );
			remove_filter( 'plausible_analytics_settings', [ $this, 'enableProxy' ] );
			$_GET = $get;
		}
	}

	/**
	 * @param array $settings
	 *
	 * @return array
	 */
	public function enableSelfHosted( $settings ) {
		$settings['self_hosted_domain'] = 'plausible.example.com';

		return $settings;
	}

	/**
	 * @param array $settings
	 *
	 * @return array
	 */
	public function enableProxy( $settings ) {
		$settings['proxy_enabled'] = 'on';

		return $settings;
	}

	/**
	 * Disable the proxy, which also disables the Domain name field.
	 *
	 * @param array $settings
	 *
	 * @return array
	 */
	public function disableProxy( $settings ) {
		$settings['proxy_enabled'] = '';

		return $settings;
	}

	/**
	 * Find a field by its slug in a (nested) list of fields.
	 *
	 * @param array  $fields
	 * @param string $slug
	 * @param string $type
	 *
	 * @return array
	 */
	private function getField( $fields, $slug, $type = 'text' ) {
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}

			if ( ( $field['slug'] ?? '' ) === $slug && ( $field['type'] ?? '' ) === $type ) {
				return $field;
			}

			$found = $this->getField( $field, $slug, $type );

			if ( $found ) {
				return $found;
			}
		}

		return [];
	}

	/**
	 * Register the plugin's menu items and return the slugs in the Dashboard menu, in order.
	 *
	 * @param array $dashboard_menu The Dashboard menu before the plugin adds its item.
	 *
	 * @return array
	 */
	private function registerMenu( $dashboard_menu ) {
		global $submenu;

		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		$original_submenu = $submenu;

		try {
			add_filter( 'plausible_analytics_settings', [ $this, 'enableAnalyticsDashboard' ] );
			wp_set_current_user( 1 );

			$submenu = [ 'index.php' => $dashboard_menu ];

			$class = $this->getMockBuilder( Page::class )
			              ->disableOriginalConstructor()
			              ->onlyMethods( [] )
			              ->getMock();

			$class->register_menu();

			return array_column( $submenu['index.php'], 2 );
		} finally {
			remove_filter( 'plausible_analytics_settings', [ $this, 'enableAnalyticsDashboard' ] );
			wp_set_current_user( null );
			$submenu = $original_submenu;
		}
	}
}
