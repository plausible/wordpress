<?php
/**
 * @package Plausible Analytics Integration Tests - Dashboard Widget
 */

namespace Plausible\Analytics\Tests\Integration\Admin;

use Plausible\Analytics\Tests\TestCase;
use Plausible\Analytics\WP\Admin\DashboardWidget;

class DashboardWidgetTest extends TestCase {
	/**
	 * @var DashboardWidget
	 */
	private $widget;

	/**
	 * @var array Settings merged into the plugin's settings.
	 */
	private $settings = [];

	/**
	 * @var array Requests sent to Plausible.
	 */
	private $requests = [];

	/**
	 * @var int Status code Plausible responds with.
	 */
	private $status = 200;

	/**
	 * @var int[] Users created by the test.
	 */
	private $users = [];

	public function setUp(): void {
		parent::setUp();

		require_once ABSPATH . 'wp-admin/includes/dashboard.php';
		require_once ABSPATH . 'wp-admin/includes/template.php';
		require_once ABSPATH . 'wp-admin/includes/screen.php';

		$this->settings = [
			'enable_analytics_dashboard' => 'on',
			'shared_link'                => [ 'default' => 'https://plausible.io/share/example.com%2Fblog?auth=secret' ],
		];

		add_filter( 'plausible_analytics_settings', [ $this, 'mergeSettings' ] );
		add_filter( 'pre_http_request', [ $this, 'mockResponse' ], 10, 3 );
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', [ $this, 'getDieHandler' ] );

		$this->clearCache();
		$this->loginAs( 'administrator' );
		set_current_screen( 'dashboard' );

		$this->widget = new DashboardWidget();
	}

	public function tearDown(): void {
		remove_filter( 'plausible_analytics_settings', [ $this, 'mergeSettings' ] );
		remove_filter( 'pre_http_request', [ $this, 'mockResponse' ] );
		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'wp_die_ajax_handler', [ $this, 'getDieHandler' ] );
		remove_action( 'wp_dashboard_setup', [ $this->widget, 'register_widget' ] );
		remove_action( 'wp_ajax_' . DashboardWidget::AJAX_ACTION, [ $this->widget, 'ajax_render_stats' ] );
		wp_dequeue_script( 'plausible-dashboard-widget' );
		wp_deregister_script( 'plausible-dashboard-widget' );

		$this->clearCache();
		wp_set_current_user( 0 );
		array_map( 'wp_delete_user', $this->users );
		unset( $GLOBALS['current_screen'], $GLOBALS['wp_meta_boxes']['dashboard'] );

		$_POST    = [];
		$_REQUEST = [];

