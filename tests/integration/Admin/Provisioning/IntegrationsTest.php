<?php
/**
 * Plausible Analytics | Admin | Provisioning | Integrations
 */

namespace Plausible\Analytics\Tests\Integration\Admin\Provisioning;

use Plausible\Analytics\WP\Admin\Provisioning;
use Plausible\Analytics\WP\Admin\Provisioning\Integrations;
use Plausible\Analytics\Tests\TestCase;
use Plausible\Analytics\WP\Client;

class IntegrationsTest extends TestCase {
	/**
	 * @see Integrations::delete_integration_goals()
	 */
	public function testDeleteIntegrationGoals() {
		$client = $this->getMockBuilder( Client::class )
		               ->onlyMethods( [ 'delete_goal' ] )
		               ->getMock();

		$client->method( 'delete_goal' )->willReturn( true );

		$provisioning = $this->getMockBuilder( Provisioning::class )
		                     ->setConstructorArgs( [ $client ] )
		                     ->onlyMethods( [ 'array_search_contains' ] )
		                     ->getMock();

		$provisioning->method( 'array_search_contains' )
		             ->willReturn( 1 );

		try {
			update_option( 'plausible_analytics_enhanced_measurements_goal_ids', [ 1, 2, 3 ] );

			$integration = new Integrations( $provisioning );
			$integration->delete_integration_goals( (object) [ 'event_goals' => [ '' ] ] );

			$goal_ids = get_option( 'plausible_analytics_enhanced_measurements_goal_ids' );

			$this->assertEmpty( $goal_ids );
		} finally {
			delete_option( 'plausible_analytics_enhanced_measurements_goal_ids' );
			$this->removeAction( 'update_option_plausible_analytics_settings', 'maybe_create_' );
			$this->removeAction( 'update_option_plausible_analytics_settings', 'maybe_delete_', 11 );
		}
	}

	/**
	 * A goal that couldn't be deleted should keep its stored ID, so it can still be cleaned up later.
	 *
	 * @see Integrations::delete_integration_goals()
	 */
	public function testDeleteIntegrationGoalsKeepsFailedDeletions() {
		$client = $this->getMockBuilder( Client::class )
		               ->onlyMethods( [ 'delete_goal' ] )
		               ->getMock();

		$client->method( 'delete_goal' )->willReturnCallback(
			function ( $id ) {
				return $id !== 2;
			}
		);

		$provisioning = $this->getMockBuilder( Provisioning::class )
		                     ->setConstructorArgs( [ $client ] )
		                     ->onlyMethods( [ 'array_search_contains' ] )
		                     ->getMock();

		$provisioning->method( 'array_search_contains' )
		             ->willReturn( 1 );

		try {
			update_option( 'plausible_analytics_enhanced_measurements_goal_ids', [ 'default' => [ 1 => 'a', 2 => 'b', 3 => 'c' ] ] );

			$integration = new Integrations( $provisioning );
			$integration->delete_integration_goals( (object) [ 'event_goals' => [ '' ] ] );

			$this->assertEquals( [ 'default' => [ 2 => 'b' ] ], get_option( 'plausible_analytics_enhanced_measurements_goal_ids' ) );
		} finally {
			delete_option( 'plausible_analytics_enhanced_measurements_goal_ids' );
			$this->removeAction( 'update_option_plausible_analytics_settings', 'maybe_create_' );
			$this->removeAction( 'update_option_plausible_analytics_settings', 'maybe_delete_', 11 );
		}
	}

