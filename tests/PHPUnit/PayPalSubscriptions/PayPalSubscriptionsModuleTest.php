<?php

declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\PayPalSubscriptions;

use Mockery;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use stdClass;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;
use WC_Session;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\BillingSubscriptions;
use WooCommerce\PayPalCommerce\ApiClient\Exception\RuntimeException;
use WooCommerce\PayPalCommerce\ApiClient\Helper\LockHelper;
use WooCommerce\PayPalCommerce\TestCase;
use WooCommerce\PayPalCommerce\Vendor\Psr\Container\ContainerInterface;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\PayPalGateway;
use WooCommerce\PayPalCommerce\WcSubscriptions\Helper\SubscriptionHelper;
use function Brain\Monkey\Functions\when;

/**
 * @covers \WooCommerce\PayPalCommerce\PayPalSubscriptions\PayPalSubscriptionsModule
 */
class PayPalSubscriptionsModuleTest extends TestCase
{
	private $container;
	private $billing_subscriptions;
	private $subscriptions_helper;
	private $lock;
	private $gateway;
	private $wc_order;
	private $wc_session;
	private PayPalSubscriptionsModule $sut;

	public function setUp(): void
	{
		parent::setUp();

		$this->subscriptions_helper = Mockery::mock( SubscriptionHelper::class );
		$this->subscriptions_helper->shouldReceive( 'plugin_is_active' )->andReturn( true );
		$this->subscriptions_helper->shouldReceive( 'paypal_subscription_is_linked' )->andReturn( false )->byDefault();
		$this->subscriptions_helper->shouldReceive( 'paypal_subscription_pays_for_plan' )->andReturn( true )->byDefault();

		$this->lock = Mockery::mock( LockHelper::class );
		$this->lock->shouldReceive( 'acquire' )->andReturn( true )->byDefault();
		$this->lock->shouldReceive( 'release' )->byDefault();

		$this->billing_subscriptions = Mockery::mock( BillingSubscriptions::class );
		$this->wc_session            = Mockery::mock( WC_Session::class );
		$logger                      = Mockery::mock( LoggerInterface::class );
		$logger->shouldReceive( 'error' )->withAnyArgs();

		$this->container = Mockery::mock( ContainerInterface::class );
		$this->container->shouldReceive( 'get' )->with( 'wc-subscriptions.helper' )->andReturn( $this->subscriptions_helper );
		$this->container->shouldReceive( 'get' )->with( 'api.endpoint.billing-subscriptions' )->andReturn( $this->billing_subscriptions );
		$session_handler = Mockery::mock( 'WooCommerce\PayPalCommerce\Session\SessionHandler' );
		$this->container->shouldReceive( 'get' )->with( 'session.handler' )->andReturn( $session_handler );
		$this->container->shouldReceive( 'get' )->with( 'settings.environment' )->andReturn( Mockery::mock( 'WooCommerce\PayPalCommerce\WcGateway\Helper\Environment' ) );
		$this->container->shouldReceive( 'get' )->with( 'woocommerce.logger.woocommerce' )->andReturn( $logger );
		$this->container->shouldReceive( 'get' )->with( 'api.helper.lock' )->andReturn( $this->lock );

		$this->gateway  = Mockery::mock( PayPalGateway::class );
		$this->wc_order = Mockery::mock( WC_Order::class );

		when( 'WC' )->alias(
			function () {
				$wc          = new stdClass();
				$wc->session = $this->wc_session;
				return $wc;
			}
		);

		$this->sut = new PayPalSubscriptionsModule();
		$this->sut->run( $this->container );
	}

	/**
	 * @scenario Given a customer approves a $1/month subscription and ppcp_subscription_id is stored
	 *           in session with a cart hash, when the customer replaces the cart with a $5000
	 *           non-subscription product and re-submits checkout, then the order's cart hash will not
	 *           match the stored hash, and payment_complete() must NOT be called; the order remains unpaid.
	 */
	public function test_payment_complete_not_called_when_cart_hash_does_not_match(): void
	{
		// Arrange
		$this->wc_session->shouldReceive( 'get' )->with( 'ppcp_subscription_id' )->andReturn( 'I-SUB123' );
		$this->wc_session->shouldReceive( 'get' )->with( 'ppcp_subscription_cart_hash' )->andReturn( 'hash_from_approval' );

		$this->billing_subscriptions->shouldNotReceive( 'subscription' );

		$this->wc_order->shouldReceive( 'get_cart_hash' )->andReturn( 'hash_from_new_order' );
		$this->wc_order->shouldNotReceive( 'payment_complete' );

		// Then
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Cart changed after subscription approval; please review and approve again.' );

		// When
		$this->sut->handle_before_order_process( true, $this->gateway, $this->wc_order );
	}

