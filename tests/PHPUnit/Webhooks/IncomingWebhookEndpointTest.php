<?php

declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\Webhooks;

use Mockery;
use Psr\Log\LoggerInterface;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\WebhookEndpoint;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Webhook;
use WooCommerce\PayPalCommerce\ApiClient\Entity\WebhookEvent;
use WooCommerce\PayPalCommerce\ApiClient\Factory\WebhookEventFactory;
use WooCommerce\PayPalCommerce\TestCase;
use WooCommerce\PayPalCommerce\WcGateway\Exception\PayPalOrderMissingException;
use WooCommerce\PayPalCommerce\Webhooks\Handler\RequestHandler;
use WP_REST_Request;
use WP_REST_Response;

/**
 * @covers \WooCommerce\PayPalCommerce\Webhooks\IncomingWebhookEndpoint
 */
class IncomingWebhookEndpointTest extends TestCase
{
	/** @var WebhookEventFactory&Mockery\MockInterface */
	private $webhook_event_factory;

	/** @var WebhookEventStorage&Mockery\MockInterface */
	private $last_webhook_event_storage;

	/** @var LoggerInterface&Mockery\MockInterface */
	private $logger;

	/** @var WebhookEndpoint&Mockery\MockInterface */
	private $webhook_endpoint;

	public function setUp(): void
	{
		parent::setUp();

		$this->webhook_event_factory      = Mockery::mock(WebhookEventFactory::class);
		$this->last_webhook_event_storage = Mockery::mock(WebhookEventStorage::class);
		$this->logger                     = Mockery::mock(LoggerInterface::class)->shouldIgnoreMissing();
		$this->webhook_endpoint           = Mockery::mock(WebhookEndpoint::class);

		$this->last_webhook_event_storage->shouldReceive('save');
	}

	private function createRequest(): WP_REST_Request
	{
		/** @var WP_REST_Request&Mockery\MockInterface $request */
		$request = Mockery::mock('WP_REST_Request, ArrayAccess');
		$request->allows('get_params')->andReturn([]);
		$request->allows('offsetExists')->andReturn(true);
		$request->allows('offsetGet')->with('event_type')->andReturn('CHECKOUT.ORDER.APPROVED');

		return $request;
	}

	private function createEndpoint(RequestHandler ...$handlers): IncomingWebhookEndpoint
	{
		return new IncomingWebhookEndpoint(
			$this->webhook_endpoint,
			null,
			$this->logger,
			false,
			$this->webhook_event_factory,
			$this->last_webhook_event_storage,
			...$handlers
		);
	}

	private function createVerifyingEndpoint(Webhook $webhook): IncomingWebhookEndpoint
	{
		return new IncomingWebhookEndpoint(
			$this->webhook_endpoint,
			$webhook,
			$this->logger,
			true,
			$this->webhook_event_factory,
			$this->last_webhook_event_storage
		);
	}

	private function createJsonRequest(): WP_REST_Request
	{
		/** @var WP_REST_Request&Mockery\MockInterface $request */
		$request = Mockery::mock(WP_REST_Request::class);
		$request->allows('get_content_type')->andReturn(['value' => 'application/json']);
		$request->allows('set_query_params');
		$request->allows('set_url_params');
		$request->allows('get_params')->andReturn(['id' => 'evt-1']);

		return $request;
	}

	/**
	 * GIVEN request verification is enabled and a webhook is stored
	 * WHEN a JSON webhook request is verified
	 * THEN the request is accepted or rejected exactly as PayPal's signature check decides
	 * AND the check is made for the stored webhook
	 *
	 * @dataProvider signature_verification_results
	 */
	public function test_verify_request_returns_paypal_signature_verification_result(bool $paypal_result): void
	{
		$event = new WebhookEvent('evt-1', null, 'checkout-order', '1.0', 'CHECKOUT.ORDER.APPROVED', '', '', (object) []);
		$this->webhook_event_factory->shouldReceive('from_array')->andReturn($event);

		$webhook = new Webhook('https://mysite.com/wp-json/paypal/v1/incoming', [], 'WEBHOOK-ID');
		$this->webhook_endpoint->shouldReceive('verify_current_request_for_webhook')
			->once()
			->with($webhook)
			->andReturn($paypal_result);

		$result = $this->createVerifyingEndpoint($webhook)->verify_request($this->createJsonRequest());

		$this->assertSame($paypal_result, $result);
	}

	public function signature_verification_results(): array
	{
		return [
			'valid signature is accepted'    => [true],
			'invalid signature is rejected'  => [false],
		];
	}

	/**
	 * @scenario When a handler's handle_request() throws an exception that is not a
	 * RuntimeException (e.g. PayPalOrderMissingException, which extends the plain
	 * \Exception class), the exception must not propagate uncaught. Previously this
	 * caused an uncaught fatal (translating to an HTTP 500 with no framework-level
	 * catch), which made PayPal retry the webhook indefinitely.
	 */
	public function test_unexpected_exception_from_handler_does_not_propagate_uncaught(): void
	{
		$event = new WebhookEvent('evt-1', null, 'checkout-order', '1.0', 'CHECKOUT.ORDER.APPROVED', '', '', (object) []);
		$this->webhook_event_factory->shouldReceive('from_array')->andReturn($event);

		$handler = Mockery::mock(RequestHandler::class);
		$handler->shouldReceive('responsible_for_request')->andReturn(true);
		$handler->shouldReceive('event_types')->andReturn(['CHECKOUT.ORDER.APPROVED']);
		$handler->shouldReceive('handle_request')->andThrow(
			new PayPalOrderMissingException('There was an error processing your order.')
		);

		$this->logger->shouldReceive('error')->once();

		$sut = $this->createEndpoint($handler);

		$response = $sut->handle_request($this->createRequest());

		$this->assertInstanceOf(WP_REST_Response::class, $response);
		$this->assertSame(200, $response->get_status());
		$this->assertFalse($response->get_data()['success']);
	}

	/**
	 * @scenario The happy path (handler returns a response normally) must keep working
	 * unchanged after wrapping handle_request() in a try/catch.
	 */
	public function test_handler_response_is_returned_unchanged_on_success(): void
	{
		$event = new WebhookEvent('evt-1', null, 'checkout-order', '1.0', 'CHECKOUT.ORDER.APPROVED', '', '', (object) []);
		$this->webhook_event_factory->shouldReceive('from_array')->andReturn($event);

		$expected_response = new WP_REST_Response(['success' => true]);

		$handler = Mockery::mock(RequestHandler::class);
		$handler->shouldReceive('responsible_for_request')->andReturn(true);
		$handler->shouldReceive('event_types')->andReturn(['CHECKOUT.ORDER.APPROVED']);
		$handler->shouldReceive('handle_request')->andReturn($expected_response);

		$this->logger->shouldNotReceive('error');

		$sut = $this->createEndpoint($handler);

		$response = $sut->handle_request($this->createRequest());

		$this->assertSame($expected_response, $response);
	}
}
