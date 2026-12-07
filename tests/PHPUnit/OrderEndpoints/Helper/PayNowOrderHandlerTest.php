<?php

declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\OrderEndpoints\Helper;

use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use WC_Order;
use LogicException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Amount;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Money;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Order;
use WooCommerce\PayPalCommerce\ApiClient\Entity\PurchaseUnit;
use WooCommerce\PayPalCommerce\ApiClient\Factory\AmountFactory;
use WooCommerce\PayPalCommerce\Button\Helper\Context;
use WooCommerce\PayPalCommerce\Settings\Data\SettingsProvider;
use WooCommerce\PayPalCommerce\TestCase;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\PayPalGateway;
use function Brain\Monkey\Functions\when;

/**
 * @covers \WooCommerce\PayPalCommerce\OrderEndpoints\Helper\PayNowOrderHandler
 */
class PayNowOrderHandlerTest extends TestCase
{
	use MockeryPHPUnitIntegration;

	private WooCommerceOrderCreator $wc_order_creator;
	private PayPalGateway $gateway;
	private Order $paypal_order;
	private PayNowOrderHandler $sut;
	private Amount $payable;
	private bool $amount_approved = false;
	private \Mockery\MockInterface $wc_order;

	public function setUp(): void
	{
		parent::setUp();

		$this->wc_order_creator = Mockery::mock( WooCommerceOrderCreator::class );
		$this->gateway          = Mockery::mock( PayPalGateway::class );
		$this->paypal_order     = Mockery::mock( Order::class );

		$this->sut = $this->create_sut( true, false );
	}

	private function usd( float $value ): Amount
	{
		return new Amount( new Money( $value, 'USD' ) );
	}

	private function approve_amount( Amount $amount ): void
	{
		if ( $this->amount_approved ) {
			throw new LogicException( 'The approved amount was already set for this PayPal order; a second call has no effect.' );
		}
		$this->amount_approved = true;

		$purchase_unit = Mockery::mock( PurchaseUnit::class );
		$purchase_unit->allows( 'amount' )->andReturn( $amount );

		$this->paypal_order->allows( 'purchase_units' )->andReturn( array( $purchase_unit ) );
		$this->paypal_order->allows( 'id' )->andReturn( 'ORDER-1' );
	}

	private function create_sut( bool $pay_now_enabled, bool $is_checkout ): PayNowOrderHandler
	{
		$context = Mockery::mock( Context::class );
		$context->shouldReceive( 'is_checkout' )->andReturn( $is_checkout );

		$settings_provider = Mockery::mock( SettingsProvider::class );
		$settings_provider->shouldReceive( 'enable_pay_now' )->andReturn( $pay_now_enabled );

		$amount_factory = Mockery::mock( AmountFactory::class );
		$amount_factory->allows( 'from_wc_order' )->andReturnUsing(
			fn(): Amount => $this->payable
		);

		return new PayNowOrderHandler(
			$this->wc_order_creator,
			$this->gateway,
			$settings_provider,
			$context,
			$amount_factory,
			Mockery::mock( LoggerInterface::class )->shouldIgnoreMissing()
		);
	}

	/**
	 * GIVEN an approval request, the Pay Now setting and the current page
	 * WHEN the handler is asked whether the approval completes the purchase
	 * THEN it applies only if the client asks for a WC order, Pay Now is on and the page is not checkout
	 *
	 * @dataProvider applies_provider
	 */
	public function test_applies_only_when_all_conditions_are_met(
		array $request_data,
		bool $pay_now_enabled,
		bool $is_checkout,
		bool $expected
	): void {
		$sut = $this->create_sut( $pay_now_enabled, $is_checkout );

		$this->assertSame( $expected, $sut->applies( $request_data ) );
	}

	public function applies_provider(): array
	{
		$asked = array( 'should_create_wc_order' => true );

		return array(
			'all three conditions are met' => array( $asked, true, false, true ),
			'client does not ask for a WC order' => array( array( 'should_create_wc_order' => false ), true, false, false ),
			'request has no should_create_wc_order key' => array( array( 'order_id' => 'ORDER-1' ), true, false, false ),
			'Pay Now is disabled' => array( $asked, false, false, false ),
			'current page is the checkout' => array( $asked, true, true, false ),
		);
	}

