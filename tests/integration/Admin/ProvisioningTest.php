<?php
/**
 * @package Plausible Analytis integration tests - Provisioning
 */

namespace Plausible\Analytics\Tests\Integration\Admin;

use Plausible\Analytics\Tests\TestCase;
use Plausible\Analytics\WP\Admin\Provisioning;
use Plausible\Analytics\WP\Client;
use Plausible\Analytics\WP\Client\ApiException;
use Plausible\Analytics\WP\Client\Model\Goal;
use Plausible\Analytics\WP\Client\Model\GoalPageviewAllOfGoal;
use Plausible\Analytics\WP\EnhancedMeasurements;
use Plausible\Analytics\WP\Helpers;
use function Brain\Monkey\Functions\when;

class ProvisioningTest extends TestCase {
	/**
	 * The goal names must match the names the events are sent under, so a translation must never change them.
	 *
	 * @see https://github.com/plausible/wordpress/issues/326
	 * @return void
	 * @throws \ReflectionException
	 */
	public function testCustomEventGoalsAreNotTranslated() {
		$translate = function ( $translation, $text, $domain ) {
			return $domain === 'plausible-analytics' ? "Traduit : $text" : $translation;
		};

		add_filter( 'gettext', $translate, 10, 3 );

		try {
			$goals = new \ReflectionProperty( Provisioning::class, 'custom_event_goals' );
			$goals->setAccessible( true );

			$this->assertEquals(
				[ '404', 'Cloaked Link: Click', 'WP Form Completions', 'WP Query Parameters', 'WP Search Queries' ],
				array_values( $goals->getValue( new Provisioning( false ) ) )
			);
		} finally {
			remove_filter( 'gettext', $translate );
		}
	}

	/**
	 * @see Provisioning::create_goal_request()
	 * @return void
	 */
	public function testCreateGoalRequest() {
		$class = new Provisioning( false );

		$pageview = $class->create_goal_request( 'Test Pageview', 'Pageview', null, '/test' );

		$this->assertInstanceOf( 'Plausible\Analytics\WP\Client\Model\GoalCreateRequestPageview', $pageview );

		$revenue = $class->create_goal_request( 'Test Revenue', 'Revenue', 'EUR' );

		$this->assertInstanceOf( 'Plausible\Analytics\WP\Client\Model\GoalCreateRequestRevenue', $revenue );

		$custom_event = $class->create_goal_request( 'Test Custom Event' );

		$this->assertInstanceOf( 'Plausible\Analytics\WP\Client\Model\GoalCreateRequestCustomEvent', $custom_event );
	}

	/**
	 * @see Provisioning::maybe_create_goals()
	 * @throws ApiException
	 */
	public function testCreateGoals() {
		$settings['enhanced_measurements'] = [
			'404',
			'outbound-links',
			'file-downloads',
			'search',
		];
		$mock                              = $this->getMockBuilder( Client::class )->onlyMethods( [ 'create_goals', 'get_goals' ] )->getMock();

		$mock->method( 'create_goals' )->willReturn( $this->createGoalListResponse() );
		$mock->method( 'get_goals' )->willReturn( [] );

		$class = new Provisioning( $mock );

		$class->maybe_create_goals( [], $settings );

		$goal_ids = get_option( 'plausible_analytics_enhanced_measurements_goal_ids' );

		$this->assertCount( 1, $goal_ids );
		$this->assertCount( 4, $goal_ids['default'] );
		$this->assertArrayHasKey( 111, $goal_ids['default'] );
		$this->assertArrayHasKey( 222, $goal_ids['default'] );
		$this->assertArrayHasKey( 333, $goal_ids['default'] );
		$this->assertArrayHasKey( 444, $goal_ids['default'] );

		delete_option( 'plausible_analytics_enhanced_measurements_goal_ids' );
	}

	/**
	 * Goals that already existed in Plausible and weren't created by the plugin aren't stored, so they're never deleted.
	 *
	 * @see Provisioning::maybe_create_goals()
	 */
	public function testCreateGoalsSkipsExistingGoals() {
		$settings['enhanced_measurements'] = [ '404', 'outbound-links', 'file-downloads', 'search' ];

		update_option( 'plausible_analytics_enhanced_measurements_goal_ids', [ 'default' => [ 222 => 'Outbound Link: Click' ] ] );

		$mock = $this->getMockBuilder( Client::class )->onlyMethods( [ 'create_goals', 'get_goals' ] )->getMock();

		$mock->method( 'create_goals' )->willReturn( $this->createGoalListResponse() );
		$mock->method( 'get_goals' )->willReturn( [ [ 'goal_type' => 'Goal.CustomEvent', 'goal' => [ 'id' => 111 ] ], [ 'goal_type' => 'Goal.CustomEvent', 'goal' => [ 'id' => 222 ] ] ] );

		( new Provisioning( $mock ) )->maybe_create_goals( [], $settings );

		$this->assertEquals( [ 222, 333, 444 ], array_keys( get_option( 'plausible_analytics_enhanced_measurements_goal_ids' )['default'] ) );

		delete_option( 'plausible_analytics_enhanced_measurements_goal_ids' );
	}