	/**
	 * @scenario Given a customer approves a $1/month subscription with ppcp_subscription_id in session,
	 *           when the filter validates and calls payment_complete() on the matching order, then
	 *           both ppcp_subscription_id and ppcp_subscription_cart_hash must be removed from
	 *           WC()->session afterward so neither key can be replayed on a second checkout.
	 */
	public function test_session_cleared_after_successful_payment_complete(): void
	{
		// Arrange
		$cart_hash = 'wc_cart_hash_abc123';

		$this->wc_session->shouldReceive( 'get' )->with( 'ppcp_subscription_id' )->andReturn( 'I-SUB123' );
		$this->wc_session->shouldReceive( 'get' )->with( 'ppcp_subscription_cart_hash' )->andReturn( $cart_hash );
		$this->wc_session->shouldReceive( 'set' )->with( 'ppcp_subscription_id', null )->once();
		$this->wc_session->shouldReceive( 'set' )->with( 'ppcp_subscription_cart_hash', null )->once();

		$this->billing_subscriptions->shouldReceive( 'subscription' )->with( 'I-SUB123' )->once()
			->andReturn( $this->create_active_subscription( 'PLAN-1' ) );
		$this->wc_order->shouldReceive( 'get_items' )->andReturn( array( $this->create_plan_item( 'PLAN-1' ) ) );

		$paypal_order    = Mockery::mock( 'WooCommerce\PayPalCommerce\ApiClient\Entity\Order' );
		$session_handler = $this->container->get( 'session.handler' );
		$session_handler->shouldReceive( 'order' )->andReturn( $paypal_order );

		$this->lock->shouldReceive( 'release' )->once()->with( 'paypal_subscription_I-SUB123' );

		$this->gateway->shouldReceive( 'add_paypal_meta' )->once()->withAnyArgs();
		$this->gateway->shouldReceive( 'get_paypal_order_transaction_id' )->andReturn( null );

		when( 'wcs_get_subscriptions_for_order' )->justReturn( array() );

		$this->wc_order->shouldReceive( 'get_cart_hash' )->andReturn( $cart_hash );
		$this->wc_order->shouldReceive( 'payment_complete' )->once();

		// When
		$result = $this->sut->handle_before_order_process( true, $this->gateway, $this->wc_order );

		// Then
		$this->assertFalse( $result );
	}

	/**
	 * GIVEN the session holds a PayPal subscription that is already linked to a WC subscription
	 * WHEN the customer submits another order with a matching cart hash
	 * THEN the order is not marked as paid and the customer is asked to approve again
	 * AND the subscription lock is freed after the rejection
	 */
	public function test_payment_complete_not_called_when_subscription_is_already_linked(): void
	{
		$cart_hash = 'wc_cart_hash_abc123';

		$this->lock->shouldReceive( 'release' )->once()->with( 'paypal_subscription_I-SUB123' );

		$this->wc_session->shouldReceive( 'get' )->with( 'ppcp_subscription_id' )->andReturn( 'I-SUB123' );
		$this->wc_session->shouldReceive( 'get' )->with( 'ppcp_subscription_cart_hash' )->andReturn( $cart_hash );

		$this->billing_subscriptions->shouldReceive( 'subscription' )->with( 'I-SUB123' )
			->andReturn( $this->create_active_subscription( 'PLAN-1' ) );
		$this->wc_order->shouldReceive( 'get_items' )->andReturn( array( $this->create_plan_item( 'PLAN-1' ) ) );
		$this->subscriptions_helper->shouldReceive( 'paypal_subscription_is_linked' )->once()->with( 'I-SUB123' )->andReturn( true );

		$this->wc_order->shouldReceive( 'get_cart_hash' )->andReturn( $cart_hash );
		$this->wc_order->shouldNotReceive( 'payment_complete' );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Subscription was already used for an order. Please approve the payment again.' );

		$this->sut->handle_before_order_process( true, $this->gateway, $this->wc_order );
	}

