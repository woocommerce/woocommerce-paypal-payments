<?php

declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\WcGateway\Endpoint;

use Mockery;
use Psr\Log\LoggerInterface;
use RuntimeException;
use WC_Order;
use WC_Payment_Gateway;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\OrderEndpoint;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Order;
use WooCommerce\PayPalCommerce\ApiClient\Entity\OrderStatus;
use WooCommerce\PayPalCommerce\ApiClient\Entity\PurchaseUnit;
use WooCommerce\PayPalCommerce\ApiClient\Exception\RuntimeException as ApiRuntimeException;
use WooCommerce\PayPalCommerce\ApiClient\Helper\ReturnUrlSecret;
use WooCommerce\PayPalCommerce\Session\SessionHandler;
use WooCommerce\PayPalCommerce\TestCase;
use WooCommerce\PayPalCommerce\Webhooks\CustomIds;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\CreditCardGateway;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\PayPalGateway;
use WooCommerce\PayPalCommerce\WcGateway\Processor\OrderProcessor;
use function Brain\Monkey\Functions\expect;
use function Brain\Monkey\Functions\when;

/**
 * Sentinel thrown by the wp_safe_redirect() stub so a test can observe the
 * redirect target without letting handle_request() reach the real exit().
 */
class ReturnUrlRedirected extends RuntimeException {
	public string $url;

	public function __construct( string $url ) {
		parent::__construct( 'redirected to: ' . $url );
		$this->url = $url;
	}
}

/**
 * The unit-test stub of WC_Payment_Gateway declares get_return_url() protected, so a mock cannot
 * stub it. Real WooCommerce has it public. Payment processing is a failure here.
 */
class ReturnUrlEndpointTestGateway extends PayPalGateway {

	public const ORDER_RECEIVED_URL = 'https://example.com/order-received';

	public function get_return_url( $order = null ) {
		return self::ORDER_RECEIVED_URL;
	}

	public function process_payment( $order_id ): array {
		throw new \LogicException( 'No payment may be processed.' );
	}
}

/**
 * @covers \WooCommerce\PayPalCommerce\WcGateway\Endpoint\ReturnUrlEndpoint
 */
class ReturnUrlEndpointTest extends TestCase {

	private const WC_ORDER_ID  = 42;
	private const NONCE        = 'resume-nonce';
	private const CARD_METHOD  = 'ppcp-credit-card-gateway';
	private const SUCCESS_URL  = 'https://example.com/order-received';
	private const CHECKOUT_URL = 'https://example.com/checkout';

	private $gateway;
	private $order_endpoint;
	private $session_handler;
	private $order_processor;
	private $return_url_secret;
	private $completed_return_session;
	private LoggerInterface $logger;
	private ReturnUrlEndpoint $sut;

	private PayPalGateway $paypal_gateway;

	/** @var array<string, WC_Payment_Gateway> */
	private array $available_gateways = array();

	/** @var array<string, WC_Payment_Gateway> */
	private array $registered_gateways = array();

	private string $payment_method = self::CARD_METHOD;

	public function setUp(): void {
		parent::setUp();

		$this->gateway = Mockery::mock( PayPalGateway::class );
		$this->gateway->id = 'ppcp-gateway';

		$this->order_endpoint   = Mockery::mock( OrderEndpoint::class );
		$this->session_handler  = Mockery::mock( SessionHandler::class );
		$this->order_processor  = Mockery::mock( OrderProcessor::class );
		$this->return_url_secret = Mockery::mock( ReturnUrlSecret::class );
		$this->logger            = Mockery::mock( LoggerInterface::class )->shouldIgnoreMissing();

		$this->completed_return_session = Mockery::mock( CompletedReturnSession::class );
		$this->completed_return_session->allows( 'remembered_order_for' )->andReturn( null )->byDefault();
		$this->completed_return_session->allows( 'remember' )->byDefault();

		$this->sut = new ReturnUrlEndpoint(
			$this->gateway,
			$this->order_endpoint,
			$this->session_handler,
			$this->logger,
			$this->order_processor,
			$this->completed_return_session,
			$this->return_url_secret
		);

		when( 'apply_filters' )->alias( function ( string $hook, ...$args ) {
			return $args[0] ?? null;
		} );
		when( 'wc_get_checkout_url' )->justReturn( 'https://example.com/checkout' );
		when( 'add_filter' )->justReturn( true );
		when( 'wp_safe_redirect' )->alias( function ( string $url ): void {
			throw new ReturnUrlRedirected( $url );
		} );
	}

	public function tearDown(): void {
		unset(
			$_GET['token'],
			$_GET['ppcp_return_nonce'],
			$_GET['ppcp_resume_wc_order'],
			$_GET['ppcp_resume_nonce']
		);
		parent::tearDown();
	}

	private function make_order( string $id, string $status, string $custom_id ): Order {
		$order_status = Mockery::mock( OrderStatus::class );
		$order_status->shouldReceive( 'is' )->andReturnUsing( static function ( string $candidate ) use ( $status ): bool {
			return $candidate === $status;
		} );

		$purchase_unit = Mockery::mock( PurchaseUnit::class );
		$purchase_unit->shouldReceive( 'custom_id' )->andReturn( $custom_id );

		$order = Mockery::mock( Order::class );
		$order->shouldReceive( 'id' )->andReturn( $id );
		$order->shouldReceive( 'status' )->andReturn( $order_status );
		$order->shouldReceive( 'purchase_units' )->andReturn( array( $purchase_unit ) );

		return $order;
	}

	private function make_wc_order( int $customer_id, string $payment_method = 'ppcp-gateway' ): WC_Order {
		$wc_order = Mockery::mock( WC_Order::class );
		$wc_order->shouldReceive( 'get_payment_method' )->andReturn( $payment_method );
		$wc_order->shouldReceive( 'get_customer_id' )->andReturn( $customer_id );
		$wc_order->allows( 'get_total' )->andReturn( '20.00' );

		return $wc_order;
	}

	/**
	 * Applies the fixtures the 3DS resume scenarios need: a resume request carrying a valid
	 * nonce for a WC order paid with the card gateway, and a SUT wired to its own PayPal gateway.
	 */
	private function arrange_resume_fixture(): void {
		$this->available_gateways  = array();
		$this->registered_gateways = array();
		$this->payment_method      = self::CARD_METHOD;

		$_GET['ppcp_resume_wc_order'] = (string) self::WC_ORDER_ID;
		$_GET['ppcp_resume_nonce']    = self::NONCE;

		$wc_order = Mockery::mock( WC_Order::class );
		$wc_order->allows( 'get_meta' )->with( CreditCardGateway::THREE_DS_RESUME_META )->andReturn( self::NONCE );
		$wc_order->allows( 'get_payment_method' )->andReturnUsing(
			function (): string {
				return $this->payment_method;
			}
		);

		when( 'absint' )->alias( 'intval' );
		when( 'wc_get_order' )->justReturn( $wc_order );
		when( 'wc_add_notice' )->justReturn();
		when( 'wc_get_checkout_url' )->justReturn( self::CHECKOUT_URL );
		when( 'wp_safe_redirect' )->alias(
			static function ( string $url ): void {
				throw new RuntimeException( $url );
			}
		);

		$payment_gateways = Mockery::mock();
		$payment_gateways->allows( 'get_available_payment_gateways' )->andReturnUsing(
			function (): array {
				return $this->available_gateways;
			}
		);
		$payment_gateways->allows( 'payment_gateways' )->andReturnUsing(
			function (): array {
				return $this->registered_gateways;
			}
		);
		when( 'WC' )->justReturn( (object) array( 'payment_gateways' => $payment_gateways ) );

		$this->paypal_gateway     = Mockery::mock( PayPalGateway::class );
		$this->paypal_gateway->id = 'ppcp-gateway';

		$this->sut = $this->create_sut_with( $this->paypal_gateway );
	}

