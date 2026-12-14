<?php

declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\Tests\Integration\WcGateway\Processor;

use Mockery;
use WC_Order;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\OrderEndpoint;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Amount;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Capture;
use WooCommerce\PayPalCommerce\ApiClient\Entity\CaptureStatus;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Money;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Order;
use WooCommerce\PayPalCommerce\ApiClient\Entity\OrderStatus;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Payments;
use WooCommerce\PayPalCommerce\ApiClient\Entity\PurchaseUnit;
use WooCommerce\PayPalCommerce\ApiClient\Exception\RuntimeException;
use WooCommerce\PayPalCommerce\Tests\Integration\IntegrationMockedTestCase;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\PayPalGateway;
use WooCommerce\PayPalCommerce\WcGateway\Processor\OrderProcessor;

/**
 * A PayPal order that was captured in an earlier request (e.g. after a 3D Secure
 * challenge) only completes the WC order when it is for the amount of that order.
 */
class OrderProcessorPaidAmountTest extends IntegrationMockedTestCase {

	/**
	 * GIVEN a captured PayPal order for the total of a WC order
	 * WHEN process_captured_and_authorized() runs
	 * THEN the WC order is paid and holds the capture id
	 */
	public function test_captured_order_of_same_amount_completes_the_wc_order(): void {
		$c        = $this->bootstrapModule( array( 'api.endpoint.order' => fn() => Mockery::mock( OrderEndpoint::class ) ) );
		$wc_order = $this->getConfiguredOrder( $this->customer_id, 'ppcp-axo-gateway', array( 'simple' ), array(), false );

		$captured_order = $this->create_captured_paypal_order( $wc_order, (float) $wc_order->get_total() );

		$processor = $c->get( 'wcgateway.order-processor' );
		assert( $processor instanceof OrderProcessor );
		$processor->process_captured_and_authorized( $wc_order, $captured_order );

		$wc_order = wc_get_order( $wc_order->get_id() );
		$this->assertSame( 'processing', $wc_order->get_status() );
		$this->assertSame( 'TEST-CAPTURE-SAME-AMOUNT', $wc_order->get_transaction_id() );
	}

	/**
	 * GIVEN a captured PayPal order that was created for the WC order
	 * AND the WC order changed since, so its total is no longer the captured amount
	 * WHEN process_captured_and_authorized() runs
	 * THEN it refuses and the WC order is neither paid nor linked to the PayPal order
	 */
	public function test_captured_order_of_another_amount_does_not_complete_the_wc_order(): void {
		$c        = $this->bootstrapModule( array( 'api.endpoint.order' => fn() => Mockery::mock( OrderEndpoint::class ) ) );
		$wc_order = $this->getConfiguredOrder( $this->customer_id, 'ppcp-axo-gateway', array( 'simple' ), array(), false );

		$captured_order = $this->create_captured_paypal_order( $wc_order, (float) $wc_order->get_total() - 1 );

		$processor = $c->get( 'wcgateway.order-processor' );
		assert( $processor instanceof OrderProcessor );

		try {
			$processor->process_captured_and_authorized( $wc_order, $captured_order );
			$this->fail( 'Expected process_captured_and_authorized() to refuse the amount.' );
		} catch ( RuntimeException $exception ) {
			$this->assertStringContainsString( 'does not match', $exception->getMessage() );
		}

		$wc_order = wc_get_order( $wc_order->get_id() );
		$this->assertSame( 'pending', $wc_order->get_status() );
		$this->assertEmpty( $wc_order->get_transaction_id() );
		$this->assertEmpty( $wc_order->get_meta( PayPalGateway::ORDER_ID_META_KEY ) );
	}

	/**
	 * A COMPLETED PayPal order created for the WC order, with one completed capture.
	 */
	private function create_captured_paypal_order( WC_Order $wc_order, float $amount ): Order {
		$order_status = Mockery::mock( OrderStatus::class );
		$order_status->shouldReceive( 'is' )->andReturnUsing(
			static fn( string $status ): bool => OrderStatus::COMPLETED === $status
		);
		$order_status->shouldReceive( 'name' )->andReturn( OrderStatus::COMPLETED );

		$capture_status = Mockery::mock( CaptureStatus::class )->shouldIgnoreMissing();
		$capture_status->shouldReceive( 'name' )->andReturn( CaptureStatus::COMPLETED );
		$capture_status->shouldReceive( 'details' )->andReturn( null );

		$capture = Mockery::mock( Capture::class )->shouldIgnoreMissing();
		$capture->shouldReceive( 'id' )->andReturn( 'TEST-CAPTURE-SAME-AMOUNT' );
		$capture->shouldReceive( 'status' )->andReturn( $capture_status );

		$payments = Mockery::mock( Payments::class )->shouldIgnoreMissing();
		$payments->shouldReceive( 'captures' )->andReturn( array( $capture ) );
		$payments->shouldReceive( 'authorizations' )->andReturn( array() );

		$purchase_unit = Mockery::mock( PurchaseUnit::class )->shouldIgnoreMissing();
		$purchase_unit->shouldReceive( 'custom_id' )->andReturn( (string) $wc_order->get_id() );
		$purchase_unit->shouldReceive( 'amount' )->andReturn( new Amount( new Money( $amount, $wc_order->get_currency() ) ) );
		$purchase_unit->shouldReceive( 'payments' )->andReturn( $payments );

		$paypal_order = Mockery::mock( Order::class )->shouldIgnoreMissing();
		$paypal_order->shouldReceive( 'id' )->andReturn( 'PP-CAPTURED-' . $wc_order->get_id() );
		$paypal_order->shouldReceive( 'intent' )->andReturn( 'CAPTURE' );
		$paypal_order->shouldReceive( 'status' )->andReturn( $order_status );
		$paypal_order->shouldReceive( 'purchase_units' )->andReturn( array( $purchase_unit ) );

		return $paypal_order;
	}
}
