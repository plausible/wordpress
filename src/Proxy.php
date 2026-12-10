<?php
/**
 * Plausible Analytics | Proxy.
 *
 * @since      1.3.0
 * @package    WordPress
 * @subpackage Plausible Analytics
 * @copyright  This code was copied from CAOS Pro, created by:
 * @author     Daan van den Bergh
 *            https://daan.dev/wordpress/caos-pro/
 */

namespace Plausible\Analytics\WP;

use Exception;
use WP_Error;
use WP_HTTP_Response;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

class Proxy {
	/**
	 * Proxy IP Headers used to detect the visitors IP prior to sending the data to Plausible's Measurement Protocol.
	 *
	 * @see https://support.cloudflare.com/hc/en-us/articles/200170986-How-does-Cloudflare-handle-HTTP-Request-headers-
	 * @var array
	 * For CloudFlare compatibility HTTP_CF_CONNECTING_IP has been added.
	 */
	const PROXY_IP_HEADERS = [
		'HTTP_CF_CONNECTING_IP',
		'HTTP_X_FORWARDED_FOR',
		'REMOTE_ADDR',
		'HTTP_CLIENT_IP',
	];

	/**
	 * Maximum size (in bytes) of an event's body. Leaves room for long URLs and 30 custom properties.
	 */
	const MAX_BODY_BYTES = 102400;

	/**
	 * API namespace
	 *
	 * @var string
	 */
	private $namespace = '';

	/**
	 * API base
	 *
	 * @var string
	 */
	private $base = '';

	/**
	 * Endpoint
	 *
	 * @var string
	 */
	private $endpoint = '';

	/**
	 * Build properties.
	 *
	 * @return void
	 * @throws Exception
	 */
	public function __construct( $init = true ) {
		$this->namespace = Helpers::get_proxy_resource( 'namespace' ) . '/v1';
		$this->base      = Helpers::get_proxy_resource( 'base' );
		$this->endpoint  = Helpers::get_proxy_resource( 'endpoint' );

		$this->init( $init );
	}

	/**
	 * Actions
	 *
	 * @return void
	 */
	private function init( $init ) {
		if ( ! $init ) {
			return;
		}

		$settings = [];

		if ( array_key_exists( 'option_name', $_POST ) && $_POST[ 'option_name' ] == 'proxy_enabled' && array_key_exists( 'option_value', $_POST ) && $_POST[ 'option_value' ] == 'on' ) {
			$settings[ 'proxy_enabled' ] = 'on'; // @codeCoverageIgnore
		}

		// No need to continue if Proxy isn't enabled .
		if ( Helpers::proxy_enabled( $settings ) ) {
			add_action( 'rest_api_init', [ $this, 'register_route' ] );
			add_filter( 'rest_index', [ $this, 'hide_from_index' ] );
			add_filter( 'rest_pre_dispatch', [ $this, 'hide_namespace_index' ], 10, 3 );
		}

		add_filter( 'rest_post_dispatch', [ $this, 'force_http_response_code' ], null, 3 );
	}

	/**
	 * A public wrapper to programmatically send hits to the Plausible API.
	 *
	 * @see https://plausible.io/docs/events-api
	 *
	 * @param string $name   Name of the event, defaults to 'pageview', all other names are treated as custom events by the API.
	 * @param string $domain Domain of the site in Plausible where the event should be registered.
	 * @param string $url    URL of the page where the event was triggered.
	 * @param array  $props  Custom properties for the event.
	 *
	 * @return array|WP_Error
	 */
	public function do_request( $name = 'pageview', $domain = '', $url = '', $props = [] ) {
		$request = new \WP_REST_Request( 'POST', "/$this->namespace/v1/$this->base/$this->endpoint" );
		$body    = [
			'n' => $name,
			'd' => $domain ?: Helpers::get_domain(),
			'u' => $url ?: wp_get_referer(),
		];

		// URL is required, so if no $url was set and no referer was found, attempt to create it from the REQUEST_URI server variable.
		if ( empty( $body[ 'u' ] ) ) {
			$body[ 'u' ] = $this->generate_event_url(); // @codeCoverageIgnore
		}

		// Revenue events use a different approach.
		if ( isset( $props[ 'revenue' ] ) ) {
			$body[ 'revenue' ] = reset( $props ); // @codeCoverageIgnore
		} elseif ( ! empty( $props ) ) {
			$body[ 'p' ] = $props; // @codeCoverageIgnore
		}

		$request->set_body( wp_json_encode( $body ) );

		return $this->send_event( $request );
	}

	/**
	 * Attempts to generate the Event URL from available resources.
	 *
	 * @return string
	 */
	public function generate_event_url() {
		$url            = '';
		$parts          = wp_parse_url( $_SERVER[ 'REQUEST_URI' ] );
		$home_url_parts = wp_parse_url( get_home_url() );

		if ( isset( $home_url_parts[ 'scheme' ] ) && isset( $home_url_parts[ 'host' ] ) && isset( $parts[ 'path' ] ) ) {
			$url = $home_url_parts[ 'scheme' ] . '://' . $home_url_parts [ 'host' ] . $parts[ 'path' ];
		}

		return $url;
	}

