<?php
declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\Tests\Integration\Webhooks;

use RuntimeException;
use WC_Order;
use WC_Product_Simple;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\OrderEndpoint;
use WooCommerce\PayPalCommerce\Session\SessionHandler;
use WooCommerce\PayPalCommerce\Tests\Integration\IntegrationMockedTestCase;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\PayPalGateway;
use WooCommerce\PayPalCommerce\WcGateway\Processor\OrderProcessingLock;
use WooCommerce\PayPalCommerce\Webhooks\Handler\PaymentCaptureCompleted;
use WP_REST_Request;
use WP_REST_Response;

class CaptureWebhookOrderLockTest extends IntegrationMockedTestCase
{
	private const LOCK_META_KEY = '_ppcp_processing';

	private PaymentCaptureCompleted $capture_handler;

	private OrderProcessingLock $lock;

	private ?WC_Product_Simple $product = null;

	/** @var WC_Order[] */
	private array $orders = [];

	private int $payment_complete_count = 0;

	private int $watched_order_id = 0;

	private bool $webhook_invoked = false;

	private ?WP_REST_Response $webhook_response = null;

	private ?WP_REST_Request $webhook_request = null;

	public function setUp(): void
	{
		parent::setUp();

		$container = $this->bootstrapModule();

		$order_endpoint = $this->createStub(OrderEndpoint::class);
		$order_endpoint->method('order')->willThrowException(new RuntimeException('No PayPal API in tests.'));

		$this->lock = $container->get('wcgateway.order-processing-lock');
		$this->capture_handler = new PaymentCaptureCompleted(
			$container->get('woocommerce.logger.woocommerce'),
			$order_endpoint,
			$this->lock,
			$container->get('api.factory.seller-receivable-breakdown')
		);

		add_action('woocommerce_payment_complete', [$this, 'count_payment_complete']);
	}

	public function tearDown(): void
	{
		remove_action('woocommerce_payment_complete', [$this, 'count_payment_complete']);
		remove_action('woocommerce_pre_payment_complete', [$this, 'deliver_webhook_during_payment_complete']);

		foreach ($this->orders as $order) {
			$order->delete(true);
		}
		if ($this->product !== null) {
			$this->product->delete(true);
		}

		parent::tearDown();
	}

	public function count_payment_complete($order_id): void
	{
		if ((int) $order_id === $this->watched_order_id) {
			$this->payment_complete_count++;
		}
	}

	public function deliver_webhook_during_payment_complete($order_id): void
	{
		if ($this->webhook_invoked || (int) $order_id !== $this->watched_order_id) {
			return;
		}
		$this->webhook_invoked = true;

		$this->webhook_response = $this->capture_handler->handle_request($this->webhook_request);
	}

	/**
	 * GIVEN the buyer returns to the shop and the return path is capturing and completing the order
	 * WHEN the PAYMENT.CAPTURE.COMPLETED webhook arrives while the order is being completed
	 * THEN the webhook is answered with 409 so that PayPal redelivers it
	 * AND the order is completed only once
	 * AND the order ends processing
	 */
	public function test_webhook_during_return_path_does_not_complete_order_a_second_time(): void
	{
		$mock_endpoint = $this->mockOrderEndpoint('CAPTURE', false, true);
		$paypal_order = $mock_endpoint->order('test-order-id');

		$session_handler = \Mockery::mock(SessionHandler::class);
		$session_handler->shouldReceive('order')->andReturn($paypal_order);
		$session_handler->shouldReceive('is_free_trial_vaulted')->andReturn(false);

		$container = $this->bootstrapModule([
			'api.endpoint.order' => fn() => $mock_endpoint,
			'session.handler' => fn() => $session_handler,
		]);

		$wc_order = $this->getConfiguredOrder($this->customer_id, 'ppcp-gateway', ['simple'], [], false);
		$this->orders[] = $wc_order;
		$this->watched_order_id = $wc_order->get_id();
		$this->webhook_request = $this->capture_completed_request(
			$this->watched_order_id,
			$wc_order->get_total(),
			$wc_order->get_currency(),
			$paypal_order->id()
		);

		add_action('woocommerce_pre_payment_complete', [$this, 'deliver_webhook_during_payment_complete']);

		$container->get('wcgateway.order-processor')->process($wc_order);

		$this->assertTrue($this->webhook_invoked, 'The webhook was never delivered during payment_complete().');
		$this->assertSame(409, $this->webhook_response->get_status());
		$this->assertSame(1, $this->payment_complete_count);
		$this->assertSame('processing', wc_get_order($this->watched_order_id)->get_status());
	}

