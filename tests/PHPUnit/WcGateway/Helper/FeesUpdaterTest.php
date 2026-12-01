<?php

declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\WcGateway\Helper;

use Mockery;
use Psr\Log\LoggerInterface;
use WC_Order;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\Orders;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Money;
use WooCommerce\PayPalCommerce\ApiClient\Entity\SellerReceivableBreakdown;
use WooCommerce\PayPalCommerce\ApiClient\Factory\CaptureFactory;
use WooCommerce\PayPalCommerce\TestCase;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\PayPalGateway;

/**
 * @covers \WooCommerce\PayPalCommerce\WcGateway\Helper\FeesUpdater
 */
class FeesUpdaterTest extends TestCase
{
	private array $meta = array();

	private FeesUpdater $sut;

	public function setUp(): void
	{
		parent::setUp();

		$this->meta = array();

		$this->sut = new FeesUpdater(
			Mockery::mock( Orders::class ),
			Mockery::mock( CaptureFactory::class ),
			Mockery::mock( LoggerInterface::class )->shouldIgnoreMissing()
		);
	}

	/**
	 * GIVEN a breakdown with a PayPal fee of 3.50 USD
	 * WHEN the breakdown is applied to an order
	 * THEN the order stores the breakdown and the PayPal transaction fee
	 * AND the order is not saved
	 */
	public function test_apply_breakdown_sets_fee_meta_without_saving(): void
	{
		$breakdown = new SellerReceivableBreakdown(
			new Money( 100.00, 'USD' ),
			new Money( 3.50, 'USD' ),
			null,
			new Money( 96.50, 'USD' ),
			null,
			null,
			array()
		);
		$order = $this->make_order();
		$order->expects( 'save' )->never();
		$order->expects( 'save_meta_data' )->never();

		$this->sut->apply_breakdown( $order, $breakdown );

		$this->assertSame( $breakdown->to_array(), $this->meta[ PayPalGateway::FEES_META_KEY ] );
		$this->assertSame( '3.5', $this->meta['PayPal Transaction Fee'] );
	}

	/**
	 * GIVEN a breakdown without a PayPal fee
	 * WHEN the breakdown is applied to an order
	 * THEN only the breakdown is stored
	 * AND the order is not saved
	 */
	public function test_apply_breakdown_skips_transaction_fee_when_breakdown_has_no_fee(): void
	{
		$breakdown = new SellerReceivableBreakdown(
			new Money( 100.00, 'USD' ),
			null,
			null,
			null,
			null,
			null,
			array()
		);
		$order = $this->make_order();
		$order->expects( 'save' )->never();
		$order->expects( 'save_meta_data' )->never();

		$this->sut->apply_breakdown( $order, $breakdown );

		$this->assertSame( array( PayPalGateway::FEES_META_KEY => $breakdown->to_array() ), $this->meta );
	}

	/**
	 * @return WC_Order&\Mockery\MockInterface
	 */
	private function make_order()
	{
		$order = Mockery::mock( WC_Order::class )->shouldIgnoreMissing();
		$order->allows( 'update_meta_data' )->andReturnUsing(
			function ( $key, $value ): void {
				$this->meta[ $key ] = $value;
			}
		);

		return $order;
	}
}
