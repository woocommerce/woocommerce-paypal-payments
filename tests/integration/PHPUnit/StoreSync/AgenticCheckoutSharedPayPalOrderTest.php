<?php
declare( strict_types = 1 );

namespace WooCommerce\PayPalCommerce\Tests\Integration\StoreSync;

use Mockery;
use Psr\Log\NullLogger;
use WC_Order;
use WP_Error;
use WooCommerce\PayPalCommerce\Session\SessionHandler;
use WooCommerce\PayPalCommerce\Vendor\Psr\Container\ContainerInterface;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\Orders;
use WooCommerce\PayPalCommerce\ApiClient\Entity\OrderStatus;
use WooCommerce\PayPalCommerce\ApiClient\Exception\RuntimeException;
use WooCommerce\PayPalCommerce\StoreSync\CartValidation\CouponValidator\AppliedCouponsBuilder;
use WooCommerce\PayPalCommerce\StoreSync\Helper\AgenticCheckoutProcessor;
use WooCommerce\PayPalCommerce\StoreSync\Schema\PayPalCart;
use WooCommerce\PayPalCommerce\StoreSync\StoreData\StorePayPalCart;
use WooCommerce\PayPalCommerce\StoreSync\Validation\StoreValidation;
use WooCommerce\PayPalCommerce\Tests\Integration\Fixtures\SharedPayPalOrder;
use WooCommerce\PayPalCommerce\Tests\Integration\IntegrationMockedTestCase;
use WooCommerce\PayPalCommerce\Tests\Integration\Traits\ClearsStoreSyncProductCache;

/**
 * One PayPal order is captured once, so it pays at most one WC order,
 * and that order's total is the captured amount.
 */
class AgenticCheckoutSharedPayPalOrderTest extends IntegrationMockedTestCase {

	use ClearsStoreSyncProductCache;

	public function setUp(): void {
		parent::setUp();

		$this->clear_store_sync_product_cache();
	}

	/**
	 * GIVEN two checkouts for the same approved PayPal order
	 * AND the second checkout runs completely while the first one waits for PayPal
	 * WHEN both checkouts have finished
	 * THEN at most one WC order is paid
	 * AND every paid WC order has a total equal to the captured amount
	 */
	public function test_paypal_order_pays_at_most_one_checkout_for_the_captured_amount(): void {
		$paypal_order = new SharedPayPalOrder( 'PP-SHARED-' . uniqid(), OrderStatus::APPROVED, '10.00', 'USD' );
		$processor    = $this->create_processor( $paypal_order );

		$results = array();

		$paypal_order->run_on_first_patch(
			function () use ( $processor, $paypal_order, &$results ): void {
				$results['second'] = $this->checkout( $processor, $paypal_order, 1 );
			}
		);

		$results['first'] = $this->checkout( $processor, $paypal_order, 2 );

		$paid_orders = $this->paid_orders( $results );

		$this->assertLessThanOrEqual( 1, count( $paid_orders ) );
		foreach ( $paid_orders as $paid_order ) {
			$this->assertEqualsWithDelta( (float) $paypal_order->captured_amount(), (float) $paid_order->get_total(), 0.001 );
		}
	}

	/**
	 * GIVEN a PayPal order that is already captured
	 * WHEN a checkout is made for it
	 * THEN no paid WC order is created
	 */
	public function test_checkout_of_already_captured_paypal_order_creates_no_paid_order(): void {
		$paypal_order = new SharedPayPalOrder( 'PP-SHARED-' . uniqid(), OrderStatus::COMPLETED, '10.00', 'USD' );
		$processor    = $this->create_processor( $paypal_order );

		$result = $this->checkout( $processor, $paypal_order, 1 );

		$this->assertSame( array(), $this->paid_orders( array( $result ) ) );
	}

	/**
	 * GIVEN two checkouts for the same approved PayPal order
	 * AND the second checkout runs completely while the first one waits for PayPal
	 * WHEN both checkouts have finished
	 * THEN the second checkout gets an error, not an order
	 * AND the PayPal order is captured once
	 */
	public function test_checkout_that_overlaps_another_checkout_of_the_paypal_order_gets_an_error(): void {
		$paypal_order = new SharedPayPalOrder( 'PP-SHARED-' . uniqid(), OrderStatus::APPROVED, '10.00', 'USD' );
		$processor    = $this->create_processor( $paypal_order );

		$second = null;
		$paypal_order->run_on_first_patch(
			function () use ( $processor, $paypal_order, &$second ): void {
				$second = $this->checkout( $processor, $paypal_order, 1 );
			}
		);

		$this->checkout( $processor, $paypal_order, 2 );

		$this->assertInstanceOf( WP_Error::class, $second );
		$this->assertSame( 'order_in_progress', $second->get_error_code() );
		$this->assertSame( 1, $paypal_order->capture_count() );
	}

