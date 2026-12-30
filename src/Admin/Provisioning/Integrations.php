<?php
/**
 * Plausible Analytics | Provisioning | Integrations
 * @since      2.3.0
 * @package    WordPress
 * @subpackage Plausible Analytics
 */

namespace Plausible\Analytics\WP\Admin\Provisioning;

use Plausible\Analytics\WP\Admin\Provisioning;
use Plausible\Analytics\WP\Client;
use Plausible\Analytics\WP\Helpers;
use Plausible\Analytics\WP\Integrations as WPIntegrations;

class Integrations {
	/**
	 * @var Provisioning
	 */
	private $provisioning;

	/**
	 * @var array The goals of each Language Domain's site, keyed by domain key. Retrieved once per request and shared by
	 *            the WooCommerce and EDD funnels. @see self::get_existing_goals()
	 */
	private $existing_goals = [];

	/**
	 * @var array The goal IDs of each outdated funnel that's kept, keyed by domain key and funnel name. These goals are
	 *            still funnel steps, so they're never removed as stale. @see self::maybe_dismantle_outdated_funnel()
	 */
	private $kept_funnel_goal_ids = [];

	/**
	 * Build class.
	 *
	 * We use DI to prevent circular dependency.
	 *
	 * @param Provisioning|null $provisioning
	 *
	 * @codeCoverageIgnore
	 */
	public function __construct( $provisioning = null ) {
		$this->provisioning = $provisioning;

		if ( ! $this->provisioning ) {
			$this->provisioning = new Provisioning();
		}

		$this->init();
	}

	/**
	 * Action & filter hooks.
	 *
	 * We use Dependency Injection to prevent circular dependency.
	 *
	 * @return void
	 * @codeCoverageIgnore This is merely a wrapper to load classes. No need to test.
	 */
	private function init() {
		new Integrations\WooCommerce( $this );
		new Integrations\EDD( $this );
		new Integrations\GravityForms( $this );
	}

	/**
	 * @since 2.6.2 Added $post_type, to allow translating the Pageview goal's path.
	 *
	 * @param array  $event_goals
	 * @param string $funnel_name
	 * @param string $post_type   The integration's product post type, e.g. 'product'.
	 *
	 * @return void
	 * @codeCoverageIgnore We don't want to test the API.
	 */
	public function create_integration_funnel( $event_goals, $funnel_name, $post_type = '' ) {
		$all_ids = $this->provisioning->normalize_option(
			get_option( 'plausible_analytics_enhanced_measurements_goal_ids', [] )
		);

		foreach ( $this->provisioning->get_clients() as $key => $client ) {
			$currency = ! empty( $event_goals['purchase'] ) ? $this->get_purchase_goal_currency( $event_goals['purchase'], $key, $client ) : '';

			// The existing goals couldn't be read, so the purchase goal's currency is unknown. Skip this domain rather
			// than risk a rejected funnel; it's provisioned on the next settings save.
			if ( $currency === null ) {
				continue;
			}

			$goals = [];
			/**
			 * Goals which shouldn't (or can't) be part of the funnel.
			 */
			$extra_goals        = [];
			$view_product_paths = [];

			foreach ( $event_goals as $event_key => $event_goal ) {
				if ( $event_key === 'remove-from-cart' ) {
					$extra_goals[] = $this->provisioning->create_goal_request( $event_goal );

					continue;
				}

				if ( $event_key === 'purchase' ) {
					$goals[] = $this->provisioning->create_goal_request( $event_goal, 'Revenue', $currency );

					continue;
				}

				if ( $event_key === 'view-product' ) {
					$view_product_paths = $this->get_pageview_goal_paths( $this->get_goal_path( $event_goal ), $key, $post_type );

					/**
					 * A funnel step holds one goal, so the default language's path is the one that ends up in the
					 * funnel. The other languages get a goal of their own.
					 */
					$goals[] = $this->provisioning->create_goal_request( $event_goal, 'Pageview', null, $view_product_paths[0] );

					foreach ( array_slice( $view_product_paths, 1 ) as $path ) {
						$extra_goals[] = $this->provisioning->create_goal_request( $event_goal, 'Pageview', null, $path );
					}

					continue;
				}

				$goals[] = $this->provisioning->create_goal_request( $event_goal );
			}

			if ( ! empty( $extra_goals ) ) {
				$all_ids = $this->provisioning->create_goals( $extra_goals, $client, $key, $all_ids );

				// Persist immediately so the localized Pageview goals stay tracked (and thus cleanable) even if the
				// funnel creation below fails and never gets to save them.
				update_option( 'plausible_analytics_enhanced_measurements_goal_ids', $all_ids );
			}

			if ( ! empty( $view_product_paths ) ) {
				$all_ids = $this->maybe_dismantle_outdated_funnel( $funnel_name, $view_product_paths[0], $key, $client, $all_ids );
			}

			$all_ids = $this->provisioning->create_funnel( $funnel_name, $goals, $client, $key, $all_ids );

			$all_ids = $this->reconcile_view_product_goals(
				$view_product_paths,
				$key,
				$client,
				$all_ids,
				$this->get_other_view_product_paths( $post_type, $key )
			);
		}
	}