	/**
	 * A current view-product goal the plugin didn't create isn't stored, but still counts as present, so stale goals the
	 * plugin did create are deleted.
	 *
	 * @see Integrations::reconcile_view_product_goals()
	 * @return void
	 * @throws \ReflectionException
	 */
	public function testReconcileViewProductGoalsCountsReturnedGoals() {
		$client = $this->getMockBuilder( Client::class )->onlyMethods( [ 'delete_goal' ] )->getMock();
		$client->expects( $this->once() )->method( 'delete_goal' )->with( 5 )->willReturn( true );

		$provisioning = $this->getMockBuilder( Provisioning::class )
		                     ->setConstructorArgs( [ $client ] )
		                     ->onlyMethods( [ 'get_returned_goal_names' ] )
		                     ->getMock();
		$provisioning->method( 'get_returned_goal_names' )->willReturn( [ 'Visit /product*' ] );

		$integrations = new Integrations( $provisioning );
		$method       = new \ReflectionMethod( Integrations::class, 'reconcile_view_product_goals' );
		$method->setAccessible( true );

		try {
			$all_ids = $method->invoke( $integrations, [ '/product*' ], 'default', $client, [ 'default' => [ 5 => 'Visit /de/product*' ] ] );

			$this->assertEquals( [ 'default' => [] ], $all_ids );
		} finally {
			delete_option( 'plausible_analytics_enhanced_measurements_goal_ids' );
			$this->removeAction( 'update_option_plausible_analytics_settings', 'maybe_create_' );
			$this->removeAction( 'update_option_plausible_analytics_settings', 'maybe_delete_', 11 );
		}
	}

	/**
	 * A goal deleted while dismantling an outdated funnel no longer counts as returned, so it isn't seen as present.
	 *
	 * @see Integrations::maybe_dismantle_outdated_funnel()
	 * @return void
	 * @throws \ReflectionException
	 */
	public function testDismantleOutdatedFunnelForgetsDeletedGoals() {
		$client = $this->getMockBuilder( Client::class )->onlyMethods( [ 'get_funnels', 'delete_goal' ] )->getMock();
		$client->method( 'get_funnels' )->willReturn(
			[
				[
					'funnel' => [
						'name'  => 'Woo Purchase Funnel',
						'steps' => [
							[ 'goal' => [ 'id' => 7, 'display_name' => 'Visit /product*' ] ],
							[ 'goal' => [ 'id' => 8, 'display_name' => 'Woo Purchase' ] ],
						],
					],
				],
			]
		);
		$client->method( 'delete_goal' )->willReturn( true );

		$provisioning = $this->getMockBuilder( Provisioning::class )
		                     ->setConstructorArgs( [ $client ] )
		                     ->onlyMethods( [ 'forget_returned_goal_name' ] )
		                     ->getMock();
		$provisioning->expects( $this->once() )->method( 'forget_returned_goal_name' )->with( 'default', 'Visit /product*' );

		$integrations = new Integrations( $provisioning );
		$method       = new \ReflectionMethod( Integrations::class, 'maybe_dismantle_outdated_funnel' );
		$method->setAccessible( true );

		try {
			$method->invoke( $integrations, 'Woo Purchase Funnel', '/de/product*', 'default', $client, [ 'default' => [ 7 => 'Visit /product*' ] ] );
		} finally {
			delete_option( 'plausible_analytics_enhanced_measurements_goal_ids' );
			$this->removeAction( 'update_option_plausible_analytics_settings', 'maybe_create_' );
			$this->removeAction( 'update_option_plausible_analytics_settings', 'maybe_delete_', 11 );
		}
	}

	/**
	 * An outdated funnel isn't dismantled when deleting the goals the plugin created wouldn't remove it, so goals that
	 * already existed are kept and the funnel keeps all its steps.
	 *
	 * @see Integrations::maybe_dismantle_outdated_funnel()
	 * @return void
	 * @throws \ReflectionException
	 */
	public function testDismantleOutdatedFunnelKeepsExistingGoals() {
		$client = $this->getMockBuilder( Client::class )->onlyMethods( [ 'get_funnels', 'delete_goal' ] )->getMock();
		$client->method( 'get_funnels' )->willReturn(
			[
				[
					'funnel' => [
						'name'  => 'Woo Purchase Funnel',
						'steps' => [
							[ 'goal' => [ 'id' => 6, 'display_name' => 'Visit /product*' ] ],
							[ 'goal' => [ 'id' => 7, 'display_name' => 'Woo Add to Cart' ] ],
							[ 'goal' => [ 'id' => 8, 'display_name' => 'Woo Purchase' ] ],
						],
					],
				],
			]
		);
		$client->expects( $this->never() )->method( 'delete_goal' );

		$integrations = new Integrations( new Provisioning( $client ) );
		$method       = new \ReflectionMethod( Integrations::class, 'maybe_dismantle_outdated_funnel' );
		$method->setAccessible( true );

		try {
			$all_ids = $method->invoke( $integrations, 'Woo Purchase Funnel', '/de/product*', 'default', $client, [ 'default' => [ 7 => 'Woo Add to Cart' ] ] );

			$this->assertSame( [ 'default' => [ 7 => 'Woo Add to Cart' ] ], $all_ids );
		} finally {
			delete_option( 'plausible_analytics_enhanced_measurements_goal_ids' );
			$this->removeAction( 'update_option_plausible_analytics_settings', 'maybe_create_' );
			$this->removeAction( 'update_option_plausible_analytics_settings', 'maybe_delete_', 11 );
		}
	}

