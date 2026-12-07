<?php

namespace WooCommerce\PayPalCommerce\Tests\Integration\Transaction;

use Mockery;
use Psr\Log\LoggerInterface;
use WC_Order;
use WC_Payment_Gateway;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\OrderEndpoint;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Amount;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Money;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Order;
use WooCommerce\PayPalCommerce\Session\SessionHandler;
use WooCommerce\PayPalCommerce\Tests\Integration\IntegrationMockedTestCase;
use WooCommerce\PayPalCommerce\WcGateway\Endpoint\CaptureCardPayment;
use WooCommerce\PayPalCommerce\WcGateway\Endpoint\CompletedReturnSession;
use WooCommerce\PayPalCommerce\WcGateway\Endpoint\ReturnUrlEndpoint;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\CreditCardGateway;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\PayPalGateway;
use WooCommerce\PayPalCommerce\WcGateway\Processor\AuthorizedPaymentsProcessor;
use WooCommerce\PayPalCommerce\WcGateway\Processor\OrderProcessor;

/**
 * @group transactions
 */
class VaultedCard3dsTransactionTest extends IntegrationMockedTestCase {
	/**
	 * @var callable|null Filter registered to expose the credit-card gateway; removed in tearDown.
	 */
	private $register_cc_gateway_filter = null;

	public function tearDown(): void {
		if ( null !== $this->register_cc_gateway_filter ) {
			remove_filter( 'woocommerce_payment_gateways', $this->register_cc_gateway_filter );
			$this->register_cc_gateway_filter = null;
			WC()->payment_gateways()->init();
		}

		parent::tearDown();
	}

	/**
	 * GIVEN a saved card whose issuer requires 3D Secure
	 * AND PayPal returns the created order with a payer-action link
	 * WHEN the saved card is charged through the credit card gateway
	 * THEN the buyer is redirected to the payer-action URL
	 * AND the order stores a resume nonce and the PayPal order id
	 * AND the resume nonce is bound to that PayPal order id
	 * AND the order is no longer a draft, which WooCommerce would keep syncing with the cart
	 */
	public function test_saved_card_requiring_3ds_redirects_to_payer_action() {
		wp_set_current_user( $this->customer_id );

		// WC core's get_tokens() only returns tokens whose gateway_id is a
		// registered payment gateway. In a live DCC checkout the credit-card
		// gateway is registered; this test env does not enable it, so register
		// it here or the saved token would be filtered out before the vault
		// branch can match it.
		$this->registerCreditCardGateway();

		$token = $this->createAPaymentTokenForTheCustomer(
			$this->customer_id,
			'ppcp-credit-card-gateway'
		);

		$order = $this->getConfiguredOrder(
			$this->customer_id,
			'ppcp-credit-card-gateway',
			array( 'simple' ),
			array(),
			false
		);
		$order->update_status( 'checkout-draft' );

		$payer_action_url = 'https://www.sandbox.paypal.com/checkoutnow?token=PP-ORDER-3DS';

		$created_order = Mockery::mock( Order::class )->shouldIgnoreMissing();
		$created_order->shouldReceive( 'id' )->andReturn( 'PP-ORDER-3DS' );
		$created_order->shouldReceive( 'intent' )->andReturn( 'CAPTURE' );
		$created_order->shouldReceive( 'payment_source' )->andReturn( null );
		$created_order->shouldReceive( 'payer' )->andReturn( null );
		$created_order->shouldReceive( 'purchase_units' )->andReturn( [] );
		$created_order->shouldReceive( 'links' )->andReturn( [
			(object) array(
				'rel'  => 'self',
				'href' => 'https://api.paypal.com/v2/checkout/orders/PP-ORDER-3DS',
			),
			(object) array( 'rel' => 'payer-action', 'href' => $payer_action_url ),
		] );

		$captureCardPayment = Mockery::mock( CaptureCardPayment::class );
		$captureCardPayment->shouldReceive( 'create_order' )->andReturn( $created_order );

		$orderEndpoint = Mockery::mock( OrderEndpoint::class );
		$orderEndpoint->shouldReceive( 'order' )->andReturn( $created_order );

		$c = $this->bootstrapModule( array(
			'wcgateway.endpoint.capture-card-payment' => fn() => $captureCardPayment,
			'api.endpoint.order'                      => fn() => $orderEndpoint,
		) );

		$_POST['wc-ppcp-credit-card-gateway-payment-token'] = (string) $token->get_id();

		$gateway = $c->get( 'wcgateway.credit-card-gateway' );
		$result  = $gateway->process_payment( $order->get_id() );

		$this->assertSame( 'success', $result['result'] );
		$this->assertSame( $payer_action_url, $result['redirect'] );

		$order = wc_get_order( $order->get_id() );
		$this->assertNotEmpty( $order->get_meta( CreditCardGateway::THREE_DS_RESUME_META ) );
		$this->assertSame( 'PP-ORDER-3DS', $order->get_meta( PayPalGateway::ORDER_ID_META_KEY ) );
		$this->assertSame( 'PP-ORDER-3DS', $order->get_meta( CreditCardGateway::THREE_DS_RESUME_ORDER_META ) );
		$this->assertSame( 'pending', $order->get_status() );

		unset( $_POST['wc-ppcp-credit-card-gateway-payment-token'] );
	}

