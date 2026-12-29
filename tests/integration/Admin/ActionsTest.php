<?php
/**
 * @package Plausible Analytics Integration Tests - Admin Actions
 */

namespace Plausible\Analytics\Tests\Integration\Admin;

use Exception;
use Plausible\Analytics\Tests\TestCase;
use Plausible\Analytics\WP\Admin\Actions;
use Plausible\Analytics\WP\Cron;
use Plausible\Analytics\WP\Helpers;
use Plausible\Analytics\WP\Setup;

class ActionsTest extends TestCase {
	/**
	 * @var mixed $wizard_done
	 */
	private $wizard_done;

	/**
	 * Start every test as an admin who hasn't finished the wizard.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		$this->wizard_done = get_option( 'plausible_analytics_wizard_done' );

		delete_option( 'plausible_analytics_wizard_done' );
		delete_transient( Actions::REDIRECT_TRANSIENT );
		wp_set_current_user( 1 );

		// Throw instead of exiting, so the redirect target can be checked.
		add_filter( 'wp_redirect', [ $this, 'throw_redirect' ] );
	}

	/**
	 * @return void
	 */
	public function tear_down() {
		remove_filter( 'wp_redirect', [ $this, 'throw_redirect' ] );
		delete_transient( Actions::REDIRECT_TRANSIENT );
		$this->wizard_done === false ? delete_option( 'plausible_analytics_wizard_done' ) : update_option( 'plausible_analytics_wizard_done', $this->wizard_done );
		wp_set_current_user( 0 );
		unset( $_GET['page'], $_GET['activate-multi'] );

		parent::tear_down();
	}

	/**
	 * @param string $location
	 *
	 * @return void
	 * @throws Exception
	 */
	public function throw_redirect( $location ) {
		throw new Exception( $location );
	}

	/**
	 * @see Setup::set_wizard_redirect()
	 * @return void
	 */
	public function testActivationSetsRedirect() {
		$setup = new Setup();

		$setup->set_wizard_redirect( true );

		$this->assertFalse( get_transient( Actions::REDIRECT_TRANSIENT ) );

		$setup->set_wizard_redirect();

		$this->assertNotEmpty( get_transient( Actions::REDIRECT_TRANSIENT ) );
	}

	/**
	 * @see Actions::maybe_redirect_to_wizard()
	 * @return void
	 */
	public function testNoRedirectWithoutActivation() {
		( new Actions() )->maybe_redirect_to_wizard();

		$this->addToAssertionCount( 1 );
	}

	/**
	 * @see Actions::maybe_redirect_to_wizard()
	 * @return void
	 */
	public function testRedirectsOnceAfterActivation() {
		set_transient( Actions::REDIRECT_TRANSIENT, true, MINUTE_IN_SECONDS );

		$location = '';

		try {
			( new Actions() )->maybe_redirect_to_wizard();
		} catch ( Exception $e ) {
			$location = $e->getMessage();
		}

		$this->assertStringContainsString( 'options-general.php?page=plausible_analytics#welcome_slide', $location );
		$this->assertFalse( get_transient( Actions::REDIRECT_TRANSIENT ) );

		// The second admin page load isn't redirected anymore.
		( new Actions() )->maybe_redirect_to_wizard();
	}

	/**
	 * @see Actions::maybe_redirect_to_wizard()
	 * @return void
	 */
	public function testNoRedirectOnBulkActivation() {
		set_transient( Actions::REDIRECT_TRANSIENT, true, MINUTE_IN_SECONDS );

		$_GET['activate-multi'] = 'true';

		( new Actions() )->maybe_redirect_to_wizard();

		$this->assertFalse( get_transient( Actions::REDIRECT_TRANSIENT ) );
	}

	/**
	 * @see Actions::show_wizard_notice()
	 * @return void
	 */
	public function testWizardNoticeUntilWizardIsDone() {
		$actions = new Actions();

		ob_start();
		$actions->show_wizard_notice();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'options-general.php?page=plausible_analytics#welcome_slide', $output );

		$_GET['page'] = 'plausible_analytics';

		ob_start();
		$actions->show_wizard_notice();
		$this->assertEmpty( ob_get_clean() );

		unset( $_GET['page'] );
		update_option( 'plausible_analytics_wizard_done', true );