	/**
	 * When the existing goals can't be retrieved, only the goals that were already stored are kept.
	 *
	 * @see Provisioning::maybe_create_goals()
	 */
	public function testCreateGoalsWithoutExistingGoals() {
		$settings['enhanced_measurements'] = [ '404', 'outbound-links', 'file-downloads', 'search' ];

		update_option( 'plausible_analytics_enhanced_measurements_goal_ids', [ 'default' => [ 222 => 'Outbound Link: Click' ] ] );

		$mock = $this->getMockBuilder( Client::class )->onlyMethods( [ 'create_goals', 'get_goals' ] )->getMock();

		$mock->method( 'create_goals' )->willReturn( $this->createGoalListResponse() );
		$mock->method( 'get_goals' )->willReturn( false );

		( new Provisioning( $mock ) )->maybe_create_goals( [], $settings );

		$this->assertEquals( [ 222 ], array_keys( get_option( 'plausible_analytics_enhanced_measurements_goal_ids' )['default'] ) );

		delete_option( 'plausible_analytics_enhanced_measurements_goal_ids' );
	}

	/**
	 * @see Provisioning::forget_returned_goal_name()
	 * @throws \ReflectionException
	 */
	public function testForgetReturnedGoalName() {
		$class    = new Provisioning( $this->getMockBuilder( Client::class )->getMock() );
		$property = new \ReflectionProperty( Provisioning::class, 'returned_goal_names' );
		$property->setAccessible( true );
		$property->setValue( $class, [ 'default' => [ 'Visit /product*', 'Visit /de/product*' ] ] );

		$class->forget_returned_goal_name( 'default', 'Visit /product*' );

		$this->assertEquals( [ 'Visit /de/product*' ], $class->get_returned_goal_names( 'default' ) );

		$this->removeAction( 'update_option_plausible_analytics_settings', 'maybe_create_' );
		$this->removeAction( 'update_option_plausible_analytics_settings', 'maybe_delete_', 11 );
	}

	/**
	 * A goal that couldn't be deleted when its Enhanced Measurement is turned off keeps its stored ID.
	 *
	 * @see Provisioning::maybe_delete_goals()
	 * @return void
	 */
	public function testMaybeDeleteGoalsKeepsFailedDeletions() {
		$client = $this->getMockBuilder( Client::class )->onlyMethods( [ 'delete_goal' ] )->getMock();
		$client->method( 'delete_goal' )->willReturnCallback(
			function ( $id ) {
				return $id !== 1;
			}
		);

		$class = $this->getMockBuilder( Provisioning::class )
		              ->setConstructorArgs( [ $client ] )
		              ->onlyMethods( [ 'get_clients' ] )
		              ->getMock();
		$class->method( 'get_clients' )->willReturn( [ 'default' => $client ] );

		try {
			update_option( 'plausible_analytics_enhanced_measurements_goal_ids', [ 'default' => [ 1 => '404', 2 => 'WP Search Queries' ] ] );

			$class->maybe_delete_goals(
				[ 'enhanced_measurements' => [ EnhancedMeasurements::FOUR_O_FOUR, EnhancedMeasurements::SEARCH_QUERIES ] ],
				[ 'enhanced_measurements' => [] ]
			);

			$this->assertEquals( [ 'default' => [ 1 => '404' ] ], get_option( 'plausible_analytics_enhanced_measurements_goal_ids' ) );
		} finally {
			delete_option( 'plausible_analytics_enhanced_measurements_goal_ids' );
			$this->removeAction( 'update_option_plausible_analytics_settings', 'maybe_create_' );
			$this->removeAction( 'update_option_plausible_analytics_settings', 'maybe_delete_', 11 );
		}
	}

	/**
	 * Creates the response of the get-or-create Goals endpoint, holding goals 111, 222, 333 and 444.
	 *
	 * @return Client\Model\GoalListResponse
	 */
	private function createGoalListResponse() {
		$goals_array = [
			new Goal(
				[
					'goal'      => new GoalPageviewAllOfGoal( [
						'display_name' => '404',
						'id'           => 111,
						'path'         => null,
					] ),
					'goal_type' => 'Goal.CustomEvent',
				]
			),
			new Goal(
				[
					'goal'      => new GoalPageviewAllOfGoal( [
						'display_name' => 'Outbound Link: Click',
						'id'           => 222,
						'path'         => null,
					] ),
					'goal_type' => 'Goal.CustomEvent',
				]
			),
			new Goal(
				[
					'goal'      => new GoalPageviewAllOfGoal( [
						'display_name' => 'File Downloads',
						'id'           => 333,
						'path'         => null,
					] ),
					'goal_type' => 'Goal.CustomEvent',
				]
			),
			new Goal(
				[
					'goal'      => new GoalPageviewAllOfGoal( [
						'display_name' => 'Search',
						'id'           => 444,
						'path'         => null,
					] ),
					'goal_type' => 'Goal.Pageview',
				]
			),
		];
		$goals       = new Client\Model\GoalListResponse();

		$goals->setGoals( $goals_array );
		$goals->setMeta( new Client\Model\GoalListResponseMeta() );

		return $goals;
	}