	/**
	 * GIVEN an order with a stored resume nonce and PayPal order id
	 * AND the buyer returns with the matching nonce in the URL
	 * AND PayPal reports the order as capturable and the capture completes
	 * WHEN the payment is processed
	 * THEN the order is captured and reaches the processing status
	 * AND the resume nonce is cleared
	 */
	public function test_returning_from_3ds_captures_and_completes_the_order() {
		$order = $this->getConfiguredOrder(
			$this->customer_id,
			'ppcp-credit-card-gateway',
			array( 'simple' ),
			array(),
			false
		);

		$resume_nonce = 'test-resume-nonce-abc123';
		$order->update_meta_data( CreditCardGateway::THREE_DS_RESUME_META, $resume_nonce );
		$order->update_meta_data( CreditCardGateway::THREE_DS_RESUME_ORDER_META, 'PP-ORDER-3DS' );
		$order->update_meta_data( PayPalGateway::ORDER_ID_META_KEY, 'PP-ORDER-3DS' );
		$order->save();

		$orderEndpoint = $this->mockOrderEndpointWithAmount( 'CAPTURE', (float) $order->get_total(), $order );

		$sessionHandler = Mockery::mock( SessionHandler::class )->shouldIgnoreMissing();
		$sessionHandler->shouldReceive( 'order' )->andReturn( null );
		$sessionHandler->shouldReceive( 'destroy_session_data' )->andReturnSelf();

		$c = $this->bootstrapModule( array(
			'api.endpoint.order' => fn() => $orderEndpoint,
			'session.handler'    => fn() => $sessionHandler,
		) );

		$_GET['ppcp_resume_wc_order'] = (string) $order->get_id();
		$_GET['ppcp_resume_nonce']    = $resume_nonce;

		$gateway = $c->get( 'wcgateway.credit-card-gateway' );
		$result  = $gateway->process_payment( $order->get_id() );

		unset( $_GET['ppcp_resume_wc_order'], $_GET['ppcp_resume_nonce'] );

		$this->assertSame( 'success', $result['result'] );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertNotEmpty( $order->get_transaction_id() );
		$this->assertEmpty( $order->get_meta( CreditCardGateway::THREE_DS_RESUME_META ) );
		$this->assertEmpty( $order->get_meta( CreditCardGateway::THREE_DS_RESUME_ORDER_META ) );
	}

	/**
	 * GIVEN an order that is awaiting a 3D Secure resume for one PayPal order
	 * AND another payment attempt replaced the PayPal order id and left the nonce in place
	 * AND that other PayPal order is completed
	 * WHEN the buyer returns with the matching nonce in the URL
	 * THEN the other PayPal order is not even fetched and the order is not paid
	 * AND the resume nonce is cleared
	 */
	public function test_returning_from_3ds_rejects_replaced_paypal_order(): void {
		$order = $this->getConfiguredOrder(
			$this->customer_id,
			'ppcp-credit-card-gateway',
			array( 'simple' ),
			array(),
			false
		);

		$order->update_meta_data( CreditCardGateway::THREE_DS_RESUME_ORDER_META, 'PP-ORDER-3DS' );
		$order->update_meta_data( PayPalGateway::ORDER_ID_META_KEY, 'PP-ORDER-WALLET' );

		$orderEndpoint = Mockery::mock( OrderEndpoint::class );
		$orderEndpoint->shouldNotReceive( 'order' );
		$orderEndpoint->shouldNotReceive( 'capture' );

		$this->assertResumeIsRejected( $order, $orderEndpoint );
	}