	/**
	 * GIVEN an approved PayPal order and a WC order created from the cart
	 * WHEN the gateway returns a redirect for the payment
	 * THEN the handler returns exactly that redirect
	 *
	 * @dataProvider gateway_redirect_provider
	 */
	public function test_pay_returns_the_redirect_of_the_gateway( string $redirect ): void
	{
		$this->approve_amount( $this->usd( 10.0 ) );
		$this->payable = $this->usd( 10.0 );

		$cart = $this->prepare_payment( null, 'processing', $redirect );
		$cart->shouldReceive( 'empty_cart' );

		$this->assertSame( $redirect, $this->sut->pay( $this->paypal_order ) );
	}

	public function gateway_redirect_provider(): array
	{
		return array(
			'order-received URL after a successful payment' => array( 'https://shop.example/checkout/order-received/55/?key=wc_order_abc' ),
			'PayPal approval URL when payment needs another approval' => array( 'https://www.paypal.com/checkoutnow?token=ORDER-1' ),
			'checkout URL when the payment fails' => array( 'https://shop.example/checkout/' ),
		);
	}

	/**
	 * GIVEN a WC order for which the gateway reports success
	 * WHEN the order has a given status after the payment
	 * THEN the cart is emptied unless the order is pending, failed or canceled
	 *
	 * @dataProvider order_status_provider
	 */
	public function test_pay_empties_cart_depending_on_order_status( string $status, bool $cart_is_emptied ): void
	{
		$this->approve_amount( $this->usd( 10.0 ) );
		$this->payable = $this->usd( 10.0 );

		$cart = $this->prepare_payment( null, $status, 'https://shop.example/checkout/order-received/55/' );
		$cart->shouldReceive( 'empty_cart' )->times( $cart_is_emptied ? 1 : 0 );

		$this->sut->pay( $this->paypal_order );

		$this->addToAssertionCount( 1 );
	}

	public function order_status_provider(): array
	{
		return array(
			'processing order empties the cart' => array( 'processing', true ),
			'completed order empties the cart' => array( 'completed', true ),
			'on-hold order (authorize only) empties the cart' => array( 'on-hold', true ),
			'pending order (retry) keeps the cart' => array( 'pending', false ),
			'failed order keeps the cart' => array( 'failed', false ),
			'canceled order keeps the cart' => array( 'cancelled', false ),
		);
	}

	/**
	 * GIVEN the payer and shipping data of the buyer's request
	 * WHEN the order is paid
	 * THEN the WC order is created from the PayPal order, the cart and that data
	 *
	 * @dataProvider paypal_data_provider
	 */
	public function test_pay_passes_the_paypal_data_to_the_order_creator( ?array $paypal_data ): void
	{
		$this->approve_amount( $this->usd( 10.0 ) );
		$this->payable = $this->usd( 10.0 );

		$cart = $this->prepare_payment( $paypal_data, 'processing', 'https://shop.example/checkout/' );
		$cart->shouldReceive( 'empty_cart' );

		$this->sut->pay( $this->paypal_order, $paypal_data );

		$this->addToAssertionCount( 1 );
	}

	public function paypal_data_provider(): array
	{
		return array(
			'payer data from the request' => array( array( 'payer' => array( 'email_address' => 'buyer@example.com' ) ) ),
			'no data from the request' => array( null ),
		);
	}

	/**
	 * GIVEN a buyer approved a PayPal order and the cart now comes to less, or in another currency
	 * WHEN the order is paid
	 * THEN the WC order is deleted and the payment is refused with a message to check the cart
	 * AND the gateway is never called
	 *
	 * @dataProvider payable_below_approval_provider
	 */
	public function test_pay_refuses_an_order_below_the_approved_amount( Amount $approved, Amount $payable ): void
	{
		$this->approve_amount( $approved );
		$this->payable = $payable;

		$this->prepare_order_creation( null );
		$this->wc_order->shouldReceive( 'delete' )->once()->with( true );
		$this->gateway->shouldNotReceive( 'process_payment' );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Your cart changed after you approved the payment. Check your cart and try again.' );

		$this->sut->pay( $this->paypal_order );
	}