	/**
	 * GIVEN another concurrent request already holds the lock for this PayPal subscription
	 * WHEN the order is processed
	 * THEN the order is not marked as paid and the customer is asked to approve again
	 * AND the lock held by the other request is not released
	 */
	public function test_payment_complete_not_called_when_subscription_lock_is_not_acquired(): void
	{
		$cart_hash = 'wc_cart_hash_abc123';

		$this->lock->shouldReceive( 'acquire' )->once()->with( 'paypal_subscription_I-SUB123' )->andReturn( false );
		$this->lock->shouldReceive( 'release' )->never();

		$this->wc_session->shouldReceive( 'get' )->with( 'ppcp_subscription_id' )->andReturn( 'I-SUB123' );
		$this->wc_session->shouldReceive( 'get' )->with( 'ppcp_subscription_cart_hash' )->andReturn( $cart_hash );

		$this->billing_subscriptions->shouldReceive( 'subscription' )->with( 'I-SUB123' )
			->andReturn( $this->create_active_subscription( 'PLAN-1' ) );
		$this->wc_order->shouldReceive( 'get_items' )->andReturn( array( $this->create_plan_item( 'PLAN-1' ) ) );

		$this->wc_order->shouldReceive( 'get_cart_hash' )->andReturn( $cart_hash );
		$this->wc_order->shouldNotReceive( 'payment_complete' );
		$this->subscriptions_helper->shouldReceive( 'paypal_subscription_is_linked' )->never();

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Subscription is being processed. Please approve the payment again.' );

		$this->sut->handle_before_order_process( true, $this->gateway, $this->wc_order );
	}

	/**
	 * GIVEN a customer approved a PayPal subscription and the cart hash still matches
	 * AND a decimal-quantity plugin makes the order item report its quantity as the float 1.0
	 * WHEN the order holding that single item of the approved plan is processed
	 * THEN the order is marked as paid
	 * AND the approval is removed from the session
	 */
	public function test_order_with_float_quantity_of_one_is_paid_and_session_cleared(): void
	{
		$cart_hash = 'wc_cart_hash_abc123';

		$this->wc_session->shouldReceive( 'get' )->with( 'ppcp_subscription_id' )->andReturn( 'I-SUB123' );
		$this->wc_session->shouldReceive( 'get' )->with( 'ppcp_subscription_cart_hash' )->andReturn( $cart_hash );
		$this->wc_session->shouldReceive( 'set' )->with( 'ppcp_subscription_id', null )->once();
		$this->wc_session->shouldReceive( 'set' )->with( 'ppcp_subscription_cart_hash', null )->once();

		$this->billing_subscriptions->shouldReceive( 'subscription' )->with( 'I-SUB123' )
			->andReturn( $this->create_active_subscription( 'PLAN-1' ) );
		$this->wc_order->shouldReceive( 'get_items' )->andReturn( array( $this->create_plan_item( 'PLAN-1', 1.0 ) ) );

		$paypal_order    = Mockery::mock( 'WooCommerce\PayPalCommerce\ApiClient\Entity\Order' );
		$session_handler = $this->container->get( 'session.handler' );
		$session_handler->shouldReceive( 'order' )->andReturn( $paypal_order );

		$this->gateway->shouldReceive( 'add_paypal_meta' )->withAnyArgs();
		$this->gateway->shouldReceive( 'get_paypal_order_transaction_id' )->andReturn( null );

		when( 'wcs_get_subscriptions_for_order' )->justReturn( array() );

		$this->wc_order->shouldReceive( 'get_cart_hash' )->andReturn( $cart_hash );
		$this->wc_order->shouldReceive( 'payment_complete' )->once();

		$result = $this->sut->handle_before_order_process( true, $this->gateway, $this->wc_order );

		$this->assertFalse( $result );
	}

	/**
	 * @scenario Given a customer's cart changes (item added or removed) after a subscription approval
	 *           has stored ppcp_subscription_id in session, when the cart change event fires, then
	 *           ppcp_subscription_id must be cleared from WC()->session as housekeeping (the
	 *           cart-hash comparison in handle_before_order_process is the actual security gate).
	 */
	public function test_session_cleared_when_cart_item_is_removed(): void
	{
		// Arrange
		$this->wc_session->shouldReceive( 'set' )->with( 'ppcp_subscription_id', null )->once();
		$this->wc_session->shouldReceive( 'set' )->with( 'ppcp_subscription_cart_hash', null )->once();

		// When
		$this->sut->clear_subscription_on_cart_change();

		// Then — Mockery expectation verified in tearDown
		$this->addToAssertionCount( 1 );
	}

