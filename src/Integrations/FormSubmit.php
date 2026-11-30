<?php
/**
 * Plausible Analytics | Integrations | Form Submissions.
 * @since      2.2.0
 * @package    WordPress
 * @subpackage Plausible Analytics
 */

namespace Plausible\Analytics\WP\Integrations;

use Plausible\Analytics\WP\Helpers;
use Plausible\Analytics\WP\Proxy;

class FormSubmit {
	/**
	 * Build class.
	 *
	 * @codeCoverageIgnore
	 */
	public function __construct() {
		$this->init();
	}

	/**
	 * Init
	 *
	 * @return void
	 *
	 * @codeCoverageIgnore
	 */
	private function init() {
		/**
		 * Adds required JS and classes.
		 */
		add_action( 'wp_enqueue_scripts', [ $this, 'add_js' ], 1 );
		/**
		 * Contact Form 7 doesn't respect JS' checkValidity() function, so this is a custom compatibility fix.
		 */
		add_filter( 'wpcf7_validate', [ $this, 'maybe_track_submission' ], 10, 2 );
		/**
		 * Gravity Forms contains its own form submission handler, so this is a custom compatibility fix.
		 */
		add_action( 'gform_after_submission', [ $this, 'track_gravity_forms_submission' ], 10 );
	}

	/**
	 * Enqueues the required JavaScript for form submissions integration.
	 * @return void
	 *
	 * @codeCoverageIgnore because there's nothing to test here.
	 */
	public function add_js() {
		if ( ! Helpers::main_script_is_initialized() ) {
			return;
		}

		wp_register_script(
			'plausible-form-submit-integration',
			PLAUSIBLE_ANALYTICS_PLUGIN_URL . 'assets/dist/js/plausible-form-submit-integration.js',
			[ 'plausible-analytics' ],
			filemtime( PLAUSIBLE_ANALYTICS_PLUGIN_DIR . 'assets/dist/js/plausible-form-submit-integration.js' ),
			[ 'in_footer' => true ],
		);

		wp_localize_script(
			'plausible-form-submit-integration',
			'plausible_analytics_i18n',
			// The goal's name, which is deliberately not translatable. @see Provisioning::__construct()
			[ 'form_completions' => 'WP Form Completions', ]
		);

		wp_enqueue_script( 'plausible-form-submit-integration' );
	}

	/**
	 * Tracks the form submission if CF7 says it's valid.
	 *
	 * @filter             wpcf7_validate
	 *
	 * @param \WPCF7_Validation $result Form submission result object containing validation results.
	 * @param array             $tags   Array of tags associated with the form fields.
	 *
	 * @return \WPCF7_Validation
	 */
	public function maybe_track_submission( $result, $tags ) {
		$invalid_fields = $result->get_invalid_fields();

		if ( empty( $invalid_fields ) ) {
			$uri = $this->get_cf7_submission_path();

			if ( $uri ) {
				$this->track_submission( $uri );
			}
		}

		return $result;
	}

	/**
	 * Returns the path of the page containing the CF7 form. Falls back to the referer when the form isn't rendered inside
	 * a publicly viewable post (e.g. in a widget), where CF7 sends 0 as the container post.
	 *
	 * @return string Empty if the path can't be determined.
	 */
	private function get_cf7_submission_path() {
		$post_id = absint( $_POST['_wpcf7_container_post'] ?? 0 );
		$post    = $post_id ? get_post( $post_id ) : null;

		if ( $post && is_post_publicly_viewable( $post ) ) {
			return '/' . $post->post_name . '/';
		}

		return (string) wp_parse_url( (string) wp_get_raw_referer(), PHP_URL_PATH );
	}

	/**
	 * Track submission using the Proxy.
	 *
	 * @param $uri
	 *
	 * @return void
	 *
	 * @codeCoverageIgnore because we can't test XHR requests here.
	 */
	private function track_submission( $uri ) {
		// Not for user roles that aren't tracked. @see Helpers::is_current_user_tracked()
		if ( ! Helpers::is_current_user_tracked() ) {
			return;
		}

		$proxy = new Proxy( false );

		$proxy->do_request(
			'WP Form Completions',
			null,
			null,
			[ 'path' => $uri ]
		);
	}

	/**
	 * Compatibility fix for Gravity Forms.
	 *
	 * @action             gform_after_submission
	 *
	 * @param $form
	 * @param $entry
	 *
	 * @return void
	 *
	 * @codeCoverageIgnore because we can't test XHR requests here.
	 */
	public function track_gravity_forms_submission( $form ) {
		$uri = str_replace( home_url(), '', $form['source_url'] ) ?? '';

		if ( empty( $uri ) ) {
			return;
		}

		$this->track_submission( $uri );
	}
}
