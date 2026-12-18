<?php

declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\WcGateway\Helper;

use ArrayObject;
use Mockery;
use Psr\Log\LoggerInterface;
use WC_Order;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\Orders;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Capture;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Money;
use WooCommerce\PayPalCommerce\ApiClient\Entity\SellerReceivableBreakdown;
use WooCommerce\PayPalCommerce\ApiClient\Factory\CaptureFactory;
use WooCommerce\PayPalCommerce\Button\Exception\RuntimeException;
use WooCommerce\PayPalCommerce\TestCase;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\PayPalGateway;

/**
 * @covers \WooCommerce\PayPalCommerce\WcGateway\Helper\FeesUpdater
 */
class FeesUpdaterTest extends TestCase
{
	private const PAYPAL_ORDER_ID = 'PAYPAL-ORDER-1';

	/** @var Orders&\Mockery\MockInterface */
	private $orders_endpoint;

	/** @var CaptureFactory&\Mockery\MockInterface */
	private $capture_factory;

	private FeesUpdater $sut;

	public function setUp(): void
	{
		parent::setUp();

		$this->orders_endpoint = Mockery::mock( Orders::class );
		$this->capture_factory = Mockery::mock( CaptureFactory::class );

		$this->sut = new FeesUpdater(
			$this->orders_endpoint,
			$this->capture_factory,
			Mockery::mock( LoggerInterface::class )->shouldIgnoreMissing()
		);
	}

	/**
	 * GIVEN a PayPal order whose capture has a breakdown with a PayPal fee of 3.50 USD
	 * WHEN the fees of a WC order are updated
	 * THEN the order stores the breakdown and the PayPal transaction fee
	 * AND the order is saved after the fee meta was written
	 */
	public function test_update_stores_fee_meta_and_saves_when_capture_has_a_breakdown(): void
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
		$this->paypal_order_has_capture( $this->make_capture( $breakdown ) );
		$meta  = new ArrayObject();
		$order = $this->make_order( $meta );

		$this->sut->update( self::PAYPAL_ORDER_ID, $order );

		$this->assertSame(
			array(
				PayPalGateway::FEES_META_KEY => $breakdown->to_array(),
				'PayPal Transaction Fee'     => '3.5',
				'saved'                      => true,
			),
			$meta->getArrayCopy()
		);
	}

	/**
	 * GIVEN a PayPal order whose capture has no seller receivable breakdown
	 * WHEN the fees of a WC order are updated
	 * THEN nothing is written to the order and it is not saved
	 */
	public function test_update_writes_nothing_when_capture_has_no_breakdown(): void
	{
		$this->paypal_order_has_capture( $this->make_capture( null ) );
		$meta  = new ArrayObject();
		$order = $this->make_order( $meta );

		$this->sut->update( self::PAYPAL_ORDER_ID, $order );

		$this->assertSame( array(), $meta->getArrayCopy() );
	}

	/**
	 * GIVEN PayPal cannot return the order
	 * WHEN the fees of a WC order are updated
	 * THEN no exception is thrown
	 * AND nothing is written to the order
	 */
	public function test_update_writes_nothing_and_does_not_throw_when_paypal_order_cannot_be_fetched(): void
	{
		$this->orders_endpoint->allows( 'order' )->andThrow( new RuntimeException( 'PayPal is down.' ) );
		$meta  = new ArrayObject();
		$order = $this->make_order( $meta );

		$this->sut->update( self::PAYPAL_ORDER_ID, $order );

		$this->assertSame( array(), $meta->getArrayCopy() );
	}

	private function paypal_order_has_capture( Capture $capture ): void
	{
		$body = (object) array(
			'purchase_units' => array(
				(object) array(
					'payments' => (object) array( 'captures' => array( (object) array( 'id' => 'CAPTURE-1' ) ) ),
				),
			),
		);
		$this->orders_endpoint->allows( 'order' )
			->with( self::PAYPAL_ORDER_ID )
			->andReturn( array( 'body' => json_encode( $body ) ) );
		$this->capture_factory->allows( 'from_paypal_response' )->andReturn( $capture );
	}

	private function make_capture( ?SellerReceivableBreakdown $breakdown ): Capture
	{
		$capture = Mockery::mock( Capture::class );
		$capture->allows( 'seller_receivable_breakdown' )->andReturn( $breakdown );

		return $capture;
	}

	private function make_order( ArrayObject $meta ): WC_Order
	{
		$order = Mockery::mock( WC_Order::class );
		$order->allows( 'get_id' )->andReturn( 15 );
		$order->allows( 'update_meta_data' )->andReturnUsing(
			static function ( $key, $value ) use ( $meta ): void {
				$meta[ $key ] = $value;
			}
		);
		$order->allows( 'save' )->andReturnUsing(
			static function () use ( $meta ): int {
				$meta['saved'] = true;
				return 15;
			}
		);

		return $order;
	}
}
