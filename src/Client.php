<?php

namespace Plausible\Analytics\WP;

use Exception;
use Plausible\Analytics\WP\Capabilities as WPCapabilities;
use Plausible\Analytics\WP\Admin\Messages;
use Plausible\Analytics\WP\Client\ApiException;
use Plausible\Analytics\WP\Client\Lib\GuzzleHttp\Client as GuzzleClient;
use Plausible\Analytics\WP\Client\Api\DefaultApi;
use Plausible\Analytics\WP\Client\Configuration;
use Plausible\Analytics\WP\Client\Model\Capabilities;
use Plausible\Analytics\WP\Client\Model\CapabilitiesFeatures;
use Plausible\Analytics\WP\Client\Model\CustomPropEnableRequestBulkEnable;
use Plausible\Analytics\WP\Client\Model\FunnelCreateRequest;
use Plausible\Analytics\WP\Client\Model\GoalCreateRequestBulkGetOrCreate;
use Plausible\Analytics\WP\Client\Model\GoalListResponse;
use Plausible\Analytics\WP\Client\Model\PaymentRequiredError;
use Plausible\Analytics\WP\Client\Model\SharedLink;
use Plausible\Analytics\WP\Client\Model\UnauthorizedError;
use Plausible\Analytics\WP\Client\Model\UnprocessableEntityError;

/**
 * This class acts as middleware between our OpenAPI generated API client and our WP plugin and takes care of setting
 * the required configuration, so we can use the Client in a unified manner.
 */
class Client {
	/**
	 * @var DefaultApi $api_instance
	 */
	private $api_instance;

	/**
	 * @var GuzzleClient $http_client
	 */
	private $http_client;

	/**
	 * @var string $domain_key
	 */
	private $domain_key;

	/**
	 * Set up basic authorization, basic_auth.
	 *
	 * @param string $token      Allows specifying the token, e.g., when it's not stored in the DB yet.
	 * @param string $domain_key The domain key to use for this client.
	 */
	public function __construct( $token = '', $domain_key = 'default' ) {
		$this->domain_key = $domain_key;
		$timeout          = (float) apply_filters( 'plausible_analytics_api_timeout', 10.0 );
		$connect_timeout  = (float) apply_filters( 'plausible_analytics_api_connect_timeout', 5.0 );
		$config           = new Configuration();
		$config->setUsername( 'WordPress' )
		       ->setPassword( $token )
		       ->setHost( Helpers::get_hosted_domain_url() );
		$this->http_client  = new GuzzleClient( [ 'timeout' => $timeout, 'connect_timeout' => $connect_timeout ] );
		$this->api_instance = new DefaultApi( $this->http_client, $config );
	}

	/**
	 * Allows creating Funnels in bulk.
	 *
	 * @param FunnelCreateRequest $funnel
	 *
	 * @return Client\Model\Funnel|PaymentRequiredError|UnauthorizedError|UnprocessableEntityError|void
	 *
	 * @codeCoverageIgnore
	 */
	public function create_funnel( $funnel ) {
		try {
			return $this->api_instance->funnelGetOrCreate( $funnel );
		} catch ( Exception $e ) {
			// translators: %s: Error message.
			$this->send_json_error( $e, __( 'Something went wrong while creating Funnel: %s', 'plausible-analytics' ) );
		}
	}

	/**
	 * @param Exception $e
	 * @param string    $error_message The human-readable part of the error message, requires a %s at the end!
	 *
	 * @return void
	 *
	 * @codeCoverageIgnore
	 */
	private function send_json_error( $e, $error_message ) {
		if ( ! wp_doing_ajax() ) {
			return;
		}

		$code = $e->getCode();

		// Any error codes outside the 4xx range should show a generic error.
		if ( $code <= 399 || $code >= 500 ) {
			Messages::set_error( __( 'Something went wrong, try again later.', 'plausible-analytics' ) );

			wp_send_json_error( null, $code );
		}

		$message       = $e->getMessage();
		$response_body = $e->getResponseBody();

		if ( $response_body !== null ) {
			$response_json = json_decode( $response_body );

			if ( ! empty( $response_json->errors ) ) {
				$message = '';

				foreach ( $response_json->errors as $error_no => $error ) {
					$message .= esc_html( $error->detail ?? '' );

					if ( $error_no + 1 === count( $response_json->errors ) ) {
						$message .= '.';
					} elseif ( count( $response_json->errors ) > 1 ) {
						$message .= ', ';
					}
				}
			}
		}

		Messages::set_error( sprintf( $error_message, $message ) );

		$caps = $this->update_capabilities( '', $this->domain_key );

		wp_send_json_error( [ 'capabilities' => $caps ], $code );
	}