	public function payable_below_approval_provider(): array
	{
		return array(
			'payable is lower than approved' => array(
				new Amount( new Money( 10.0, 'USD' ) ),
				new Amount( new Money( 9.99, 'USD' ) ),
			),
			'payable is in another currency with the same value' => array(
				new Amount( new Money( 10.0, 'USD' ) ),
				new Amount( new Money( 10.0, 'EUR' ) ),
			),
			'payable is in another currency with a higher value' => array(
				new Amount( new Money( 10.0, 'USD' ) ),
				new Amount( new Money( 25.0, 'EUR' ) ),
			),
		);
	}

	/**
	 * GIVEN a buyer approved a PayPal order and the cart comes to the same or a higher amount
	 * WHEN the order is paid
	 * THEN the payment goes to the gateway and the WC order is kept
	 *
	 * @dataProvider payable_not_below_approval_provider
	 */
	public function test_pay_proceeds_when_the_order_is_not_below_the_approved_amount( Amount $approved, Amount $payable ): void
	{
		$this->approve_amount( $approved );
		$this->payable = $payable;

		$cart = $this->prepare_payment( null, 'processing', 'https://shop.example/checkout/order-received/55/' );
		$cart->shouldReceive( 'empty_cart' );
		$this->wc_order->shouldReceive( 'delete' )->never();

		$redirect = $this->sut->pay( $this->paypal_order );

		$this->assertSame( 'https://shop.example/checkout/order-received/55/', $redirect );
	}

	public function payable_not_below_approval_provider(): array
	{
		return array(
			'payable equals the approved amount' => array(
				new Amount( new Money( 10.0, 'USD' ) ),
				new Amount( new Money( 10.0, 'USD' ) ),
			),
			'payable is higher than approved' => array(
				new Amount( new Money( 10.0, 'USD' ) ),
				new Amount( new Money( 12.5, 'USD' ) ),
			),
		);
	}

	/**
	 * GIVEN the approved PayPal order has no purchase unit to compare with
	 * WHEN the order is paid
	 * THEN the payment goes to the gateway
	 */
	public function test_pay_proceeds_when_the_paypal_order_has_no_purchase_unit(): void
	{
		$paypal_order = Mockery::mock( Order::class );
		$paypal_order->allows( 'purchase_units' )->andReturn( array() );
		$this->paypal_order = $paypal_order;
		$this->payable      = new Amount( new Money( 1.0, 'USD' ) );

		$cart = $this->prepare_payment( null, 'processing', 'https://shop.example/checkout/order-received/55/' );
		$cart->shouldReceive( 'empty_cart' );

		$redirect = $this->sut->pay( $this->paypal_order );

		$this->assertSame( 'https://shop.example/checkout/order-received/55/', $redirect );
	}

	/**
	 * Sets up the order creator, the gateway and the WC globals for one payment.
	 * The order creator only returns the WC order for the expected arguments.
	 *
	 * @return \Mockery\MockInterface The WC cart double.
	 */
	private function prepare_payment( ?array $paypal_data, string $status, string $redirect ): \Mockery\MockInterface
	{
		$cart = $this->prepare_order_creation( $paypal_data );

		$reloaded_order = Mockery::mock( WC_Order::class );
		$reloaded_order->shouldReceive( 'has_status' )->andReturnUsing(
			static fn( $statuses ): bool => in_array( $status, (array) $statuses, true )
		);
		when( 'wc_get_order' )->justReturn( $reloaded_order );

		$this->gateway->shouldReceive( 'process_payment' )
			->with( 55 )
			->andReturn( array( 'result' => 'success', 'redirect' => $redirect ) );

		return $cart;
	}

	private function prepare_order_creation( ?array $paypal_data ): \Mockery\MockInterface
	{
		$cart = Mockery::mock();
		$wc   = Mockery::mock();

		$wc->cart = $cart;
		when( 'WC' )->justReturn( $wc );

		$this->wc_order = Mockery::mock( WC_Order::class );
		$this->wc_order->shouldReceive( 'get_id' )->andReturn( 55 );

		$this->wc_order_creator->shouldReceive( 'create_from_paypal_order' )
			->with( $this->paypal_order, $cart, $paypal_data )
			->andReturn( $this->wc_order );

		return $cart;
	}
}