	/**
	 * Creates a purchase (Revenue) goal for an integration that doesn't have a funnel.
	 *
	 * @since 2.6.6
	 *
	 * @param string $event_goal The purchase goal's name.
	 * @param string $currency   ISO 4217 currency code.
	 *
	 * @return void
	 */
	public function create_purchase_goal( $event_goal, $currency ) {
		$all_ids = $this->provisioning->normalize_option(
			get_option( 'plausible_analytics_enhanced_measurements_goal_ids', [] )
		);

		foreach ( $this->provisioning->get_clients() as $key => $client ) {
			$goal_currency = $this->get_purchase_goal_currency( $event_goal, $key, $client, $currency );

			// The existing goals couldn't be read. The goal is created on the next settings save.
			if ( $goal_currency === null ) {
				continue;
			}

			$goal    = $this->provisioning->create_goal_request( $event_goal, 'Revenue', $goal_currency );
			$all_ids = $this->provisioning->create_goals( [ $goal ], $client, $key, $all_ids );

			// Persist immediately, because on AJAX a failing API call for the next domain ends the request.
			update_option( 'plausible_analytics_enhanced_measurements_goal_ids', $all_ids );
		}
	}

	/**
	 * Makes Plausible remove $key's funnel when its view-product step targets a path that's no longer served there, e.g.
	 * "Visit /product*" on a domain that serves its products under /producto/, so it's recreated with the current steps.
	 *
	 * Funnels are sequential, so such a funnel never gets past its first step. The API can't update or delete a funnel,
	 * and creating it returns an existing funnel of the same name unchanged. But Plausible removes a funnel once fewer
	 * than two of its steps remain, which happens when their goals are deleted. So every step's goal is deleted except
	 * the last one, the purchase (Revenue) goal, whose currency can't be changed. create_funnel() then recreates the
	 * funnel and its goals. The goals' history is kept, as Plausible computes conversions from the events themselves.
	 *
	 * Deleted goals can't be restored, so there's nothing to roll back if recreating the funnel fails: it no longer
	 * exists then, and the next settings save creates it. A goal that couldn't be deleted keeps its stored ID.
	 *
	 * Only goals the plugin created (i.e. stored) are deleted. When that wouldn't remove the funnel, nothing is deleted,
	 * and the funnel's goals are kept by reconcile_view_product_goals() too.
	 *
	 * Note: a user-made funnel that shares one of these goals loses that step.
	 *
	 * @since 2.6.2
	 *
	 * @param string $funnel_name
	 * @param string $view_product_path The path the funnel's view-product step should target, e.g. /producto*.
	 * @param string $key
	 * @param Client $client
	 * @param array  $all_ids
	 *
	 * @return array The (possibly pruned) goal-ID map.
	 *
	 * @codeCoverageIgnore We don't want to test the API.
	 */
	private function maybe_dismantle_outdated_funnel( $funnel_name, $view_product_path, $key, $client, $all_ids ) {
		foreach ( (array) $client->get_funnels() as $funnel ) {
			$steps = $funnel['funnel']['steps'] ?? [];

			if ( ( $funnel['funnel']['name'] ?? '' ) !== $funnel_name || count( $steps ) < 2 ) {
				continue;
			}

			$first_step = (string) ( $steps[0]['goal']['display_name'] ?? '' );

			// Only the view-product step is checked: it's the only step whose goal changes, with the languages served.
			if ( strpos( $first_step, 'Visit ' ) !== 0 || $first_step === sprintf( 'Visit %s', $view_product_path ) ) {
				return $all_ids;
			}

			// Goals that already existed in Plausible aren't stored, and are kept.
			$own_steps = array_filter(
				array_slice( $steps, 0, -1 ),
				function ( $step ) use ( $all_ids, $key ) {
					return isset( $all_ids[ $key ][ $step['goal']['id'] ?? null ] );
				}
			);

			$this->kept_funnel_goal_ids[ $key ][ $funnel_name ] = array_column( array_column( $steps, 'goal' ), 'id' );

			// Deleting only some steps wouldn't remove the funnel, so it's left intact.
			if ( count( $steps ) - count( $own_steps ) >= 2 ) {
				return $all_ids;
			}

			// The view-product step is deleted last and a failure stops the loop, so the next save can retry.
			foreach ( array_reverse( $own_steps ) as $step ) {
				$id = $step['goal']['id'];

				if ( ! $client->delete_goal( $id ) ) {
					return $all_ids;
				}

				unset( $all_ids[ $key ][ $id ] );
				$this->provisioning->forget_returned_goal_name( $key, (string) ( $step['goal']['display_name'] ?? '' ) );
				update_option( 'plausible_analytics_enhanced_measurements_goal_ids', $all_ids );
			}

			unset( $this->kept_funnel_goal_ids[ $key ][ $funnel_name ] );

			break;
		}

		return $all_ids;
	}