	/**
	 * The goals of an outdated funnel that's kept aren't removed as stale afterwards, so it keeps its view-product step.
	 *
	 * @see Integrations::maybe_dismantle_outdated_funnel()
	 * @see Integrations::reconcile_view_product_goals()
	 * @return void
	 * @throws \ReflectionException
	 */
	public function testKeptFunnelGoalsArentReconciled() {
		$client = $this->getMockBuilder( Client::class )->onlyMethods( [ 'get_funnels', 'delete_goal' ] )->getMock();
		$client->method( 'get_funnels' )->willReturn(
			[
				[
					'funnel' => [
						'name'  => 'Woo Purchase Funnel',
						'steps' => [
							[ 'goal' => [ 'id' => 6, 'display_name' => 'Visit /product*' ] ],
							[ 'goal' => [ 'id' => 7, 'display_name' => 'Woo Add to Cart' ] ],
							[ 'goal' => [ 'id' => 9, 'display_name' => 'Woo Start Checkout' ] ],
							[ 'goal' => [ 'id' => 8, 'display_name' => 'Woo Purchase' ] ],
						],
					],
				],
			]
		);
		$client->expects( $this->never() )->method( 'delete_goal' );

		$integrations = new Integrations( new Provisioning( $client ) );
		$dismantle    = new \ReflectionMethod( Integrations::class, 'maybe_dismantle_outdated_funnel' );
		$reconcile    = new \ReflectionMethod( Integrations::class, 'reconcile_view_product_goals' );
		$dismantle->setAccessible( true );
		$reconcile->setAccessible( true );
		$all_ids = [ 'default' => [ 6 => 'Visit /product*', 10 => 'Visit /de/product*' ] ];

		try {
			$all_ids = $dismantle->invoke( $integrations, 'Woo Purchase Funnel', '/de/product*', 'default', $client, $all_ids );
			$all_ids = $reconcile->invoke( $integrations, [ '/de/product*' ], 'default', $client, $all_ids );

			$this->assertSame( [ 'default' => [ 6 => 'Visit /product*', 10 => 'Visit /de/product*' ] ], $all_ids );
		} finally {
			delete_option( 'plausible_analytics_enhanced_measurements_goal_ids' );
			$this->removeAction( 'update_option_plausible_analytics_settings', 'maybe_create_' );
			$this->removeAction( 'update_option_plausible_analytics_settings', 'maybe_delete_', 11 );
		}
	}

