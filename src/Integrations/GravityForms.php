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
	 * Tracks a one-time payment made through any of Gravity Forms' payment add-ons.
	 *
	 * The confirmation is used, because it's handled in the visitor's own request, also when they return from an external
	 * payment page. The payment hooks can be triggered by the gateway's webhooks, which can't be linked to a visit. The
	 * event is sent from the server, because nothing is rendered when the confirmation is a redirect.
	 *
	 * Subscriptions aren't tracked, because the amount that was charged (e.g. with a trial or setup fee) isn't known yet.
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

		// Don't track on page reload.
		if ( gform_get_meta( $entry['id'], Integrations::PURCHASE_TRACKED_META_KEY ) ) {
			return $confirmation;
		}

		gform_update_meta( $entry['id'], Integrations::PURCHASE_TRACKED_META_KEY, true );

		$proxy = new Proxy( false );

		$proxy->do_request(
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