	/**
	 * GIVEN a customer approved a PayPal subscription and the cart hash still matches
	 * WHEN the order being paid does not hold exactly one unit of the product of the approved plan
	 * THEN the order is not marked as paid and the customer is asked to approve again
	 * AND the approval stays in the session
	 *
	 * @dataProvider orders_not_matching_the_approved_plan_provider
	 */
	public function test_order_not_matching_approved_plan_is_not_paid( string $scenario ): void
	{
		$cart_hash = 'wc_cart_hash_abc123';

		$this->wc_session->shouldReceive( 'get' )->with( 'ppcp_subscription_id' )->andReturn( 'I-SUB123' );
		$this->wc_session->shouldReceive( 'get' )->with( 'ppcp_subscription_cart_hash' )->andReturn( $cart_hash );
		$this->wc_session->shouldNotReceive( 'set' );

		$this->billing_subscriptions->shouldReceive( 'subscription' )->with( 'I-SUB123' )
			->andReturn( $this->create_active_subscription( 'PLAN-1' ) );

		$this->wc_order->shouldReceive( 'get_cart_hash' )->andReturn( $cart_hash );
		$this->wc_order->shouldReceive( 'get_id' )->andReturn( 42 );
		$this->wc_order->shouldReceive( 'get_items' )->andReturn( $this->create_items_for( $scenario ) );
		$this->wc_order->shouldNotReceive( 'payment_complete' );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Subscription could not be validated. Please approve the payment again.' );

		$this->sut->handle_before_order_process( true, $this->gateway, $this->wc_order );
	}

	public function orders_not_matching_the_approved_plan_provider(): array
	{
		return array(
			'order holds two line items'                  => array( 'two_items' ),
			'single item has quantity two'                => array( 'quantity_two' ),
			'product belongs to a different plan'         => array( 'other_plan' ),
			'product has no plan, e.g. variation'         => array( 'no_plan' ),
			'order has no line items'                     => array( 'no_items' ),
		);
	}

	private function create_items_for( string $scenario ): array
	{
		switch ( $scenario ) {
			case 'two_items':
				return array( $this->create_plan_item( 'PLAN-1' ), $this->create_plan_item( 'PLAN-1' ) );
			case 'quantity_two':
				return array( $this->create_plan_item( 'PLAN-1', 2 ) );
			case 'other_plan':
				return array( $this->create_plan_item( 'PLAN-CHEAP' ) );
			case 'no_plan':
				return array( $this->create_plan_item( null ) );
			default:
				return array();
		}
	}

	/**
	 * Builds an order line item whose product is connected to the given plan, or to none for null.
	 *
	 * @param string|null $plan_id  The connected plan ID.
	 * @param int|float   $quantity The quantity, a float when a decimal-quantity plugin is active.
	 */
	private function create_plan_item( ?string $plan_id, $quantity = 1 ): WC_Order_Item_Product
	{
		$product = Mockery::mock( WC_Product::class );
		$product->shouldReceive( 'get_meta' )->with( 'ppcp_subscription_plan' )
			->andReturn( null === $plan_id ? '' : array( 'id' => $plan_id ) );

		$item = Mockery::mock( WC_Order_Item_Product::class );
		$item->shouldReceive( 'get_quantity' )->andReturn( $quantity );
		$item->shouldReceive( 'get_product' )->andReturn( $product );

		return $item;
	}

	/**
	 * GIVEN a connected subscription variation whose parent product is not sold individually
	 * WHEN "Connect to PayPal" is ticked and the product meta is saved
	 * THEN the parent product is set to sold individually and saved once
	 */
	public function test_connecting_variation_marks_parent_sold_individually(): void
	{
		$parent = $this->create_parent_product( false );
		$parent->shouldReceive( 'set_sold_individually' )->once()->with( true );
		$parent->shouldReceive( 'save' )->once();
		when( 'wc_get_product' )->justReturn( $parent );

		$this->update_product_meta( $this->create_connected_product( 'subscription_variation' ), 'yes' );

		$this->addToAssertionCount( 1 );
	}

