<?php
declare( strict_types=1 );

namespace WooCommerce\PayPalCommerce\Tests\Integration\Webhooks;

use Mockery;
use WC_Order;
use WooCommerce\PayPalCommerce\ApiClient\Entity\OrderStatus;
use WooCommerce\PayPalCommerce\ApiClient\Helper\PayPalOrderLock;
use WooCommerce\PayPalCommerce\Session\SessionHandler;
use WooCommerce\PayPalCommerce\Tests\Integration\Fixtures\SharedPayPalOrder;
use WooCommerce\PayPalCommerce\Tests\Integration\IntegrationMockedTestCase;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\PayPalGateway;
use WooCommerce\PayPalCommerce\Webhooks\Handler\CheckoutOrderApproved;
use WP_REST_Request;

/**
 * A PayPal order pays at most one WC order.
 */
class CheckoutOrderApprovedPayPalOrderLockTest extends IntegrationMockedTestCase {

	private ?PayPalOrderLock $held_lock = null;

	private string $held_paypal_order_id = '';

	public function tearDown(): void {
		if ( null !== $this->held_lock ) {
			$this->held_lock->release( $this->held_paypal_order_id );
		}

		parent::tearDown();
	}

	/**
	 * GIVEN a pending WC order that belongs to an approved PayPal order
	 * AND another request is processing that PayPal order
	 * WHEN the approval event of the PayPal order arrives
	 * THEN the response reports a failure
	 * AND the WC order is not paid
	 * AND the PayPal order is not captured
	 */
	public function test_approval_event_fails_while_another_request_processes_the_paypal_order(): void {
		$paypal_id    = 'PP-SHARED-' . uniqid();
		$wc_order     = $this->getConfiguredOrder( $this->customer_id, 'ppcp-gateway', array( 'simple' ), array(), false );
		$paypal_order = new SharedPayPalOrder(
			$paypal_id,
			OrderStatus::APPROVED,
			(string) $wc_order->get_total(),
			$wc_order->get_currency()
		);
		$wc_order->update_meta_data( PayPalGateway::ORDER_ID_META_KEY, $paypal_id );
		$wc_order->save();

		$handler = $this->create_handler( $paypal_order );
		$this->hold_lock_of_other_request( $paypal_id );

		$response = $handler->handle_request( $this->approval_request( $paypal_id, $wc_order ) );

		$this->assertFalse( $response->get_data()['success'] ?? null );
		$this->assertFalse( wc_get_order( $wc_order->get_id() )->is_paid() );
		$this->assertSame( 0, $paypal_order->capture_count() );
	}

	/**
	 * GIVEN a pending WC order that belongs to an approved PayPal order
	 * AND no other request is processing that PayPal order
	 * WHEN the approval event of the PayPal order arrives
	 * THEN the response reports success
	 * AND the WC order is paid
	 * AND the PayPal order is captured once
	 */
	public function test_approval_event_pays_the_wc_order_when_no_other_request_processes_the_paypal_order(): void {
		$paypal_id    = 'PP-SHARED-' . uniqid();
		$wc_order     = $this->getConfiguredOrder( $this->customer_id, 'ppcp-gateway', array( 'simple' ), array(), false );
		$paypal_order = new SharedPayPalOrder(
			$paypal_id,
			OrderStatus::APPROVED,
			(string) $wc_order->get_total(),
			$wc_order->get_currency()
		);
		$wc_order->update_meta_data( PayPalGateway::ORDER_ID_META_KEY, $paypal_id );
		$wc_order->save();

		$handler = $this->create_handler( $paypal_order );

		$response = $handler->handle_request( $this->approval_request( $paypal_id, $wc_order ) );

		$this->assertTrue( $response->get_data()['success'] ?? null );
		$this->assertTrue( wc_get_order( $wc_order->get_id() )->is_paid() );
		$this->assertSame( 1, $paypal_order->capture_count() );
	}

	private function create_handler( SharedPayPalOrder $paypal_order ): CheckoutOrderApproved {
		$session_handler = Mockery::mock( SessionHandler::class )->shouldIgnoreMissing();
		$session_handler->shouldReceive( 'order' )->andReturnUsing( fn() => $paypal_order->order() );

		$c = $this->bootstrapModule(
			array(
				'api.endpoint.order' => fn() => $paypal_order->endpoint(),
				'session.handler'    => fn() => $session_handler,
			)
		);

		return new CheckoutOrderApproved(
			$c->get( 'woocommerce.logger.woocommerce' ),
			$paypal_order->endpoint(),
			$session_handler,
			$c->get( 'wcgateway.funding-source.renderer' ),
			$c->get( 'wcgateway.order-processor' )
		);
	}

	private function hold_lock_of_other_request( string $paypal_order_id ): void {
		$this->held_lock            = $this->getContainer()->get( 'api.helper.paypal-order-lock' );
		$this->held_paypal_order_id = $paypal_order_id;

		$this->assertTrue( $this->held_lock->acquire( $paypal_order_id ) );
	}

	private function approval_request( string $paypal_order_id, WC_Order $wc_order ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST' );
		$request->set_param( 'id', 'WH-' . uniqid() );
		$request->set_param( 'event_type', 'CHECKOUT.ORDER.APPROVED' );
		$request->set_param(
			'resource',
			array(
				'id'             => $paypal_order_id,
				'purchase_units' => array(
					array( 'custom_id' => (string) $wc_order->get_id() ),
				),
			)
		);

		return $request;
	}
}