		parent::tearDown();
	}

	public function mergeSettings( $settings ) {
		return array_merge( $settings, $this->settings );
	}

	public function getDieHandler() {
		return function () {
			throw new \RuntimeException( 'wp_die' );
		};
	}

	/**
	 * Responds like Plausible: days without visitors are only present in the time labels.
	 */
	public function mockResponse( $response, $args, $url ) {
		$body             = json_decode( $args['body'], true );
		$this->requests[] = [
			'url'  => $url,
			'body' => $body,
		];

		$data = [ 'results' => [ [ 'metrics' => [ 1234, 5678 ], 'dimensions' => [] ] ], 'meta' => [] ];

		if ( $body['dimensions'] ) {
			$data = [
				'results' => [
					[ 'metrics' => [ 10 ], 'dimensions' => [ '2026-01-01' ] ],
					[ 'metrics' => [ 40 ], 'dimensions' => [ '2026-01-03' ] ],
				],
				'meta'    => [ 'time_labels' => [ '2026-01-01', '2026-01-02', '2026-01-03' ] ],
			];
		}

		return [
			'headers'  => [],
			'cookies'  => [],
			'filename' => null,
			'response' => [ 'code' => $this->status, 'message' => '' ],
			'body'     => wp_json_encode( $data ),
		];
	}

	private function clearCache() {
		global $wpdb;

		// The keys contain a hash of the shared link, and this test case doesn't roll back the database.
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%plausible\_analytics\_dashboard\_widget\_%'" );
		wp_cache_flush();
	}

	private function loginAs( $role ) {
		$user_id       = wp_insert_user( [ 'user_login' => uniqid( $role ), 'user_pass' => 'password', 'role' => $role ] );
		$this->users[] = $user_id;

		wp_set_current_user( $user_id );
	}

	private function isRegistered() {
		$this->widget->register_widget();

		return ! empty( $GLOBALS['wp_meta_boxes']['dashboard']['normal']['core']['plausible_analytics_dashboard_widget'] );
	}

	/**
	 * @return array Decoded JSON response.
	 */
	private function request( $period, $nonce = null ) {
		$_POST    = [
			'period' => $period,
			'_nonce' => $nonce ?? wp_create_nonce( DashboardWidget::AJAX_ACTION ),
		];
		$_REQUEST = $_POST;

		ob_start();

		try {
			$this->widget->ajax_render_stats();
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'wp_die', $e->getMessage() );
		}

		return json_decode( ob_get_clean(), true );
	}

	/**
	 * @see DashboardWidget::register_widget()
	 */
	public function testRegistersForAdministrator() {
		$this->assertTrue( $this->isRegistered() );
		$this->assertTrue( wp_script_is( 'plausible-dashboard-widget', 'enqueued' ) );
		$this->assertEmpty( $this->requests, 'Loading the Dashboard should not wait for Plausible.' );
	}

	/**
	 * @see DashboardWidget::register_widget()
	 */
	public function testNotRegisteredWhenViewStatsIsDisabled() {
		$this->settings['enable_analytics_dashboard'] = '';

		$this->assertFalse( $this->isRegistered() );
	}

	/**
	 * @see DashboardWidget::register_widget()
	 */
	public function testNotRegisteredWithoutSharedLink() {
		$this->settings['shared_link'] = [ 'default' => '' ];

		$this->assertFalse( $this->isRegistered() );
	}

	/**
	 * @see DashboardWidget::has_access()
	 */
	public function testOnlyAllowedRolesHaveAccess() {
		$this->loginAs( 'editor' );

		$this->assertFalse( $this->isRegistered() );
		$this->assertFalse( $this->request( '30d' )['success'] );
		$this->assertEmpty( $this->requests );

		$this->settings['expand_dashboard_access'] = [ 'editor' ];

		$this->assertTrue( $this->isRegistered() );
		$this->assertTrue( $this->request( '30d' )['success'] );
	}

	/**
	 * @see DashboardWidget::render_widget()
	 */
	public function testRenderWidgetDoesNotExposeSharedLink() {
		ob_start();
		$this->widget->render_widget();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'page=plausible_analytics_statistics', $html );
		$this->assertMatchesRegularExpression( '/value="30d"\s+selected/', $html );
		$this->assertStringNotContainsString( 'secret', $html );
	}

	/**
	 * @see DashboardWidget::ajax_render_stats()
	 */
	public function testRendersStats() {
		$response = $this->request( '7d' );

		$this->assertTrue( $response['success'] );
		$this->assertStringContainsString( '1,234', $response['data'] );
		$this->assertStringContainsString( '5,678', $response['data'] );
		$this->assertSame( 3, substr_count( $response['data'], '<rect' ) );
		$this->assertStringContainsString( 'x="0" y="75" width="0.8" height="25"', $response['data'] );
		$this->assertStringContainsString( 'x="1" y="100" width="0.8" height="0"', $response['data'] );
		$this->assertStringContainsString( 'x="2" y="0" width="0.8" height="100"', $response['data'] );
		$this->assertStringNotContainsString( 'secret', $response['data'] );

		$this->assertCount( 2, $this->requests );
		$this->assertSame( 'https://plausible.io/api/stats/example.com%2Fblog/query?auth=secret', $this->requests[0]['url'] );
		$this->assertSame( '7d', $this->requests[0]['body']['date_range'] );
	}

	/**
	 * @see DashboardWidget::ajax_render_stats()
	 */
	public function testRejectsInvalidRequests() {
		$this->assertFalse( $this->request( '30d', 'invalid' )['success'] );
		$this->assertFalse( $this->request( 'all' )['success'] );
		$this->assertEmpty( $this->requests );
	}

	/**
	 * @see DashboardWidget::get_stats()
	 */
	public function testCachesPerSharedLink() {
		$this->request( '30d' );
		$this->request( '30d' );
		$this->assertCount( 2, $this->requests );

		$this->settings['shared_link'] = [ 'default' => 'https://plausible.io/share/other.com?auth=other' ];

		$this->request( '30d' );
		$this->assertCount( 4, $this->requests );
		$this->assertStringContainsString( '/other.com/', $this->requests[2]['url'] );

		// Each link has its own entry, so switching back doesn't call Plausible again.
		$this->settings['shared_link'] = [ 'default' => 'https://plausible.io/share/example.com%2Fblog?auth=secret' ];

		$this->request( '30d' );
		$this->assertCount( 4, $this->requests );
	}

	/**
	 * Replaced or filtered shared links aren't in the settings, so uninstall can't rely on those.
	 */
	public function testUninstallDeletesCachedStatsOfAnyLink() {
		$transient = 'plausible_analytics_dashboard_widget_7d_' . md5( 'https://plausible.io/share/replaced?auth=old' );
		set_transient( $transient, [ 'stats' => [] ], MINUTE_IN_SECONDS );

		$this->uninstallTransients();

		$this->assertFalse( get_transient( $transient ) );
	}

	/**
	 * A persistent object cache keeps transients out of the database, so they can only be deleted by their key.
	 */
	public function testUninstallDeletesCachedStatsFromObjectCache() {
		$transient = 'plausible_analytics_dashboard_widget_7d_' . md5( $this->settings['shared_link']['default'] );
		$settings  = function () {
			return $this->settings;
		};
		add_filter( 'pre_option_plausible_analytics_settings', $settings );
		$ext_cache = wp_using_ext_object_cache( true );
		set_transient( $transient, [ 'stats' => [] ], MINUTE_IN_SECONDS );

		$this->uninstallTransients();
		$cached = get_transient( $transient );

		wp_using_ext_object_cache( $ext_cache );
		remove_filter( 'pre_option_plausible_analytics_settings', $settings );

		$this->assertFalse( $cached );
	}

	/**
	 * Run only the transient cleanup of the uninstaller, so the settings stay.
	 */
	private function uninstallTransients() {
		defined( 'WP_UNINSTALL_PLUGIN' ) || define( 'WP_UNINSTALL_PLUGIN', true );

		$method = new \ReflectionMethod( \Plausible\Analytics\WP\Uninstall::class, 'delete_transients' );
		$method->setAccessible( true );
		$method->invoke( new \Plausible\Analytics\WP\Uninstall() );
	}

	/**
	 * @see DashboardWidget::get_stats()
	 */
	public function testApiErrorIsReportedAndCached() {
		$this->status = 404;

		$this->assertFalse( $this->request( '30d' )['success'] );
		$this->assertFalse( $this->request( '30d' )['success'] );
		$this->assertCount( 1, $this->requests );
	}

	/**
	 * @see DashboardWidget::query()
	 */
	public function testMalformedSharedLinkSendsNoRequest() {
		$this->settings['shared_link'] = [ 'default' => 'https://plausible.io/example.com' ];

		$this->assertFalse( $this->request( '30d' )['success'] );
		$this->assertEmpty( $this->requests );
	}

	/**
	 * @see DashboardWidget::get_shared_link()
	 */
	public function testNotRegisteredForSelfHosted() {
		$this->settings['self_hosted_domain']      = 'stats.example.com';
		$this->settings['self_hosted_shared_link'] = 'https://stats.example.com/share/example.com?auth=selfhosted';

		$this->assertFalse( $this->isRegistered() );
		$this->assertFalse( $this->request( '30d' )['success'] );
		$this->assertEmpty( $this->requests );
	}

	/**
	 * @see DashboardWidget::get_shared_link()
	 */
	public function testUsesSharedLinkOfCurrentLanguage() {
		$this->settings['shared_link']['nl'] = 'https://plausible.io/share/example.nl?auth=dutch';

		$per_domain = '__return_true';
		$language   = function () {
			return 'nl';
		};

		add_filter( 'plausible_analytics_language_per_domain_mode', $per_domain );
		add_filter( 'plausible_analytics_current_language_domain_key', $language );

		try {
			$this->request( '30d' );

			ob_start();
			$this->widget->render_widget();
			$html = ob_get_clean();
		} finally {
			remove_filter( 'plausible_analytics_language_per_domain_mode', $per_domain );
			remove_filter( 'plausible_analytics_current_language_domain_key', $language );
		}

		$this->assertStringContainsString( '/example.nl/', $this->requests[0]['url'] );
		$this->assertStringContainsString( 'domain=nl', $html );
	}
}
