<?php
/**
 * @package Plausible Analytics Integration Tests - Integrations > WooCommerce
 */

namespace Plausible\Analytics\Tests\Integration;

use AllowDynamicProperties;
use Plausible\Analytics\Tests\TestCase;
use Plausible\Analytics\WP\Integrations\WooCommerce;
use function Brain\Monkey\Functions\when;

#[AllowDynamicProperties]
class WooCommerceTest extends TestCase {
	/**
	 * The event names identify the goals in Plausible, so a translation must never change them.
	 *
	 * @see https://github.com/plausible/wordpress/issues/326
	 * @return void
	 */
	public function testEventGoalsAreNotTranslated() {
		when( 'wc_get_permalink_structure' )->justReturn( [ 'product_base' => 'product' ] );

		$translate = function ( $translation, $text, $domain ) {
			return $domain === 'plausible-analytics' ? "Traduit : $text" : $translation;
		};

		add_filter( 'gettext', $translate, 10, 3 );

		try {
			$this->assertEquals(
				[
					'view-product'     => 'Visit /product*',
					'add-to-cart'      => 'Woo Add to Cart',
					'remove-from-cart' => 'Woo Remove from Cart',
					'checkout'         => 'Woo Start Checkout',
					'purchase'         => 'Woo Complete Purchase',
				],
				( new WooCommerce( false ) )->event_goals
			);
		} finally {
			remove_filter( 'gettext', $translate );
		}
	}

	/**
	 * @see WooCommerce::track_entered_checkout()
	 * @return void
	 */
	public function testTrackEnteredCheckout() {
		$this->enqueueMainScript();
		when( 'is_checkout' )->justReturn( true );
		when( 'is_wc_endpoint_url' )->justReturn( false );
		when( 'wc_get_permalink_structure' )->justReturn( [ 'product_base' => 'product' ] );
		when( 'get_woocommerce_currency' )->justReturn( 'EUR' );

		$cart_mock = $this->getMockBuilder( 'WC_Cart' )->setMethods(
			[
				'get_subtotal',
				'get_shipping_total',
				'get_total_tax',
				'get_total',
			]
		)->getMock();

		$cart_mock->method( 'get_subtotal' )->willReturn( 10 );
		$cart_mock->method( 'get_shipping_total' )->willReturn( 5 );
		$cart_mock->method( 'get_total_tax' )->willReturn( 1 );
		$cart_mock->method( 'get_total' )->willReturn( "16.00" );

		$class = $this->getMockBuilder( WooCommerce::class )
		              ->onlyMethods( [ 'get_wc_cart' ] )
		              ->setConstructorArgs( [ false ] )
		              ->getMock();
		$class->method( 'get_wc_cart' )->willReturn( $cart_mock );

		$this->expectOutputContains( '{"props":{"subtotal":10,"shipping":5,"tax":1,"total":"16.00","currency":"EUR"}}' );

		$class->track_entered_checkout();
	}

	/**
	 * @see WooCommerce::track_purchase()
	 * @return void
	 */
	public function testTrackPurchase() {
		$this->enqueueMainScript();
		when( 'wc_get_permalink_structure' )->justReturn( [ 'product_base' => 'product' ] );

		$class = new WooCommerce( false );
		$mock  = $this->getMockBuilder( 'WC_Order' )->setMethods(
			[
				'get_meta',
				'get_total',
				'get_currency',
				'add_meta_data',
				'save',
			]
		)->getMock();
		$mock->method( 'get_meta' )->willReturn( false );
		$mock->method( 'get_total' )->willReturn( 10 );
		$mock->method( 'get_currency' )->willReturn( 'EUR' );

		when( 'wc_get_order' )->justReturn( $mock );

		$this->expectOutputContains( '{"revenue":{"amount":"10","currency":"EUR"},"props":{"currency":"EUR"}}' );

		$class->track_purchase( 1 );
	}

