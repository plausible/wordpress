<?php
/**
 * Plausible Analytics | Integrations | Gravity Forms.
 *
 * @since      2.6.6
 * @package    WordPress
 * @subpackage Plausible Analytics
 */

namespace Plausible\Analytics\WP\Integrations;

use Plausible\Analytics\WP\EnhancedMeasurements;
use Plausible\Analytics\WP\Helpers;
use Plausible\Analytics\WP\Integrations;
use Plausible\Analytics\WP\Proxy;

class GravityForms {
	/**
	 * @var array Custom Event Goals used to track Events in Gravity Forms.
	 */
	public $event_goals = [];

	/**
	 * Build class.
	 *
	 * @param bool $init
	 */
	public function __construct( $init = true ) {
		/**
		 * This name identifies the goal in Plausible Analytics, so it must never change and is deliberately not
		 * translatable. @see https://github.com/plausible/wordpress/issues/326
		 */
		$this->event_goals = [
			'purchase' => 'GF Complete Purchase',
		];

		$this->init( $init );
	}

	/**
	 * Action & filter hooks.
	 *
	 * @param bool $init
	 *
	 * @return void
	 */
	private function init( $init ) {
		if ( ! $init ) {
			return;
		}

		/** @see \GFPaymentAddOn::confirmation() runs on priority 20. */
		add_filter( 'gform_confirmation', [ $this, 'track_purchase' ], 100, 3 );
	}

	/**
	 * Tracks a completed one-time payment from Gravity Forms' payment add-ons, when the confirmation is shown.
	 *
	 * @filter gform_confirmation
	 *
	 * @param string|array $confirmation The confirmation message, or an array containing the URL to redirect to.
	 * @param array        $form
	 * @param array        $entry
	 *
	 * @return string|array
	 */
	public function track_purchase( $confirmation, $form, $entry ) {
		// Not for user roles that aren't tracked. @see Helpers::is_current_user_tracked()
		if ( empty( $entry['id'] ) || ! Helpers::is_current_user_tracked() ) {
			return $confirmation;
		}

		// The payment might've been completed after $entry was loaded.
		$entry = \GFAPI::get_entry( $entry['id'] );

		if ( is_wp_error( $entry ) || ! $this->is_purchase( $entry ) ) {
			return $confirmation;
		}

		global $wpdb;

		// Only one of two overlapping requests may send the event. MySQL frees the lock if a request dies, so it never
		// expires or gets taken over. Lock names are shared by every site on the database server, hence the hash.
		$lock = 'plausible_gf_' . md5( DB_NAME . $wpdb->prefix . $entry['id'] );

		$claim = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) );

		// NULL is a database error, '0' means another request holds the lock. The SQLite drop-in returns '1=1', so don't require '1'.
		if ( null === $claim || '0' === $claim ) {
			return $confirmation;
		}

		// Don't track on page reload.
		if ( ! gform_get_meta( $entry['id'], Integrations::PURCHASE_TRACKED_META_KEY ) ) {
			$proxy = new Proxy( false );

			$response = $proxy->do_request(
				$this->event_goals['purchase'],
				null,
				$entry['source_url'],
				[
					EnhancedMeasurements::ECOMMERCE_REVENUE => [
						'amount'   => (string) $entry['payment_amount'],
						'currency' => $entry['currency'],
					],
				]
			);

			$code = (int) wp_remote_retrieve_response_code( $response );

			// A failed request isn't marked, so the next reload tries again.
			if ( $code >= 200 && $code < 300 ) {
				gform_update_meta( $entry['id'], Integrations::PURCHASE_TRACKED_META_KEY, true );
			}
		}

		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );

		return $confirmation;
	}

	/**
	 * Checks if a one-time payment (transaction type 1, subscriptions are 2) was completed for this entry.
	 *
	 * @param array $entry
	 *
	 * @return bool
	 */
	private function is_purchase( $entry ) {
		return $entry['payment_status'] === 'Paid' && (int) $entry['transaction_type'] === 1 && (float) $entry['payment_amount'] > 0;
	}
}