	/**
	 * GIVEN a PayPal order that is still CREATED (needs 3DS completion) and a request
	 *       that carries no valid proof of origin (no nonce, no session, no login)
	 * WHEN handle_request() processes the return
	 * THEN order_endpoint->capture() is never called
	 * AND session_handler->replace_order() is never called
	 * AND the gateway never processes the payment
	 */
	public function test_authorization_runs_before_capture_and_process_payment(): void {
		// Arrange
		$_GET['token'] = 'TOKEN-ORDERING';
		unset( $_GET['ppcp_return_nonce'] );

		$order = $this->make_order( 'TOKEN-ORDERING', OrderStatus::CREATED, '55' );
		$this->order_endpoint->shouldReceive( 'order' )->with( 'TOKEN-ORDERING' )->andReturn( $order );
		$this->order_endpoint->shouldReceive( 'capture' )->never();

		$wc_order = $this->make_wc_order( 0 );
		expect( 'wc_get_order' )->with( 55 )->andReturn( $wc_order );

		$this->return_url_secret->shouldReceive( 'verify' )->with( 'TOKEN-ORDERING', '' )->andReturn( false );
		$this->return_url_secret->shouldReceive( 'has_secret' )->with( 'TOKEN-ORDERING' )->andReturn( true );
		$this->return_url_secret->shouldReceive( 'consume' )->never();

		$this->session_handler->shouldReceive( 'order' )->andReturn( null );
		$this->session_handler->shouldReceive( 'replace_order' )->never();

		when( 'get_current_user_id' )->justReturn( 0 );
		expect( 'wc_add_notice' )->once();

		$this->gateway->shouldReceive( 'process_payment' )->never();

		// When
		try {
			$this->sut->handle_request();
			$this->fail( 'Expected handle_request() to redirect.' );
		} catch ( ReturnUrlRedirected $redirected ) {
			// Then
			$this->assertSame( 'https://example.com/checkout', $redirected->url );
		}
	}

	/**
	 * GIVEN a request that carries a ppcp_return_nonce equal to the secret bound to the token
	 *       with no WC session and no logged-in user
	 * WHEN handle_request() processes the return
	 * THEN the secret is verified against the token
	 * AND process_payment() is called once for the resolved WC order
	 * AND the request is redirected to the success URL
	 */
	public function test_accepts_request_with_valid_nonce_without_session_or_login(): void {
		// Arrange
		$_GET['token']              = 'TOKEN-NONCE-OK';
		$_GET['ppcp_return_nonce']  = 'NONCE-VALID';

		$order = $this->make_order( 'TOKEN-NONCE-OK', OrderStatus::APPROVED, '77' );
		$this->order_endpoint->shouldReceive( 'order' )->with( 'TOKEN-NONCE-OK' )->andReturn( $order );

		$wc_order = $this->make_wc_order( 0 );
		expect( 'wc_get_order' )->with( 77 )->andReturn( $wc_order );

		$this->return_url_secret->shouldReceive( 'verify' )
			->once()
			->with( 'TOKEN-NONCE-OK', 'NONCE-VALID' )
			->andReturn( true );
		$this->return_url_secret->shouldReceive( 'consume' )->with( 'TOKEN-NONCE-OK' );

		$this->session_handler->shouldReceive( 'replace_order' );

		$this->gateway->shouldReceive( 'process_payment' )
			->once()
			->with( 77 )
			->andReturn( array( 'result' => 'success', 'redirect' => 'https://www.paypal.com/success' ) );

		// When
		try {
			$this->sut->handle_request();
			$this->fail( 'Expected handle_request() to redirect.' );
		} catch ( ReturnUrlRedirected $redirected ) {
			// Then
			$this->assertSame( 'https://www.paypal.com/success', $redirected->url );
		}
	}

	/**
	 * GIVEN an authorized return for a PayPal order that is still CREATED after a 3D Secure challenge
	 * AND the WC order is still for the amount the PayPal order was created with
	 * WHEN handle_request() processes the return
	 * THEN the amount is verified before the PayPal order is captured
	 * AND process_payment() is called for the WC order
	 */
	public function test_verifies_amount_before_3ds_capture(): void {
		// Arrange
		$_GET['token']             = 'TOKEN-3DS';
		$_GET['ppcp_return_nonce'] = 'NONCE-VALID';

		$order          = $this->make_order( 'TOKEN-3DS', OrderStatus::CREATED, '77' );
		$captured_order = $this->make_order( 'TOKEN-3DS', OrderStatus::COMPLETED, '77' );
		$this->order_endpoint->shouldReceive( 'order' )->with( 'TOKEN-3DS' )->andReturn( $order );

		$wc_order = $this->make_wc_order( 0 );
		expect( 'wc_get_order' )->with( 77 )->andReturn( $wc_order );

		$this->return_url_secret->shouldReceive( 'verify' )->with( 'TOKEN-3DS', 'NONCE-VALID' )->andReturn( true );
		$this->return_url_secret->shouldReceive( 'consume' )->with( 'TOKEN-3DS' );

		$this->order_processor->shouldReceive( 'verify_paid_amount' )
			->once()
			->with( $wc_order, $order )
			->globally()
			->ordered();
		$this->order_endpoint->shouldReceive( 'capture' )
			->once()
			->with( $order )
			->andReturn( $captured_order )
			->globally()
			->ordered();

		$this->session_handler->shouldReceive( 'replace_order' )->with( $captured_order );

		$this->gateway->shouldReceive( 'process_payment' )
			->once()
			->with( 77 )
			->andReturn( array( 'result' => 'success', 'redirect' => self::SUCCESS_URL ) );

		// When
		try {
			$this->sut->handle_request();
			$this->fail( 'Expected handle_request() to redirect.' );
		} catch ( ReturnUrlRedirected $redirected ) {
			// Then
			$this->assertSame( self::SUCCESS_URL, $redirected->url );
		}
	}

	/**
	 * GIVEN an authorized return for a PayPal order that is still CREATED after a 3D Secure challenge
	 * AND the WC order changed during the challenge, so it is no longer for the amount of the PayPal order
	 * WHEN handle_request() processes the return
	 * THEN capture(), replace_order() and process_payment() are never called
	 * AND the request is redirected to the checkout
	 */
	public function test_refuses_3ds_capture_when_wc_order_amount_changed(): void {
		// Arrange
		$_GET['token']             = 'TOKEN-3DS';
		$_GET['ppcp_return_nonce'] = 'NONCE-VALID';

		$order = $this->make_order( 'TOKEN-3DS', OrderStatus::CREATED, '77' );
		$this->order_endpoint->shouldReceive( 'order' )->with( 'TOKEN-3DS' )->andReturn( $order );
		$this->order_endpoint->shouldReceive( 'capture' )->never();

		$wc_order = $this->make_wc_order( 0 );
		expect( 'wc_get_order' )->with( 77 )->andReturn( $wc_order );

		$this->return_url_secret->shouldReceive( 'verify' )->with( 'TOKEN-3DS', 'NONCE-VALID' )->andReturn( true );
		$this->return_url_secret->shouldReceive( 'consume' )->never();

		$this->order_processor->shouldReceive( 'verify_paid_amount' )
			->once()
			->with( $wc_order, $order )
			->andThrow( new ApiRuntimeException( 'The paid amount does not match the order total.' ) );

		$this->session_handler->shouldReceive( 'replace_order' )->never();

		expect( 'wc_add_notice' )->once();

		$this->gateway->shouldReceive( 'process_payment' )->never();

		// When
		try {
			$this->sut->handle_request();
			$this->fail( 'Expected handle_request() to redirect.' );
		} catch ( ReturnUrlRedirected $redirected ) {
			// Then
			$this->assertSame( self::CHECKOUT_URL, $redirected->url );
		}
	}

	/**
	 * GIVEN a token that has a secret bound to it, and a request whose ppcp_return_nonce
	 *       does not match that secret
	 * WHEN handle_request() processes the return
	 * THEN capture(), replace_order() and process_payment() are never called
	 * AND the logger receives a warning
	 * AND the notice shown to the requester names neither the WC order id, the token,
	 *     nor any ownership wording
	 */
	public function test_refuses_request_with_wrong_nonce_for_bound_token(): void {
		// Arrange
		$_GET['token']             = 'TOKEN-WRONG-NONCE';
		$_GET['ppcp_return_nonce'] = 'WRONG-NONCE';

		$order = $this->make_order( 'TOKEN-WRONG-NONCE', OrderStatus::APPROVED, '88' );
		$this->order_endpoint->shouldReceive( 'order' )->with( 'TOKEN-WRONG-NONCE' )->andReturn( $order );
		$this->order_endpoint->shouldReceive( 'capture' )->never();

		$wc_order = $this->make_wc_order( 0 );
		expect( 'wc_get_order' )->with( 88 )->andReturn( $wc_order );

		$this->return_url_secret->shouldReceive( 'verify' )
			->once()
			->with( 'TOKEN-WRONG-NONCE', 'WRONG-NONCE' )
			->andReturn( false );
		$this->return_url_secret->shouldReceive( 'has_secret' )->with( 'TOKEN-WRONG-NONCE' )->andReturn( true );

		$this->session_handler->shouldReceive( 'order' )->andReturn( null );
		$this->session_handler->shouldReceive( 'replace_order' )->never();

		when( 'get_current_user_id' )->justReturn( 0 );

		$this->gateway->shouldReceive( 'process_payment' )->never();

		$this->logger->shouldReceive( 'warning' )->once();

		expect( 'wc_add_notice' )
			->once()
			->with(
				Mockery::on( function ( string $message ): bool {
					$lowered = strtolower( $message );
					return strpos( $message, '88' ) === false
						&& strpos( $message, 'TOKEN-WRONG-NONCE' ) === false
						&& strpos( $lowered, 'owner' ) === false
						&& strpos( $lowered, 'belongs' ) === false
						&& strpos( $lowered, 'your order' ) === false;
				} ),
				'error'
			);

		// When / Then
		try {
			$this->sut->handle_request();
			$this->fail( 'Expected handle_request() to redirect.' );
		} catch ( ReturnUrlRedirected $redirected ) {
			$this->assertSame( 'https://example.com/checkout', $redirected->url );
		}
	}