	/**
	 * GIVEN an order with a resume nonce that is bound to no PayPal order
	 * WHEN the buyer returns with the matching nonce in the URL
	 * THEN the order is not paid and the resume nonce is cleared
	 */
	public function test_returning_from_3ds_rejects_unbound_nonce(): void {
		$order = $this->getConfiguredOrder(
			$this->customer_id,
			'ppcp-credit-card-gateway',
			array( 'simple' ),
			array(),
			false
		);

		$order->update_meta_data( PayPalGateway::ORDER_ID_META_KEY, 'PP-ORDER-3DS' );

		$orderEndpoint = Mockery::mock( OrderEndpoint::class );
		$orderEndpoint->shouldNotReceive( 'order' );
		$orderEndpoint->shouldNotReceive( 'capture' );

		$this->assertResumeIsRejected( $order, $orderEndpoint );
	}

	/**
	 * GIVEN an order that is awaiting a 3D Secure resume
	 * AND its PayPal order was patched to another WC order and captured for that one
	 * WHEN the buyer returns with the matching nonce in the URL
	 * THEN the order is not paid from the capture of the other WC order
	 * AND the resume nonce is cleared
	 */
	public function test_returning_from_3ds_rejects_paypal_order_of_another_wc_order(): void {
		$order = $this->getConfiguredOrder(
			$this->customer_id,
			'ppcp-credit-card-gateway',
			array( 'simple' ),
			array(),
			false
		);

		$order->update_meta_data( CreditCardGateway::THREE_DS_RESUME_ORDER_META, 'PP-ORDER-3DS' );
		$order->update_meta_data( PayPalGateway::ORDER_ID_META_KEY, 'PP-ORDER-3DS' );

		$orderEndpoint = $this->mockOrderEndpointFor( (string) ( $order->get_id() + 1 ), 'CAPTURE' );

		$this->assertResumeIsRejected( $order, $orderEndpoint );
	}

	/**
	 * GIVEN an order that was awaiting a 3D Secure resume
	 * AND a later payment attempt replaced the PayPal order id and paid the order
	 * WHEN the buyer returns late with the matching nonce in the URL
	 * THEN the resume is rejected and the paid order keeps its status
	 */
	public function test_rejected_3ds_return_leaves_paid_order_untouched(): void {
		$order = $this->getConfiguredOrder(
			$this->customer_id,
			'ppcp-credit-card-gateway',
			array( 'simple' ),
			array(),
			false
		);

		$order->update_meta_data( CreditCardGateway::THREE_DS_RESUME_ORDER_META, 'PP-ORDER-3DS' );
		$order->update_meta_data( PayPalGateway::ORDER_ID_META_KEY, 'PP-ORDER-WALLET' );
		$order->set_status( 'processing' );

		$this->assertResumeIsRejected( $order, Mockery::mock( OrderEndpoint::class ) );
	}

