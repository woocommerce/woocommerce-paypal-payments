<?php

declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\Tests\Integration\PayPalSubscriptions;

use stdClass;
use WC_Order;
use WC_Product_Simple;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\BillingSubscriptions;
use WooCommerce\PayPalCommerce\ApiClient\Exception\RuntimeException;
use WooCommerce\PayPalCommerce\PayPalSubscriptions\PayPalSubscriptionsModule;
use WooCommerce\PayPalCommerce\Session\SessionHandler;
use WooCommerce\PayPalCommerce\Tests\Integration\Fixtures\PayPalOrderPresets;
use WooCommerce\PayPalCommerce\Tests\Integration\IntegrationMockedTestCase;

/**
 * @group subscriptions
 * @group subscription-paypal
 */
class PayPalSubscriptionsPaymentGateTest extends IntegrationMockedTestCase
{
	private const PAYPAL_SUBSCRIPTION_ID = 'I-S33NYK6CJAA2';
	private const PLAN_ID                = 'P-9JB50476T4031725WNKZ64HI';
	private const CART_HASH              = 'cart-hash-of-the-approval';
	private const REJECTION_MESSAGE      = 'Subscription could not be validated. Please approve the payment again.';

	/** @var WC_Order[] */
	private array $created_orders = array();

	/** @var WC_Product_Simple[] */
	private array $created_products = array();

	/** @var \WC_Subscription[] */
	private array $created_subscriptions = array();

	private ?BillingSubscriptions $billing_subscriptions = null;

	public function tearDown(): void
	{
		foreach ( $this->created_subscriptions as $subscription ) {
			$subscription->delete( true );
		}
		$this->created_subscriptions = array();

		foreach ( $this->created_orders as $order ) {
			$order->delete( true );
		}
		foreach ( $this->created_products as $product ) {
			$product->delete( true );
		}
		$this->created_orders   = array();
		$this->created_products = array();

		WC()->session->set( 'ppcp_subscription_id', null );
		WC()->session->set( 'ppcp_subscription_cart_hash', null );

		parent::tearDown();
	}

	/**
	 * GIVEN a buyer approved a PayPal subscription for the plan linked to the product of the order
	 * AND PayPal reports it ACTIVE, started no later than it was activated, with the plan unchanged
	 * WHEN the order is processed
	 * THEN the order is paid
	 */
	public function test_order_is_paid_when_paypal_subscription_pays_for_the_linked_plan(): void
	{
		$order = $this->create_order_for_linked_plan();
		$this->approve_paypal_subscription( $this->paypal_subscription() );

		$rejection = $this->rejection_when_processing( $order );

		$this->assertSame( '', $rejection );
		$this->assertTrue( wc_get_order( $order->get_id() )->is_paid() );
	}

	/**
	 * GIVEN a buyer approved a PayPal subscription that already paid for a first order
	 * AND the WooCommerce subscription of that order carries the PayPal subscription ID
	 * WHEN the same approval is used for a second order
	 * THEN the second order is rejected as already used
	 * AND the second order is not paid
	 */
	public function test_paypal_subscription_approval_is_single_use(): void
	{
		$first_order = $this->create_order_for_linked_plan();
		$this->create_wc_subscription_for( $first_order );
		$this->approve_paypal_subscription( $this->paypal_subscription() );
		$this->rejection_when_processing( $first_order );

		$this->assertTrue( wc_get_order( $first_order->get_id() )->is_paid() );
		$this->assertSame(
			self::PAYPAL_SUBSCRIPTION_ID,
			wcs_get_subscription( $this->created_subscriptions[0]->get_id() )->get_meta( 'ppcp_subscription' )
		);

		$second_order = $this->create_order_for_linked_plan();
		$this->approve_paypal_subscription( $this->paypal_subscription() );

		$rejection = $this->rejection_when_processing( $second_order );

		$this->assertSame( 'Subscription was already used for an order. Please approve the payment again.', $rejection );
		$this->assertFalse( wc_get_order( $second_order->get_id() )->is_paid() );
	}

	/**
	 * GIVEN a buyer approved a PayPal subscription for the plan linked to the product of the order
	 * AND PayPal reports a subscription that does not pay for its plan
	 * WHEN the order is processed
	 * THEN the buyer is asked to approve the payment again
	 * AND the order is not paid
	 *
	 * @dataProvider subscriptions_not_paying_for_their_plan_provider
	 */
	public function test_order_is_not_paid_when_paypal_subscription_does_not_pay_for_its_plan( array $overrides ): void
	{
		$order = $this->create_order_for_linked_plan();
		$this->approve_paypal_subscription( $this->paypal_subscription( $overrides ) );

		$rejection = $this->rejection_when_processing( $order );

		$this->assertSame( self::REJECTION_MESSAGE, $rejection );
		$this->assertFalse( wc_get_order( $order->get_id() )->is_paid() );
	}