	/**
	 * GIVEN a token that has a secret bound to it, and a request that carries no
	 *       ppcp_return_nonce at all
	 * WHEN handle_request() processes the return
	 * THEN capture(), replace_order() and process_payment() are never called
	 * AND the logger receives a warning
	 * AND the notice shown to the requester names neither the WC order id, the token,
	 *     nor any ownership wording
	 */
	public function test_refuses_request_with_absent_nonce_for_bound_token(): void {
		// Arrange
		$_GET['token'] = 'TOKEN-ABSENT-NONCE';
		unset( $_GET['ppcp_return_nonce'] );

		$order = $this->make_order( 'TOKEN-ABSENT-NONCE', OrderStatus::APPROVED, '89' );
		$this->order_endpoint->shouldReceive( 'order' )->with( 'TOKEN-ABSENT-NONCE' )->andReturn( $order );
		$this->order_endpoint->shouldReceive( 'capture' )->never();

		$wc_order = $this->make_wc_order( 0 );
		expect( 'wc_get_order' )->with( 89 )->andReturn( $wc_order );

		$this->return_url_secret->shouldReceive( 'verify' )
			->once()
			->with( 'TOKEN-ABSENT-NONCE', '' )
			->andReturn( false );
		$this->return_url_secret->shouldReceive( 'has_secret' )->with( 'TOKEN-ABSENT-NONCE' )->andReturn( true );

		$this->session_handler->shouldReceive( 'order' )->andReturn( null );
		$this->session_handler->shouldReceive( 'replace_order' )->never();

		when( 'get_current_user_id' )->justReturn( 0 );

		$this->gateway->shouldReceive( 'process_payment' )->never();

		$this->logger->shouldReceive( 'warning' )->once();

		expect( 'wc_add_notice' )
			->once()
			->with(
				Mockery::on( function ( string $message ): bool {
					$lowered = strtolower( $message );
					return strpos( $message, '89' ) === false
						&& strpos( $message, 'TOKEN-ABSENT-NONCE' ) === false
						&& strpos( $lowered, 'owner' ) === false
						&& strpos( $lowered, 'belongs' ) === false
						&& strpos( $lowered, 'your order' ) === false;
				} ),
				'error'
			);

		// When / Then
		try {
			$this->sut->handle_request();
			$this->fail( 'Expected handle_request() to redirect.' );
		} catch ( ReturnUrlRedirected $redirected ) {
			$this->assertSame( 'https://example.com/checkout', $redirected->url );
		}
	}

	/**
	 * GIVEN a request that is accepted through a valid nonce and process_payment() succeeds
	 * WHEN handle_request() finishes processing the return
	 * THEN ReturnUrlSecret::consume() deletes the secret bound to the token
	 */
	public function test_consumes_secret_after_successful_process_payment(): void {
		// Arrange
		$_GET['token']             = 'TOKEN-CONSUME';
		$_GET['ppcp_return_nonce'] = 'NONCE-CONSUME';

		$order = $this->make_order( 'TOKEN-CONSUME', OrderStatus::APPROVED, '99' );
		$this->order_endpoint->shouldReceive( 'order' )->with( 'TOKEN-CONSUME' )->andReturn( $order );

		$wc_order = $this->make_wc_order( 0 );
		expect( 'wc_get_order' )->with( 99 )->andReturn( $wc_order );

		$this->return_url_secret->shouldReceive( 'verify' )
			->with( 'TOKEN-CONSUME', 'NONCE-CONSUME' )
			->andReturn( true );
		$this->return_url_secret->shouldReceive( 'consume' )
			->once()
			->with( 'TOKEN-CONSUME' );

		$this->session_handler->shouldReceive( 'replace_order' );

		$this->gateway->shouldReceive( 'process_payment' )
			->once()
			->with( 99 )
			->andReturn( array( 'result' => 'success', 'redirect' => 'https://www.paypal.com/ok' ) );

		// When
		try {
			$this->sut->handle_request();
			$this->fail( 'Expected handle_request() to redirect.' );
		} catch ( ReturnUrlRedirected $redirected ) {
			// Then
			$this->assertSame( 'https://www.paypal.com/ok', $redirected->url );
		}
	}

	/**
	 * GIVEN a successful return remembered by the WC session of the requester
	 * WHEN the same token arrives again in that session
	 * THEN the requester is redirected to the order-received URL of the WC order
	 * AND PayPal is not asked for the order
	 * AND no payment is processed and no notice is added
	 */
	public function test_repeated_return_in_same_session_redirects_to_order_received_page(): void {
		$_GET['token'] = 'TOKEN-REPEAT';

		$wc_order = $this->make_wc_order( 0 );
		$this->completed_return_session->allows( 'remembered_order_for' )
			->with( 'TOKEN-REPEAT' )
			->andReturn( $wc_order );

		$gateway     = ( new \ReflectionClass( ReturnUrlEndpointTestGateway::class ) )->newInstanceWithoutConstructor();
		$gateway->id = 'ppcp-gateway';
		$sut         = new ReturnUrlEndpoint(
			$gateway,
			$this->order_endpoint,
			$this->session_handler,
			$this->logger,
			$this->order_processor,
			$this->completed_return_session,
			$this->return_url_secret
		);

		$this->order_endpoint->shouldNotReceive( 'order' );
		$this->order_endpoint->shouldNotReceive( 'capture' );
		expect( 'wc_add_notice' )->never();

		try {
			$sut->handle_request();
			$this->fail( 'Expected handle_request() to redirect.' );
		} catch ( ReturnUrlRedirected $redirected ) {
			$this->assertSame( ReturnUrlEndpointTestGateway::ORDER_RECEIVED_URL, $redirected->url );
		}
	}

	/**
	 * GIVEN an authorized return whose payment processing fails
	 * WHEN handle_request() finishes the return
	 * THEN the return is not remembered
	 * AND the return secret is not consumed
	 */
	public function test_does_not_remember_return_when_payment_fails(): void {
		$_GET['token']             = 'TOKEN-FAILED';
		$_GET['ppcp_return_nonce'] = 'NONCE-VALID';

		$order = $this->make_order( 'TOKEN-FAILED', OrderStatus::APPROVED, '78' );
		$this->order_endpoint->allows( 'order' )->with( 'TOKEN-FAILED' )->andReturn( $order );
		when( 'wc_get_order' )->justReturn( $this->make_wc_order( 0 ) );
		when( 'wc_add_notice' )->justReturn();

		$this->return_url_secret->allows( 'verify' )->with( 'TOKEN-FAILED', 'NONCE-VALID' )->andReturn( true );
		$this->return_url_secret->shouldNotReceive( 'consume' );
		$this->session_handler->allows( 'replace_order' );

		$this->gateway->allows( 'process_payment' )->with( 78 )->andReturn( array( 'result' => 'failure' ) );

		$this->completed_return_session->shouldNotReceive( 'remember' );

		try {
			$this->sut->handle_request();
			$this->fail( 'Expected handle_request() to redirect.' );
		} catch ( ReturnUrlRedirected $redirected ) {
			$this->assertSame( self::CHECKOUT_URL, $redirected->url );
		}
	}