	/**
	 * Returns the currency to create $key's purchase (Revenue) goal in.
	 *
	 * A Revenue goal's name is unique per site and its currency can't be changed. So, when $key's dashboard already
	 * has this goal (e.g. created in the store's base currency before 2.6.2), its currency is kept: requesting another
	 * currency is rejected (422), which would abort the funnel. Deleting and recreating the goal isn't an option either:
	 * the existing funnel would lose its purchase step, and funnels can't be updated through the API.
	 *
	 * @since 2.6.2
	 *
	 * @param string $event_goal The purchase goal's name.
	 * @param string $key        The Language Domain the goal is created for.
	 * @param Client $client
	 * @param string $currency   The currency of a new goal. Defaults to the store's currency.
	 *
	 * @return string|null ISO 4217 currency code, or null when the existing goals couldn't be retrieved.
	 *
	 * @codeCoverageIgnore We don't want to test the API.
	 */
	private function get_purchase_goal_currency( $event_goal, $key, $client, $currency = '' ) {
		$goals = $this->get_existing_goals( $key, $client );

		if ( $goals === false ) {
			return null;
		}

		foreach ( $goals as $goal ) {
			if ( ( $goal['goal_type'] ?? '' ) === 'Goal.Revenue' &&
			     ( $goal['goal']['event_name'] ?? '' ) === $event_goal &&
			     ! empty( $goal['goal']['currency'] ) ) {
				return $goal['goal']['currency'];
			}
		}

		return $currency ?: Helpers::get_currency_for_language( $key );
	}

	/**
	 * Returns the goals of $key's site, retrieving them only once per request.
	 *
	 * @since 2.6.2
	 *
	 * @param string $key
	 * @param Client $client
	 *
	 * @return array|false @see Client::get_goals()
	 *
	 * @codeCoverageIgnore We don't want to test the API.
	 */
	private function get_existing_goals( $key, $client ) {
		if ( ! isset( $this->existing_goals[ $key ] ) ) {
			$this->existing_goals[ $key ] = $client->get_goals();
		}

		return $this->existing_goals[ $key ];
	}