	/**
	 * GIVEN an approved PayPal order
	 * AND no other checkout works on it
	 * WHEN a checkout is made
	 * THEN the PayPal order is captured once
	 * AND the WC order is paid for the captured amount
	 */
	public function test_single_checkout_is_paid_for_the_captured_amount(): void {
		$paypal_order = new SharedPayPalOrder( 'PP-SHARED-' . uniqid(), OrderStatus::APPROVED, '10.00', 'USD' );
		$processor    = $this->create_processor( $paypal_order );

		$result = $this->checkout( $processor, $paypal_order, 1 );

		$paid_orders = $this->paid_orders( array( $result ) );
		$this->assertSame( 1, $paypal_order->capture_count() );
		$this->assertCount( 1, $paid_orders );
		$this->assertEqualsWithDelta( (float) $paypal_order->captured_amount(), (float) $paid_orders[0]->get_total(), 0.001 );
	}

	/**
	 * GIVEN a PayPal order that is already captured
	 * AND PayPal still accepts changes to it
	 * WHEN a checkout is made for it
	 * THEN the checkout gets the error that the PayPal order is already completed
	 * AND no paid WC order is created
	 * AND the PayPal order is not captured again
	 */
	public function test_checkout_of_captured_paypal_order_that_accepts_changes_creates_no_paid_order(): void {
		$paypal_order = new SharedPayPalOrder( 'PP-SHARED-' . uniqid(), OrderStatus::COMPLETED, '10.00', 'USD' );
		$paypal_order->accept_patch_when_completed();
		$processor = $this->create_processor( $paypal_order );

		$result = $this->checkout( $processor, $paypal_order, 1 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'order_already_completed', $result->get_error_code() );
		$this->assertSame( array(), $this->paid_orders( array( $result ) ) );
		$this->assertSame( 1, $paypal_order->capture_count() );
	}

	/**
	 * GIVEN a store sync checkout and a front-end payment for the same approved PayPal order
	 * AND the front-end payment is processed while the checkout waits for PayPal
	 * WHEN both have finished
	 * THEN the front-end payment is refused because the PayPal order is in progress
	 * AND the front-end WC order is not paid
	 * AND the checkout is paid
	 * AND the PayPal order is captured once
	 */
	public function test_front_end_payment_is_refused_while_a_checkout_processes_the_paypal_order(): void {
		$front_end_order = $this->getConfiguredOrder( $this->customer_id, 'ppcp-gateway', array( 'simple' ), array(), false );
		$paypal_order    = new SharedPayPalOrder( 'PP-SHARED-' . uniqid(), OrderStatus::APPROVED, '10.00', 'USD' );
		$c               = $this->create_container( $paypal_order );
		$processor       = $this->create_processor( $paypal_order, $c );
		$front_end       = $c->get( 'wcgateway.order-processor' );

		$refusal = null;
		$paypal_order->run_on_first_patch(
			function () use ( $front_end, $front_end_order, &$refusal ): void {
				try {
					$front_end->process( wc_get_order( $front_end_order->get_id() ) );
				} catch ( RuntimeException $exception ) {
					$refusal = $exception;
				}
			}
		);

		$result = $this->checkout( $processor, $paypal_order, 1 );

		$this->assertInstanceOf( RuntimeException::class, $refusal );
		$this->assertStringContainsString( 'already being processed', $refusal->getMessage() );
		$this->assertSame( array(), $this->paid_orders( array( wc_get_order( $front_end_order->get_id() ) ) ) );
		$this->assertCount( 1, $this->paid_orders( array( $result ) ) );
		$this->assertSame( 1, $paypal_order->capture_count() );
	}