	/**
	 * The kept goals of one funnel stay kept when another funnel on the same domain is kept too.
	 *
	 * @see Integrations::maybe_dismantle_outdated_funnel()
	 * @see Integrations::reconcile_view_product_goals()
	 * @return void
	 * @throws \ReflectionException
	 */
	public function testKeptGoalsOfMultipleFunnelsArentReconciled() {
		$client = $this->getMockBuilder( Client::class )->onlyMethods( [ 'get_funnels', 'delete_goal' ] )->getMock();
		$client->method( 'get_funnels' )->willReturn(
			[
				[
					'funnel' => [
						'name'  => 'Woo Purchase Funnel',
						'steps' => [
							[ 'goal' => [ 'id' => 6, 'display_name' => 'Visit /product*' ] ],
							[ 'goal' => [ 'id' => 7, 'display_name' => 'Woo Add to Cart' ] ],
							[ 'goal' => [ 'id' => 8, 'display_name' => 'Woo Purchase' ] ],
						],
					],
				],
				[
					'funnel' => [
						'name'  => 'EDD Purchase Funnel',
						'steps' => [
							[ 'goal' => [ 'id' => 11, 'display_name' => 'Visit /downloads*' ] ],
							[ 'goal' => [ 'id' => 12, 'display_name' => 'EDD Add to Cart' ] ],
							[ 'goal' => [ 'id' => 13, 'display_name' => 'EDD Purchase' ] ],
						],
					],
				],
			]
		);
		$client->expects( $this->never() )->method( 'delete_goal' );

		$integrations = new Integrations( new Provisioning( $client ) );
		$dismantle    = new \ReflectionMethod( Integrations::class, 'maybe_dismantle_outdated_funnel' );
		$reconcile    = new \ReflectionMethod( Integrations::class, 'reconcile_view_product_goals' );
		$dismantle->setAccessible( true );
		$reconcile->setAccessible( true );
		$all_ids = [ 'default' => [ 6 => 'Visit /product*', 11 => 'Visit /downloads*', 14 => 'Visit /de/downloads*' ] ];

		try {
			$all_ids = $dismantle->invoke( $integrations, 'Woo Purchase Funnel', '/de/product*', 'default', $client, $all_ids );
			$all_ids = $dismantle->invoke( $integrations, 'EDD Purchase Funnel', '/de/downloads*', 'default', $client, $all_ids );
			$all_ids = $reconcile->invoke( $integrations, [ '/de/downloads*' ], 'default', $client, $all_ids );

			$this->assertSame( [ 6, 11, 14 ], array_keys( $all_ids['default'] ) );
		} finally {
			delete_option( 'plausible_analytics_enhanced_measurements_goal_ids' );
			$this->removeAction( 'update_option_plausible_analytics_settings', 'maybe_create_' );
			$this->removeAction( 'update_option_plausible_analytics_settings', 'maybe_delete_', 11 );
		}
	}

	/**
	 * Dismantling an outdated funnel deletes its view-product step last and stops at a failed deletion, so that step is
	 * kept (also by reconciliation) and the next save can retry.
	 *
	 * @see Integrations::maybe_dismantle_outdated_funnel()
	 * @return void
	 * @throws \ReflectionException
	 */
	public function testDismantleOutdatedFunnelStopsAtFailedDeletion() {
		$client = $this->getMockBuilder( Client::class )->onlyMethods( [ 'get_funnels', 'delete_goal' ] )->getMock();
		$client->method( 'get_funnels' )->willReturn(
			[
				[
					'funnel' => [
						'name'  => 'Woo Purchase Funnel',
						'steps' => [
							[ 'goal' => [ 'id' => 6, 'display_name' => 'Visit /product*' ] ],
							[ 'goal' => [ 'id' => 7, 'display_name' => 'Woo Add to Cart' ] ],
							[ 'goal' => [ 'id' => 9, 'display_name' => 'Woo Start Checkout' ] ],
							[ 'goal' => [ 'id' => 8, 'display_name' => 'Woo Purchase' ] ],
						],
					],
				],
			]
		);
		$deleted = [];
		$client->method( 'delete_goal' )->willReturnCallback(
			function ( $id ) use ( &$deleted ) {
				$deleted[] = $id;

				return $id !== 7;
			}
		);

		$integrations = new Integrations( new Provisioning( $client ) );
		$dismantle    = new \ReflectionMethod( Integrations::class, 'maybe_dismantle_outdated_funnel' );
		$reconcile    = new \ReflectionMethod( Integrations::class, 'reconcile_view_product_goals' );
		$dismantle->setAccessible( true );
		$reconcile->setAccessible( true );
		$all_ids = [ 'default' => [ 6 => 'Visit /product*', 7 => 'Woo Add to Cart', 9 => 'Woo Start Checkout', 10 => 'Visit /de/product*' ] ];

		try {
			$all_ids = $dismantle->invoke( $integrations, 'Woo Purchase Funnel', '/de/product*', 'default', $client, $all_ids );
			$all_ids = $reconcile->invoke( $integrations, [ '/de/product*' ], 'default', $client, $all_ids );

			$this->assertSame( [ 9, 7 ], $deleted );
			$this->assertSame( [ 'default' => [ 6 => 'Visit /product*', 7 => 'Woo Add to Cart', 10 => 'Visit /de/product*' ] ], $all_ids );
			$this->assertSame( $all_ids, get_option( 'plausible_analytics_enhanced_measurements_goal_ids' ) );
		} finally {
			delete_option( 'plausible_analytics_enhanced_measurements_goal_ids' );
			$this->removeAction( 'update_option_plausible_analytics_settings', 'maybe_create_' );
			$this->removeAction( 'update_option_plausible_analytics_settings', 'maybe_delete_', 11 );
		}
	}