	/**
	 * Stores the capabilities for the currently entered API token in the DB for later use.
	 *
	 * @param string $token
	 * @param string $domain_key
	 *
	 * @return false|array
	 *
	 * @codeCoverageIgnore
	 */
	private function update_capabilities( $token = '', $domain_key = '' ) {
		if ( empty( $domain_key ) ) {
			$domain_key = $this->domain_key;
		}

		$client_factory = new ClientFactory( $token, $domain_key );
		/** @var Client $client */
		$client = $client_factory->build();

		if ( ! $client instanceof Client ) {
			return false;
		}

		/** @var Client\Model\CapabilitiesFeatures $features */
		$features = $client->get_features();

		if ( ! $features ) {
			return false;
		}

		$caps = [
			WPCapabilities::FUNNELS => $features->getFunnels(),
			WPCapabilities::GOALS   => $features->getGoals(),
			WPCapabilities::PROPS   => $features->getProps(),
			WPCapabilities::REVENUE => $features->getRevenueGoals(),
			WPCapabilities::STATS   => $features->getStatsApi(),
		];

		$all_caps = get_option( 'plausible_analytics_api_token_caps', [] );

		/**
		 * @since v2.6.0 Normalize @var $all_caps if the plugin has been configured prior to this version.
		 */
		if ( ! empty( $all_caps ) && ! is_array( reset( $all_caps ) ) ) {
			$all_caps = [ 'default' => $all_caps ];
		}

		$all_caps[ $domain_key ] = $caps;

		update_option( 'plausible_analytics_api_token_caps', $all_caps );

		return $caps;
	}

	/**
	 * Retrieve Features from the Capabilities object.
	 *
	 * @return false|Client\Model\CapabilitiesFeatures
	 */
	public function get_features() {
		$capabilities = $this->get_capabilities();

		if ( $capabilities instanceof Capabilities ) {
			return $capabilities->getFeatures();
		}

		return false; // @codeCoverageIgnore
	}

	/**
	 * Retrieve all capabilities assigned to configured Plugin Token.
	 *
	 * @return bool|Client\Model\Capabilities
	 *
	 * @codeCoverageIgnore
	 */
	private function get_capabilities() {
		try {
			return $this->api_instance->plausibleWebPluginsAPIControllersCapabilitiesIndex();
		} catch ( \Exception $e ) {
			return false;
		}
	}

	/**
	 * Allows creating Custom Event Goals in bulk.
	 *
	 * @param GoalCreateRequestBulkGetOrCreate $goals
	 *
	 * @return GoalListResponse|PaymentRequiredError|UnauthorizedError|UnprocessableEntityError|void
	 *
	 * @codeCoverageIgnore
	 */
	public function create_goals( $goals ) {
		try {
			return $this->api_instance->goalGetOrCreate( $goals );
		} catch ( Exception $e ) {
			// translators: %s: Error message.
			$this->send_json_error( $e, __( 'Something went wrong while creating Custom Event Goal: %s', 'plausible-analytics' ) );
		}
	}

	/**
	 * Retrieves all Goals of this Client's site.
	 *
	 * @since 2.6.2
	 *
	 * @return array|false Each goal as ['goal_type' => 'Goal.Revenue', 'goal' => ['id' => 1, 'currency' => 'EUR', ...]],
	 *                     or false when the Goals couldn't be retrieved.
	 *
	 * @codeCoverageIgnore
	 */
	public function get_goals() {
		return $this->get_all( 'plausibleWebPluginsAPIControllersGoalsIndexRequest', 'goals' );
	}

	/**
	 * Retrieves all Funnels of this Client's site.
	 *
	 * @since 2.6.2
	 *
	 * @return array|false Each funnel as ['funnel' => ['id' => 1, 'name' => '...', 'steps' => [['goal' => [...]], ...]]],
	 *                     or false when the Funnels couldn't be retrieved.
	 *
	 * @codeCoverageIgnore
	 */
	public function get_funnels() {
		return $this->get_all( 'plausibleWebPluginsAPIControllersFunnelsIndexRequest', 'funnels' );
	}