	/**
	 * GIVEN a secret that was already consumed by an earlier successful return (verify()
	 *       now false, has_secret() now false) and the update grace window closed
	 * WHEN a second request replays the same nonce for the same token
	 * THEN capture(), replace_order() and process_payment() are never called
	 * AND the notice shown to the requester names neither the WC order id, the token,
	 *     nor any ownership wording
	 */
	public function test_refuses_replay_of_consumed_nonce(): void {
		// Arrange
		$_GET['token']             = 'TOKEN-REPLAY';
		$_GET['ppcp_return_nonce'] = 'NONCE-ALREADY-USED';

		$order = $this->make_order( 'TOKEN-REPLAY', OrderStatus::APPROVED, '100' );
		$this->order_endpoint->shouldReceive( 'order' )->with( 'TOKEN-REPLAY' )->andReturn( $order );
		$this->order_endpoint->shouldReceive( 'capture' )->never();

		$wc_order = $this->make_wc_order( 0 );
		expect( 'wc_get_order' )->with( 100 )->andReturn( $wc_order );

		$this->return_url_secret->shouldReceive( 'verify' )
			->with( 'TOKEN-REPLAY', 'NONCE-ALREADY-USED' )
			->andReturn( false );
		$this->return_url_secret->shouldReceive( 'has_secret' )->with( 'TOKEN-REPLAY' )->andReturn( false );
		$this->return_url_secret->shouldReceive( 'consume' )->never();

		$this->session_handler->shouldReceive( 'order' )->andReturn( null );
		$this->session_handler->shouldReceive( 'replace_order' )->never();

		when( 'get_current_user_id' )->justReturn( 0 );
		when( 'get_option' )->justReturn( time() - ( DAY_IN_SECONDS * 2 ) );

		$this->gateway->shouldReceive( 'process_payment' )->never();

		expect( 'wc_add_notice' )
			->once()
			->with(
				Mockery::on( function ( string $message ): bool {
					$lowered = strtolower( $message );
					return strpos( $message, '100' ) === false
						&& strpos( $message, 'TOKEN-REPLAY' ) === false
						&& strpos( $lowered, 'owner' ) === false
						&& strpos( $lowered, 'belongs' ) === false
						&& strpos( $lowered, 'your order' ) === false;
				} ),
				'error'
			);

		// When / Then
		try {
			$this->sut->handle_request();
			$this->fail( 'Expected handle_request() to redirect.' );
		} catch ( ReturnUrlRedirected $redirected ) {
			$this->assertSame( 'https://example.com/checkout', $redirected->url );
		}
	}

	/**
	 * GIVEN a token that has no bound secret (the order was made before the fix shipped)
	 *       while the option ppcp_return_url_binding_since places "now" inside the
	 *       three-hour grace window
	 * WHEN handle_request() processes the return, with no nonce, no session and no login
	 * THEN processing proceeds
	 * AND the logger receives a warning naming the token
	 */
	public function test_accepts_unbound_token_inside_grace_window_and_logs_warning(): void {
		// Arrange
		$_GET['token'] = 'TOKEN-GRACE-OPEN';
		unset( $_GET['ppcp_return_nonce'] );

		$order = $this->make_order( 'TOKEN-GRACE-OPEN', OrderStatus::APPROVED, '111' );
		$this->order_endpoint->shouldReceive( 'order' )->with( 'TOKEN-GRACE-OPEN' )->andReturn( $order );

		$wc_order = $this->make_wc_order( 0 );
		expect( 'wc_get_order' )->with( 111 )->andReturn( $wc_order );

		$this->return_url_secret->shouldReceive( 'verify' )->with( 'TOKEN-GRACE-OPEN', '' )->andReturn( false );
		$this->return_url_secret->shouldReceive( 'has_secret' )
			->once()
			->with( 'TOKEN-GRACE-OPEN' )
			->andReturn( false );
		$this->return_url_secret->shouldReceive( 'consume' );

		$this->session_handler->shouldReceive( 'order' )->andReturn( null );
		$this->session_handler->shouldReceive( 'replace_order' );

		when( 'get_current_user_id' )->justReturn( 0 );
		expect( 'get_option' )
			->once()
			->with( 'ppcp_return_url_binding_since', Mockery::any() )
			->andReturn( time() - ( ( 3 * HOUR_IN_SECONDS ) - 60 ) );

		$this->gateway->shouldReceive( 'process_payment' )
			->once()
			->with( 111 )
			->andReturn( array( 'result' => 'success', 'redirect' => 'https://www.paypal.com/grace' ) );

		$this->logger->shouldReceive( 'warning' )
			->once()
			->with( Mockery::on( function ( string $message ): bool {
				return strpos( $message, 'TOKEN-GRACE-OPEN' ) !== false;
			} ) );

		// When
		try {
			$this->sut->handle_request();
			$this->fail( 'Expected handle_request() to redirect.' );
		} catch ( ReturnUrlRedirected $redirected ) {
			// Then
			$this->assertSame( 'https://www.paypal.com/grace', $redirected->url );
		}
	}

	/**
	 * GIVEN a token that has no bound secret and the option ppcp_return_url_binding_since
	 *       places "now" outside the three-hour grace window, with no session and no login
	 * WHEN handle_request() processes the return
	 * THEN capture(), replace_order() and process_payment() are never called
	 * AND the notice shown to the requester names neither the WC order id, the token,
	 *     nor any ownership wording
	 */
	public function test_refuses_unbound_token_after_grace_window(): void {
		// Arrange
		$_GET['token'] = 'TOKEN-GRACE-CLOSED';
		unset( $_GET['ppcp_return_nonce'] );

		$order = $this->make_order( 'TOKEN-GRACE-CLOSED', OrderStatus::APPROVED, '112' );
		$this->order_endpoint->shouldReceive( 'order' )->with( 'TOKEN-GRACE-CLOSED' )->andReturn( $order );
		$this->order_endpoint->shouldReceive( 'capture' )->never();

		$wc_order = $this->make_wc_order( 0 );
		expect( 'wc_get_order' )->with( 112 )->andReturn( $wc_order );

		$this->return_url_secret->shouldReceive( 'verify' )->with( 'TOKEN-GRACE-CLOSED', '' )->andReturn( false );
		$this->return_url_secret->shouldReceive( 'has_secret' )
			->once()
			->with( 'TOKEN-GRACE-CLOSED' )
			->andReturn( false );

		$this->session_handler->shouldReceive( 'order' )->andReturn( null );
		$this->session_handler->shouldReceive( 'replace_order' )->never();

		when( 'get_current_user_id' )->justReturn( 0 );
		expect( 'get_option' )
			->once()
			->with( 'ppcp_return_url_binding_since', Mockery::any() )
			->andReturn( time() - ( ( 3 * HOUR_IN_SECONDS ) + 60 ) );

		$this->gateway->shouldReceive( 'process_payment' )->never();

		expect( 'wc_add_notice' )
			->once()
			->with(
				Mockery::on( function ( string $message ): bool {
					$lowered = strtolower( $message );
					return strpos( $message, '112' ) === false
						&& strpos( $message, 'TOKEN-GRACE-CLOSED' ) === false
						&& strpos( $lowered, 'owner' ) === false
						&& strpos( $lowered, 'belongs' ) === false
						&& strpos( $lowered, 'your order' ) === false;
				} ),
				'error'
			);

		// When / Then
		try {
			$this->sut->handle_request();
			$this->fail( 'Expected handle_request() to redirect.' );
		} catch ( ReturnUrlRedirected $redirected ) {
			$this->assertSame( 'https://example.com/checkout', $redirected->url );
		}
	}

	/**
	 * GIVEN the WC session still holds the same PayPal order as the returning token,
	 *       and no ppcp_return_nonce is present
	 * WHEN handle_request() processes the return
	 * THEN session_handler->order() is consulted
	 * AND process_payment() is called once for the resolved WC order
	 */
	public function test_accepts_when_session_holds_the_same_paypal_order(): void {
		// Arrange
		$_GET['token'] = 'TOKEN-SESSION-ORDER';
		unset( $_GET['ppcp_return_nonce'] );

		$order = $this->make_order( 'TOKEN-SESSION-ORDER', OrderStatus::APPROVED, '121' );
		$this->order_endpoint->shouldReceive( 'order' )->with( 'TOKEN-SESSION-ORDER' )->andReturn( $order );

		$wc_order = $this->make_wc_order( 0 );
		expect( 'wc_get_order' )->with( 121 )->andReturn( $wc_order );

		$this->return_url_secret->shouldReceive( 'verify' )->with( 'TOKEN-SESSION-ORDER', '' )->andReturn( false );
		$this->return_url_secret->shouldReceive( 'consume' );

		$session_order = Mockery::mock( Order::class );
		$session_order->shouldReceive( 'id' )->andReturn( 'TOKEN-SESSION-ORDER' );

		$this->session_handler->shouldReceive( 'order' )
			->once()
			->andReturn( $session_order );
		$this->session_handler->shouldReceive( 'replace_order' );

		$this->gateway->shouldReceive( 'process_payment' )
			->once()
			->with( 121 )
			->andReturn( array( 'result' => 'success', 'redirect' => 'https://www.paypal.com/session' ) );

		// When
		try {
			$this->sut->handle_request();
			$this->fail( 'Expected handle_request() to redirect.' );
		} catch ( ReturnUrlRedirected $redirected ) {
			// Then
			$this->assertSame( 'https://www.paypal.com/session', $redirected->url );
		}
	}

