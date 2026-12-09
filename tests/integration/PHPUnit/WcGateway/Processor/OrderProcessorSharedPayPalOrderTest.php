<?php
declare( strict_types=1 );

namespace WooCommerce\PayPalCommerce\Tests\Integration\WcGateway\Processor;

use Mockery;
use WC_Order;
use WooCommerce\PayPalCommerce\ApiClient\Entity\OrderStatus;
use WooCommerce\PayPalCommerce\ApiClient\Exception\RuntimeException;
use WooCommerce\PayPalCommerce\Session\SessionHandler;
use WooCommerce\PayPalCommerce\Tests\Integration\Fixtures\SharedPayPalOrder;
use WooCommerce\PayPalCommerce\Tests\Integration\IntegrationMockedTestCase;
use WooCommerce\PayPalCommerce\Vendor\Psr\Container\ContainerInterface;
use WooCommerce\PayPalCommerce\WcGateway\Processor\OrderProcessor;

/**
 * One PayPal order is captured once, so it pays at most one WC order,
 * and that order's total is the captured amount.
 */
class OrderProcessorSharedPayPalOrderTest extends IntegrationMockedTestCase {

	/**
	 * GIVEN two pending WC orders with the same total
	 * AND both are processed with the same approved PayPal order
	 * AND the second one is processed completely while the first one waits for PayPal
	 * WHEN both orders have been processed
	 * THEN the second order is refused because the PayPal order is in progress
	 * AND no more WC orders are paid than captures were made
	 */
	public function test_paypal_order_pays_at_most_one_wc_order(): void {
		$order_a = $this->create_pending_order();
		$order_b = $this->create_pending_order();

		$paypal_order = new SharedPayPalOrder(
			'PP-SHARED-' . uniqid(),
			OrderStatus::APPROVED,
			(string) $order_a->get_total(),
			$order_a->get_currency()
		);

		$refusal = $this->process_with_overlap( $paypal_order, $order_a, $order_b );

		$this->assert_refused_because_paypal_order_is_in_progress( $refusal );
		$this->assertLessThanOrEqual(
			$paypal_order->capture_count(),
			count( $this->paid_orders( array( $order_a, $order_b ) ) )
		);
	}

	/**
	 * GIVEN two pending WC orders, the first with a higher total than the second
	 * AND both are processed with the same approved PayPal order
	 * AND the second one is processed completely while the first one waits for PayPal
	 * WHEN both orders have been processed
	 * THEN the second order is refused because the PayPal order is in progress
	 * AND every paid WC order has a total equal to the captured amount
	 */
	public function test_paid_wc_order_total_equals_captured_amount(): void {
		$order_b = $this->create_pending_order();
		$order_a = $this->create_pending_order();
		$order_a->set_total( (string) ( (float) $order_b->get_total() + 5 ) );
		$order_a->save();

		$paypal_order = new SharedPayPalOrder(
			'PP-SHARED-' . uniqid(),
			OrderStatus::APPROVED,
			(string) $order_a->get_total(),
			$order_a->get_currency()
		);

		$refusal = $this->process_with_overlap( $paypal_order, $order_a, $order_b );

		$this->assert_refused_because_paypal_order_is_in_progress( $refusal );

		$mismatched_ids = array();
		foreach ( $this->paid_orders( array( $order_a, $order_b ) ) as $paid_order ) {
			if ( abs( (float) $paid_order->get_total() - (float) $paypal_order->captured_amount() ) > 0.001 ) {
				$mismatched_ids[] = $paid_order->get_id();
			}
		}

		$this->assertSame( array(), $mismatched_ids );
	}

	/**
	 * GIVEN a pending WC order and an approved PayPal order
	 * AND no other request works on that PayPal order
	 * WHEN the order is processed
	 * THEN the PayPal order is captured once
	 * AND the WC order is paid and holds the capture as its transaction
	 */
	public function test_single_wc_order_is_paid_with_the_capture(): void {
		$order = $this->create_pending_order();

		$paypal_order = new SharedPayPalOrder(
			'PP-SHARED-' . uniqid(),
			OrderStatus::APPROVED,
			(string) $order->get_total(),
			$order->get_currency()
		);

		$this->create_processor( $paypal_order )->process( $order );

		$paid_orders = $this->paid_orders( array( $order ) );
		$this->assertSame( 1, $paypal_order->capture_count() );
		$this->assertCount( 1, $paid_orders );
		$this->assertNotEmpty( $paid_orders[0]->get_transaction_id() );
	}