	/**
	 * GIVEN a connected subscription variation whose parent product is already sold individually
	 * WHEN "Connect to PayPal" is ticked and the product meta is saved
	 * THEN the parent product is neither modified nor saved
	 */
	public function test_connecting_variation_leaves_parent_alone_when_already_sold_individually(): void
	{
		$parent = $this->create_parent_product( true );
		$parent->shouldNotReceive( 'set_sold_individually' );
		$parent->shouldNotReceive( 'save' );
		when( 'wc_get_product' )->justReturn( $parent );

		$this->update_product_meta( $this->create_connected_product( 'subscription_variation' ), 'yes' );

		$this->addToAssertionCount( 1 );
	}

	/**
	 * GIVEN a connected subscription variation whose parent product cannot be loaded
	 * WHEN "Connect to PayPal" is ticked and the product meta is saved
	 * THEN no error occurs
	 * AND the PayPal product and plan are still updated
	 */
	public function test_connecting_variation_without_loadable_parent_still_updates_paypal(): void
	{
		when( 'wc_get_product' )->justReturn( false );

		$handler = Mockery::mock( SubscriptionsApiHandler::class );
		$handler->shouldReceive( 'update_product' )->once();
		$handler->shouldReceive( 'update_plan' )->once();

		$this->update_product_meta( $this->create_connected_product( 'subscription_variation' ), 'yes', $handler );

		$this->addToAssertionCount( 1 );
	}

	/**
	 * GIVEN a connected simple subscription product
	 * WHEN "Connect to PayPal" is ticked and the product meta is saved
	 * THEN no other product is modified or saved
	 */
	public function test_connecting_simple_subscription_changes_no_other_product(): void
	{
		// A simple subscription has no parent, so no other product is changed.
		$other_product = $this->create_parent_product( false );
		$other_product->shouldNotReceive( 'set_sold_individually' );
		$other_product->shouldNotReceive( 'save' );
		when( 'wc_get_product' )->justReturn( $other_product );

		$this->update_product_meta( $this->create_connected_product( 'subscription' ), 'yes' );

		$this->addToAssertionCount( 1 );
	}

	/**
	 * GIVEN a subscription variation whose parent is not sold individually
	 * WHEN "Connect to PayPal" is not ticked and the product meta is saved
	 * THEN the parent product is not modified or saved
	 *
	 * @dataProvider unticked_connect_values_provider
	 */
	public function test_disconnecting_variation_leaves_parent_untouched( string $posted_value ): void
	{
		$parent = $this->create_parent_product( false );
		$parent->shouldNotReceive( 'set_sold_individually' );
		$parent->shouldNotReceive( 'save' );
		when( 'wc_get_product' )->justReturn( $parent );

		$this->update_product_meta( $this->create_connected_product( 'subscription_variation' ), $posted_value );

		$this->addToAssertionCount( 1 );
	}

	public function unticked_connect_values_provider(): array
	{
		return array(
			'checkbox not submitted' => array( '' ),
			'checkbox explicitly no' => array( 'no' ),
		);
	}

	private function create_parent_product( bool $sold_individually ): Mockery\MockInterface
	{
		$parent = Mockery::mock( WC_Product::class );
		$parent->allows( 'get_sold_individually' )->andReturn( $sold_individually );

		return $parent;
	}

	private function create_connected_product( string $type ): Mockery\MockInterface
	{
		$product = Mockery::mock( WC_Product::class );
		$product->allows( 'get_type' )->andReturn( $type );
		$product->allows( 'get_parent_id' )->andReturn( 42 );
		$product->allows( 'get_sold_individually' )->andReturn( true );
		$product->allows( 'meta_exists' )->andReturn( true );
		$product->allows( 'update_meta_data' );
		$product->allows( 'save' );

		return $product;
	}

	private function update_product_meta(
		WC_Product $product,
		string $connect_value,
		?SubscriptionsApiHandler $handler = null
	): void {
		when( 'wc_bool_to_string' )->alias(
			static fn( $value ) => $value ? 'yes' : 'no'
		);

		$handler ??= Mockery::mock( SubscriptionsApiHandler::class )->shouldIgnoreMissing();

		$method = new ReflectionMethod( PayPalSubscriptionsModule::class, 'update_subscription_product_meta' );
		$method->setAccessible( true );

		$_POST['_ppcp_enable_subscription_product'] = $connect_value;
		try {
			$method->invoke( $this->sut, $product, $handler );
		} finally {
			unset( $_POST['_ppcp_enable_subscription_product'] );
		}
	}

	private function create_active_subscription( string $plan_id ): stdClass
	{
		$sub          = new stdClass();
		$sub->status  = 'ACTIVE';
		$sub->plan_id = $plan_id;
		return $sub;
	}
}
