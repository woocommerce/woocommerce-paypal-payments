<?php

declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\Webhooks\Handler;

use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Psr\Log\NullLogger;
use WC_Subscription;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Money;
use WooCommerce\PayPalCommerce\PayPalSubscriptions\RenewalHandler;
use WooCommerce\PayPalCommerce\TestCase;
use WP_REST_Request;
use function Brain\Monkey\Functions\expect;
use function Brain\Monkey\Functions\when;

/**
 * @covers \WooCommerce\PayPalCommerce\Webhooks\Handler\PaymentSaleCompleted
 */
class PaymentSaleCompletedTest extends TestCase
{
	use MockeryPHPUnitIntegration;

	private PaymentSaleCompleted $sut;

	/** @var RenewalHandler&\Mockery\MockInterface */
	private $renewal_handler;

	public function setUp(): void
	{
		parent::setUp();

		$this->renewal_handler = Mockery::mock( RenewalHandler::class );
		$this->sut             = new PaymentSaleCompleted( new NullLogger(), $this->renewal_handler );
	}

	/**
	 * GIVEN a PAYMENT.SALE.COMPLETED event that carries the amount PayPal collected
	 * AND a subscription linked to the billing agreement
	 * WHEN the event is handled
	 * THEN the renewal handler receives the subscriptions, the transaction id and the sale amount with its currency
	 * AND the event is acknowledged as successful
	 */
	public function test_sale_amount_is_passed_to_the_renewal_handler(): void
	{
		$subscription = Mockery::mock( WC_Subscription::class );
		when( 'wcs_get_subscriptions' )->justReturn( array( $subscription ) );

		$this->renewal_handler->expects( 'process' )
			->once()
			->withArgs(
				function ( array $subscriptions, string $transaction_id, Money $amount ) use ( $subscription ): bool {
					return array( $subscription ) === $subscriptions
						&& 'SALE-TX-001' === $transaction_id
						&& 10.5 === $amount->value()
						&& 'EUR' === $amount->currency_code();
				}
			);

		$response = $this->sut->handle_request( $this->make_request( array( 'total' => '10.50', 'currency' => 'EUR' ) ) );

		$this->assertTrue( $response->get_data()['success'] );
	}

	/**
	 * GIVEN a PAYMENT.SALE.COMPLETED event whose amount is missing, not a number or lacks a currency
	 * WHEN the event is handled
	 * THEN the event is refused
	 * AND no subscription is looked up or renewed
	 *
	 * @dataProvider unusable_amount_provider
	 */
	public function test_sale_without_usable_amount_is_refused( array $amount ): void
	{
		expect( 'wcs_get_subscriptions' )->never();
		$this->renewal_handler->expects( 'process' )->never();

		$response = $this->sut->handle_request( $this->make_request( $amount ) );

		$this->assertFalse( $response->get_data()['success'] );
	}

	public function unusable_amount_provider(): array
	{
		return array(
			'no amount at all'           => array( array() ),
			'total missing'              => array( array( 'currency' => 'USD' ) ),
			'total empty'                => array( array( 'total' => '', 'currency' => 'USD' ) ),
			'total not numeric'          => array( array( 'total' => 'ten dollars', 'currency' => 'USD' ) ),
			'currency missing'           => array( array( 'total' => '10.00' ) ),
			'currency empty'             => array( array( 'total' => '10.00', 'currency' => '' ) ),
		);
	}

	private function make_request( array $amount ): WP_REST_Request
	{
		$resource = array(
			'id'                   => 'SALE-TX-001',
			'billing_agreement_id' => 'I-SUBSCRIPTION',
			'amount'               => $amount,
		);

		/** @var WP_REST_Request&\Mockery\MockInterface $request */
		$request = Mockery::mock( 'WP_REST_Request, ArrayAccess' );
		$request->allows( 'offsetExists' )->andReturn( true );
		$request->allows( 'offsetGet' )->with( 'resource' )->andReturn( $resource );

		return $request;
	}
}