	/**
	 * @see Provisioning::maybe_create_shared_link()
	 * @throws ApiException
	 */
	public function testCreateSharedLink() {
		$settings                               = [];
		$settings['enable_analytics_dashboard'] = 1;
		$mock                                   = $this->getMockBuilder( Client::class )->onlyMethods( [ 'bulk_create_shared_links' ] )->getMock();
		$sharedLinkObject                       = new Client\Model\SharedLinkSharedLink(
			[
				'id'                 => 'test',
				'name'               => 'Test',
				'href'               => 'http://example.org/test',
				'password_protected' => false,
			]
		);
		$sharedLink                             = new Client\Model\SharedLink();

		$sharedLink->setSharedLink( $sharedLinkObject );
		$mock->method( 'bulk_create_shared_links' )->willReturn( $sharedLink );

		$class = new Provisioning( $mock );

		$class->maybe_create_shared_link( [], $settings );

		$sharedLink = Helpers::get_settings()['shared_link']['default'];

		$this->assertEquals( 'http://example.org/test', $sharedLink );
	}

	/**
	 * Helper to call private/protected methods.
	 */
	protected function callMethod( $obj, $name, array $args ) {
		$class  = new \ReflectionClass( $obj );
		$method = $class->getMethod( $name );
		$method->setAccessible( true );

		return $method->invokeArgs( $obj, $args );
	}

	/**
	 * @see Provisioning::maybe_add()
	 * @return void
	 */
	public function testMaybeAdd() {
		$class = new Provisioning( false );

		// Case 1: Setting has no values
		$keys                  = [ EnhancedMeasurements::CLOAKED_AFFILIATE_LINKS ];
		$settings              = [ 'affiliate_links' => [] ];
		$enhanced_measurements = [];
		$result                = $this->callMethod( $class, 'maybe_add', [ $keys, $settings, $enhanced_measurements ] );

		$this->assertEmpty( $result );

		// Case 2: Setting has values
		$settings = [ 'affiliate_links' => [ 'https://example.com' ] ];
		$result   = $this->callMethod( $class, 'maybe_add', [ $keys, $settings, $enhanced_measurements ] );

		$this->assertContains( EnhancedMeasurements::CLOAKED_AFFILIATE_LINKS, $result );

		// Case 3: Mixed keys
		$keys                  = [ EnhancedMeasurements::CLOAKED_AFFILIATE_LINKS, EnhancedMeasurements::QUERY_PARAMS ];
		$settings              = [
			'affiliate_links' => [ 'https://example.com' ],
			'query_params'    => [],
		];
		$enhanced_measurements = [ 'other-measurement' ];
		$result                = $this->callMethod( $class, 'maybe_add', [ $keys, $settings, $enhanced_measurements ] );

		$this->assertContains( 'other-measurement', $result );
		$this->assertContains( EnhancedMeasurements::CLOAKED_AFFILIATE_LINKS, $result );
		$this->assertNotContains( EnhancedMeasurements::QUERY_PARAMS, $result );
		$this->assertCount( 2, $result );
	}

	/**
	 * @see Provisioning::maybe_enable_customer_user_roles()
	 * @return void
	 */
	public function testMaybeEnableCustomerUserRole() {
		try {
			$class                             = new Provisioning( false );
			$settings                          = [];
			$settings['enhanced_measurements'] = [ 'revenue' ];
			$settings['tracked_user_roles']    = [];

			add_filter( 'plausible_analytics_integrations_woocommerce', '__return_true' );

			$new_settings = $class->maybe_enable_customer_user_roles( $settings );

			$this->assertTrue( in_array( 'customer', $new_settings['tracked_user_roles'] ) );
		} finally {
			remove_filter( 'plausible_analytics_integrations_woocommerce', '__return_true' );
		}

		try {
			add_filter( 'plausible_analytics_integrations_edd', '__return_true' );

			$new_settings = $class->maybe_enable_customer_user_roles( $settings );

			$this->assertTrue( in_array( 'subscriber', $new_settings['tracked_user_roles'] ) );
		} finally {
			remove_filter( 'plausible_analytics_integrations_edd', '__return_true' );
		}

		try {
			add_filter( 'plausible_analytics_integrations_edd_recurring', '__return_true' );

			$new_settings = $class->maybe_enable_customer_user_roles( $settings );

			$this->assertTrue( in_array( 'edd_subscriber', $new_settings['tracked_user_roles'] ) );
		} finally {
			remove_filter( 'plausible_analytics_integrations_edd_recurring', '__return_true' );
		}
	}