	/**
	 * The goal path is the event goal's URI, i.e. everything after the "Visit " prefix, with a single leading slash.
	 *
	 * @see Integrations::get_goal_path()
	 * @return void
	 * @throws \ReflectionException
	 */
	public function testGetGoalPath() {
		$integrations = ( new \ReflectionClass( Integrations::class ) )->newInstanceWithoutConstructor();
		$method       = new \ReflectionMethod( Integrations::class, 'get_goal_path' );
		$method->setAccessible( true );

		$this->assertEquals( '/product*', $method->invoke( $integrations, 'Visit /product*' ) );
		// A longer base (e.g. a multisite subdirectory install) is kept intact.
		$this->assertEquals( '/shop/product*', $method->invoke( $integrations, 'Visit /shop/product*' ) );
	}

	/**
	 * Every language should get a Pageview goal for the URL it's served under, with the default language first,
	 * because that's the one that ends up in the funnel.
	 *
	 * @see Integrations::get_pageview_goal_paths()
	 * @return void
	 * @throws \ReflectionException
	 */
	public function testGetPageviewGoalPaths() {
		$this->withLanguages(
			function ( $paths ) {
				$this->assertEquals( [ '/product*', '/es/producto*', '/nl/product*' ], $paths( '/product*', 'default' ) );
			}
		);
	}

	/**
	 * In "domain per language" mode each domain serves exactly one language, from its own root, so no prefix should be
	 * added and only the goal for that domain's language should be created.
	 *
	 * @see Integrations::get_pageview_goal_paths()
	 * @return void
	 * @throws \ReflectionException
	 */
	public function testGetPageviewGoalPathsInLanguagePerDomainMode() {
		$per_domain = '__return_true';

		add_filter( 'plausible_analytics_language_per_domain_mode', $per_domain );

		try {
			$this->withLanguages(
				function ( $paths ) {
					$this->assertEquals( [ '/producto*' ], $paths( '/product*', 'es' ) );
					$this->assertEquals( [ '/product*' ], $paths( '/product*', 'default' ) );
				}
			);
		} finally {
			remove_filter( 'plausible_analytics_language_per_domain_mode', $per_domain );
		}
	}

	/**
	 * On (multisite) subdirectory installs the site's path should precede the language prefix.
	 *
	 * @see Integrations::get_pageview_goal_paths()
	 * @see Integrations::localize_goal_path()
	 * @return void
	 * @throws \ReflectionException
	 */
	public function testGetPageviewGoalPathsInSubdirectory() {
		$home_url = function ( $url, $path ) {
			return 'https://example.com/site/' . ltrim( $path, '/' );
		};

		add_filter( 'home_url', $home_url, 10, 2 );

		try {
			$this->withLanguages(
				function ( $paths ) {
					$this->assertEquals(
						[ '/site/product*', '/site/es/producto*', '/site/nl/product*' ],
						$paths( '/site/product*', 'default' )
					);
				}
			);
		} finally {
			remove_filter( 'home_url', $home_url );
		}
	}

	/**
	 * Without a multilingual plugin, the path should be left alone.
	 *
	 * @see Integrations::get_pageview_goal_paths()
	 * @return void
	 * @throws \ReflectionException
	 */
	public function testGetPageviewGoalPathsWithoutLanguages() {
		$this->assertEquals( [ '/product*' ], $this->getPageviewGoalPaths()( '/product*', 'default' ) );
	}

