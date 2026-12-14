<?php

declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\PayPalSubscriptions;

use Exception;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Psr\Log\LoggerInterface;
use RuntimeException;
use stdClass;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;
use WC_Subscription;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\BillingSubscriptions;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Money;
use WooCommerce\PayPalCommerce\TestCase;
use function Brain\Monkey\Functions\when;

/**
 * @covers \WooCommerce\PayPalCommerce\PayPalSubscriptions\RenewalHandler
 */
class RenewalHandlerTest extends TestCase
{
	use MockeryPHPUnitIntegration;

	private const PAYPAL_SUBSCRIPTION_ID = 'I-SUBSCRIPTION';

	private RenewalHandler $sut;

	/** @var BillingSubscriptions&\Mockery\MockInterface */
	private $billing_subscriptions;

	public function setUp(): void
	{
		parent::setUp();

		$this->billing_subscriptions = Mockery::mock( BillingSubscriptions::class );
		$logger                      = Mockery::mock( LoggerInterface::class )->shouldIgnoreMissing();

		$this->sut = new RenewalHandler( $logger, $this->billing_subscriptions );
	}

	/**
	 * GIVEN a renewal sale in the subscription's currency
	 * AND the PayPal subscription bills the plan the product is linked to, without overrides
	 * WHEN the sale is processed
	 * THEN the renewal order is marked as paid once
	 * AND it is not put on hold
	 * AND the transaction id is recorded on it
	 *
	 * @dataProvider paying_subscription_provider
	 */
	public function test_renewal_order_is_paid_when_the_paypal_subscription_matches_the_plan(
		?string $linked_plan_id,
		stdClass $paypal_subscription
	): void {
		$subscription  = $this->renewal_subscription( 'USD', $linked_plan_id );
		$renewal_order = $this->renewal_order();
		$this->paypal_returns( $paypal_subscription );

		$renewal_order->shouldReceive( 'payment_complete' )->once();
		$renewal_order->shouldReceive( 'update_status' )->never();
		$renewal_order->shouldReceive( 'set_transaction_id' )->once()->with( 'SALE-1' );

		$this->sut->process( array( $subscription ), 'SALE-1', new Money( 10.0, 'USD' ) );
	}

	public function paying_subscription_provider(): array
	{
		return array(
			'plan matches the product link'              => array( 'P-LINKED', $this->paypal_subscription( 'P-LINKED' ) ),
			'product has no plan link to compare with'   => array( null, $this->paypal_subscription( 'P-ANY' ) ),
			'plan_overridden explicitly false'           => array( 'P-LINKED', $this->paypal_subscription( 'P-LINKED', false ) ),
		);
	}

	/**
	 * GIVEN a renewal sale that PayPal collected under conditions the merchant did not set up
	 * WHEN the sale is processed
	 * THEN the renewal order is not marked as paid
	 * AND it is put on hold with a note for the merchant
	 *
	 * @dataProvider suspicious_sale_provider
	 */
	public function test_renewal_order_is_held_when_the_sale_cannot_be_trusted(
		string $sale_currency,
		$paypal_response
	): void {
		$subscription  = $this->renewal_subscription( 'USD', 'P-LINKED' );
		$renewal_order = $this->renewal_order();
		$this->paypal_returns( $paypal_response );

		$renewal_order->shouldReceive( 'payment_complete' )->never();
		$renewal_order->shouldReceive( 'update_status' )->once()->with( 'on-hold', Mockery::type( 'string' ) );

		$this->sut->process( array( $subscription ), 'SALE-1', new Money( 0.01, $sale_currency ) );
	}

	public function suspicious_sale_provider(): array
	{
		return array(
			'sale currency differs from the subscription' => array( 'JPY', $this->paypal_subscription( 'P-LINKED' ) ),
			'buyer overrode the plan on PayPal'           => array( 'USD', $this->paypal_subscription( 'P-LINKED', true ) ),
			'PayPal bills a different plan'               => array( 'USD', $this->paypal_subscription( 'P-OTHER' ) ),
			'PayPal subscription cannot be fetched'       => array( 'USD', new RuntimeException( 'PayPal is down' ) ),
		);
	}