	/**
	 * GIVEN a pending WC order and an approved PayPal order
	 * AND another request captures the PayPal order after this order was read as not captured
	 * WHEN the WC order is processed
	 * THEN the PayPal order is captured once
	 * AND the WC order is paid
	 */
	public function test_wc_order_is_paid_when_paypal_reports_its_order_as_already_captured(): void {
		$order = $this->create_pending_order();

		$paypal_order = new SharedPayPalOrder(
			'PP-SHARED-' . uniqid(),
			OrderStatus::APPROVED,
			(string) $order->get_total(),
			$order->get_currency()
		);
		$paypal_order->run_on_first_patch( fn() => $paypal_order->capture_by_other_request() );

		$this->create_processor( $paypal_order )->process( $order );

		$this->assertSame( 1, $paypal_order->capture_count() );
		$this->assertCount( 1, $this->paid_orders( array( $order ) ) );
	}

	/**
	 * GIVEN two pending WC orders for the same approved PayPal order
	 * AND the second order is paid through the gateway while the first one waits for PayPal
	 * WHEN both requests have finished
	 * THEN the second order is failed
	 * AND the buyer of the second order gets an error
	 * AND the PayPal order is captured once
	 */
	public function test_request_that_cannot_process_the_paypal_order_fails_its_wc_order_with_an_error(): void {
		$order_a = $this->create_pending_order();
		$order_b = $this->create_pending_order();

		$paypal_order = new SharedPayPalOrder(
			'PP-SHARED-' . uniqid(),
			OrderStatus::APPROVED,
			(string) $order_a->get_total(),
			$order_a->get_currency()
		);

		$c         = $this->create_container( $paypal_order );
		$processor = $c->get( 'wcgateway.order-processor' );
		$gateway   = $c->get( 'wcgateway.paypal-gateway' );

		$result = array();
		$paypal_order->run_on_first_patch(
			function () use ( $gateway, $order_b, &$result ): void {
				$result = $gateway->process_payment( $order_b->get_id() );
			}
		);

		$processor->process( wc_get_order( $order_a->get_id() ) );

		$this->assertSame( 'failure', $result['result'] ?? '' );
		$this->assertSame( 'failed', wc_get_order( $order_b->get_id() )->get_status() );
		$this->assertNotEmpty( wc_get_notices( 'error' ) );
		$this->assertSame( 1, $paypal_order->capture_count() );
	}

	private function create_pending_order(): WC_Order {
		return $this->getConfiguredOrder( $this->customer_id, 'ppcp-gateway', array( 'simple' ), array(), false );
	}

	/**
	 * @return RuntimeException|null The refusal of the second order.
	 */
	private function process_with_overlap( SharedPayPalOrder $paypal_order, WC_Order $first, WC_Order $second ): ?RuntimeException {
		$processor = $this->create_processor( $paypal_order );

		$refusal = null;
		$paypal_order->run_on_first_patch(
			function () use ( $processor, $second, &$refusal ): void {
				try {
					$processor->process( wc_get_order( $second->get_id() ) );
				} catch ( RuntimeException $exception ) {
					$refusal = $exception;
				}
			}
		);

		$processor->process( wc_get_order( $first->get_id() ) );

		return $refusal;
	}

	private function assert_refused_because_paypal_order_is_in_progress( ?RuntimeException $refusal ): void {
		$this->assertInstanceOf( RuntimeException::class, $refusal );
		$this->assertStringContainsString( 'already being processed', $refusal->getMessage() );
	}

	private function create_processor( SharedPayPalOrder $paypal_order ): OrderProcessor {
		return $this->create_container( $paypal_order )->get( 'wcgateway.order-processor' );
	}

	private function create_container( SharedPayPalOrder $paypal_order ): ContainerInterface {
		$session_handler = Mockery::mock( SessionHandler::class )->shouldIgnoreMissing();
		$session_handler->shouldReceive( 'order' )->andReturnUsing( fn() => $paypal_order->order() );

		return $this->bootstrapModule(
			array(
				'api.endpoint.order' => fn() => $paypal_order->endpoint(),
				'session.handler'    => fn() => $session_handler,
			)
		);
	}

	/**
	 * @param WC_Order[] $orders
	 * @return WC_Order[]
	 */
	private function paid_orders( array $orders ): array {
		$reloaded = array_map( static fn( WC_Order $order ) => wc_get_order( $order->get_id() ), $orders );

		return array_values( array_filter( $reloaded, static fn( WC_Order $order ): bool => $order->is_paid() ) );
	}
}