	/**
	 * GIVEN a pending order whose processing lock has not expired
	 * WHEN the PAYMENT.CAPTURE.COMPLETED webhook arrives
	 * THEN the webhook is answered with 409
	 * AND the order stays pending
	 * AND the lock of the other request is kept
	 */
	public function test_webhook_is_deferred_while_order_lock_is_active(): void
	{
		$expiry = time() + 5 * MINUTE_IN_SECONDS;
		$wc_order = $this->create_locked_pending_order($expiry);

		$response = $this->capture_handler->handle_request($this->capture_completed_request($wc_order->get_id(), '900.00', 'USD', 'PAYPAL-ORDER-1'));

		$this->assertSame(409, $response->get_status());
		$this->assertSame('pending', wc_get_order($wc_order->get_id())->get_status());
		$this->assertSame((string) $expiry, $this->stored_lock($wc_order));
	}

	/**
	 * GIVEN a pending order whose processing lock has expired (left behind by a crashed request)
	 * WHEN the PAYMENT.CAPTURE.COMPLETED webhook arrives
	 * THEN the order is completed once
	 * AND the order ends processing
	 */
	public function test_webhook_completes_order_when_order_lock_has_expired(): void
	{
		$wc_order = $this->create_locked_pending_order(time() - MINUTE_IN_SECONDS);
		$this->watched_order_id = $wc_order->get_id();

		$response = $this->capture_handler->handle_request($this->capture_completed_request($wc_order->get_id(), '900.00', 'USD', 'PAYPAL-ORDER-1'));

		$this->assertSame(200, $response->get_status());
		$this->assertSame(1, $this->payment_complete_count);
		$this->assertSame('processing', wc_get_order($wc_order->get_id())->get_status());
	}

	/**
	 * GIVEN a pending order without a processing lock
	 * WHEN the PAYMENT.CAPTURE.COMPLETED webhook completes the order
	 * THEN the order is processing
	 * AND no processing lock remains on the order
	 */
	public function test_webhook_removes_order_lock_after_completing_order(): void
	{
		$wc_order = $this->create_pending_order();

		$this->capture_handler->handle_request($this->capture_completed_request($wc_order->get_id(), '900.00', 'USD', 'PAYPAL-ORDER-1'));

		$this->assertSame('processing', wc_get_order($wc_order->get_id())->get_status());
		$this->assertSame('', $this->stored_lock($wc_order));
	}

	private function create_locked_pending_order(int $expiry): WC_Order
	{
		$wc_order = $this->create_pending_order();
		$wc_order->update_meta_data(self::LOCK_META_KEY, (string) $expiry);
		$wc_order->save();

		return $wc_order;
	}

	private function create_pending_order(): WC_Order
	{
		if ($this->product === null) {
			$this->product = new WC_Product_Simple();
			$this->product->set_name('Order lock test product');
			$this->product->set_regular_price('900.00');
			$this->product->set_virtual(false);
			$this->product->save();
		}

		$order = wc_create_order();
		$order->set_currency('USD');
		$order->add_product($this->product, 1);
		$order->set_total('900.00');
		$order->set_status('pending');
		$order->update_meta_data(PayPalGateway::ORDER_ID_META_KEY, 'PAYPAL-ORDER-1');
		$order->save();

		$this->orders[] = $order;

		return $order;
	}

	private function stored_lock(WC_Order $wc_order): string
	{
		wp_cache_flush();

		return (string) wc_get_order($wc_order->get_id())->get_meta(self::LOCK_META_KEY);
	}

	private function capture_completed_request(int $wc_order_id, string $value, string $currency, string $paypal_order_id): WP_REST_Request
	{
		$request = new WP_REST_Request('POST', '/paypal/webhook');
		$request->set_body_params([
			'id' => 'WH-' . uniqid(),
			'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
			'resource' => [
				'id' => 'CAPTURE-1',
				'status' => 'COMPLETED',
				'custom_id' => (string) $wc_order_id,
				'amount' => ['currency_code' => $currency, 'value' => $value],
				'supplementary_data' => ['related_ids' => ['order_id' => $paypal_order_id]],
			],
		]);

		return $request;
	}
}
