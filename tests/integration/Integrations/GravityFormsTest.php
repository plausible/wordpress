<?php
/**
 * Plausible Analytics | Gravity Forms
 */

namespace Plausible\Analytics\Tests\Integration\Integrations;

use GFAPI;
use Plausible\Analytics\Tests\TestCase;
use Plausible\Analytics\WP\Integrations;
use Plausible\Analytics\WP\Integrations\GravityForms;
use WP_Error;
use function Brain\Monkey\Functions\when;

class GravityFormsTest extends TestCase {
	/**
	 * @var array The events that would have been sent to Plausible Analytics.
	 */
	private $sent = [];

	/**
	 * @var array The entry meta, keyed by entry ID and meta key.
	 */
	private $meta = [];

	/**
	 * @var int|WP_Error The response Plausible Analytics gives to the next events.
	 */
	private $response_code = 202;

	/**
	 * @return void
	 */
	protected function set_up() {
		parent::set_up();

		require_once PLAUSIBLE_TESTS_ROOT . 'GFAPI.php';

		$this->sent          = [];
		$this->response_code = 202;
		$this->meta     = [];
		GFAPI::$entries = [];

		when( 'gform_get_meta' )->alias(
			function ( $entry_id, $key ) {
				return $this->meta[ $entry_id ][ $key ] ?? false;
			}
		);
		when( 'gform_update_meta' )->alias(
			function ( $entry_id, $key, $value ) {
				$this->meta[ $entry_id ][ $key ] = $value;
			}
		);

		when( 'gform_delete_meta' )->alias(
			function ( $entry_id, $key ) {
				unset( $this->meta[ $entry_id ][ $key ] );
			}
		);

		add_filter( 'pre_http_request', [ $this, 'capture_event' ], 10, 3 );
	}

	/**
	 * @return void
	 */
	protected function tear_down() {
		remove_filter( 'pre_http_request', [ $this, 'capture_event' ] );
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * Records events instead of sending them.
	 *
	 * @param false|array $response
	 * @param array       $args
	 * @param string      $url
	 *
	 * @return false|array
	 */
	public function capture_event( $response, $args, $url ) {
		if ( strpos( $url, '/api/event' ) === false ) {
			return $response;
		}

		$this->sent[] = json_decode( $args['body'], true );

		if ( is_wp_error( $this->response_code ) ) {
			return $this->response_code;
		}

		return [ 'headers' => [], 'body' => '', 'response' => [ 'code' => $this->response_code, 'message' => '' ], 'cookies' => [], 'filename' => null ];
	}

	/**
	 * Stores an entry and runs it through the confirmation.
	 *
	 * @param array        $entry        Overrides for a paid entry.
	 * @param string|array $confirmation
	 *
	 * @return string|array
	 */
	private function confirm( $entry = [], $confirmation = 'Thanks!' ) {
		$entry = array_merge(
			[
				'id'               => '7',
				'form_id'          => '1',
				'source_url'       => home_url( '/donate/' ),
				'currency'         => 'EUR',
				'payment_status'   => 'Paid',
				'payment_amount'   => '49.50',
				'transaction_type' => '1',
			],
			$entry
		);

		GFAPI::$entries[ $entry['id'] ] = $entry;

		return ( new GravityForms( false ) )->track_purchase( $confirmation, [ 'id' => 1 ], [ 'id' => $entry['id'] ] );
	}

	/**
	 * @see GravityForms::track_purchase()
	 * @return void
	 */
	public function testTrackPurchase() {
		$this->assertEquals( 'Thanks!', $this->confirm() );

		$this->assertCount( 1, $this->sent );
		$this->assertEquals( 'GF Complete Purchase', $this->sent[0]['n'] );
		$this->assertEquals( home_url( '/donate/' ), $this->sent[0]['u'] );
		$this->assertEquals( [ 'amount' => '49.50', 'currency' => 'EUR' ], $this->sent[0]['revenue'] );
	}

	/**
	 * Page and redirect confirmations never render on this site's form page, so they should be tracked and left as is.
	 *
	 * @see GravityForms::track_purchase()
	 * @return void
	 */
	public function testTrackPurchaseWithRedirectConfirmation() {
		$redirect = [ 'redirect' => 'https://example.com/thanks/' ];

		$this->assertEquals( $redirect, $this->confirm( [], $redirect ) );
		$this->assertCount( 1, $this->sent );
	}

	/**
	 * A visitor leaving for e.g. Stripe Checkout hasn't paid yet. The purchase is tracked once they return.
	 *
	 * @see GravityForms::track_purchase()
	 * @return void
	 */
	public function testTrackPurchaseAfterReturningFromGateway() {
		$this->confirm( [ 'payment_status' => 'Processing', 'payment_amount' => null ] );
		$this->assertEquals( [], $this->sent );

		$this->confirm();
		$this->assertCount( 1, $this->sent );
	}

	/**
	 * @see GravityForms::track_purchase()
	 * @return void
	 */
	public function testTrackPurchaseOnlyOnce() {
		$this->confirm();
		$this->confirm();

		$this->assertCount( 1, $this->sent );
		$this->assertNotEmpty( $this->meta['7'][ Integrations::PURCHASE_TRACKED_META_KEY ] );
	}

	/**
	 * @see GravityForms::track_purchase()
	 * @return void
	 */
	public function testTrackPurchaseAgainAfterFailedRequest() {
		foreach ( [ new WP_Error( 'http_request_failed', 'Timed out' ), 400, 500 ] as $failure ) {
			$this->sent          = [];
			$this->response_code = $failure;

			$this->assertEquals( 'Thanks!', $this->confirm() );
			$this->assertEmpty( $this->meta['7'] ?? [] );

			$this->response_code = 202;
			$this->confirm();
			$this->confirm();
			$this->assertCount( 2, $this->sent );

			$this->meta = [];
		}
	}

	/**
	 * @see GravityForms::track_purchase()
	 * @return void
	 */
	public function testTrackPurchaseSkipsEntryClaimedByAnotherRequest() {
		global $wpdb;

		// A second database connection stands in for the other request.
		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock  = 'plausible_gf_' . md5( DB_NAME . $wpdb->prefix . '7' );

		try {
			$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) );

			$this->assertEquals( 'Thanks!', $this->confirm() );
			$this->assertEquals( [], $this->sent );
			$this->assertEquals( [], $this->meta );
		} finally {
			// The other request dies without releasing its lock.
			$other->close();
		}

