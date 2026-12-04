<?php

declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\Webhooks\Handler;

use Mockery;
use Psr\Log\LoggerInterface;
use WooCommerce\PayPalCommerce\ApiClient\Entity\SellerReceivableBreakdown;
use WooCommerce\PayPalCommerce\PayPalSubscriptions\RenewalHandler;
use WooCommerce\PayPalCommerce\TestCase;
use WP_REST_Request;
use function Brain\Monkey\Functions\when;

/**
 * @covers \WooCommerce\PayPalCommerce\Webhooks\Handler\PaymentSaleCompleted
 */
class PaymentSaleCompletedTest extends TestCase
{
	private const SALE_ID = 'SALE-1';

	/** @var array<int, array{0: string, 1: SellerReceivableBreakdown|null}> */
	private array $processed = array();

	private PaymentSaleCompleted $sut;

	public function setUp(): void
	{
		parent::setUp();

		$this->processed = array();

		$renewal_handler = Mockery::mock( RenewalHandler::class );
		$renewal_handler->allows( 'process' )->andReturnUsing(
			function ( array $subscriptions, string $transaction_id, ?SellerReceivableBreakdown $breakdown = null ): void {
				$this->processed[] = array( $transaction_id, $breakdown );
			}
		);

		$logger = Mockery::mock( LoggerInterface::class )->shouldIgnoreMissing();

		$this->sut = new PaymentSaleCompleted( $logger, $renewal_handler );

		when( 'wcs_get_subscriptions' )->justReturn( array( 'SUBSCRIPTION' ) );
	}

	/**
	 * GIVEN a subscription linked to a billing agreement
	 * WHEN PayPal reports a completed sale of 10.00 USD with a 0.64 USD transaction fee
	 * THEN the renewal is processed with the sale's transaction ID
	 * AND the fee breakdown carries gross 10.00, fee 0.64 and net 9.36 in USD
	 */
	public function test_renewal_receives_fee_breakdown_of_the_sale(): void
	{
		$this->handle(
			array(
				'amount'          => array( 'total' => '10.00', 'currency' => 'USD' ),
				'transaction_fee' => array( 'value' => '0.64', 'currency' => 'USD' ),
			)
		);

		$this->assertCount( 1, $this->processed );
		list( $transaction_id, $breakdown ) = $this->processed[0];
		$this->assertSame( self::SALE_ID, $transaction_id );
		$this->assertInstanceOf( SellerReceivableBreakdown::class, $breakdown );
		$this->assertSame( 10.0, $breakdown->gross_amount()->value() );
		$this->assertSame( 0.64, $breakdown->paypal_fee()->value() );
		$this->assertSame( 9.36, $breakdown->net_amount()->value() );
		$this->assertSame( 'USD', $breakdown->gross_amount()->currency_code() );
		$this->assertSame( 'USD', $breakdown->paypal_fee()->currency_code() );
		$this->assertSame( 'USD', $breakdown->net_amount()->currency_code() );
	}

	/**
	 * GIVEN a subscription linked to a billing agreement
	 * WHEN PayPal reports a completed sale whose fee cannot be determined reliably
	 * THEN the renewal is still processed
	 * AND it receives no fee breakdown
	 *
	 * @dataProvider unreliable_fee_provider
	 */
	public function test_renewal_receives_no_breakdown_when_sale_fee_is_unreliable( array $sale_extras ): void
	{
		$this->handle( $sale_extras );

		$this->assertCount( 1, $this->processed );
		$this->assertSame( self::SALE_ID, $this->processed[0][0] );
		$this->assertNull( $this->processed[0][1] );
	}

	public function unreliable_fee_provider(): array
	{
		$amount = array( 'total' => '10.00', 'currency' => 'USD' );

		return array(
			'transaction fee is missing'         => array( array( 'amount' => $amount ) ),
			'fee currency differs from the sale' => array( array( 'amount' => $amount, 'transaction_fee' => array( 'value' => '0.58', 'currency' => 'EUR' ) ) ),
			'fee currency is missing'            => array( array( 'amount' => $amount, 'transaction_fee' => array( 'value' => '0.64' ) ) ),
			'fee value is not numeric'           => array( array( 'amount' => $amount, 'transaction_fee' => array( 'value' => 'n/a', 'currency' => 'USD' ) ) ),
			'sale total is missing'              => array( array( 'amount' => array( 'currency' => 'USD' ), 'transaction_fee' => array( 'value' => '0.64', 'currency' => 'USD' ) ) ),
			'sale currency is missing'           => array( array( 'amount' => array( 'total' => '10.00' ), 'transaction_fee' => array( 'value' => '0.64', 'currency' => 'USD' ) ) ),
		);
	}

	private function handle( array $sale_extras ): \WP_REST_Response
	{
		$data = array(
			'id'         => 'WEBHOOK-1',
			'event_type' => 'PAYMENT.SALE.COMPLETED',
			'resource'   => array_merge(
				array(
					'id'                   => self::SALE_ID,
					'billing_agreement_id' => 'I-BILLING-AGREEMENT',
				),
				$sale_extras
			),
		);

		/** @var WP_REST_Request&\Mockery\MockInterface $request */
		$request = Mockery::mock( 'WP_REST_Request, ArrayAccess' );
		$request->allows( 'offsetExists' )->andReturnUsing(
			static function ( $key ) use ( $data ): bool {
				return isset( $data[ $key ] );
			}
		);
		$request->allows( 'offsetGet' )->andReturnUsing(
			static function ( $key ) use ( $data ) {
				return $data[ $key ] ?? null;
			}
		);

		return $this->sut->handle_request( $request );
	}
}
