<?php
/**
 * Plausible Analytics | Module.
 *
 * @since      1.3.0
 * @package    WordPress
 * @subpackage Plausible Analytics
 */

namespace Plausible\Analytics\WP;

use Plausible\Analytics\WP\Admin\Messages;
use Plausible\Analytics\WP\Admin\Settings\Hooks;
use Plausible\Analytics\WP\Admin\Settings\OptionsParser;
use Plausible\Analytics\WP\Admin\Settings\Page;
use Plausible\Analytics\WP\Client\ApiException;

/**
 * @codeCoverageIgnore At least until I figure out how to properly test AJAX requests in CI.
 */
class Ajax {
	/**
	 * Build class.
	 */
	public function __construct() {
		$this->init();
	}

	/**
	 * Action and filter hooks.
	 *
	 * @return void
	 */
	private function init() {
		add_action( 'wp_ajax_plausible_analytics_messages', [ $this, 'fetch_messages' ] );
		add_action( 'wp_ajax_plausible_analytics_quit_wizard', [ $this, 'quit_wizard' ] );
		add_action( 'wp_ajax_plausible_analytics_show_wizard', [ $this, 'show_wizard' ] );
		add_action( 'wp_ajax_plausible_analytics_toggle_option', [ $this, 'toggle_option' ] );
		add_action( 'wp_ajax_plausible_analytics_save_options', [ $this, 'save_options' ] );
		add_action( 'wp_ajax_plausible_analytics_bulk_toggle', [ $this, 'bulk_toggle_options' ] );
		add_action( 'wp_ajax_plausible_analytics_dismiss_multilang_notice', [ $this, 'dismiss_multilang_notice' ] );
	}

	public function bulk_toggle_options() {
		$post_data = $this->clean( $_POST );
		$settings  = Helpers::get_settings();

		if ( ! current_user_can( 'manage_options' ) || wp_verify_nonce( $post_data['_nonce'], 'plausible_analytics_toggle_option' ) < 1 ) {
			wp_send_json_error( __( 'Not allowed.', 'plausible-analytics' ), 403 );
		}

		$options = json_decode( $post_data['options'], true );

		if ( empty( $options ) ) {
			wp_send_json_error( __( 'No options found.', 'plausible-analytics' ), 400 );
		}

		foreach ( $options as $option ) {
			$name   = sanitize_text_field( $option['name'] );
			$value  = sanitize_text_field( $option['value'] );
			$status = sanitize_text_field( $option['status'] );

			if ( ! isset( $settings[ $name ] ) || ! is_array( $settings[ $name ] ) ) {
				continue;
			}

			if ( $status === 'on' ) {
				if ( ! in_array( $value, $settings[ $name ] ) ) {
					$settings[ $name ][] = $value;
				}
			} else {
				if ( ( $key = array_search( $value, $settings[ $name ] ) ) !== false ) {
					unset( $settings[ $name ][ $key ] );
				}
			}
		}

		update_option( 'plausible_analytics_settings', $settings );

		Messages::set_success( __( 'Settings saved.', 'plausible-analytics' ) );

		wp_send_json_success( null, 200 );
	}

	/**
	 * Clean variables using `sanitize_text_field`.
	 * Arrays are cleaned recursively. Non-scalar values are ignored.
	 *
	 * @since  1.3.0
	 * @access public
	 *
	 * @param string|array $var Sanitize the variable.
	 *
	 * @return string|array
	 */
	private function clean( $var, $key = '' ) {
		// If the variable is an array, recursively apply the function to each element of the array.
		if ( is_array( $var ) ) {
			$cleaned = [];

			foreach ( $var as $k => $v ) {
				$cleaned[ $k ] = $this->clean( $v, $k );
			}

			return $cleaned;
		}

		// If the variable is a scalar value (string, integer, float, boolean).
		if ( is_scalar( $var ) ) {
			/**
			 * If the variable is the options object, we only unslash it, but don't sanitize it yet.
			 * Sanitization will happen after json_decode.
			 */
			if ( $key === 'options' ) {
				return wp_unslash( $var );
			}

			// Parse the variable using the wp_parse_url function.
			$parsed = wp_parse_url( $var );

			// If the variable has a scheme (e.g. http:// or https://), sanitize the variable using the esc_url_raw function.
			if ( isset( $parsed['scheme'] ) ) {
				return esc_url_raw( wp_unslash( $var ) );
			}

			// If the variable does not have a scheme, sanitize the variable using the sanitize_text_field function.
			return sanitize_text_field( wp_unslash( $var ) );
		}

		// If the variable is not an array or a scalar value, return the variable unchanged.
		return $var;
	}