		$this->confirm();
		$this->assertCount( 1, $this->sent );

		// The lock is free again after sending.
		$this->assertSame( '1', $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', $lock ) ) );
	}

	/**
	 * @see GravityForms::track_purchase()
	 * @return void
	 */
	public function testTrackPurchaseSendsOnlyWhenLockQueryAnswers() {
		$answer = 'SELECT NULL';
		$filter = function ( $query ) use ( &$answer ) {
			return strpos( $query, 'GET_LOCK(' ) === false ? $query : $answer;
		};

		add_filter( 'query', $filter );

		try {
			// A database error.
			$this->confirm();
			$this->assertEquals( [], $this->sent );
			$this->assertEquals( [], $this->meta );

			// The SQLite drop-in's stand-in for GET_LOCK().
			$answer = "SELECT '1=1'";
			$this->confirm();
			$this->assertCount( 1, $this->sent );
		} finally {
			remove_filter( 'query', $filter );
		}
	}

	/**
	 * @see GravityForms::track_purchase()
	 * @return void
	 */
	public function testTrackPurchaseSkipsEntriesWithoutPurchase() {
		$entries = [
			'form without a payment' => [ 'payment_status' => null, 'payment_amount' => null, 'transaction_type' => null ],
			'failed payment'         => [ 'payment_status' => 'Failed' ],
			'authorized payment'     => [ 'payment_status' => 'Authorized' ],
			'free order'             => [ 'payment_amount' => '0.00' ],
			'active subscription'    => [ 'payment_status' => 'Active', 'transaction_type' => '2' ],
			'paid subscription'      => [ 'transaction_type' => '2' ],
		];

		foreach ( $entries as $name => $entry ) {
			$this->assertEquals( 'Thanks!', $this->confirm( $entry ), $name );
			$this->assertEquals( [], $this->sent, $name );
			$this->assertEquals( [], $this->meta, $name );
		}
	}

	/**
	 * Gravity Forms passes an empty entry when e.g. a spam filter aborts the submission.
	 *
	 * @see GravityForms::track_purchase()
	 * @return void
	 */
	public function testTrackPurchaseWithoutEntry() {
		$class = new GravityForms( false );

		$this->assertEquals( 'Thanks!', $class->track_purchase( 'Thanks!', [ 'id' => 1 ], null ) );
		$this->assertEquals( 'Thanks!', $class->track_purchase( 'Thanks!', [ 'id' => 1 ], [ 'id' => 999 ] ) );
		$this->assertEquals( [], $this->sent );
	}

	/**
	 * @see GravityForms::track_purchase()
	 * @return void
	 */
	public function testTrackPurchaseSkipsUntrackedRoles() {
		$user_id = wp_insert_user( [ 'user_login' => 'pa_gf_' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'administrator' ] );

		try {
			wp_set_current_user( $user_id );
			$this->confirm();
			$this->assertEquals( [], $this->sent );

			add_filter( 'plausible_analytics_settings', [ $this, 'enableAdministratorTracking' ] );
			$this->confirm();
			$this->assertCount( 1, $this->sent );
		} finally {
			remove_filter( 'plausible_analytics_settings', [ $this, 'enableAdministratorTracking' ] );
			wp_delete_user( $user_id );
		}
	}
}