	/**
	 * Formats and sends $request to the Plausible API.
	 *
	 * @return array|WP_Error
	 */
	public function send_event( $request ) {
		$params = $request->get_body();

		$ip  = $this->get_user_ip_address();
		$url = Helpers::get_hosted_domain_url() . '/api/event';
		$ua  = ! empty ( $_SERVER[ 'HTTP_USER_AGENT' ] ) ? wp_kses( $_SERVER[ 'HTTP_USER_AGENT' ], 'strip' ) : '';

		return wp_remote_post(
			$url,
			[
				'user-agent' => $ua,
				'headers'    => array_merge(
					$this->get_forwarded_headers(),
					[
						'X-Forwarded-For' => $ip,
						'Content-Type'    => 'application/json',
					]
				),
				'body'       => wp_kses_no_null( $params ),
			]
		);
	}

	/**
	 * Returns the visitor's Accept-Language and User-Agent Client Hints (Sec-CH-UA*) headers, so Plausible's bot
	 * detection can use them for proxied requests, too.
	 *
	 * @since v2.6.4
	 *
	 * @return array
	 */
	public function get_forwarded_headers() {
		$headers = [];

		foreach ( $_SERVER as $key => $value ) {
			if ( $key !== 'HTTP_ACCEPT_LANGUAGE' && strpos( $key, 'HTTP_SEC_CH_UA' ) !== 0 ) {
				continue;
			}

			$value = trim( wp_kses( wp_unslash( (string) $value ), 'strip' ) );

			if ( $value === '' ) {
				continue;
			}

			// e.g. HTTP_SEC_CH_UA_PLATFORM -> Sec-CH-UA-Platform
			$name = str_replace( ' ', '-', ucwords( strtolower( str_replace( '_', ' ', substr( $key, 5 ) ) ) ) );
			$name = str_replace( 'Sec-Ch-Ua', 'Sec-CH-UA', $name );

			$headers[ $name ] = $value;
		}

		return $headers;
	}

	/**
	 * @return string
	 *
	 * @codeCoverageIgnore
	 */
	private function get_user_ip_address() {
		$ip = '';

		foreach ( self::PROXY_IP_HEADERS as $header ) {
			if ( $this->header_exists( $header ) ) {
				$ip = wp_kses( $_SERVER[ $header ], 'strip' );

				if ( strpos( $ip, ',' ) !== false ) {
					$ip = explode( ',', $ip );

					return $ip[ 0 ];
				}

				return $ip;
			}
		}

		return $ip;
	}

	/**
	 * Checks if a HTTP header is set and is not empty.
	 *
	 * @param mixed $global
	 *
	 * @return bool
	 */
	private function header_exists( $global ) {
		return ! empty( $_SERVER[ $global ] );
	}

	/**
	 * Register the API route.
	 *
	 * @return void
	 *
	 * @codeCoverageIgnore Because we have no way of knowing if the API works in integration tests.
	 */
	public function register_route() {
		register_rest_route(
			$this->namespace,
			'/' . $this->base . '/' . $this->endpoint,
			[
				[
					'methods'             => 'POST',
					'callback'            => [ $this, 'send_event' ],
					'permission_callback' => [ $this, 'validate_request' ],
					'show_in_index'       => false,
				],
				'schema' => null,
			]
		);
	}

	/**
	 * Removes the proxy's namespace from the REST API index (/wp-json/), so the endpoint can't be discovered there.
	 *
	 * @since v2.6.5
	 *
	 * @param WP_REST_Response $response
	 *
	 * @return WP_REST_Response
	 */
	public function hide_from_index( $response ) {
		$data = $response->get_data();

		if ( isset( $data['namespaces'] ) ) {
			$data['namespaces'] = array_values( array_diff( $data['namespaces'], [ $this->namespace ] ) );
		}

		unset( $data['routes'][ '/' . $this->namespace ] );

		$response->set_data( $data );

		return $response;
	}

	/**
	 * Returns a 404 for the index of the proxy's namespace, because it lists the endpoint.
	 *
	 * @since v2.6.5
	 *
	 * @param mixed           $result
	 * @param WP_REST_Server  $server
	 * @param WP_REST_Request $request
	 *
	 * @return mixed
	 */
	public function hide_namespace_index( $result, $server, $request ) {
		if ( strtolower( untrailingslashit( $request->get_route() ) ) !== '/' . $this->namespace ) {
			return $result;
		}

		return $this->no_route_error();
	}

	/**
	 * Checks if the request is an event sent by the tracker on this site. All requests rejected here get the same
	 * response, so it doesn't reveal which check failed.
	 *
	 * @since v2.6.5
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return true|WP_Error
	 */
	public function validate_request( $request ) {
		$body = (string) $request->get_body();
		// Only limits what's forwarded: PHP has already read the body, so limiting request sizes is up to the web server.
		$max_bytes = (int) apply_filters( 'plausible_analytics_proxy_max_body_bytes', self::MAX_BODY_BYTES );

		if ( strlen( $body ) > $max_bytes ) {
			return $this->no_route_error();
		}

		// The tracker sends its JSON as text/plain, so the request's JSON params aren't available.
		$event = json_decode( $body, true );

		if ( ! is_array( $event ) || ! $this->is_valid_event( $event ) || ! $this->is_same_site( $request ) ) {
			return $this->no_route_error();
		}

		return true;
	}

