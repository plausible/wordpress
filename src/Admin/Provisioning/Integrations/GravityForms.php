<?php
/**
 * Plausible Analytics | Provisioning | Integrations | Gravity Forms
 * @since      2.6.6
 * @package    WordPress
 * @subpackage Plausible Analytics
 */

namespace Plausible\Analytics\WP\Admin\Provisioning\Integrations;

use Plausible\Analytics\WP\Admin\Provisioning;
use Plausible\Analytics\WP\EnhancedMeasurements;
use Plausible\Analytics\WP\Integrations;

class GravityForms {
	/**
	 * @var Provisioning\Integrations $integrations
	 */
	private $integrations;

	/**
	 * Build class.
	 */
	public function __construct( $integrations ) {
		$this->integrations = $integrations;

		$this->init();
	}

	/**
	 * Action and filter hooks.
	 *
	 * @return void
	 */
	private function init() {
		add_action( 'update_option_plausible_analytics_settings', [ $this, 'maybe_create_gravity_forms_goal' ], 10, 2 );
		add_action( 'update_option_plausible_analytics_settings', [ $this, 'maybe_delete_gravity_forms_goal' ], 11, 2 );
	}

	/**
	 * Creates the purchase goal if Ecommerce revenue is enabled and Gravity Forms is active. There's no funnel, because
	 * a purchase is the only event that's tracked.
	 *
	 * @param array $old_settings The previous settings before the update.
	 * @param array $settings     The updated settings array.
	 *
	 * @return void
	 */
	public function maybe_create_gravity_forms_goal( $old_settings, $settings ) {
		if ( ! EnhancedMeasurements::is_enabled( EnhancedMeasurements::ECOMMERCE_REVENUE, $settings['enhanced_measurements'] ) || ! Integrations::is_gravity_forms_active() ) {
			return;
		}

		$gravity_forms = new Integrations\GravityForms( false );

		$this->integrations->create_purchase_goal( $gravity_forms->event_goals['purchase'], get_option( 'rg_gforms_currency' ) ?: 'USD' );
	}

	/**
	 * Deletes the purchase goal if Ecommerce revenue is disabled.
	 *
	 * @param array $old_settings The previous settings before the update.
	 * @param array $settings     The current updated settings.
	 *
	 * @return void
	 */
	public function maybe_delete_gravity_forms_goal( $old_settings, $settings ) {
		$enhanced_measurements = $settings['enhanced_measurements'] ?? [];

		if ( ! is_array( $enhanced_measurements ) ) {
			$enhanced_measurements = [];
		}

		$enhanced_measurements = array_filter( $enhanced_measurements );

		if ( EnhancedMeasurements::is_enabled( EnhancedMeasurements::ECOMMERCE_REVENUE, $enhanced_measurements ) ) {
			return;
		}

		$this->integrations->delete_integration_goals( new Integrations\GravityForms( false ) );
	}
}