	/**
	 * GIVEN an authorized return for a PayPal order that the payer has not approved
	 * AND the session of the visitor holds a different PayPal order
	 * WHEN handle_request() processes the return
	 * THEN no gateway processes a payment and nothing is captured
	 * AND the session order is not replaced and the return secret is not consumed
	 * AND the visitor is sent back to the checkout with a notice
	 */
	public function test_refuses_unapproved_return_when_session_holds_another_paypal_order(): void {
		$_GET['token']             = 'TOKEN-UNAPPROVED';
		$_GET['ppcp_return_nonce'] = 'NONCE-VALID';

		$order = $this->make_order( 'TOKEN-UNAPPROVED', OrderStatus::PAYER_ACTION_REQUIRED, '79' );
		$this->order_endpoint->shouldReceive( 'order' )->with( 'TOKEN-UNAPPROVED' )->andReturn( $order );
		$this->order_endpoint->shouldReceive( 'capture' )->never();

		when( 'wc_get_order' )->justReturn( $this->make_wc_order( 0 ) );

		$this->return_url_secret->shouldReceive( 'verify' )->with( 'TOKEN-UNAPPROVED', 'NONCE-VALID' )->andReturn( true );
		$this->return_url_secret->shouldReceive( 'consume' )->never();

		$this->session_handler->shouldReceive( 'order' )
			->andReturn( $this->make_order( 'ORDER-OF-THE-VISITOR', OrderStatus::APPROVED, 'pcp_customer_visitor' ) );
		$this->session_handler->shouldReceive( 'replace_order' )->never();
		$this->session_handler->shouldReceive( 'destroy_session_data' )->never();

		$this->gateway->shouldReceive( 'process_payment' )->never();

		expect( 'wc_add_notice' )->once()->with( Mockery::type( 'string' ), 'error' );

		try {
			$this->sut->handle_request();
			$this->fail( 'Expected handle_request() to redirect.' );
		} catch ( ReturnUrlRedirected $redirected ) {
			$this->assertSame( self::CHECKOUT_URL, $redirected->url );
		}
	}

	/**
	 * GIVEN an authorized return for a PayPal order that the payer has not approved
	 * AND the session holds no other PayPal order (none, or the one the return names)
	 * WHEN handle_request() processes the return
	 * THEN the gateway of the WC order still processes the payment
	 * AND the visitor is redirected to the gateway's URL
	 *
	 * @dataProvider harmless_session_provider
	 *
	 * @param string|null $session_order_id ID of the PayPal order in the session, if any.
	 */
	public function test_processes_unapproved_return_when_session_holds_no_other_paypal_order(
		?string $session_order_id
	): void {
		$_GET['token']             = 'TOKEN-UNAPPROVED';
		$_GET['ppcp_return_nonce'] = 'NONCE-VALID';

		$order = $this->make_order( 'TOKEN-UNAPPROVED', OrderStatus::PAYER_ACTION_REQUIRED, '79' );
		$this->order_endpoint->shouldReceive( 'order' )->with( 'TOKEN-UNAPPROVED' )->andReturn( $order );

		when( 'wc_get_order' )->justReturn( $this->make_wc_order( 0 ) );

		$this->return_url_secret->shouldReceive( 'verify' )->with( 'TOKEN-UNAPPROVED', 'NONCE-VALID' )->andReturn( true );
		$this->return_url_secret->shouldReceive( 'consume' )->with( 'TOKEN-UNAPPROVED' );

		$session_order = $session_order_id
			? $this->make_order( $session_order_id, OrderStatus::PAYER_ACTION_REQUIRED, '79' )
			: null;
		$this->session_handler->shouldReceive( 'order' )->andReturn( $session_order );
		$this->session_handler->shouldReceive( 'replace_order' )->never();

		$this->gateway->shouldReceive( 'process_payment' )
			->once()
			->with( 79 )
			->andReturn( array( 'result' => 'success', 'redirect' => 'https://www.paypal.com/checkoutnow' ) );

		try {
			$this->sut->handle_request();
			$this->fail( 'Expected handle_request() to redirect.' );
		} catch ( ReturnUrlRedirected $redirected ) {
			$this->assertSame( 'https://www.paypal.com/checkoutnow', $redirected->url );
		}
	}

	public function harmless_session_provider(): array {
		return array(
			'the session holds no PayPal order'         => array( null ),
			'the session holds the PayPal order named by the return' => array( 'TOKEN-UNAPPROVED' ),
		);
	}

	/**
	 * GIVEN an authorized return for a WC order with no total to pay
	 * AND the session holds a vaulted PayPal account object staged for a free trial
	 * WHEN handle_request() processes the return, whatever the status of the PayPal order
	 * THEN no gateway processes a payment
	 * AND the session order is not replaced and the return secret is not consumed
	 * AND the visitor is sent back to the checkout with a notice
	 *
	 * @dataProvider paypal_order_status_provider
	 */
	public function test_refuses_return_for_free_trial_order_when_session_holds_staged_paypal_account(
		string $paypal_status
	): void {
		$this->arrange_authorized_return( $paypal_status, $this->make_wc_order_with_total( '0.00' ) );
		$this->stub_wc_session_values( array( 'ppcp_guest_payment_for_free_trial' => new \stdClass() ) );

		$this->assert_return_is_refused();
	}

	public function paypal_order_status_provider(): array {
		return array(
			'the PayPal order is approved'                    => array( OrderStatus::APPROVED ),
			'the PayPal order still needs the payer to act'   => array( OrderStatus::PAYER_ACTION_REQUIRED ),
		);
	}

	/**
	 * GIVEN an authorized return for a WC order with no total to pay
	 * AND the session holds a saved card token staged for a free trial
	 * WHEN handle_request() processes the return
	 * THEN no gateway processes a payment
	 * AND the session order is not replaced and the return secret is not consumed
	 * AND the visitor is sent back to the checkout with a notice
	 */
	public function test_refuses_return_for_free_trial_order_when_session_holds_staged_card_token(): void {
		$this->arrange_authorized_return( OrderStatus::APPROVED, $this->make_wc_order_with_total( '0.00' ) );
		$this->stub_wc_session_values( array( 'ppcp_card_payment_token_for_free_trial' => 'tok_123' ) );

		$this->assert_return_is_refused();
	}

	/**
	 * GIVEN an authorized return for a WC order with a total to pay
	 * AND the session holds payment methods staged for a free trial
	 * WHEN handle_request() processes the return
	 * THEN the gateway of the WC order processes the payment
	 * AND the visitor is redirected to the gateway's URL
	 */
	public function test_processes_return_for_order_with_total_even_when_session_holds_free_trial_markers(): void {
		$this->arrange_authorized_return( OrderStatus::APPROVED, $this->make_wc_order_with_total( '20.00' ) );
		$this->stub_wc_session_values(
			array(
				'ppcp_guest_payment_for_free_trial'      => new \stdClass(),
				'ppcp_card_payment_token_for_free_trial' => 'tok_123',
			)
		);

		$this->assert_return_is_processed();
	}

	/**
	 * GIVEN an authorized return for a WC order with no total to pay
	 * AND the session holds no payment method staged for a free trial
	 * WHEN handle_request() processes the return
	 * THEN the gateway of the WC order processes the payment
	 * AND the visitor is redirected to the gateway's URL
	 */
	public function test_processes_return_for_free_trial_order_when_session_holds_no_staged_payment_method(): void {
		$this->arrange_authorized_return( OrderStatus::APPROVED, $this->make_wc_order_with_total( '0.00' ) );
		$this->stub_wc_session_values( array() );

		$this->assert_return_is_processed();
	}

	private function make_wc_order_with_total( string $total ): WC_Order {
		$wc_order = Mockery::mock( WC_Order::class );
		$wc_order->allows( 'get_payment_method' )->andReturn( 'ppcp-gateway' );
		$wc_order->allows( 'get_customer_id' )->andReturn( 0 );
		$wc_order->allows( 'get_id' )->andReturn( 79 );
		$wc_order->allows( 'get_total' )->andReturn( $total );

		return $wc_order;
	}

	private function arrange_authorized_return( string $paypal_status, WC_Order $wc_order ): void {
		$_GET['token']             = 'TOKEN-FREE-TRIAL';
		$_GET['ppcp_return_nonce'] = 'NONCE-VALID';

		$order = $this->make_order( 'TOKEN-FREE-TRIAL', $paypal_status, '79' );
		$this->order_endpoint->allows( 'order' )->with( 'TOKEN-FREE-TRIAL' )->andReturn( $order );

		when( 'wc_get_order' )->justReturn( $wc_order );

		$this->return_url_secret->allows( 'verify' )->with( 'TOKEN-FREE-TRIAL', 'NONCE-VALID' )->andReturn( true );
		$this->session_handler->allows( 'order' )->andReturn( null );
	}