	/**
	 * Runs $test with a site that serves Spanish and Dutch besides its default language, of which Spanish has a
	 * translated product base.
	 *
	 * @param callable $test Receives a callable which returns the Pageview goal paths for a path/domain key.
	 *
	 * @return void
	 * @throws \ReflectionException
	 */
	private function withLanguages( $test ) {
		$languages = function () {
			return [ 'en', 'es', 'nl' ];
		};
		$default   = function () {
			return 'en';
		};
		$prefix    = function ( $prefix, $language ) {
			return $language === 'en' ? '' : $language;
		};
		$slug      = function ( $translated, $slug, $language ) {
			return $language === 'es' && $slug === 'product' ? 'producto' : $translated;
		};

		add_filter( 'plausible_analytics_active_languages', $languages );
		add_filter( 'plausible_analytics_default_language', $default );
		add_filter( 'plausible_analytics_language_url_prefix', $prefix, 10, 2 );
		add_filter( 'plausible_analytics_translated_url_slug', $slug, 10, 3 );

		try {
			$test( $this->getPageviewGoalPaths() );
		} finally {
			remove_filter( 'plausible_analytics_active_languages', $languages );
			remove_filter( 'plausible_analytics_default_language', $default );
			remove_filter( 'plausible_analytics_language_url_prefix', $prefix, 10 );
			remove_filter( 'plausible_analytics_translated_url_slug', $slug, 10 );
		}
	}

	/**
	 * @return callable
	 * @throws \ReflectionException
	 */
	private function getPageviewGoalPaths() {
		$integrations = ( new \ReflectionClass( Integrations::class ) )->newInstanceWithoutConstructor();
		$method       = new \ReflectionMethod( Integrations::class, 'get_pageview_goal_paths' );
		$method->setAccessible( true );

		return function ( $path, $domain_key ) use ( $method, $integrations ) {
			return $method->invoke( $integrations, $path, $domain_key, 'product' );
		};
	}

	/**
	 * Reconciling one integration's view-product goals keeps the current view-product goals of the other integrations.
	 *
	 * @see Integrations::reconcile_view_product_goals()
	 * @return void
	 * @throws \ReflectionException
	 */
	public function testReconcileViewProductGoalsKeepsOtherIntegrationsGoals() {
		$client = $this->getMockBuilder( Client::class )->onlyMethods( [ 'delete_goal' ] )->getMock();
		$client->expects( $this->once() )->method( 'delete_goal' )->with( 7 )->willReturn( true );

		$provisioning = $this->getMockBuilder( Provisioning::class )
		                     ->setConstructorArgs( [ $client ] )
		                     ->onlyMethods( [ 'get_returned_goal_names' ] )
		                     ->getMock();
		$provisioning->method( 'get_returned_goal_names' )->willReturn( [] );

		$integrations = new Integrations( $provisioning );
		$method       = new \ReflectionMethod( Integrations::class, 'reconcile_view_product_goals' );
		$method->setAccessible( true );
		$all_ids = [ 'default' => [ 5 => 'Visit /product*', 6 => 'Visit /downloads*', 7 => 'Visit /shop*' ] ];

		try {
			$all_ids = $method->invoke( $integrations, [ '/product*' ], 'default', $client, $all_ids, [ '/downloads*' ] );

			$this->assertSame( [ 'default' => [ 5 => 'Visit /product*', 6 => 'Visit /downloads*' ] ], $all_ids );
		} finally {
			delete_option( 'plausible_analytics_enhanced_measurements_goal_ids' );
			$this->removeAction( 'update_option_plausible_analytics_settings', 'maybe_create_' );
			$this->removeAction( 'update_option_plausible_analytics_settings', 'maybe_delete_', 11 );
		}
	}