	/**
	 * Removes stale localized view-product goals for $key's domain: a non-localized "Visit /product*" left by a
	 * pre-2.6.2 install, or a goal for a path no longer served. Provisioning is otherwise create-only, so those would
	 * linger alongside the current localized goals.
	 *
	 * This runs only after the current goals have been (re)created, and never when the current paths can't be trusted:
	 * it deletes nothing while a multilingual plugin is active but its language list is empty (the paths would fall
	 * back to the unlocalized "/product*" and the localized goals would be wrongly deleted), nor unless every current
	 * goal is already present (so a failed (re)create can't leave the domain without a view-product goal). View-product
	 * goals are the only Pageview ("Visit ") goals the plugin creates, so the current goals of the other active
	 * integrations are kept too.
	 *
	 * @since 2.6.2
	 *
	 * @param array  $view_product_paths       The current view-product goal paths, @see self::get_pageview_goal_paths().
	 *                                         Empty when the integration has no view-product goal.
	 * @param string $key
	 * @param Client $client
	 * @param array  $all_ids
	 * @param array  $other_view_product_paths The other active integrations' current view-product goal paths.
	 *
	 * @return array The (possibly pruned) goal-ID map.
	 *
	 * @codeCoverageIgnore Because it depends on 3rd party plugins.
	 */
	private function reconcile_view_product_goals( $view_product_paths, $key, $client, $all_ids, $other_view_product_paths = [] ) {
		if ( empty( $view_product_paths ) ||
		     ( Helpers::get_multilang_plugin() && empty( Helpers::get_active_languages() ) ) ) {
			return $all_ids;
		}

		$current_view_product = array_map(
			static function ( $path ) {
				return sprintf( 'Visit %s', $path );
			},
			$view_product_paths
		);

		// Only prune once every current goal is present, so a failed (re)create can't leave the domain goalless. Present
		// goals the plugin didn't create aren't stored, so the API's responses count too.
		$present = array_merge( (array) ( $all_ids[ $key ] ?? [] ), $this->provisioning->get_returned_goal_names( $key ) );

		if ( array_diff( $current_view_product, $present ) ) {
			return $all_ids;
		}

		$kept_view_product = array_merge(
			$current_view_product,
			array_map(
				static function ( $path ) {
					return sprintf( 'Visit %s', $path );
				},
				$other_view_product_paths
			)
		);
		$kept_ids          = array_merge( [], ...array_values( $this->kept_funnel_goal_ids[ $key ] ?? [] ) );

		foreach ( $all_ids[ $key ] ?? [] as $id => $name ) {
			if ( strpos( (string) $name, 'Visit ' ) === 0 && ! in_array( $name, $kept_view_product, true ) &&
			     ! in_array( (int) $id, array_map( 'intval', $kept_ids ), true ) && $client->delete_goal( $id ) ) {
				unset( $all_ids[ $key ][ $id ] );
				update_option( 'plausible_analytics_enhanced_measurements_goal_ids', $all_ids );
			}
		}

		return $all_ids;
	}

	/**
	 * Returns the current view-product goal paths of the active integrations other than the one for $post_type, e.g.
	 * EDD's /downloads* while reconciling WooCommerce's goals.
	 *
	 * @param string $post_type The post type of the integration that's being reconciled.
	 * @param string $key       The Language Domain the goals are created for.
	 *
	 * @return array
	 *
	 * @codeCoverageIgnore Because it depends on 3rd party plugins.
	 */
	public function get_other_view_product_paths( $post_type, $key ) {
		$integrations = [];

		if ( WPIntegrations::is_wc_active() ) {
			$integrations[] = new WPIntegrations\WooCommerce( false );
		}

		if ( WPIntegrations::is_edd_active() ) {
			$integrations[] = new WPIntegrations\EDD( false );
		}

		$paths = [];

		foreach ( $integrations as $integration ) {
			if ( $integration->post_type === $post_type || empty( $integration->event_goals['view-product'] ) ) {
				continue;
			}

			$path  = $this->get_goal_path( $integration->event_goals['view-product'] );
			$paths = array_merge( $paths, $this->get_pageview_goal_paths( $path, $key, $integration->post_type ) );
		}

		return $paths;
	}

	/**
	 * Returns the path of a "Visit /some/path*" goal.
	 *
	 * @since 2.6.2
	 *
	 * @param string $event_goal
	 *
	 * @return string
	 */
	private function get_goal_path( $event_goal ) {
		return '/' . preg_replace( '/^.*?\//', '', $event_goal );
	}