	/**
	 * @param array<string, mixed> $values Values that WC()->session->get() gives, by session key.
	 */
	private function stub_wc_session_values( array $values ): void {
		$wc_session = Mockery::mock( 'WC_Session' );
		$wc_session->allows( 'get' )->andReturnUsing(
			static function ( string $key ) use ( $values ) {
				return $values[ $key ] ?? null;
			}
		);

		when( 'WC' )->justReturn( (object) array( 'session' => $wc_session ) );
	}

	private function assert_return_is_refused(): void {
		$this->session_handler->shouldReceive( 'replace_order' )->never();
		$this->return_url_secret->shouldReceive( 'consume' )->never();
		$this->gateway->shouldReceive( 'process_payment' )->never();
		expect( 'wc_add_notice' )->once()->with( Mockery::type( 'string' ), 'error' );

		try {
			$this->sut->handle_request();
			$this->fail( 'Expected handle_request() to redirect.' );
		} catch ( ReturnUrlRedirected $redirected ) {
			$this->assertSame( self::CHECKOUT_URL, $redirected->url );
		}
	}

	private function assert_return_is_processed(): void {
		$this->session_handler->allows( 'replace_order' );
		$this->return_url_secret->allows( 'consume' );
		$this->gateway->shouldReceive( 'process_payment' )
			->once()
			->with( 79 )
			->andReturn( array( 'result' => 'success', 'redirect' => 'https://www.paypal.com/free-trial' ) );

		try {
			$this->sut->handle_request();
			$this->fail( 'Expected handle_request() to redirect.' );
		} catch ( ReturnUrlRedirected $redirected ) {
			$this->assertSame( 'https://www.paypal.com/free-trial', $redirected->url );
		}
	}

	/**
	 * GIVEN the custom_id carries the customer-id prefix and its suffix matches the
	 *       WC session customer id, and no ppcp_return_nonce is present
	 * WHEN handle_request() processes the return
	 * NOTE: this custom_id casts to (int) 0, so the handler stays in the continuation
	 *       mode (never resolves a WC order and never calls process_payment())
	 * THEN WC()->session->get_customer_id() is consulted
	 * AND the request is redirected to the plain checkout URL without an error notice
	 * AND process_payment() is never called
	 */
	public function test_accepts_when_custom_id_session_suffix_matches_wc_session(): void {
		// Arrange
		$_GET['token'] = 'TOKEN-CUSTOM-ID-SUFFIX';
		unset( $_GET['ppcp_return_nonce'] );

		$custom_id = CustomIds::CUSTOMER_ID_PREFIX . 'sess-abc';
		$order     = $this->make_order( 'TOKEN-CUSTOM-ID-SUFFIX', OrderStatus::APPROVED, $custom_id );
		$this->order_endpoint->shouldReceive( 'order' )->with( 'TOKEN-CUSTOM-ID-SUFFIX' )->andReturn( $order );

		$this->return_url_secret->shouldReceive( 'verify' )->with( 'TOKEN-CUSTOM-ID-SUFFIX', '' )->andReturn( false );

		$this->session_handler->shouldReceive( 'order' )
			->once()
			->andReturn( null );
		$this->session_handler->shouldReceive( 'replace_order' );

		$wc_session = Mockery::mock( 'WC_Session' );
		$wc_session->shouldReceive( 'get_customer_id' )
			->once()
			->andReturn( 'sess-abc' );
		$woocommerce          = new \stdClass();
		$woocommerce->session = $wc_session;
		when( 'WC' )->justReturn( $woocommerce );

		$this->gateway->shouldReceive( 'process_payment' )->never();
		expect( 'wc_add_notice' )->never();

		// When
		try {
			$this->sut->handle_request();
			$this->fail( 'Expected handle_request() to redirect.' );
		} catch ( ReturnUrlRedirected $redirected ) {
			// Then
			$this->assertSame( 'https://example.com/checkout', $redirected->url );
		}
	}

	/**
	 * GIVEN a logged-in user whose ID equals the customer ID of the WC order,
	 *       and no ppcp_return_nonce is present
	 * WHEN handle_request() processes the return
	 * THEN get_current_user_id() is consulted
	 * AND process_payment() is called once for the resolved WC order
	 */
	public function test_accepts_when_logged_in_user_owns_the_wc_order(): void {
		// Arrange
		$_GET['token'] = 'TOKEN-OWNER';
		unset( $_GET['ppcp_return_nonce'] );

		$order = $this->make_order( 'TOKEN-OWNER', OrderStatus::APPROVED, '131' );
		$this->order_endpoint->shouldReceive( 'order' )->with( 'TOKEN-OWNER' )->andReturn( $order );

		$wc_order = Mockery::mock( WC_Order::class );
		$wc_order->shouldReceive( 'get_payment_method' )->andReturn( 'ppcp-gateway' );
		$wc_order->shouldReceive( 'get_customer_id' )->once()->andReturn( 42 );
		$wc_order->allows( 'get_total' )->andReturn( '20.00' );
		expect( 'wc_get_order' )->with( 131 )->andReturn( $wc_order );

		$this->return_url_secret->shouldReceive( 'verify' )->with( 'TOKEN-OWNER', '' )->andReturn( false );
		$this->return_url_secret->shouldReceive( 'consume' );

		$this->session_handler->shouldReceive( 'order' )->andReturn( null );
		$this->session_handler->shouldReceive( 'replace_order' );

		expect( 'get_current_user_id' )->once()->andReturn( 42 );

		$this->gateway->shouldReceive( 'process_payment' )
			->once()
			->with( 131 )
			->andReturn( array( 'result' => 'success', 'redirect' => 'https://www.paypal.com/owner' ) );

		// When
		try {
			$this->sut->handle_request();
			$this->fail( 'Expected handle_request() to redirect.' );
		} catch ( ReturnUrlRedirected $redirected ) {
			// Then
			$this->assertSame( 'https://www.paypal.com/owner', $redirected->url );
		}
	}

	/**
	 * GIVEN a guest (get_current_user_id() is 0) returning for a guest order
	 *       (get_customer_id() is also 0), with no nonce and no matching session
	 * WHEN handle_request() processes the return
	 * THEN the customer proof alone must not authorize the request: 0 does not equal 0
	 *      for ownership purposes, so capture(), replace_order() and process_payment()
	 *      are never called
	 * AND the notice shown to the requester names neither the WC order id, the token,
	 *     nor any ownership wording
	 */
	public function test_does_not_accept_guest_order_on_customer_proof_alone(): void {
		// Arrange
		$_GET['token'] = 'TOKEN-GUEST';
		unset( $_GET['ppcp_return_nonce'] );

		$order = $this->make_order( 'TOKEN-GUEST', OrderStatus::APPROVED, '141' );
		$this->order_endpoint->shouldReceive( 'order' )->with( 'TOKEN-GUEST' )->andReturn( $order );
		$this->order_endpoint->shouldReceive( 'capture' )->never();

		$wc_order = $this->make_wc_order( 0 );
		expect( 'wc_get_order' )->with( 141 )->andReturn( $wc_order );

		$this->return_url_secret->shouldReceive( 'verify' )->with( 'TOKEN-GUEST', '' )->andReturn( false );
		$this->return_url_secret->shouldReceive( 'has_secret' )->with( 'TOKEN-GUEST' )->andReturn( true );

		$this->session_handler->shouldReceive( 'order' )->andReturn( null );
		$this->session_handler->shouldReceive( 'replace_order' )->never();

		when( 'get_current_user_id' )->justReturn( 0 );

		$this->gateway->shouldReceive( 'process_payment' )->never();

		expect( 'wc_add_notice' )
			->once()
			->with(
				Mockery::on( function ( string $message ): bool {
					$lowered = strtolower( $message );
					return strpos( $message, '141' ) === false
						&& strpos( $message, 'TOKEN-GUEST' ) === false
						&& strpos( $lowered, 'owner' ) === false
						&& strpos( $lowered, 'belongs' ) === false
						&& strpos( $lowered, 'your order' ) === false;
				} ),
				'error'
			);

		// When / Then
		try {
			$this->sut->handle_request();
			$this->fail( 'Expected handle_request() to redirect.' );
		} catch ( ReturnUrlRedirected $redirected ) {
			$this->assertSame( 'https://example.com/checkout', $redirected->url );
		}
	}