	/**
	 * The other integrations' view-product goal paths only include the active integrations, not the one reconciled.
	 *
	 * @see Integrations::get_other_view_product_paths()
	 * @return void
	 */
	public function testGetOtherViewProductPaths() {
		$integrations = ( new \ReflectionClass( Integrations::class ) )->newInstanceWithoutConstructor();

		add_filter( 'plausible_analytics_integrations_woocommerce', '__return_false' );
		add_filter( 'plausible_analytics_integrations_edd', '__return_true' );

		try {
			$this->assertEquals( [ '/downloads*' ], $integrations->get_other_view_product_paths( 'product', 'default' ) );
			$this->assertEquals( [], $integrations->get_other_view_product_paths( 'download', 'default' ) );
		} finally {
			remove_filter( 'plausible_analytics_integrations_woocommerce', '__return_false' );
			remove_filter( 'plausible_analytics_integrations_edd', '__return_true' );
		}
	}

	/**
	 * The Gravity Forms purchase goal should be created as a Revenue goal in Gravity Forms' currency, unless it already
	 * exists in another currency, because a goal's currency can't be changed.
	 *
	 * @see Integrations\GravityForms::maybe_create_gravity_forms_goal()
	 * @return void
	 */
	public function testCreateGravityFormsGoal() {
		$existing = [ 'goal_type' => 'Goal.Revenue', 'goal' => [ 'id' => 1, 'event_name' => 'GF Complete Purchase', 'currency' => 'GBP' ] ];

		require_once PLAUSIBLE_TESTS_ROOT . 'GFCommon.php';

		add_filter( 'plausible_analytics_integrations_gravity_forms', '__return_true' );
		update_option( 'rg_gforms_currency', 'EUR' );

		try {
			$this->assertEquals( [ 'GF Complete Purchase', 'EUR' ], $this->createGravityFormsGoal( [] ) );
			$this->assertEquals( [ 'GF Complete Purchase', 'GBP' ], $this->createGravityFormsGoal( [ $existing ] ) );
			// Gravity Forms' currency can be set by its filter.
			$chf = function () {
				return 'CHF';
			};
			add_filter( 'gform_currency', $chf );
			$this->assertEquals( [ 'GF Complete Purchase', 'CHF' ], $this->createGravityFormsGoal( [] ) );
			remove_filter( 'gform_currency', $chf );
			// The existing goals couldn't be retrieved.
			$this->assertNull( $this->createGravityFormsGoal( false ) );
			// Ecommerce revenue is disabled.
			$this->assertNull( $this->createGravityFormsGoal( [], [] ) );
			// Ecommerce revenue is disabled in the submitted settings, but not yet in the saved ones.
			$saved = function () {
				return [ 'enhanced_measurements' => [ 'revenue' ] ];
			};
			add_filter( 'pre_option_plausible_analytics_settings', $saved );
			$this->assertNull( $this->createGravityFormsGoal( [], [ 'form-completions' ] ) );
			remove_filter( 'pre_option_plausible_analytics_settings', $saved );

			delete_option( 'rg_gforms_currency' );
			$this->assertEquals( [ 'GF Complete Purchase', 'USD' ], $this->createGravityFormsGoal( [] ) );

			remove_filter( 'plausible_analytics_integrations_gravity_forms', '__return_true' );
			$this->assertNull( $this->createGravityFormsGoal( [] ) );
		} finally {
			remove_filter( 'plausible_analytics_integrations_gravity_forms', '__return_true' );
			delete_option( 'rg_gforms_currency' );
			delete_option( 'plausible_analytics_enhanced_measurements_goal_ids' );
			$this->removeAction( 'update_option_plausible_analytics_settings', 'maybe_create_' );
			$this->removeAction( 'update_option_plausible_analytics_settings', 'maybe_delete_', 11 );
		}
	}

