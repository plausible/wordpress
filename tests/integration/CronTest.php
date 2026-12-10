<?php
/**
 * @package Plausible Analytics Integration Tests - Cron
 */

namespace Plausible\Analytics\Tests\Integration;

use Plausible\Analytics\Tests\TestCase;
use Plausible\Analytics\WP\Cron;

class CronTest extends TestCase {
	/**
	 * Points the API at a closed port, so every request fails right away.
	 *
	 * @param array $settings
	 *
	 * @return array
	 */
	public function setUnreachableApi( $settings ) {
		$settings['self_hosted_domain'] = '127.0.0.1:9';
		$settings['api_token']          = [ 'default' => 'plausible-plugin-test', 'es' => 'plausible-plugin-test-es' ];

		return $settings;
	}

	/**
	 * @see Cron::update_data_domains()
	 * @return void
	 */
	public function testDataDomainsAreOnlyUpdatedInCron() {
		add_filter( 'plausible_analytics_settings', [ $this, 'setUnreachableApi' ] );
		update_option( Cron::DATA_DOMAINS_OPTION, [ 'default' => 'renamed.dev', 'nl' => 'removed.dev' ] );

		try {
			// Settings saves don't make API requests for the domains.
			new Cron();

			$this->assertEquals( [ 'default' => 'renamed.dev', 'nl' => 'removed.dev' ], get_option( Cron::DATA_DOMAINS_OPTION ) );

			add_filter( 'wp_doing_cron', '__return_true' );

			// Known domains are kept when the API can't be reached, domains of removed tokens aren't.
			new Cron();

			$this->assertEquals( [ 'default' => 'renamed.dev' ], get_option( Cron::DATA_DOMAINS_OPTION ) );
		} finally {
			remove_filter( 'wp_doing_cron', '__return_true' );
			remove_filter( 'plausible_analytics_settings', [ $this, 'setUnreachableApi' ] );
			delete_option( Cron::DATA_DOMAINS_OPTION );
		}
	}
}