	/**
	 * GIVEN an order with a stored resume nonce and PayPal order id
	 * AND the order changed during the 3D Secure challenge, so the PayPal order is for a lower amount
	 * WHEN the buyer returns with the matching nonce and the payment is processed
	 * THEN the PayPal order is neither captured nor authorized
	 * AND the order is not paid
	 *
	 * @dataProvider intentProvider
	 */
	public function test_returning_from_3ds_does_not_charge_another_amount( string $intent ): void {
		$order = $this->getConfiguredOrder(
			$this->customer_id,
			'ppcp-credit-card-gateway',
			array( 'simple' ),
			array(),
			false
		);

		$resume_nonce = 'test-resume-nonce-amount';
		$order->update_meta_data( CreditCardGateway::THREE_DS_RESUME_META, $resume_nonce );
		$order->update_meta_data( PayPalGateway::ORDER_ID_META_KEY, 'PP-ORDER-3DS' );
		$order->update_meta_data( CreditCardGateway::THREE_DS_RESUME_ORDER_META, 'PP-ORDER-3DS' );
		$order->save();

		$orderEndpoint = $this->mockOrderEndpointWithAmount( $intent, (float) $order->get_total() - 1, $order );

		$sessionHandler = Mockery::mock( SessionHandler::class )->shouldIgnoreMissing();
		$sessionHandler->shouldReceive( 'order' )->andReturn( null );
		$sessionHandler->shouldReceive( 'destroy_session_data' )->andReturnSelf();

		$c = $this->bootstrapModule( array(
			'api.endpoint.order' => fn() => $orderEndpoint,
			'session.handler'    => fn() => $sessionHandler,
		) );

		$_GET['ppcp_resume_wc_order'] = (string) $order->get_id();
		$_GET['ppcp_resume_nonce']    = $resume_nonce;

		$gateway = $c->get( 'wcgateway.credit-card-gateway' );
		$result  = $gateway->process_payment( $order->get_id() );

		unset( $_GET['ppcp_resume_wc_order'], $_GET['ppcp_resume_nonce'] );

		$this->assertSame( 'failure', $result['result'] );
		$orderEndpoint->shouldNotHaveReceived( 'capture' );
		$orderEndpoint->shouldNotHaveReceived( 'authorize' );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'failed', $order->get_status() );
		$this->assertEmpty( $order->get_transaction_id() );
	}

	public function intentProvider(): array {
		return array(
			'capture'   => array( 'CAPTURE' ),
			'authorize' => array( 'AUTHORIZE' ),
		);
	}

	/**
	 * GIVEN a resume request whose ppcp_resume_wc_order points to an order that has
	 * NO stored resume nonce (e.g. a guessed/arbitrary order id)
	 * AND a nonce is supplied in the URL
	 * WHEN the return endpoint handles it
	 * THEN payment processing is not invoked and the order is left untouched
	 */
	public function test_resume_ignores_order_without_stored_nonce() {
		$order = $this->getConfiguredOrder(
			$this->customer_id,
			PayPalGateway::ID,
			array( 'simple' ),
			array(),
			false
		);

		$status_before = $order->get_status();

		$_GET['ppcp_resume_wc_order'] = (string) $order->get_id();
		$_GET['ppcp_resume_nonce']    = 'any-nonce';

		$this->invokeResume();

		unset( $_GET['ppcp_resume_wc_order'], $_GET['ppcp_resume_nonce'] );

		$this->assertSame( $status_before, wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * GIVEN an order that is awaiting a 3D Secure resume (a nonce is stored)
	 * AND the buyer/attacker returns with a nonce that does NOT match
	 * WHEN the return endpoint handles it
	 * THEN payment processing is not invoked and the order is left untouched
	 */
	public function test_resume_rejects_mismatched_nonce() {
		$order = $this->getConfiguredOrder(
			$this->customer_id,
			PayPalGateway::ID,
			array( 'simple' ),
			array(),
			false
		);

		$order->update_meta_data( CreditCardGateway::THREE_DS_RESUME_META, 'the-real-nonce' );
		$order->save();
		$status_before = $order->get_status();

		$_GET['ppcp_resume_wc_order'] = (string) $order->get_id();
		$_GET['ppcp_resume_nonce']    = 'a-guessed-nonce';

		$this->invokeResume();

		unset( $_GET['ppcp_resume_wc_order'], $_GET['ppcp_resume_nonce'] );

		$this->assertSame( $status_before, wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( 'the-real-nonce', wc_get_order( $order->get_id() )->get_meta( CreditCardGateway::THREE_DS_RESUME_META ) );
	}

	/**
	 * GIVEN an order with a matching stored resume nonce
	 * AND the order's gateway plugin was deactivated between the 3DS redirect and the buyer's return
	 *     so the order's payment_method id no longer resolves to any WC payment gateway
	 * WHEN maybe_resume_card_3ds runs
	 * THEN it returns early without invoking payment processing
	 * AND the order status is unchanged and the stored nonce is still present
	 */
	public function test_resume_returns_when_gateway_not_found(): void {
		$order = $this->getConfiguredOrder(
			$this->customer_id,
			'deactivated-gateway',
			array( 'simple' ),
			array(),
			false
		);

		$resume_nonce = 'test-nonce-no-gateway';
		$order->update_meta_data( CreditCardGateway::THREE_DS_RESUME_META, $resume_nonce );
		$order->save();
		$status_before = $order->get_status();

		$_GET['ppcp_resume_wc_order'] = (string) $order->get_id();
		$_GET['ppcp_resume_nonce']    = $resume_nonce;

		$no_process_gateway     = Mockery::mock( PayPalGateway::class );
		$no_process_gateway->id = PayPalGateway::ID;
		$no_process_gateway->shouldNotReceive( 'process_payment' );

		$this->invokeResume( $no_process_gateway );

		unset( $_GET['ppcp_resume_wc_order'], $_GET['ppcp_resume_nonce'] );

		$refreshed = wc_get_order( $order->get_id() );
		$this->assertSame( $status_before, $refreshed->get_status() );
		$this->assertSame( $resume_nonce, $refreshed->get_meta( CreditCardGateway::THREE_DS_RESUME_META ) );
	}

	/**
	 * GIVEN an order with a matching stored resume nonce
	 * AND the order's payment_method equals the injected gateway's id
	 * AND the gateway's process_payment() returns a failure result (not a success array)
	 * WHEN maybe_resume_card_3ds runs
	 * THEN it returns without redirecting or exiting
	 * AND the order is left untouched
	 */
	public function test_resume_returns_when_process_payment_fails(): void {
		$order = $this->getConfiguredOrder(
			$this->customer_id,
			PayPalGateway::ID,
			array( 'simple' ),
			array(),
			false
		);

		$resume_nonce = 'test-nonce-failure-result';
		$order->update_meta_data( CreditCardGateway::THREE_DS_RESUME_META, $resume_nonce );
		$order->save();
		$status_before = $order->get_status();

		$_GET['ppcp_resume_wc_order'] = (string) $order->get_id();
		$_GET['ppcp_resume_nonce']    = $resume_nonce;

		$failing_gateway     = Mockery::mock( PayPalGateway::class );
		$failing_gateway->id = PayPalGateway::ID;
		$failing_gateway->allows( 'process_payment' )->andReturn( [ 'result' => 'failure' ] );

		$this->invokeResume( $failing_gateway );

		unset( $_GET['ppcp_resume_wc_order'], $_GET['ppcp_resume_nonce'] );

		$refreshed = wc_get_order( $order->get_id() );
		$this->assertSame( $status_before, $refreshed->get_status() );
	}

	/**
	 * GIVEN an order with a stored resume nonce and PayPal order id
	 * AND the buyer returns with the matching nonce in the URL
	 * AND PayPal returns an AUTHORIZE-intent order
	 * WHEN the payment is processed via the resume path
	 * THEN finalize_vaulted_card_order takes the AUTHORIZE branch:
	 *      order_endpoint->authorize() is called and the order reaches on-hold status
	 * AND the CAPTURED_META_KEY is set to 'false' on the WC order
	 * AND the resume nonce is cleared
	 */
	public function test_returning_from_3ds_authorizes_the_order(): void {
		$order = $this->getConfiguredOrder(
			$this->customer_id,
			'ppcp-credit-card-gateway',
			array( 'simple' ),
			array(),
			false
		);

		$resume_nonce = 'test-resume-nonce-authorize';
		$order->update_meta_data( CreditCardGateway::THREE_DS_RESUME_META, $resume_nonce );
		$order->update_meta_data( CreditCardGateway::THREE_DS_RESUME_ORDER_META, 'PP-ORDER-AUTH' );
		$order->update_meta_data( PayPalGateway::ORDER_ID_META_KEY, 'PP-ORDER-AUTH' );
		$order->save();

		$orderEndpoint = $this->mockOrderEndpointWithAmount( 'AUTHORIZE', (float) $order->get_total(), $order );

		$sessionHandler = Mockery::mock( SessionHandler::class )->shouldIgnoreMissing();
		$sessionHandler->shouldReceive( 'order' )->andReturn( null );
		$sessionHandler->shouldReceive( 'destroy_session_data' )->andReturnSelf();

		$c = $this->bootstrapModule( array(
			'api.endpoint.order' => fn() => $orderEndpoint,
			'session.handler'    => fn() => $sessionHandler,
		) );

		$_GET['ppcp_resume_wc_order'] = (string) $order->get_id();
		$_GET['ppcp_resume_nonce']    = $resume_nonce;

		$gateway = $c->get( 'wcgateway.credit-card-gateway' );
		$result  = $gateway->process_payment( $order->get_id() );

		unset( $_GET['ppcp_resume_wc_order'], $_GET['ppcp_resume_nonce'] );

		$this->assertSame( 'success', $result['result'] );

		$refreshed = wc_get_order( $order->get_id() );
		$this->assertSame( 'on-hold', $refreshed->get_status() );
		$this->assertSame( 'false', $refreshed->get_meta( AuthorizedPaymentsProcessor::CAPTURED_META_KEY ) );
		$this->assertEmpty( $refreshed->get_meta( CreditCardGateway::THREE_DS_RESUME_META ) );
	}

	/**
	 * Mocks the OrderEndpoint to return a successful PayPal order whose custom_id
	 * is the given one.
	 */
	private function mockOrderEndpointFor( string $custom_id, string $intent ): object {
		$orderEndpoint = $this->mockOrderEndpoint( $intent, true, true );
		$orderEndpoint->order( '' )->purchase_units()[0]->shouldReceive( 'custom_id' )->andReturn( $custom_id );

		return $orderEndpoint;
	}

	/**
	 * Returns from the 3D Secure challenge with the matching nonce and asserts that
	 * the payment fails, the WC order keeps its status and the nonce is used up.
	 */
	private function assertResumeIsRejected( \WC_Order $order, object $orderEndpoint ): void {
		$resume_nonce = 'test-resume-nonce-rejected';
		$order->update_meta_data( CreditCardGateway::THREE_DS_RESUME_META, $resume_nonce );
		$order->save();
		$status_before = $order->get_status();

		$sessionHandler = Mockery::mock( SessionHandler::class )->shouldIgnoreMissing();
		$sessionHandler->shouldReceive( 'order' )->andReturn( null );
		$sessionHandler->shouldReceive( 'destroy_session_data' )->andReturnSelf();

		$c = $this->bootstrapModule( array(
			'api.endpoint.order' => fn() => $orderEndpoint,
			'session.handler'    => fn() => $sessionHandler,
		) );

		$_GET['ppcp_resume_wc_order'] = (string) $order->get_id();
		$_GET['ppcp_resume_nonce']    = $resume_nonce;

		$gateway = $c->get( 'wcgateway.credit-card-gateway' );
		$result  = $gateway->process_payment( $order->get_id() );

		unset( $_GET['ppcp_resume_wc_order'], $_GET['ppcp_resume_nonce'] );

		$this->assertSame( 'failure', $result['result'] );

		$refreshed = wc_get_order( $order->get_id() );
		$this->assertSame( $status_before, $refreshed->get_status() );
		$this->assertEmpty( $refreshed->get_transaction_id() );
		$this->assertEmpty( $refreshed->get_meta( CreditCardGateway::THREE_DS_RESUME_META ) );
		$this->assertEmpty( $refreshed->get_meta( CreditCardGateway::THREE_DS_RESUME_ORDER_META ) );
	}

	/**
	 * Same as mockOrderEndpointFor() for the WC order, with the PayPal order being for the given amount in the currency of the WC order.
	 */
	private function mockOrderEndpointWithAmount( string $intent, float $amount, WC_Order $wc_order ): object {
		$orderEndpoint = $this->mockOrderEndpointFor( (string) $wc_order->get_id(), $intent );

		$orderEndpoint->order( '' )->purchase_units()[0]
			->shouldReceive( 'amount' )
			->andReturn( new Amount( new Money( $amount, $wc_order->get_currency() ) ) );

		return $orderEndpoint;
	}

	/**
	 * Registers a minimal stub gateway under the credit-card gateway id so WC
	 * core's WC_Payment_Token_Data_Store::get_tokens() does not filter out the
	 * saved card token (it keeps only tokens whose gateway is registered).
	 */
	private function registerCreditCardGateway(): void {
		$stub = new class extends WC_Payment_Gateway {
			public function __construct() {
				$this->id = CreditCardGateway::ID;
			}
		};

		$this->register_cc_gateway_filter =
			static function ( array $gateways ) use ( $stub ): array {
				$gateways[] = $stub;

				return $gateways;
			};

		add_filter( 'woocommerce_payment_gateways', $this->register_cc_gateway_filter );
		WC()->payment_gateways()->init();
	}

	/**
	 * Invokes the private ReturnUrlEndpoint::maybe_resume_card_3ds() with the
	 * supplied gateway. Defaults to a gateway that must never be asked to process
	 * a payment, so a rejected resume is proven by process_payment not being
	 * called and the order being left untouched.
	 *
	 * @param WC_Payment_Gateway|null $gateway  Gateway to inject; null uses the default no-process
	 *                                          mock.
	 */
	private function invokeResume( $gateway = null ): void {
		if ( $gateway === null ) {
			$gateway     = Mockery::mock( PayPalGateway::class );
			$gateway->id = PayPalGateway::ID;
			$gateway->shouldNotReceive( 'process_payment' );
		}

		$endpoint = new ReturnUrlEndpoint(
			$gateway,
			Mockery::mock( OrderEndpoint::class ),
			Mockery::mock( SessionHandler::class ),
			Mockery::mock( LoggerInterface::class ),
			Mockery::mock( OrderProcessor::class ),
			new CompletedReturnSession()
		);

		$method = new \ReflectionMethod( ReturnUrlEndpoint::class, 'maybe_resume_card_3ds' );
		$method->setAccessible( true );
		$method->invoke( $endpoint );
	}
}