	/**
	 * GIVEN a renewal sale that is held because its currency differs
	 * WHEN the sale is processed
	 * THEN the transaction id is still recorded on the renewal order for the merchant
	 */
	public function test_transaction_id_is_recorded_on_a_held_renewal_order(): void
	{
		$subscription  = $this->renewal_subscription( 'USD', 'P-LINKED' );
		$renewal_order = $this->renewal_order();
		$this->paypal_returns( $this->paypal_subscription( 'P-LINKED' ) );

		$renewal_order->allows( 'update_status' );
		$renewal_order->shouldReceive( 'set_transaction_id' )->once()->with( 'SALE-1' );

		$this->sut->process( array( $subscription ), 'SALE-1', new Money( 10.0, 'JPY' ) );
	}

	/**
	 * GIVEN a sale that arrives within hours of the subscription start, before any renewal
	 * WHEN the sale is processed
	 * THEN the transaction id is stored on the parent order
	 * AND the PayPal subscription is not fetched
	 * AND no renewal order is created
	 */
	public function test_parent_order_sale_is_recorded_without_asking_paypal(): void
	{
		$subscription = $this->subscription( 'USD', null, '', time() - 60 );
		$subscription->allows( 'get_parent' )->andReturn( 77 );
		$subscription->allows( 'update_meta_data' );
		$subscription->allows( 'save_meta_data' );

		$parent_order = Mockery::mock( WC_Order::class );
		$parent_order->allows( 'get_id' )->andReturn( 77 );
		$parent_order->allows( 'save' );
		$parent_order->allows( 'add_order_note' );
		$parent_order->shouldReceive( 'set_transaction_id' )->once()->with( 'SALE-1' );
		when( 'wc_get_order' )->justReturn( $parent_order );
		when( 'wcs_create_renewal_order' )->alias(
			function () {
				throw new Exception( 'No renewal order may be created for the first payment.' );
			}
		);

		$this->billing_subscriptions->shouldReceive( 'subscription' )->never();

		$this->sut->process( array( $subscription ), 'SALE-1', new Money( 10.0, 'USD' ) );
	}

	private function paypal_subscription( string $plan_id, ?bool $plan_overridden = null ): stdClass
	{
		$paypal_subscription          = new stdClass();
		$paypal_subscription->plan_id = $plan_id;
		if ( null !== $plan_overridden ) {
			$paypal_subscription->plan_overridden = $plan_overridden;
		}

		return $paypal_subscription;
	}

	/**
	 * @param stdClass|Exception $response What PayPal answers for the subscription.
	 */
	private function paypal_returns( $response ): void
	{
		$expectation = $this->billing_subscriptions->shouldReceive( 'subscription' )->with( self::PAYPAL_SUBSCRIPTION_ID );
		if ( $response instanceof Exception ) {
			$expectation->andThrow( $response );
			return;
		}

		$expectation->andReturn( $response );
	}

	private function renewal_subscription( string $currency, ?string $linked_plan_id ): WC_Subscription
	{
		return $this->subscription( $currency, $linked_plan_id, 'true', time() - 100 * 3600 );
	}

	private function subscription( string $currency, ?string $linked_plan_id, string $renewal_flag, int $start_time ): WC_Subscription
	{
		$product = Mockery::mock( WC_Product::class );
		$product->allows( 'get_meta' )
			->with( 'ppcp_subscription_plan' )
			->andReturn( null === $linked_plan_id ? '' : array( 'id' => $linked_plan_id ) );

		$item = Mockery::mock( WC_Order_Item_Product::class );
		$item->allows( 'get_product' )->andReturn( $product );

		$subscription = Mockery::mock( WC_Subscription::class );
		$subscription->allows( 'get_id' )->andReturn( 5 );
		$subscription->allows( 'get_currency' )->andReturn( $currency );
		$subscription->allows( 'get_payment_method' )->andReturn( 'ppcp-gateway' );
		$subscription->allows( 'get_items' )->andReturn( array( $item ) );
		$subscription->allows( 'get_time' )->with( 'start' )->andReturn( $start_time );
		$subscription->allows( 'get_meta' )->with( '_ppcp_is_subscription_renewal' )->andReturn( $renewal_flag );
		$subscription->allows( 'get_meta' )->with( 'ppcp_subscription' )->andReturn( self::PAYPAL_SUBSCRIPTION_ID );
		$subscription->allows( 'update_status' );

		return $subscription;
	}

	private function renewal_order(): WC_Order
	{
		$renewal_order = Mockery::mock( WC_Order::class );
		$renewal_order->allows( 'get_id' )->andReturn( 99 );
		$renewal_order->allows( 'set_payment_method' );
		$renewal_order->allows( 'save' );
		$renewal_order->allows( 'add_order_note' );
		when( 'wcs_create_renewal_order' )->justReturn( $renewal_order );

		return $renewal_order;
	}
}