	/**
	 * GIVEN a front-end payment and a store sync checkout for the same approved PayPal order
	 * AND the checkout is made while the front-end payment waits for PayPal
	 * WHEN both have finished
	 * THEN the checkout gets an error
	 * AND the front-end WC order is paid
	 * AND the PayPal order is captured once
	 */
	public function test_checkout_is_refused_while_a_front_end_payment_processes_the_paypal_order(): void {
		$front_end_order = $this->getConfiguredOrder( $this->customer_id, 'ppcp-gateway', array( 'simple' ), array(), false );
		$paypal_order    = new SharedPayPalOrder(
			'PP-SHARED-' . uniqid(),
			OrderStatus::APPROVED,
			(string) $front_end_order->get_total(),
			$front_end_order->get_currency()
		);
		$c               = $this->create_container( $paypal_order );
		$processor       = $this->create_processor( $paypal_order, $c );
		$front_end       = $c->get( 'wcgateway.order-processor' );

		$checkout_result = null;
		$paypal_order->run_on_first_patch(
			function () use ( $processor, $paypal_order, &$checkout_result ): void {
				$checkout_result = $this->checkout( $processor, $paypal_order, 1 );
			}
		);

		$front_end->process( $front_end_order );

		$this->assertInstanceOf( WP_Error::class, $checkout_result );
		$this->assertSame( 'order_in_progress', $checkout_result->get_error_code() );
		$this->assertCount( 1, $this->paid_orders( array( wc_get_order( $front_end_order->get_id() ) ) ) );
		$this->assertSame( 1, $paypal_order->capture_count() );
	}

	private function create_container( SharedPayPalOrder $paypal_order ): ContainerInterface {
		$session_handler = Mockery::mock( SessionHandler::class )->shouldIgnoreMissing();
		$session_handler->shouldReceive( 'order' )->andReturnUsing( fn() => $paypal_order->order() );

		return $this->bootstrapModule(
			array(
				'api.endpoint.order'  => fn() => $paypal_order->endpoint(),
				'api.endpoint.orders' => fn() => Mockery::mock( Orders::class )->shouldIgnoreMissing(),
				'session.handler'     => fn() => $session_handler,
			)
		);
	}

	private function create_processor( SharedPayPalOrder $paypal_order, ?ContainerInterface $c = null ): AgenticCheckoutProcessor {
		$c = $c ?? $this->create_container( $paypal_order );

		$coupons_builder = Mockery::mock( AppliedCouponsBuilder::class );
		$coupons_builder->allows( 'calculate_total_discount' )->andReturn( 0.0 );

		return new AgenticCheckoutProcessor(
			$c->get( 'agentic.helper.paypal-order-manager' ),
			$c->get( 'button.helper.wc-order-creator' ),
			$c->get( 'agentic.helper.cart-builder' ),
			$coupons_builder,
			$c->get( 'api.factory.shipping' ),
			new NullLogger(),
			$c->get( 'api.helper.paypal-order-lock' )
		);
	}

	/**
	 * @return WC_Order|\WP_Error
	 */
	private function checkout( AgenticCheckoutProcessor $processor, SharedPayPalOrder $paypal_order, int $quantity ) {
		$token = $paypal_order->order()->id();

		$cart = PayPalCart::from_array(
			array(
				'items'            => array(
					array(
						'variant_id' => 'DUMMY_SIMPLE_SKU_01',
						'quantity'   => $quantity,
					),
				),
				'customer'         => array(
					'name'          => array(
						'given_name' => 'John',
						'surname'    => 'Doe',
					),
					'email_address' => 'jdoe-pp@paypal.com',
				),
				'shipping_address' => array(
					'address_line_1' => '456 Fictional St',
					'admin_area_2'   => 'San Jose',
					'postal_code'    => '90210',
					'country_code'   => 'US',
				),
				'payment_method'   => array(
					'type'  => 'paypal',
					'token' => $token,
				),
			),
			new StoreValidation()
		);

		$c          = $this->getContainer();
		$store_cart = new StorePayPalCart(
			$cart,
			new StoreValidation(),
			array(),
			$c->get( 'agentic.helper.cart-builder' ),
			$c->get( 'agentic.config.store-currency' )
		);

		return $processor->process( $store_cart, $cart->payment_method(), $token );
	}

	/**
	 * @param array<int|string, WC_Order|\WP_Error> $results
	 * @return WC_Order[]
	 */
	private function paid_orders( array $results ): array {
		$paid = array();
		foreach ( $results as $result ) {
			if ( ! $result instanceof WC_Order ) {
				continue;
			}

			$reloaded = wc_get_order( $result->get_id() );
			if ( $reloaded instanceof WC_Order && $reloaded->is_paid() ) {
				$paid[] = $reloaded;
			}
		}

		return $paid;
	}
}
