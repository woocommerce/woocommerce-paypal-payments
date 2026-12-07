<?php
declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\Tests\Integration\PayPalSubscriptions;

use Mockery;
use WC_Product_Subscription_Variation;
use WC_Product_Variable_Subscription;
use WooCommerce\PayPalCommerce\PayPalSubscriptions\SubscriptionsApiHandler;
use WooCommerce\PayPalCommerce\Tests\Integration\IntegrationMockedTestCase;

/**
 * @group subscriptions
 * @group subscription-paypal
 * @covers \WooCommerce\PayPalCommerce\PayPalSubscriptions\PayPalSubscriptionsModule
 */
class ConnectSubscriptionVariationTest extends IntegrationMockedTestCase {

	private const MANUAL_RENEWALS_OPTION = 'woocommerce_subscriptions_accept_manual_renewals';

	/**
	 * Fields the admin variation form posts for the variation at index 0; WooCommerce
	 * Subscriptions reads them without checking they are set.
	 */
	private const VARIATION_FORM_FIELDS = array(
		'variable_subscription_price'           => '10',
		'variable_subscription_period'          => 'month',
		'variable_subscription_period_interval' => '1',
		'variable_subscription_length'          => '0',
		'variable_subscription_trial_period'    => 'day',
		'variable_subscription_trial_length'    => '0',
		'variable_subscription_sign_up_fee'     => '',
	);

	/**
	 * @var int[]
	 */
	private $parent_ids = array();

	/**
	 * @var mixed
	 */
	private $previous_manual_renewals;

	public function setUp(): void {
		parent::setUp();

		if ( ! class_exists( WC_Product_Variable_Subscription::class ) || ! class_exists( 'WC_Subscriptions_Product' ) ) {
			$this->markTestSkipped( 'WooCommerce Subscriptions is not available in this environment.' );
		}

		$this->previous_manual_renewals = get_option( self::MANUAL_RENEWALS_OPTION, false );
		update_option( self::MANUAL_RENEWALS_OPTION, 'no' );
	}

	public function tearDown(): void {
		unset( $_POST['_wcsnonce_save_variations'], $_POST['_ppcp_enable_subscription_product'] );
		foreach ( self::VARIATION_FORM_FIELDS as $field => $value ) {
			unset( $_POST[ $field ] );
		}

		foreach ( $this->parent_ids as $parent_id ) {
			$parent = wc_get_product( $parent_id );
			if ( $parent ) {
				$parent->delete( true );
			}
		}
		$this->parent_ids = array();

		if ( false === $this->previous_manual_renewals ) {
			delete_option( self::MANUAL_RENEWALS_OPTION );
		} else {
			update_option( self::MANUAL_RENEWALS_OPTION, $this->previous_manual_renewals );
		}

		parent::tearDown();
	}

	/**
	 * GIVEN a variable subscription product, not sold individually, with one subscription variation
	 * AND automatic (non-manual) renewals are in effect
	 * WHEN the merchant ticks "Connect to PayPal" on the variation and saves it
	 * THEN the variation is sold individually
	 * AND its parent product is sold individually, so a shopper cannot raise the quantity above one
	 */
	public function test_connecting_subscription_variation_marks_variation_and_parent_sold_individually(): void {
		$variation = $this->create_subscription_variation();
		$parent_id = $variation->get_parent_id();

		$this->assertFalse( wc_get_product( $parent_id )->is_sold_individually() );
		$this->assertFalse( wc_get_product( $variation->get_id() )->is_sold_individually() );

		$this->boot_plugin_with_api_handler_stub();

		$_POST['_wcsnonce_save_variations']        = wp_create_nonce( 'wcs_subscription_variations' );
		$_POST['_ppcp_enable_subscription_product'] = 'yes';
		foreach ( self::VARIATION_FORM_FIELDS as $field => $value ) {
			$_POST[ $field ] = array( 0 => $value );
		}

		do_action( 'woocommerce_save_product_variation', $variation->get_id(), 0 );

		$this->assertTrue( wc_get_product( $variation->get_id() )->is_sold_individually() );
		$this->assertTrue( wc_get_product( $parent_id )->is_sold_individually() );
	}

	private function create_subscription_variation(): WC_Product_Subscription_Variation {
		$parent = new WC_Product_Variable_Subscription();
		$parent->set_name( 'Connect variation test subscription' );
		$parent->set_status( 'publish' );
		$parent->set_sold_individually( false );
		$parent->save();
		$this->parent_ids[] = $parent->get_id();

		$variation = new WC_Product_Subscription_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_status( 'publish' );
		$variation->set_regular_price( '10' );
		$variation->update_meta_data( '_subscription_price', '10' );
		$variation->update_meta_data( '_subscription_period', 'month' );
		$variation->update_meta_data( '_subscription_period_interval', '1' );
		$variation->save();

		return $variation;
	}

	/**
	 * The plugin registers its hooks once at WordPress load, bound to a container with the
	 * real PayPal API handler. bootstrapModule() registers them again against the container
	 * holding the stub, so the original priority 30 callbacks must go or they would still
	 * call PayPal. TestCase::tearDown() restores the original hooks.
	 */
	private function boot_plugin_with_api_handler_stub(): void {
		remove_all_actions( 'woocommerce_save_product_variation', 30 );

		$api_handler = Mockery::mock( SubscriptionsApiHandler::class )->shouldIgnoreMissing();

		$this->bootstrapModule(
			array(
				'paypal-subscriptions.api-handler' => static function () use ( $api_handler ): SubscriptionsApiHandler {
					return $api_handler;
				},
			)
		);
	}
}