	/**
	 * For a user role that isn't tracked, window.plausible isn't initialized, so no purchase should be sent (and the
	 * order shouldn't be marked as tracked).
	 *
	 * @see WooCommerce::track_purchase()
	 * @return void
	 */
	public function testTrackPurchaseSkipsUntrackedRoles() {
		$this->dequeueMainScript();
		when( 'wc_get_permalink_structure' )->justReturn( [ 'product_base' => 'product' ] );

		$class = new WooCommerce( false );
		$mock  = $this->getMockBuilder( 'WC_Order' )->setMethods( [ 'get_meta', 'add_meta_data', 'save' ] )->getMock();
		$mock->expects( $this->never() )->method( 'add_meta_data' );

		when( 'wc_get_order' )->justReturn( $mock );

		ob_start();
		$class->track_purchase( 1 );
		$this->assertEquals( '', ob_get_clean() );
	}

	/**
	 * @see WooCommerce::track_entered_checkout()
	 * @return void
	 */
	public function testTrackEnteredCheckoutSkipsUntrackedRoles() {
		$this->dequeueMainScript();
		when( 'is_checkout' )->justReturn( true );
		when( 'is_wc_endpoint_url' )->justReturn( false );
		when( 'wc_get_permalink_structure' )->justReturn( [ 'product_base' => 'product' ] );

		ob_start();
		( new WooCommerce( false ) )->track_entered_checkout();
		$this->assertEquals( '', ob_get_clean() );
	}

	/**
	 * @see WooCommerce::track_direct_add_to_cart()
	 * @return void
	 */
	public function testTrackDirectAddToCartRequiresReferrerFromThisSite() {
		$_REQUEST['add-to-cart'] = '12';

		when( 'wc_get_permalink_structure' )->justReturn( [ 'product_base' => 'product' ] );

		when( 'wc_get_product' )->justReturn( $this->createProductStub( 'publish' ) );

		$referers = [
			''                          => 0,
			'https://crawler.test/shop/' => 0,
			home_url( '/shop/' )        => 1,
		];

		foreach ( $referers as $referer => $expected ) {
			$_SERVER['HTTP_REFERER'] = $referer;

			$class = $this->getMockBuilder( WooCommerce::class )
			              ->onlyMethods( [ 'track_add_to_cart', 'get_wc_cart' ] )
			              ->setConstructorArgs( [ false ] )
			              ->getMock();
			$class->method( 'get_wc_cart' )->willReturn( $this->getMockBuilder( 'WC_Cart' )->getMock() );
			$class->expects( $this->exactly( $expected ) )->method( 'track_add_to_cart' );

			$class->track_direct_add_to_cart();
		}

		// A relative _wp_http_referer request field doesn't hide a same-site Referer.
		$_REQUEST['_wp_http_referer'] = '/shop/';
		$_SERVER['HTTP_REFERER']      = home_url( '/shop/' );

		$class = $this->getMockBuilder( WooCommerce::class )
		              ->onlyMethods( [ 'track_add_to_cart', 'get_wc_cart' ] )
		              ->setConstructorArgs( [ false ] )
		              ->getMock();
		$class->method( 'get_wc_cart' )->willReturn( $this->getMockBuilder( 'WC_Cart' )->getMock() );
		$class->expects( $this->once() )->method( 'track_add_to_cart' );

		$class->track_direct_add_to_cart();

		unset( $_REQUEST['_wp_http_referer'] );

		$_SERVER['HTTP_REFERER'] = '';
		$_GET['utm_source']      = '0';

		$class = $this->getMockBuilder( WooCommerce::class )
		              ->onlyMethods( [ 'track_add_to_cart', 'get_wc_cart' ] )
		              ->setConstructorArgs( [ false ] )
		              ->getMock();
		$class->method( 'get_wc_cart' )->willReturn( $this->getMockBuilder( 'WC_Cart' )->getMock() );
		$class->expects( $this->once() )->method( 'track_add_to_cart' );

		$class->track_direct_add_to_cart();

		unset( $_GET['utm_source'] );

		add_filter( 'plausible_analytics_woocommerce_track_direct_add_to_cart', '__return_true' );

		$class = $this->getMockBuilder( WooCommerce::class )
		              ->onlyMethods( [ 'track_add_to_cart', 'get_wc_cart' ] )
		              ->setConstructorArgs( [ false ] )
		              ->getMock();
		$class->method( 'get_wc_cart' )->willReturn( $this->getMockBuilder( 'WC_Cart' )->getMock() );
		$class->expects( $this->once() )->method( 'track_add_to_cart' );

		$class->track_direct_add_to_cart();

		remove_filter( 'plausible_analytics_woocommerce_track_direct_add_to_cart', '__return_true' );
		unset( $_REQUEST['add-to-cart'], $_SERVER['HTTP_REFERER'] );
	}

