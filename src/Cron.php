<?php
/**
 * Plausible Analytics | Cron.
 *
 * @since      1.3.0
 * @package    WordPress
 * @subpackage Plausible Analytics
 */

namespace Plausible\Analytics\WP;

use WpOrg\Requests\Exception\InvalidArgument;
use Exception;

class Cron {
	/**
	 * Cron job handle
	 *
	 * @var string
	 */
	const TASK_NAME = 'plausible_analytics_update_js';

	/**
	 * Option holding the domain of the Plausible site each API token belongs to, per language domain key.
	 *
	 * @var string
	 */
	const DATA_DOMAINS_OPTION = 'plausible_analytics_data_domains';

	/**
	 * Returns the domains Plausible returned for the current API tokens, per language domain key. Domains stored for a
	 * token that has since been replaced are left out.
	 *
	 * @return array
	 */
	public static function get_data_domains() {
		$stored  = (array) get_option( self::DATA_DOMAINS_OPTION, [] );
		$tokens  = Helpers::get_settings()['api_token'];
		$domains = [];

		foreach ( $stored as $key => $entry ) {
			if ( ! empty( $tokens[ $key ] ) && isset( $entry['token'], $entry['domain'] ) && $entry['token'] === self::hash_token( $tokens[ $key ] ) ) {
				$domains[ $key ] = $entry['domain'];
			}
		}

		return $domains;
	}

	/**
	 * Identifies a token in the stored domains, without storing the token itself again.
	 *
	 * @param string $token
	 *
	 * @return string
	 */
	private static function hash_token( $token ) {
		return md5( (string) $token );
	}

	/**
	 * Build class
	 *
	 * @return void
	 * @throws InvalidArgument
	 * @throws Exception
	 */
	public function __construct() {
		$this->init();
	}

	/**
	 * Run
	 *
	 * @return void
	 * @throws InvalidArgument
	 * @throws Exception
	 */
	private function init() {
		$this->maybe_download();

		// Settings saves also run this class, so the API is only asked for the domains in the (background) cron.
		if ( wp_doing_cron() ) {
			$this->update_data_domains();
		}
	}

	/**
	 * Stores the domain of the Plausible site each API token belongs to, so a Domain Name setting that doesn't match
	 * it (anymore) can be pointed out.
	 *
	 * @return void
	 */
	private function update_data_domains() {
		$previous     = self::get_data_domains();
		$data_domains = [];

		foreach ( Helpers::get_settings()['api_token'] as $key => $token ) {
			if ( empty( $token ) ) {
				continue;
			}

			$client = ( new ClientFactory( $token, $key ) )->build();

			if ( ! $client instanceof Client ) {
				continue; // @codeCoverageIgnore
			}

			$data_domain = $client->get_data_domain();

			// Keeps the last known domain of this token when the API can't be reached.
			if ( empty( $data_domain ) ) {
				$data_domain = $previous[ $key ] ?? '';
			}

			if ( ! empty( $data_domain ) ) {
				$data_domains[ $key ] = [ 'token' => self::hash_token( $token ), 'domain' => $data_domain ];
			}
		}

		update_option( self::DATA_DOMAINS_OPTION, $data_domains );
	}

	/**
	 * Download the plausible.js file if the Proxy is enabled and downloads it to the uploads directory with an alias.
	 *
	 * @return bool
	 * @throws InvalidArgument
	 * @throws Exception
	 */
	private function maybe_download() {
		if ( ! Helpers::proxy_enabled() ) {
			return false;
		}

		$settings = Helpers::get_settings();
		$tokens   = $settings['api_token'];
		$success  = true;

		foreach ( $tokens as $key => $token ) {
			if ( empty( $token ) ) {
				continue;
			}

			// Force the language domain key for this iteration so get_filename() / get_api_token() resolve correctly.
			$force_key = function () use ( $key ) {
				return $key;
			};

			add_filter( 'plausible_analytics_current_language_domain_key', $force_key );

			$remote = Helpers::get_js_url();
			$local  = Helpers::get_js_path();

			if ( ! $remote || ! $local ) {
				$success = false;
			} elseif ( ! $this->download_file( $remote, $local ) ) {
				$success = false;
			}

			remove_filter( 'plausible_analytics_current_language_domain_key', $force_key );
		}

		return $success;
	}

	/**
	 * Downloads a remote file to this server.
	 *
	 * @since 1.3.0
	 *
	 * @param string $remote_file Full URL to file to download.
	 *
	 * @param string $local_file  Absolute path to where to store the $remote_file.
	 *
	 * @return bool True when successful. False if it fails.
	 * @throws InvalidArgument
	 *
	 * @throws Exception
	 */
	private function download_file( $remote_file, $local_file ) {
		$file_contents = wp_remote_get( $remote_file );

		if ( is_wp_error( $file_contents ) || wp_remote_retrieve_response_code( $file_contents ) !== 200 ) {
			return false; // @codeCoverageIgnore
		}

		/**
		 * Some servers don't do a full overwrite if file already exists, so we delete it first.
		 */
		if ( file_exists( $local_file ) ) {
			wp_delete_file( $local_file );
		}

		$write = file_put_contents( $local_file, wp_remote_retrieve_body( $file_contents ) );

		return $write > 0;
	}
}