	/**
	 * Retrieves all pages of a paginated index endpoint.
	 *
	 * The responses are decoded as-is, because the generated models deserialize every goal as a Pageview goal,
	 * dropping e.g. a Revenue goal's event_name and currency.
	 *
	 * @since 2.6.2
	 *
	 * @param string $request_method The DefaultApi method that builds the index request.
	 * @param string $key            The response's key holding the items, e.g. 'goals'.
	 *
	 * @return array|false False when any of the pages couldn't be retrieved.
	 *
	 * @codeCoverageIgnore
	 */
	private function get_all( $request_method, $key ) {
		$items = [];
		$after = null;

		try {
			do {
				$request  = $this->api_instance->$request_method( 100, $after );
				$response = json_decode( (string) $this->http_client->send( $request )->getBody(), true );

				if ( ! isset( $response[ $key ] ) || ! is_array( $response[ $key ] ) ) {
					return false;
				}

				$items = array_merge( $items, $response[ $key ] );
				$after = null;

				if ( ! empty( $response['meta']['pagination']['has_next_page'] ) ) {
					wp_parse_str( (string) wp_parse_url( $response['meta']['pagination']['links']['next']['url'] ?? '', PHP_URL_QUERY ), $query );

					$after = $query['after'] ?? null;
				}
			} while ( $after );
		} catch ( \Throwable $e ) {
			return false;
		}

		return $items;
	}

	/**
	 * Create Shared Link in Plausible Dashboard.
	 *
	 * @return void
	 */
	public function create_shared_link( $key = 'default' ) {
		$shared_link = (object) [];
		$result      = (object) [];

		try {
			$result = $this->bulk_create_shared_links();
			// @codeCoverageIgnoreStart
		} catch ( Exception $e ) {
			// translators: %s: Error message.
			$this->send_json_error( $e, __( 'Something went wrong while creating Shared Link: %s', 'plausible-analytics' ) );
			// @codeCoverageIgnoreEnd
		}

		if ( $result instanceof SharedLink ) {
			$shared_link = $result->getSharedLink();
		}

		if ( ! empty( $shared_link->getHref() ) ) {
			Helpers::update_setting( 'shared_link', esc_url_raw( $shared_link->getHref(), [ 'http', 'https' ] ), $key );
		}
	}

	/**
	 * @return SharedLink|UnauthorizedError|UnprocessableEntityError
	 * @throws ApiException
	 *
	 * @codeCoverageIgnore
	 */
	public function bulk_create_shared_links() {
		return $this->api_instance->plausibleWebPluginsAPIControllersSharedLinksCreate(
			[ 'shared_link' => [ 'name' => 'WordPress - Shared Dashboard', 'password_protected' => false ] ]
		);
	}

	/**
	 * Delete a Custom Event Goal by ID.
	 *
	 * @since 2.6.2 Returns whether the goal is gone. Deleting a goal that doesn't exist (anymore) succeeds.
	 *
	 * @param int $id
	 *
	 * @return bool
	 *
	 * @codeCoverageIgnore
	 */
	public function delete_goal( $id ) {
		try {
			$this->api_instance->plausibleWebPluginsAPIControllersGoalsDelete( $id );
		} catch ( Exception $e ) {
			$this->send_json_error(
				$e,
				// translators: %s: Error message.
				__(
					'Something went wrong while deleting a Custom Event Goal: %s',
					'plausible-analytics'
				)
			);

			return false;
		}

		return true;
	}

	/**
	 * Enable (or get) a custom property.
	 *
	 * @param CustomPropEnableRequestBulkEnable $enable_request
	 *
	 * @throws PaymentRequiredError|UnauthorizedError|UnprocessableEntityError
	 *
	 * @codeCoverageIgnore
	 */
	public function enable_custom_property( $enable_request ) {
		try {
			$this->api_instance->customPropGetOrEnable( $enable_request );
		} catch ( Exception $e ) {
			$this->send_json_error(
				$e,
				// translators: %s: Error message.
				__(
					'Something went wrong while enabling Pageview Properties: %s',
					'plausible-analytics'
				)
			);
		}
	}