	public function subscriptions_not_paying_for_their_plan_provider(): array
	{
		return array(
			'not active'                      => array( array( 'status' => 'APPROVED' ) ),
			'billing starts after activation' => array( array( 'start_time' => '2026-12-16T15:03:55Z' ) ),
			'plan overridden'                 => array( array( 'plan_overridden' => true ) ),
		);
	}

	/**
	 * Recorded sandbox response of an activated subscription (regular plan, first payment taken at checkout).
	 */
	private function paypal_subscription( array $overrides = array() ): stdClass
	{
		$subscription = array_replace(
			array(
				'id'                 => self::PAYPAL_SUBSCRIPTION_ID,
				'plan_id'            => self::PLAN_ID,
				'status'             => 'ACTIVE',
				'start_time'         => '2026-11-16T15:03:41Z',
				'create_time'        => '2026-11-16T15:03:54Z',
				'status_update_time' => '2026-11-16T15:03:55Z',
				'plan_overridden'    => false,
				'billing_info'       => array(
					'last_payment' => array(
						'amount' => array(
							'currency_code' => 'USD',
							'value'         => '25.0',
						),
						'time'   => '2026-11-16T15:03:54Z',
					),
				),
			),
			$overrides
		);

		return json_decode( (string) wp_json_encode( $subscription ) );
	}

	private function approve_paypal_subscription( stdClass $paypal_subscription ): void
	{
		WC()->session->set( 'ppcp_subscription_id', self::PAYPAL_SUBSCRIPTION_ID );
		WC()->session->set( 'ppcp_subscription_cart_hash', self::CART_HASH );

		$this->billing_subscriptions = \Mockery::mock( BillingSubscriptions::class );
		$this->billing_subscriptions->allows( 'subscription' )
			->with( self::PAYPAL_SUBSCRIPTION_ID )
			->andReturn( $paypal_subscription );
	}

	private function rejection_when_processing( WC_Order $order ): string
	{
		$session_handler = \Mockery::mock( SessionHandler::class )->shouldIgnoreMissing();
		$container       = $this->bootstrapModule(
			array(
				'api.endpoint.billing-subscriptions' => fn() => $this->billing_subscriptions,
				'session.handler'                    => fn() => $session_handler,
			)
		);

		$paypal_order = $container->get( 'api.factory.order' )->from_paypal_response(
			json_decode( (string) wp_json_encode( PayPalOrderPresets::order( 'TEST-ORDER-123', 'APPROVED' ) ) )
		);
		$session_handler->allows( 'order' )->andReturn( $paypal_order );

		$module = new PayPalSubscriptionsModule();
		$module->run( $container );

		try {
			$module->handle_before_order_process( true, $container->get( 'wcgateway.paypal-gateway' ), $order );
		} catch ( RuntimeException $exception ) {
			return $exception->getMessage();
		}

		return '';
	}

	private function create_wc_subscription_for( WC_Order $parent_order ): void
	{
		$subscription = wcs_create_subscription(
			array(
				'order_id'         => $parent_order->get_id(),
				'customer_id'      => $this->customer_id,
				'billing_period'   => 'month',
				'billing_interval' => 1,
				'payment_method'   => 'ppcp-gateway',
			)
		);
		$this->assertNotInstanceOf( \WP_Error::class, $subscription );
		$this->created_subscriptions[] = $subscription;
	}

	private function create_order_for_linked_plan(): WC_Order
	{
		$product = new WC_Product_Simple();
		$product->set_props(
			array(
				'name'          => 'Linked Plan Product',
				'regular_price' => 10,
				'price'         => 10,
			)
		);
		$product->update_meta_data( 'ppcp_subscription_plan', array( 'id' => self::PLAN_ID ) );
		$product->save();
		$this->created_products[] = $product;

		$order = wc_create_order(
			array(
				'customer_id'    => $this->customer_id,
				'payment_method' => 'ppcp-gateway',
			)
		);
		$order->add_product( $product, 1 );
		$order->set_cart_hash( self::CART_HASH );
		$order->calculate_totals();
		$order->save();
		$this->created_orders[] = $order;

		return $order;
	}
}