		ob_start();
		$actions->show_wizard_notice();
		$this->assertEmpty( ob_get_clean() );
	}

	/**
	 * @see Actions::show_domain_mismatch_notice()
	 * @return void
	 */
	public function testDomainMismatchNotice() {
		$actions = new Actions();
		$domains = function ( $settings ) {
			$settings['domain_name'] = [ 'default' => 'test.dev', 'es' => 'es.test.dev' ];
			$settings['api_token']   = [ 'default' => 'token', 'es' => 'token-es' ];

			return $settings;
		};

		add_filter( 'plausible_analytics_settings', $domains );

		try {
			ob_start();
			$actions->show_domain_mismatch_notice();
			$this->assertEmpty( ob_get_clean() );

			update_option( Cron::DATA_DOMAINS_OPTION, [ 'default' => [ 'token' => md5( 'token' ), 'domain' => 'WWW.test.dev' ] ] );

			ob_start();
			$actions->show_domain_mismatch_notice();
			$this->assertEmpty( ob_get_clean() );

			// Domains of a replaced token are ignored.
			update_option( Cron::DATA_DOMAINS_OPTION, [ 'es' => [ 'token' => md5( 'old-token-es' ), 'domain' => 'renamed.dev' ] ] );

			ob_start();
			$actions->show_domain_mismatch_notice();
			$this->assertEmpty( ob_get_clean() );

			update_option(
				Cron::DATA_DOMAINS_OPTION,
				[
					'default' => [ 'token' => md5( 'token' ), 'domain' => 'test.dev' ],
					'es'      => [ 'token' => md5( 'token-es' ), 'domain' => 'renamed.dev' ],
				]
			);

			ob_start();
			$actions->show_domain_mismatch_notice();
			$output = ob_get_clean();

			$this->assertStringContainsString( 'Your Plausible Analytics API token is for a different site than your Domain Name.', $output );
			$this->assertStringContainsString( 'href="' . admin_url( 'options-general.php?page=plausible_analytics' ) . '"', $output );
			$this->assertSame( 1, substr_count( $output, 'notice-warning' ) );

			// Mismatches in several languages show one notice.
			update_option(
				Cron::DATA_DOMAINS_OPTION,
				[
					'default' => [ 'token' => md5( 'token' ), 'domain' => 'renamed.dev' ],
					'es'      => [ 'token' => md5( 'token-es' ), 'domain' => 'renamed.dev' ],
				]
			);

			ob_start();
			$actions->show_domain_mismatch_notice();
			$this->assertSame( 1, substr_count( ob_get_clean(), 'notice-warning' ) );

			wp_set_current_user( 0 );

			ob_start();
			$actions->show_domain_mismatch_notice();
			$this->assertEmpty( ob_get_clean() );
		} finally {
			remove_filter( 'plausible_analytics_settings', $domains );
			delete_option( Cron::DATA_DOMAINS_OPTION );
		}
	}

	/**
	 * @see Actions::maybe_refresh_data_domains()
	 * @return void
	 */
	public function testRefreshDataDomainsOnTokenChange() {
		$actions  = new Actions();
		$settings = [ 'domain_name' => [ 'default' => 'test.dev' ], 'api_token' => [ 'default' => 'abc' ] ];

		wp_clear_scheduled_hook( Cron::TASK_NAME );

		try {
			$actions->maybe_refresh_data_domains( $settings, [ 'domain_name' => [ 'default' => 'renamed.dev' ] ] + $settings );

			$this->assertFalse( wp_next_scheduled( Cron::TASK_NAME ) );

			$actions->maybe_refresh_data_domains( $settings, [ 'api_token' => [ 'default' => 'def' ] ] + $settings );

			$this->assertNotFalse( wp_next_scheduled( Cron::TASK_NAME ) );
		} finally {
			wp_clear_scheduled_hook( Cron::TASK_NAME );
		}
	}

	/**
	 * The PLAUSIBLE_SELF_HOSTED_DOMAIN constant is stored as the Domain name setting, and the old instance's Tracker ID is
	 * removed.
	 *
	 * @see Actions::sync_self_hosted_domain()
	 * @return void
	 */
	public function testSyncSelfHostedDomain() {
		$settings = get_option( 'plausible_analytics_settings' );

		Helpers::update_setting( 'self_hosted_domain', 'old.example.com' );
		update_option( 'plausible_analytics_tracker_id', [ 'default' => 'pa-old' ] );

		try {
			( new Actions() )->sync_self_hosted_domain( 'new.example.com' );

			$this->assertEquals( 'new.example.com', Helpers::get_settings()['self_hosted_domain'] );
			$this->assertFalse( get_option( 'plausible_analytics_tracker_id' ) );
		} finally {
			update_option( 'plausible_analytics_settings', $settings );
			delete_option( 'plausible_analytics_tracker_id' );
		}
	}

	/**
	 * Nothing changes when the constant isn't set or already matches the setting.
	 *
	 * @see Actions::sync_self_hosted_domain()
	 * @return void
	 */
	public function testSyncSelfHostedDomainWithoutChanges() {
		$settings = get_option( 'plausible_analytics_settings' );

		Helpers::update_setting( 'self_hosted_domain', 'old.example.com' );
		update_option( 'plausible_analytics_tracker_id', [ 'default' => 'pa-old' ] );

		try {
			( new Actions() )->sync_self_hosted_domain( '' );
			( new Actions() )->sync_self_hosted_domain( 'old.example.com' );
			// Without the constant, the admin_init callback doesn't change anything either.
			( new Actions() )->maybe_sync_self_hosted_domain();

			$this->assertEquals( 'old.example.com', Helpers::get_settings()['self_hosted_domain'] );
			$this->assertEquals( [ 'default' => 'pa-old' ], get_option( 'plausible_analytics_tracker_id' ) );
		} finally {
			update_option( 'plausible_analytics_settings', $settings );
			delete_option( 'plausible_analytics_tracker_id' );
		}
	}
}