	/**
	 * GIVEN a token with a secret bound to it, a request whose ppcp_return_nonce does
	 *       NOT match that secret, no session proof and no logged-in user
	 * AND the WC order that the PayPal order's custom_id points to does not exist
	 * WHEN handle_request() processes the return
	 * THEN the notice shown to the requester is the same generic refusal used for any
	 *      other unauthorized return: it names neither the WC order id nor "not found"
	 * AND capture(), replace_order() and process_payment() are never called
	 *
	 * @scenario Before this fix, the "WC order not found" bail ran ahead of the
	 *           authorization check, so a caller probing arbitrary tokens could tell
	 *           a real-but-unauthorized order apart from a made-up one by the notice
	 *           text alone. The bail must not leak that information to a requester who
	 *           holds no proof of origin.
	 * @covers \WooCommerce\PayPalCommerce\WcGateway\Endpoint\ReturnUrlEndpoint::handle_request
	 */
	public function test_missing_wc_order_is_indistinguishable_from_refusal_without_proof(): void {
		// Arrange
		$_GET['token']             = 'TOKEN-MISSING-WC-ORDER';
		$_GET['ppcp_return_nonce'] = 'WRONG-NONCE';

		$order = $this->make_order( 'TOKEN-MISSING-WC-ORDER', OrderStatus::APPROVED, '150' );
		$this->order_endpoint->shouldReceive( 'order' )->with( 'TOKEN-MISSING-WC-ORDER' )->andReturn( $order );
		$this->order_endpoint->shouldReceive( 'capture' )->never();

		expect( 'wc_get_order' )->with( 150 )->andReturn( false );

		$this->return_url_secret->shouldReceive( 'verify' )
			->once()
			->with( 'TOKEN-MISSING-WC-ORDER', 'WRONG-NONCE' )
			->andReturn( false );
		$this->return_url_secret->shouldReceive( 'has_secret' )->with( 'TOKEN-MISSING-WC-ORDER' )->andReturn( true );

		$this->session_handler->shouldReceive( 'order' )->andReturn( null );
		$this->session_handler->shouldReceive( 'replace_order' )->never();

		when( 'get_current_user_id' )->justReturn( 0 );

		$this->gateway->shouldReceive( 'process_payment' )->never();

		expect( 'wc_add_notice' )
			->once()
			->with(
				Mockery::on( function ( string $message ): bool {
					$lowered = strtolower( $message );
					return strpos( $message, '150' ) === false
						&& strpos( $lowered, 'not found' ) === false;
				} ),
				'error'
			);

		// When / Then
		try {
			$this->sut->handle_request();
			$this->fail( 'Expected handle_request() to redirect.' );
		} catch ( ReturnUrlRedirected $redirected ) {
			$this->assertSame( 'https://example.com/checkout', $redirected->url );
		}
	}

	/**
	 * GIVEN a request whose ppcp_return_nonce matches the secret bound to the token
	 * AND the WC order that the PayPal order's custom_id points to does not exist
	 * WHEN handle_request() processes the return
	 * THEN the requester sees the "Order not found" notice, naming the WC order id
	 * AND the logger receives a warning naming the WC order id
	 * AND capture(), replace_order() and process_payment() are never called, because
	 *     there is no WC order to act on
	 *
	 * @scenario An authorized requester still deserves an accurate diagnostic when the
	 *           WC order genuinely does not exist; only requesters without proof of
	 *           origin get the generic refusal.
	 * @covers \WooCommerce\PayPalCommerce\WcGateway\Endpoint\ReturnUrlEndpoint::handle_request
	 */
	public function test_authorized_return_still_reports_missing_wc_order(): void {
		// Arrange
		$_GET['token']             = 'TOKEN-AUTHORIZED-MISSING-WC-ORDER';
		$_GET['ppcp_return_nonce'] = 'VALID-NONCE';

		$order = $this->make_order( 'TOKEN-AUTHORIZED-MISSING-WC-ORDER', OrderStatus::APPROVED, '160' );
		$this->order_endpoint->shouldReceive( 'order' )->with( 'TOKEN-AUTHORIZED-MISSING-WC-ORDER' )->andReturn( $order );
		$this->order_endpoint->shouldReceive( 'capture' )->never();

		expect( 'wc_get_order' )->with( 160 )->andReturn( false );

		$this->return_url_secret->shouldReceive( 'verify' )
			->once()
			->with( 'TOKEN-AUTHORIZED-MISSING-WC-ORDER', 'VALID-NONCE' )
			->andReturn( true );

		$this->session_handler->shouldReceive( 'replace_order' )->never();

		$this->gateway->shouldReceive( 'process_payment' )->never();

		$this->logger->shouldReceive( 'warning' )
			->once()
			->with( Mockery::on( function ( string $message ): bool {
				return strpos( $message, '160' ) !== false;
			} ) );

		expect( 'wc_add_notice' )
			->once()
			->with( 'Order not found. Please try placing your order again.', 'error' );

		// When / Then
		try {
			$this->sut->handle_request();
			$this->fail( 'Expected handle_request() to redirect.' );
		} catch ( ReturnUrlRedirected $redirected ) {
			$this->assertSame( 'https://example.com/checkout', $redirected->url );
		}
	}

	/**
	 * GIVEN a token that has no bound secret on an installation that has never been
	 *       updated, so the option ppcp_return_url_binding_since was never written
	 *       and get_option() gives the 0 default
	 * WHEN handle_request() processes the return, with no nonce, no session and no login
	 * THEN the return is refused: capture(), replace_order() and process_payment()
	 *      are never called
	 *
	 * @scenario A fresh install has no order in transit to rescue, so the grace
	 *           branch has nothing to do there. If the option were stamped on a fresh
	 *           install, every token that carries no bound secret would be accepted
	 *           for the width of the window.
	 */
	public function test_refuses_unbound_token_when_binding_since_was_never_written(): void {
		// Arrange
		$_GET['token'] = 'TOKEN-FRESH-INSTALL';
		unset( $_GET['ppcp_return_nonce'] );

		$order = $this->make_order( 'TOKEN-FRESH-INSTALL', OrderStatus::APPROVED, '113' );
		$this->order_endpoint->shouldReceive( 'order' )->with( 'TOKEN-FRESH-INSTALL' )->andReturn( $order );
		$this->order_endpoint->shouldReceive( 'capture' )->never();

		$wc_order = $this->make_wc_order( 0 );
		expect( 'wc_get_order' )->with( 113 )->andReturn( $wc_order );

		$this->return_url_secret->shouldReceive( 'verify' )->with( 'TOKEN-FRESH-INSTALL', '' )->andReturn( false );
		$this->return_url_secret->shouldReceive( 'has_secret' )
			->once()
			->with( 'TOKEN-FRESH-INSTALL' )
			->andReturn( false );
		$this->return_url_secret->shouldReceive( 'consume' )->never();

		$this->session_handler->shouldReceive( 'order' )->andReturn( null );
		$this->session_handler->shouldReceive( 'replace_order' )->never();

		when( 'get_current_user_id' )->justReturn( 0 );

		// The option is absent, so get_option() gives back the default it was handed.
		expect( 'get_option' )
			->once()
			->with( 'ppcp_return_url_binding_since', Mockery::any() )
			->andReturnUsing( static function ( string $name, $default ) {
				return $default;
			} );

		$this->gateway->shouldReceive( 'process_payment' )->never();

		expect( 'wc_add_notice' )->once()->with( Mockery::type( 'string' ), 'error' );

		// When / Then
		try {
			$this->sut->handle_request();
			$this->fail( 'Expected handle_request() to redirect.' );
		} catch ( ReturnUrlRedirected $redirected ) {
			$this->assertSame( 'https://example.com/checkout', $redirected->url );
		}
	}

	/**
	 * GIVEN a token that has no bound secret, and the option
	 *       ppcp_return_url_binding_since places "now" exactly on the far edge of
	 *       the grace window
	 * WHEN handle_request() processes the return, with no nonce, no session and no login
	 * THEN the return is refused, because the window is an exclusive bound
	 *
	 * @scenario Pins the comparison as time() < $binding_since + BINDING_GRACE_PERIOD.
	 *           Without this the boundary could drift to <= and widen the window by a
	 *           request, and no other test would notice.
	 */
	public function test_refuses_unbound_token_exactly_at_the_grace_window_edge(): void {
		// Arrange
		$_GET['token'] = 'TOKEN-GRACE-EDGE';
		unset( $_GET['ppcp_return_nonce'] );

		$order = $this->make_order( 'TOKEN-GRACE-EDGE', OrderStatus::APPROVED, '114' );
		$this->order_endpoint->shouldReceive( 'order' )->with( 'TOKEN-GRACE-EDGE' )->andReturn( $order );
		$this->order_endpoint->shouldReceive( 'capture' )->never();

		$wc_order = $this->make_wc_order( 0 );
		expect( 'wc_get_order' )->with( 114 )->andReturn( $wc_order );

		$this->return_url_secret->shouldReceive( 'verify' )->with( 'TOKEN-GRACE-EDGE', '' )->andReturn( false );
		$this->return_url_secret->shouldReceive( 'has_secret' )
			->once()
			->with( 'TOKEN-GRACE-EDGE' )
			->andReturn( false );
		$this->return_url_secret->shouldReceive( 'consume' )->never();

		$this->session_handler->shouldReceive( 'order' )->andReturn( null );
		$this->session_handler->shouldReceive( 'replace_order' )->never();

		when( 'get_current_user_id' )->justReturn( 0 );
		expect( 'get_option' )
			->once()
			->with( 'ppcp_return_url_binding_since', Mockery::any() )
			->andReturn( time() - ( 3 * HOUR_IN_SECONDS ) );

		$this->gateway->shouldReceive( 'process_payment' )->never();

		expect( 'wc_add_notice' )->once()->with( Mockery::type( 'string' ), 'error' );

		// When / Then
		try {
			$this->sut->handle_request();
			$this->fail( 'Expected handle_request() to redirect.' );
		} catch ( ReturnUrlRedirected $redirected ) {
			$this->assertSame( 'https://example.com/checkout', $redirected->url );
		}
	}