	/**
	 * Dismiss Multilang Notice
	 *
	 * @return void
	 */
	public function dismiss_multilang_notice() {
		$request_data = $this->clean( $_REQUEST );

		if ( ! current_user_can( 'manage_options' ) || empty( $request_data['_nonce'] ) || wp_verify_nonce( $request_data['_nonce'], 'plausible_analytics_dismiss_multilang_notice' ) < 1 ) {
			wp_send_json_error( __( 'Not allowed.', 'plausible-analytics' ), 403 );
		}

		update_option( 'plausible_analytics_multilang_notice_dismissed', true, false );

		wp_send_json_success();
	}

	/**
	 * Returns an array of messages fetched from transients for display by JS.
	 */
	public function fetch_messages() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}

		$notice             = get_transient( Messages::NOTICE_TRANSIENT );
		$error              = get_transient( Messages::ERROR_TRANSIENT );
		$success            = get_transient( Messages::SUCCESS_TRANSIENT );
		$additional         = get_transient( Messages::ADDITIONAL_TRANSIENT ) ?: [];
		$additional_message = [];

		if ( ! empty( $additional ) ) {
			$additional_message = [
				'id'      => array_key_first( $additional ),
				'message' => $additional[ array_key_first( $additional ) ],
			];
		}

		$messages = apply_filters(
			'plausible_analytics_messages',
			[
				'notice'     => $notice,
				'error'      => $error,
				'success'    => $success,
				'additional' => $additional_message,
			]
		);

		wp_send_json_success( $messages, 200 );
	}

	/**
	 * Mark the wizard as finished, so it won't appear again and optionally redirect.
	 *
	 * @return void
	 */
	public function quit_wizard() {
		$request_data = $this->clean( $_REQUEST );

		if ( ! current_user_can( 'manage_options' ) || wp_verify_nonce( $request_data['_nonce'], 'plausible_analytics_quit_wizard' ) < 1 ) {
			if ( current_user_can( 'manage_options' ) ) {
				Messages::set_error( __( 'Not allowed', 'plausible-analytics' ) );
			}

			wp_send_json_error( null, 403 );
		}

		update_option( 'plausible_analytics_wizard_done', true );

		$this->maybe_handle_redirect( $request_data['redirect'] );

		wp_send_json_success();
	}

	/**
	 * Makes the AJAX request redirect instead of e.g. return JSON.
	 *
	 * @param $direction
	 *
	 * @return void
	 *
	 * @codeCoverageIgnore
	 */
	private function maybe_handle_redirect( $direction ) {
		if ( ! empty( $direction ) ) {
			$url = admin_url( 'options-general.php?page=plausible_analytics' );

			// Redirect param points to a specific option.
			if ( strpos( $direction, 'self-hosted' ) !== false ) {
				$url .= '&tab=' . $direction;
			} elseif ( $direction !== '1' ) {
				$url .= '#' . $direction;
			}

			wp_safe_redirect( $url );

			exit;
		}
	}

	/**
	 * Save Options
	 *
	 * @return void
	 * @throws ApiException
	 */
	public function save_options() {
		// Sanitize all the post-data before using.
		$post_data = $this->clean( $_POST );
		$settings  = Helpers::get_settings();

		if ( ! current_user_can( 'manage_options' ) || wp_verify_nonce( $post_data['_nonce'], 'plausible_analytics_toggle_option' ) < 1 ) {
			// Only show this in the admin's message channel when it's an admin's request that failed.
			if ( current_user_can( 'manage_options' ) ) {
				Messages::set_error( __( 'Not allowed.', 'plausible-analytics' ) );
			}

			wp_send_json_error( null, 403 );
		}

		$options = json_decode( $post_data['options'] );

		if ( empty( $options ) ) {
			Messages::set_error( __( 'No options found to save.', 'plausible-analytics' ) );

			if ( defined( 'PLAUSIBLE_CI' ) ) {
				return;
			}

			wp_send_json_error( null, 400 );
		}

		/**
		 * Convert the object to array before parsing.
		 */
		$options_to_parse = [];

		foreach ( $options as $option ) {
			$options_to_parse[] = (array) $option;
		}

		$parsed_options = OptionsParser::parse_keyed_options( $options_to_parse, $settings );
		$options        = $parsed_options['options'];
		$posted_values  = $parsed_options['posted_values'];
		$posted_keys    = $parsed_options['posted_keys'];

		foreach ( $options as $option ) {
			$name      = sanitize_text_field( $option['name'] );
			$value     = $this->clean( $option['value'] );
			$old_value = $settings[ $name ] ?? null;

			// Clean spaces
			if ( is_string( $value ) ) {
				$settings[ $name ] = trim( $value );
			} else {
				$settings[ $name ] = $value;
			}

			// The shared link is used as an iframe source, so only http(s) URLs are stored.
			if ( $name === 'self_hosted_shared_link' && is_string( $settings[ $name ] ) ) {
				$settings[ $name ] = esc_url_raw( $settings[ $name ], [ 'http', 'https' ] );
			}

			// Validate Plugin Token if this is the Plugin Token field.
			if ( $name === 'api_token' ) {
				if ( isset( $posted_values['api_token'] ) ) {
					/**
					 * Multilingual plugin compatibility.
					 */
					$language_domain_key = $posted_keys['api_token'] ?? 'default';
					$posted_domain       = $settings['domain_name'][ $language_domain_key ] ?? '';

					if ( isset( $posted_keys['domain_name'], $posted_values['domain_name'] ) && $posted_keys['domain_name'] === $language_domain_key ) {
						$posted_domain = $this->clean( $posted_values['domain_name'] );
					}

					// 1. Force get_current_multilang_key() to return the key we're saving for.
					$force_key = function () use ( $language_domain_key ) {
						return $language_domain_key;
					};

					// 2. Force get_domain() to find the not-yet-persisted domain name under that key.
					$force_domain = function ( $s ) use ( $posted_domain, $language_domain_key ) {
						$s['domain_name'][ $language_domain_key ] = $posted_domain;

						return $s;
					};

					add_filter( 'plausible_analytics_current_language_domain_key', $force_key );
					add_filter( 'plausible_analytics_settings', $force_domain );

					$this->validate_api_token( $this->clean( $posted_values['api_token'] ), $language_domain_key );

					remove_filter( 'plausible_analytics_current_language_domain_key', $force_key );
					remove_filter( 'plausible_analytics_settings', $force_domain );
				} else {
					$this->validate_api_token( $value );

					$additional = $this->maybe_render_additional_message( $name, $value );

					Messages::set_additional( $additional, $name );
				}
			}

			// Refresh Tracker ID if Domain Name or Self-Hosted Domain has changed (e.g., after migration from staging to production)
			if ( $name === 'domain_name' || ( $name === 'self_hosted_domain' && $settings[ $name ] !== $old_value ) ) {
				delete_option( 'plausible_analytics_tracker_id' );
			}
		}

		update_option( 'plausible_analytics_settings', $settings );

		Messages::set_success( __( 'Settings saved.', 'plausible-analytics' ) );

		/**
		 * Allow devs to perform additional actions.
		 */
		do_action( 'plausible_analytics_settings_saved', $settings );

		if ( ! defined( 'PLAUSIBLE_CI' ) ) {
			wp_send_json_success( null, 200 );
		}
	}

	/**
	 * Validate the entered Plugin Token, before storing it to the DB. wp_send_json_error() ensures that code execution stops.
	 *
	 * @param string $token
	 * @param string $domain_key
	 *
	 * @return void
	 * @throws ApiException
	 */
	private function validate_api_token( $token = '', $domain_key = '' ) {
		$client_factory = new ClientFactory( $token, $domain_key );
		$client         = $client_factory->build();

		if ( $client instanceof Client && ! $client->validate_api_token() ) {
			$hosted_domain = Helpers::get_hosted_domain_url();
			$domain        = Helpers::get_domain();

			Messages::set_error(
				sprintf(
				// translators: 1: URL to create a new plugin token, 2: URL to read more.
					__(
						'Oops! The Plugin Token you used is invalid. Please <a href="%1$s" target="_blank">create a new token</a>. <a target="_blank" href="%2$s">Read more</a>',
						'plausible-analytics'
					),
					"$hosted_domain/$domain/settings/integrations?new_token=WordPress",
					'https://plausible.io/docs/troubleshoot-integration#plugin-token-showing-as-invalid'
				)
			);

			wp_send_json_error( 'invalid_api_token', 400 );
		}
	}

	/**
	 * Adds the 'additional' array element to $message if applicable.
	 *
	 * @param $option_name
	 * @param $option_value
	 *
	 * @return string
	 */
	private function maybe_render_additional_message( $option_name, $option_value ) {
		$additional_message_html = '';
		$hooks                   = new Hooks( false );

		if ( $option_name === 'proxy_enabled' && $option_value !== '' ) {
			$additional_message_html = $hooks->render_hook_field( Page::PROXY_WARNING_HOOK );
		}

		if ( $option_name === 'enable_analytics_dashboard' && $option_value !== '' ) {
			$additional_message_html = $hooks->render_hook_field( Page::ENABLE_ANALYTICS_DASH_NOTICE );
		}

		if ( $option_name === 'api_token' && $option_value === '' ) {
			$additional_message_html = $hooks->render_hook_field( Page::API_TOKEN_MISSING_HOOK );
		}

		return $additional_message_html;
	}

	/**
	 * Removes the plausible_analytics_wizard_done row from the wp_options table, effectively displaying the wizard on next page load.
	 *
	 * @return void
	 */
	public function show_wizard() {
		$request_data = $this->clean( $_REQUEST );

		if ( ! current_user_can( 'manage_options' ) || wp_verify_nonce( $request_data['_nonce'], 'plausible_analytics_show_wizard' ) < 1 ) {
			// Only show this in the admin's message channel when it's an admin's request that failed.
			if ( current_user_can( 'manage_options' ) ) {
				Messages::set_error( __( 'Not allowed.', 'plausible-analytics' ) );
			}

			wp_send_json_error( null, 403 );
		}

		delete_option( 'plausible_analytics_wizard_done' );

		$this->maybe_handle_redirect( $request_data['redirect'] );

		wp_send_json_success();
	}

	/**
	 * Save Admin Settings
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function toggle_option() {
		// Sanitize all the post-data before using.
		$post_data = $this->clean( $_POST );
		$settings  = Helpers::get_settings();

		if ( ! current_user_can( 'manage_options' ) || wp_verify_nonce( $post_data['_nonce'], 'plausible_analytics_toggle_option' ) < 1 ) {
			wp_send_json_error( __( 'Not allowed.', 'plausible-analytics' ), 403 );
		}

		if ( $post_data['is_list'] ) {
			/**
			 * Toggle lists.
			 */
			if ( $post_data['toggle_status'] === 'on' ) {
				// If the toggle is on, store the value under a new key.
				if ( ! in_array( $post_data['option_value'], $settings[ $post_data['option_name'] ] ) ) {
					$settings[ $post_data['option_name'] ][] = $post_data['option_value'];
				}
			} else {
				// If the toggle is off, find the key by its value and unset it.
				if ( ( $key = array_search( $post_data['option_value'], $settings[ $post_data['option_name'] ] ) ) !== false ) {
					unset( $settings[ $post_data['option_name'] ][ $key ] );
				}
			}
		} else {
			/**
			 * Single toggles.
			 */
			$settings[ $post_data['option_name'] ] = $post_data['toggle_status'];
		}

		// Update all the options to plausible settings.
		update_option( 'plausible_analytics_settings', $settings );

		/**
		 * Allow devs to perform additional actions.
		 */
		do_action( 'plausible_analytics_settings_saved', $settings );

		$option_label  = $post_data['option_label'];
		$toggle_status = $post_data['toggle_status'] === 'on' ? __( 'enabled', 'plausible-analytics' ) : __( 'disabled', 'plausible-analytics' );
		$message       = apply_filters(
			'plausible_analytics_toggle_option_success_message',
			sprintf( '%s %s.', $option_label, $toggle_status ),
			$post_data['option_name'],
			$post_data['toggle_status']
		);

		Messages::set_success( $message );

		$additional = $this->maybe_render_additional_message( $post_data['option_name'], $post_data['toggle_status'] );

		Messages::set_additional( $additional, $post_data['option_name'] );

		wp_send_json_success( null, 200 );
	}
}
