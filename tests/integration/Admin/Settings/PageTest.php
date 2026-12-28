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