	/**
	 * GIVEN the buyer returns from 3DS with a valid resume nonce
	 * AND the order's gateway is the PayPal gateway, an available gateway, or only a registered gateway
	 * WHEN the return URL endpoint handles the request
	 * THEN that gateway processes the payment for the order
	 * AND the buyer is redirected to the gateway's success URL
	 *
	 * @dataProvider gateway_location_provider
	 */
	public function test_resume_processes_payment_with_gateway_of_order(
		string $location
	): void {
		$this->arrange_resume_fixture();
		$gateway = $this->create_gateway_expecting_payment();

		if ( $location === 'injected' ) {
			$this->sut = $this->create_sut_with( $gateway );
		} elseif ( $location === 'available' ) {
			$this->available_gateways[ self::CARD_METHOD ]  = $gateway;
			$this->registered_gateways[ self::CARD_METHOD ] = $gateway;
		} else {
			$this->registered_gateways[ self::CARD_METHOD ] = $gateway;
		}

		$this->assertSame( self::SUCCESS_URL, $this->resume_redirect_target() );
	}

	public function gateway_location_provider(): array {
		return array(
			'gateway is the injected PayPal gateway'                => array( 'injected' ),
			'gateway is available in the current checkout'          => array( 'available' ),
			'gateway is registered but hidden in continuation mode' => array( 'registered' ),
		);
	}

	/**
	 * GIVEN the buyer returns from 3DS with a valid resume nonce
	 * AND the order's payment method matches no gateway
	 * WHEN the return URL endpoint handles the request
	 * THEN no gateway processes a payment
	 * AND the buyer is sent back to the checkout
	 */
	public function test_resume_processes_no_payment_when_order_gateway_is_unknown(): void {
		$this->arrange_resume_fixture();

		$other_gateway = Mockery::mock( WC_Payment_Gateway::class );
		$other_gateway->shouldNotReceive( 'process_payment' );
		$this->available_gateways['ppcp-other']  = $other_gateway;
		$this->registered_gateways['ppcp-other'] = $other_gateway;
		$this->paypal_gateway->shouldNotReceive( 'process_payment' );

		$this->assertSame( self::CHECKOUT_URL, $this->resume_redirect_target() );
	}

	/**
	 * GIVEN the buyer returns from 3DS with a valid resume nonce
	 * AND the order's payment method was changed from the card gateway to another gateway of this plugin
	 * WHEN the return URL endpoint handles the request
	 * THEN no gateway processes a payment
	 * AND the buyer is sent back to the checkout
	 */
	public function test_resume_processes_no_payment_when_order_left_the_card_gateway(): void {
		$this->arrange_resume_fixture();
		$this->payment_method = 'ppcp-gateway';

		$card_gateway = Mockery::mock( WC_Payment_Gateway::class );
		$card_gateway->shouldNotReceive( 'process_payment' );
		$this->available_gateways[ self::CARD_METHOD ]  = $card_gateway;
		$this->registered_gateways[ self::CARD_METHOD ] = $card_gateway;
		$this->paypal_gateway->shouldNotReceive( 'process_payment' );

		$this->assertSame( self::CHECKOUT_URL, $this->resume_redirect_target() );
	}

	/**
	 * GIVEN the buyer returns from 3DS with a valid resume nonce
	 * AND the order's payment method is not a gateway of this plugin, or is a
	 *     disabled gateway of this plugin
	 * WHEN the return URL endpoint handles the request
	 * THEN the gateway does not process a payment
	 * AND the buyer is sent back to the checkout
	 *
	 * @dataProvider refused_gateway_provider
	 */
	public function test_resume_refuses_gateway_that_must_not_finish_the_order(
		string $payment_method,
		bool $is_available,
		string $enabled
	): void {
		$this->arrange_resume_fixture();
		$this->payment_method = $payment_method;
		$gateway              = $this->create_refused_gateway( $payment_method, $enabled );

		$this->registered_gateways[ $payment_method ] = $gateway;
		if ( $is_available ) {
			$this->available_gateways[ $payment_method ] = $gateway;
		}

		$this->assertSame( self::CHECKOUT_URL, $this->resume_redirect_target() );
	}

	/**
	 * GIVEN the buyer returns from PayPal with a valid return nonce for an approved order
	 * AND the WC order's payment method is not a gateway of this plugin, or is a
	 *     disabled gateway of this plugin
	 * WHEN the return URL endpoint handles the request
	 * THEN the gateway does not process a payment
	 * AND the buyer is sent back to the checkout
	 *
	 * @dataProvider refused_gateway_provider
	 */
	public function test_return_refuses_gateway_that_must_not_finish_the_order(
		string $payment_method,
		bool $is_available,
		string $enabled
	): void {
		$_GET['token']             = 'TOKEN-REFUSED-GATEWAY';
		$_GET['ppcp_return_nonce'] = 'NONCE-VALID';

		$order = $this->make_order( 'TOKEN-REFUSED-GATEWAY', OrderStatus::APPROVED, '170' );
		$this->order_endpoint->shouldReceive( 'order' )->with( 'TOKEN-REFUSED-GATEWAY' )->andReturn( $order );
		$this->return_url_secret->shouldReceive( 'verify' )->with( 'TOKEN-REFUSED-GATEWAY', 'NONCE-VALID' )->andReturn( true );
		$this->session_handler->shouldReceive( 'replace_order' );

		when( 'wc_get_order' )->justReturn( $this->make_wc_order( 0, $payment_method ) );
		when( 'wc_add_notice' )->justReturn();

		$gateway = $this->create_refused_gateway( $payment_method, $enabled );

		$payment_gateways = Mockery::mock();
		$payment_gateways->allows( 'get_available_payment_gateways' )->andReturn(
			$is_available ? array( $payment_method => $gateway ) : array()
		);
		$payment_gateways->allows( 'payment_gateways' )->andReturn( array( $payment_method => $gateway ) );
		when( 'WC' )->justReturn( (object) array( 'payment_gateways' => $payment_gateways ) );

		try {
			$this->sut->handle_request();
			$this->fail( 'Expected handle_request() to redirect.' );
		} catch ( ReturnUrlRedirected $redirected ) {
			$this->assertSame( self::CHECKOUT_URL, $redirected->url );
		}
	}

	public function refused_gateway_provider(): array {
		return array(
			'cod gateway is available and registered'  => array( 'cod', true, 'yes' ),
			'plugin gateway is registered but disabled' => array( 'ppcp-other', false, 'no' ),
		);
	}

	private function create_refused_gateway( string $payment_method, string $enabled ): WC_Payment_Gateway {
		$gateway          = Mockery::mock( WC_Payment_Gateway::class );
		$gateway->id      = $payment_method;
		$gateway->enabled = $enabled;
		$gateway->shouldNotReceive( 'process_payment' );

		return $gateway;
	}

	private function create_gateway_expecting_payment(): PayPalGateway {
		$gateway          = Mockery::mock( PayPalGateway::class );
		$gateway->id      = self::CARD_METHOD;
		$gateway->enabled = 'yes';
		$gateway->expects( 'process_payment' )
			->with( self::WC_ORDER_ID )
			->andReturn(
				array(
					'result'   => 'success',
					'redirect' => self::SUCCESS_URL,
				)
			);

		return $gateway;
	}

	private function create_sut_with( PayPalGateway $gateway ): ReturnUrlEndpoint {
		return new ReturnUrlEndpoint(
			$gateway,
			Mockery::mock( OrderEndpoint::class ),
			Mockery::mock( SessionHandler::class ),
			Mockery::mock( LoggerInterface::class )->shouldIgnoreMissing(),
			Mockery::mock( OrderProcessor::class ),
			$this->completed_return_session
		);
	}

	private function resume_redirect_target(): string {
		try {
			$this->sut->handle_request();
		} catch ( RuntimeException $redirect ) {
			return $redirect->getMessage();
		}

		return '';
	}
}