	/**
	 * Direct add to cart requests for products that aren't published aren't tracked.
	 *
	 * @return void
	 */
	public function testTrackDirectAddToCartRequiresPublishedProduct() {
		$_REQUEST['add-to-cart'] = '12';
		$_SERVER['HTTP_REFERER'] = home_url( '/shop/' );

		when( 'wc_get_permalink_structure' )->justReturn( [ 'product_base' => 'product' ] );

		foreach ( [ 'publish' => 1, 'draft' => 0, 'private' => 0 ] as $status => $expected ) {
			when( 'wc_get_product' )->justReturn( $this->createProductStub( $status ) );

			$class = $this->getMockBuilder( WooCommerce::class )
			              ->onlyMethods( [ 'track_add_to_cart', 'get_wc_cart' ] )
			              ->setConstructorArgs( [ false ] )
			              ->getMock();
			$class->method( 'get_wc_cart' )->willReturn( $this->getMockBuilder( 'WC_Cart' )->getMock() );
			$class->expects( $this->exactly( $expected ) )->method( 'track_add_to_cart' );

			$class->track_direct_add_to_cart();
		}

		when( 'wc_get_product' )->justReturn( false );

		$class = $this->getMockBuilder( WooCommerce::class )
		              ->onlyMethods( [ 'track_add_to_cart', 'get_wc_cart' ] )
		              ->setConstructorArgs( [ false ] )
		              ->getMock();
		$class->method( 'get_wc_cart' )->willReturn( $this->getMockBuilder( 'WC_Cart' )->getMock() );
		$class->expects( $this->never() )->method( 'track_add_to_cart' );

		$class->track_direct_add_to_cart();

		unset( $_REQUEST['add-to-cart'], $_SERVER['HTTP_REFERER'] );
	}

	/**
	 * Direct add to cart requests without a cart (e.g. REST requests) aren't tracked.
	 *
	 * @return void
	 */
	public function testTrackDirectAddToCartRequiresCart() {
		$_REQUEST['add-to-cart'] = '12';
		$_SERVER['HTTP_REFERER'] = home_url( '/shop/' );

		when( 'wc_get_permalink_structure' )->justReturn( [ 'product_base' => 'product' ] );
		when( 'wc_get_product' )->justReturn( $this->createProductStub( 'publish' ) );

		$class = $this->getMockBuilder( WooCommerce::class )
		              ->onlyMethods( [ 'track_add_to_cart', 'get_wc_cart' ] )
		              ->setConstructorArgs( [ false ] )
		              ->getMock();
		$class->method( 'get_wc_cart' )->willReturn( null );
		$class->expects( $this->never() )->method( 'track_add_to_cart' );

		$class->track_direct_add_to_cart();

		unset( $_REQUEST['add-to-cart'], $_SERVER['HTTP_REFERER'] );
	}

	/**
	 * Creates a product post with the given status and an object with the product methods the integration uses.
	 *
	 * @param string $status
	 *
	 * @return object
	 */
	private function createProductStub( $status ) {
		$product_id = wp_insert_post( [ 'post_title' => 'Test Product', 'post_type' => 'product', 'post_status' => $status ] );

		return new class( $product_id ) {
			private $id;

			public function __construct( $id ) {
				$this->id = $id;
			}

			public function get_id() {
				return $this->id;
			}

			public function get_parent_id() {
				return 0;
			}
		};
	}
}
