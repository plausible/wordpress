<?php
/**
 * @package Plausible Analytics Integration Tests - Admin Actions
 */

namespace Plausible\Analytics\Tests\Integration\Admin;

use Exception;
use Plausible\Analytics\Tests\TestCase;
use Plausible\Analytics\WP\Admin\Actions;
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
}