	/**
	 * Test multi-domain iteration.
	 */
	public function testMultiDomainIteration() {
		// Mock settings to have two domains with tokens.
		$settings              = Helpers::get_settings();
		$settings['api_token'] = [
			'default' => 'token-a',
			'nl'      => 'token-b',
		];
		update_option( 'plausible_analytics_settings', $settings );

		$mock_a = $this->getMockBuilder( Client::class )->disableOriginalConstructor()->onlyMethods( [ 'validate_api_token', 'create_shared_link' ] )->getMock();
		$mock_a->method( 'validate_api_token' )->willReturn( true );
		$mock_a->expects( $this->once() )->method( 'create_shared_link' );

		$mock_b = $this->getMockBuilder( Client::class )->disableOriginalConstructor()->onlyMethods( [ 'validate_api_token', 'create_shared_link' ] )->getMock();
		$mock_b->method( 'validate_api_token' )->willReturn( true );
		$mock_b->expects( $this->once() )->method( 'create_shared_link' );

		// We need a way to return these mocks. Since we can't easily mock ClientFactory::build() without more effort,
		// we'll mock get_clients_per_domain directly in a partial mock of Provisioning.
		$provisioning = $this->getMockBuilder( Provisioning::class )
		                     ->onlyMethods( [ 'get_clients' ] )
		                     ->getMock();

		$provisioning->method( 'get_clients' )->willReturn( [
			'default' => $mock_a,
			'nl'      => $mock_b,
		] );

		$provisioning->maybe_create_shared_link( [], [ 'enable_analytics_dashboard' => 1 ] );

		delete_option( 'plausible_analytics_settings' );
	}

	/**
	 * Test legacy data normalization.
	 */
	public function testNormalizePerDomainOption() {
		$provisioning = new Provisioning();

		// Flat format (legacy)
		$legacy_goals = [ 123 => 'Goal Name' ];
		$normalized   = $this->callMethod( $provisioning, 'normalize_option', [ $legacy_goals ] );
		$this->assertEquals( [ 'default' => $legacy_goals ], $normalized );

		$legacy_caps = [ 'goals' => true, 'stats' => false ];
		$normalized  = $this->callMethod( $provisioning, 'normalize_option', [ $legacy_caps ] );
		$this->assertEquals( [ 'default' => $legacy_caps ], $normalized );

		// New format
		$new_format = [ 'default' => [ 123 => 'Goal Name' ], 'fr' => [ 456 => 'Goal FR' ] ];
		$normalized = $this->callMethod( $provisioning, 'normalize_option', [ $new_format ] );
		$this->assertEquals( $new_format, $normalized );
	}

	/**
	 * @see Provisioning::update_tracker_script_config()
	 * @throws ApiException
	 */
	public function testUpdateTrackerScriptConfig() {
		$mock = $this->getMockBuilder( Client::class )->onlyMethods( [ 'update_tracker_script_configuration' ] )->getMock();
		$mock->method( 'update_tracker_script_configuration' )->willReturn( true );
		$class    = new Provisioning( $mock );
		$settings = [];

		// File Downloads enabled.
		try {
			$settings['enhanced_measurements'] = [ EnhancedMeasurements::FILE_DOWNLOADS ];

			$config = $class->update_tracker_script_config( [], $settings );

			$this->assertTrue( $config['tracker_script_configuration']['file_downloads'] == true );
		} finally {
			$settings = [];
		}

		// Form Submissions enabled.
		try {
			$settings['enhanced_measurements'] = [ EnhancedMeasurements::FORM_COMPLETIONS ];

			$config = $class->update_tracker_script_config( [], $settings );

			$this->assertTrue( $config['tracker_script_configuration']['form_submissions'] == true );
		} finally {
			$settings = [];
		}

		// Hash-Based Routing enabled.
		try {
			$settings['enhanced_measurements'] = [ EnhancedMeasurements::HASH_BASED_ROUTING ];

			$config = $class->update_tracker_script_config( [], $settings );

			$this->assertTrue( $config['tracker_script_configuration']['hash_based_routing'] == true );
		} finally {
			$settings = [];
		}

		// Outbound Links enabled.
		try {
			$settings['enhanced_measurements'] = [ EnhancedMeasurements::OUTBOUND_LINKS ];

			$config = $class->update_tracker_script_config( [], $settings );

			$this->assertTrue( $config['tracker_script_configuration']['outbound_links'] == true );
		} finally {
			$settings = [];
		}
	}
}