	/**
	 * Returns the Pageview goal paths for $path: one for each language that's served on $domain_key's domain.
	 *
	 * Multilingual plugins serve translated content under a language prefix (/es/product/...) and, when the post type's
	 * base slug is translated (e.g. WooCommerce Multilingual's Store URLs), under a translated base (/producto/...).
	 * A goal for the default language's path would never match those pageviews.
	 *
	 * The default language's path is always the first element.
	 *
	 * @since 2.6.2
	 *
	 * @param string $path       E.g. /product*
	 * @param string $domain_key The Language Domain the goal is created for.
	 * @param string $post_type  The post type $path's base slug belongs to.
	 *
	 * @return array
	 *
	 * @codeCoverageIgnore Because it depends on 3rd party plugins.
	 */
	private function get_pageview_goal_paths( $path, $domain_key, $post_type ) {
		$languages = Helpers::get_active_languages();

		if ( empty( $languages ) ) {
			return [ $path ];
		}

		$default = Helpers::get_default_language();

		if ( Helpers::is_language_per_domain_mode() ) {
			// Each domain serves exactly one language, from its own root.
			$languages = [ $domain_key === 'default' ? $default : $domain_key ];
		} else {
			$languages = array_merge( [ $default ], array_diff( $languages, [ $default ] ) );
		}

		$paths = [];

		foreach ( array_filter( $languages ) as $language ) {
			$paths[] = $this->localize_goal_path( $path, $language, $post_type );
		}

		$paths = array_values( array_unique( array_filter( $paths ) ) );

		return ! empty( $paths ) ? $paths : [ $path ];
	}

	/**
	 * Rewrites $path to the URL the given language is served under, e.g. /product* > /es/producto*.
	 *
	 * @since 2.6.2
	 *
	 * @param string $path
	 * @param string $language_code
	 * @param string $post_type
	 *
	 * @return string
	 *
	 * @codeCoverageIgnore Because it depends on 3rd party plugins.
	 */
	private function localize_goal_path( $path, $language_code, $post_type ) {
		$relative = Helpers::get_home_relative_path( $path );
		// On multisite subdirectory installs the site's path precedes the language prefix.
		$home_path = $relative !== trim( $path, '/' ) ? Helpers::get_home_path() : '';
		$suffix    = '';

		if ( substr( $relative, -1 ) === '*' ) {
			$suffix   = '*';
			$relative = substr( $relative, 0, -1 );
		}

		$slug  = Helpers::translate_url_slug( trim( $relative, '/' ), $language_code, $post_type );
		$parts = array_filter( [ $home_path, Helpers::get_language_url_prefix( $language_code ), $slug ] );

		return '/' . implode( '/', $parts ) . $suffix;
	}

	/**
	 * Deletes the integration-specific goals using the stored goal IDs.
	 *
	 * @since 2.6.2 Also deletes the Pageview goals created for the other languages, including languages that have since
	 *        been removed (whose localized goal name can no longer be regenerated).
	 *
	 * @param object $integration The integration object containing event goals to be deleted.
	 *
	 * @return void
	 *
	 * @codeCoverageIgnore We don't want to test the API.
	 */
	public function delete_integration_goals( $integration ) {
		$all_ids = $this->provisioning->normalize_option(
			get_option( 'plausible_analytics_enhanced_measurements_goal_ids', [] )
		);

		/**
		 * A view-product goal is a Pageview goal named "Visit <path>*", whose localized path depends on the languages
		 * that were active when it was created. Those may since have changed (a language removed), so regenerating the
		 * name from the current languages no longer matches it, and it would be orphaned. The plugin only ever stores
		 * its own goals, and the view-product goals are the only Pageview goals it creates, so when this integration
		 * has a view-product goal every stored "Visit " goal is one of ours and can be removed regardless of the
		 * current languages.
		 */
		$delete_view_product = ! empty( $integration->event_goals['view-product'] );

		foreach ( $this->provisioning->get_clients() as $domain_key => $client ) {
			$goals = $all_ids[ $domain_key ] ?? [];

			foreach ( $goals as $id => $name ) {
				$is_view_product = $delete_view_product && strpos( (string) $name, 'Visit ' ) === 0;

				if ( ( $is_view_product || $this->provisioning->array_search_contains( $name, $integration->event_goals ) ) &&
				     $client->delete_goal( $id ) ) {
					unset( $goals[ $id ] );
				}
			}

			if ( empty( $goals ) ) {
				unset( $all_ids[ $domain_key ] );
			} else {
				$all_ids[ $domain_key ] = $goals;
			}
		}

		update_option( 'plausible_analytics_enhanced_measurements_goal_ids', $all_ids );
	}
}