	/**
	 * Returns the name and currency of the Revenue goal that's requested, or null if none is.
	 *
	 * @param array|false $existing_goals
	 * @param array       $enhanced_measurements
	 *
	 * @return array|null
	 */
	private function createGravityFormsGoal( $existing_goals, $enhanced_measurements = [ 'revenue' ] ) {
		$requested = null;
		$client    = $this->getMockBuilder( Client::class )->onlyMethods( [ 'get_goals', 'create_goals' ] )->getMock();
		$client->method( 'get_goals' )->willReturn( $existing_goals );
		$client->method( 'create_goals' )->willReturnCallback(
			function ( $request ) use ( &$requested ) {
				$goal      = $request->getGoals()[0];
				$requested = [ $goal->getGoal()['event_name'], $goal->getGoal()['currency'] ];

				$this->assertEquals( 'Goal.Revenue', $goal->getGoalType() );
			}
		);

		$integrations = new Integrations( new Provisioning( $client ) );
		( new Integrations\GravityForms( $integrations ) )->maybe_create_gravity_forms_goal( [], [ 'enhanced_measurements' => $enhanced_measurements ] );

		return $requested;
	}

	/**
	 * A failing API call ends an AJAX request, so the goals of the domains before it should already be stored.
	 *
	 * @see Integrations::create_purchase_goal()
	 * @return void
	 */
	public function testCreatePurchaseGoalStoresIdsPerDomain() {
		$client = $this->getMockBuilder( Client::class )->onlyMethods( [ 'get_goals' ] )->getMock();
		$client->method( 'get_goals' )->willReturn( [] );

		$provisioning = $this->getMockBuilder( Provisioning::class )
		                     ->setConstructorArgs( [ $client ] )
		                     ->onlyMethods( [ 'get_clients', 'create_goals' ] )
		                     ->getMock();
		$provisioning->method( 'get_clients' )->willReturn( [ 'en' => $client, 'de' => $client ] );
		$provisioning->method( 'create_goals' )->willReturnCallback(
			function ( $goals, $client, $key, $all_ids ) {
				if ( $key === 'de' ) {
					throw new \RuntimeException( 'Request ended' );
				}

				return [ $key => [ 1 => 'GF Complete Purchase (EUR)' ] ] + $all_ids;
			}
		);

		try {
			( new Integrations( $provisioning ) )->create_purchase_goal( 'GF Complete Purchase', 'EUR' );
			$this->fail( 'The second domain should fail.' );
		} catch ( \RuntimeException $e ) {
			$this->assertEquals( [ 'en' => [ 1 => 'GF Complete Purchase (EUR)' ] ], get_option( 'plausible_analytics_enhanced_measurements_goal_ids' ) );
		} finally {
			delete_option( 'plausible_analytics_enhanced_measurements_goal_ids' );
			$this->removeAction( 'update_option_plausible_analytics_settings', 'maybe_create_' );
			$this->removeAction( 'update_option_plausible_analytics_settings', 'maybe_delete_', 11 );
		}
	}

	/**
	 * Disabling Ecommerce revenue should only delete the Gravity Forms purchase goal.
	 *
	 * @see Integrations\GravityForms::maybe_delete_gravity_forms_goal()
	 * @return void
	 */
	public function testDeleteGravityFormsGoal() {
		$goals  = [ 'default' => [ 1 => 'GF Complete Purchase (EUR)', 2 => 'WP Form Completions' ] ];
		$client = $this->getMockBuilder( Client::class )->onlyMethods( [ 'delete_goal' ] )->getMock();
		$client->expects( $this->once() )->method( 'delete_goal' )->with( 1 )->willReturn( true );

		try {
			$integration = new Integrations\GravityForms( new Integrations( new Provisioning( $client ) ) );
			update_option( 'plausible_analytics_enhanced_measurements_goal_ids', $goals );

			$integration->maybe_delete_gravity_forms_goal( [], [ 'enhanced_measurements' => [ 'revenue' ] ] );
			$this->assertEquals( $goals, get_option( 'plausible_analytics_enhanced_measurements_goal_ids' ) );

			$integration->maybe_delete_gravity_forms_goal( [], [ 'enhanced_measurements' => [] ] );
			$this->assertEquals( [ 'default' => [ 2 => 'WP Form Completions' ] ], get_option( 'plausible_analytics_enhanced_measurements_goal_ids' ) );
		} finally {
			delete_option( 'plausible_analytics_enhanced_measurements_goal_ids' );
			$this->removeAction( 'update_option_plausible_analytics_settings', 'maybe_create_' );
			$this->removeAction( 'update_option_plausible_analytics_settings', 'maybe_delete_', 11 );
		}
	}
}