	/**
	 * Checks the properties each event should have: a name, (one of) this site's Plausible domain(s) and a URL on this site.
	 *
	 * @param array $event
	 *
	 * @return bool
	 */
	private function is_valid_event( $event ) {
		// The 404 event's name is sent as a number.
		if ( isset( $event['n'] ) && is_int( $event['n'] ) ) {
			$event['n'] = (string) $event['n'];
		}

		foreach ( [ 'n', 'd', 'u' ] as $key ) {
			if ( empty( $event[ $key ] ) || ! is_string( $event[ $key ] ) ) {
				return false;
			}
		}

		// The domains Plausible returns for the API tokens are only used for this check, not for the hosts events come from.
		$domains = array_merge( $this->get_allowed_domains(), array_map( [ $this, 'normalize_domain' ], Cron::get_data_domains() ) );

		return in_array( $this->normalize_domain( $event['d'] ), $domains, true ) && $this->is_allowed_host( $event['u'] );
	}

	/**
	 * Checks if the Origin header, or the Referer header if there's no (valid) Origin, matches this site.
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return bool
	 */
	private function is_same_site( $request ) {
		if ( ! apply_filters( 'plausible_analytics_proxy_require_same_site', true ) ) {
			return true;
		}

		return $this->is_allowed_host( (string) $request->get_header( 'origin' ) ) || $this->is_allowed_host( (string) $request->get_header( 'referer' ) );
	}

	/**
	 * Returns all Plausible domains configured for this site. The multilingual plugins might not be loaded in proxy
	 * requests, so the domains of all languages are allowed. The site's own domain is allowed too, so events keep
	 * coming in when a Domain Name setting is outdated, e.g. after the site was renamed in Plausible.
	 *
	 * @return array
	 */
	private function get_allowed_domains() {
		$domains   = (array) Helpers::get_settings()['domain_name'];
		$domains[] = Helpers::get_domain();
		$domains[] = wp_parse_url( get_option( 'home' ), PHP_URL_HOST );
		$domains[] = wp_parse_url( get_option( 'siteurl' ), PHP_URL_HOST );
		$domains   = (array) apply_filters( 'plausible_analytics_proxy_allowed_domains', array_values( array_filter( $domains ) ) );

		return array_map( [ $this, 'normalize_domain' ], $domains );
	}

	/**
	 * Checks if the host of $url is one this site is served from.
	 *
	 * @param string $url
	 *
	 * @return bool
	 */
	public function is_allowed_host( $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );

		if ( ! $host ) {
			return false;
		}

		$hosts = [
			wp_parse_url( get_option( 'home' ), PHP_URL_HOST ),
			wp_parse_url( get_option( 'siteurl' ), PHP_URL_HOST ),
			wp_parse_url( 'http://' . ( $_SERVER['HTTP_HOST'] ?? '' ), PHP_URL_HOST ),
		];

		foreach ( $this->get_allowed_domains() as $domain ) {
			$hosts[] = wp_parse_url( 'http://' . $domain, PHP_URL_HOST );
		}

		$hosts = (array) apply_filters( 'plausible_analytics_proxy_allowed_hosts', array_values( array_filter( $hosts ) ) );

		return in_array( $this->normalize_domain( $host ), array_map( [ $this, 'normalize_domain' ], $hosts ), true );
	}

	/**
	 * Strips the scheme, www. and trailing slashes/dots, so domains can be compared.
	 *
	 * @param string $domain
	 *
	 * @return string
	 */
	private function normalize_domain( $domain ) {
		return Helpers::normalize_domain( $domain );
	}

	/**
	 * The same error WordPress returns for routes that don't exist.
	 *
	 * @return WP_Error
	 */
	private function no_route_error() {
		// phpcs:ignore WordPress.WP.I18n.MissingArgDomain
		return new WP_Error( 'rest_no_route', __( 'No route was found matching the URL and request method.' ), [ 'status' => 404 ] );
	}

	/**
	 * Make sure our response code is returned, instead of the default 200 on success.
	 *
	 * @param WP_HTTP_Response $response
	 * @param WP_REST_Server   $server
	 * @param WP_REST_Request  $request
	 *
	 * @return WP_HTTP_Response
	 *
	 * @codeCoverageIgnore
	 */
	public function force_http_response_code( $response, $server, $request ) {
		if ( strpos( $request->get_route(), $this->namespace ) === false ) {
			return $response; // @codeCoverageIgnore
		}

		$response_code = wp_remote_retrieve_response_code( $response->get_data() );

		// Errors already have the correct status.
		if ( $response_code ) {
			$response->set_status( $response_code );
		}

		return $response;
	}
}