	/**
	 * Retrieve the configured Tracker ID and stores it in WP's options table.
	 *
	 * @return string
	 *
	 * @codeCoverageIgnore Because we don't want to test WordPress core functionality.
	 */
	public function get_tracker_id( $key = 'default' ) {
		$ids = get_option( 'plausible_analytics_tracker_id', [] );

		if ( ! is_array( $ids ) ) {
			/** @since v2.6.0 normalization for earlier versions. */
			$ids = [ 'default' => $ids ];
		}

		if ( empty( $ids[ $key ] ) ) {
			$tracker_configuration = $this->get_configuration();

			if ( ! $tracker_configuration instanceof Client\Model\TrackerScriptConfigurationTrackerScriptConfiguration ) {
				return '';
			}

			$ids[ $key ] = $tracker_configuration->getId();

			if ( ! Helpers::is_valid_filename( $ids[ $key ] ) ) {
				return '';
			}

			update_option( 'plausible_analytics_tracker_id', $ids );
		}

		// The tracker ID is used as a filename, so anything other than a plain name is rejected.
		return Helpers::is_valid_filename( $ids[ $key ] ) ? $ids[ $key ] : '';
	}

	/**
	 * Retrieve the configured Tracker Script Configuration.
	 *
	 * @return false|Client\Model\TrackerScriptConfigurationTrackerScriptConfiguration
	 *
	 * @codeCoverageIgnore Because we don't want to test the API's response.
	 */
	private function get_configuration() {
		try {
			$configuration = $this->api_instance->plausibleWebPluginsAPIControllersTrackerScriptConfigurationGet();

			return $configuration->getTrackerScriptConfiguration();
		} catch ( \Exception $e ) {
			return false;
		}
	}

	/**
	 * Update the configured Tracker Script Configuration.
	 *
	 * @param \Plausible\Analytics\WP\Client\Model\TrackerScriptConfigurationUpdateRequest $tracker_script_config_update_request
	 *
	 * @codeCoverageIgnore
	 */
	public function update_tracker_script_configuration( $tracker_script_config_update_request ) {
		try {
			$this->api_instance->plausibleWebPluginsAPIControllersTrackerScriptConfigurationUpdate(
				$tracker_script_config_update_request
			);
		} catch ( Exception $e ) {
			$this->send_json_error(
				$e,
				// translators: %s: Error message.
				__(
					'Something went wrong while updating tracker script configuration: %s',
					'plausible-analytics'
				)
			);
		}
	}

	/**
	 * Validates the Plugin Token (password) set in the current instance and caches the state to a transient valid for 1 day.
	 *
	 * @return bool
	 */
	public function validate_api_token() {
		if ( $this->is_api_token_valid() ) {
			return true; // @codeCoverageIgnore
		}

		$features = $this->get_features();

		if ( ! $features instanceof CapabilitiesFeatures ) {
			return false; // @codeCoverageIgnore
		}

		$data_domain = $this->get_data_domain();
		$token       = $this->api_instance->getConfig()->getPassword();
		$is_valid    = str_contains( $token, 'plausible-plugin' ) && ! empty( $features->getGoals() ) && $data_domain === Helpers::get_domain();

		/**
		 * Don't cache invalid API tokens.
		 */
		if ( $is_valid ) {
			$valid_tokens = get_transient( 'plausible_analytics_valid_token' );

			if ( ! is_array( $valid_tokens ) ) {
				$valid_tokens = [];
			}

			$valid_tokens[ $token ] = true;

			set_transient( 'plausible_analytics_valid_token', $valid_tokens, 86400 ); // @codeCoverageIgnore

			$this->update_capabilities( $token ); // @codeCoverageIgnore
		}

		return $is_valid;
	}

	/**
	 * Is the currently stored token valid?
	 *
	 * @return bool
	 */
	public function is_api_token_valid() {
		$token        = $this->api_instance->getConfig()->getPassword();
		$valid_tokens = get_transient( 'plausible_analytics_valid_token' );

		if ( ! is_array( $valid_tokens ) ) {
			return false;
		}

		return isset( $valid_tokens[ $token ] ) && $valid_tokens[ $token ] === true;
	}

	/**
	 * Retrieve Data Domain property from Capabilities object.
	 *
	 * @return false|string
	 *
	 * @codeCoverageIgnore
	 */
	public function get_data_domain() {
		$capabilities = $this->get_capabilities();

		if ( $capabilities instanceof Capabilities ) {
			return $capabilities->getDataDomain();
		}

		return false;
	}
}
