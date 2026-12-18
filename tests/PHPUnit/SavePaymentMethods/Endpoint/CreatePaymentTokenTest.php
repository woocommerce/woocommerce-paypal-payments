<?php

declare( strict_types=1 );

namespace WooCommerce\PayPalCommerce\SavePaymentMethods\Endpoint;

use Exception;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Psr\Log\LoggerInterface;
use WooCommerce\PayPalCommerce\SavePaymentMethods\Service\SetupTokenBinding;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\PaymentMethodTokensEndpoint;
use WooCommerce\PayPalCommerce\ApiClient\Exception\PayPalApiException;
use WooCommerce\PayPalCommerce\OrderEndpoints\Endpoint\RequestData;
use WooCommerce\PayPalCommerce\Button\Exception\NonceValidationException;
use WooCommerce\PayPalCommerce\Session\SessionHandler;
use WooCommerce\PayPalCommerce\TestCase;
use WooCommerce\PayPalCommerce\WcPaymentTokens\VaultCustomerOwnership;
use WooCommerce\PayPalCommerce\WcPaymentTokens\WooCommercePaymentTokens;
use WooCommerce\PayPalCommerce\WcSubscriptions\Helper\FreeTrialSubscriptionHelper;
use function Brain\Monkey\Functions\expect;
use function Brain\Monkey\Functions\when;

class CreatePaymentTokenTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/** @var RequestData&\Mockery\MockInterface */
	private $request_data;

	/** @var PaymentMethodTokensEndpoint&\Mockery\MockInterface */
	private $tokens_endpoint;

	/** @var WooCommercePaymentTokens&\Mockery\MockInterface */
	private $wc_payment_tokens;

	/** @var FreeTrialSubscriptionHelper&\Mockery\MockInterface */
	private $free_trial_helper;

	/** @var SetupTokenBinding&\Mockery\MockInterface */
	private $setup_token_binding;

	/** @var LoggerInterface&\Mockery\MockInterface */
	private $logger;

	/** @var SessionHandler&\Mockery\MockInterface */
	private $session_handler;

	/** @var CreatePaymentToken */
	private $sut;

	/**
	 * Real captured exchange (VISA card vault token response from PayPal sandbox).
	 */
	private function card_result_fixture(): \stdClass {
		return json_decode( '{"id":"72k37380cm2997353","customer":{"id":"LYraJLIEfz"},"payment_source":{"card":{"name":"Frictionless","last_digits":"9038","brand":"VISA","expiry":"2029-01","verification_status":"VERIFIED","verification":{"network_transaction_id":"841006768893514","three_d_secure":{"eci_flag":"FULLY_AUTHENTICATED_TRANSACTION","cavv":"AAABAWFlmQAAAABjRWWZEEFgFz+=","enrolled":"Y","pares_status":"Y","three_ds_version":"2.2.0"}},"authentication_result":{"three_d_secure":{"authentication_status":"Y","enrollment_status":"Y","authentication_id":"22674300069036246"}}}},"links":[{"href":"https://api.sandbox.paypal.com/v3/vault/payment-tokens/72k37380cm2997353","rel":"self","method":"GET"}]}' );
	}

	/**
	 * A minimal PayPal result that carries a paypal payment_source.
	 */
	private function paypal_result_fixture( string $email = 'buyer@paypal.com' ): \stdClass {
		return (object) array(
			'id'             => 'paypal-token-id-999',
			'customer'       => (object) array( 'id' => 'CustPayPal01' ),
			'payment_source' => (object) array(
				'paypal' => (object) array( 'email_address' => $email ),
			),
		);
	}

	public function setUp(): void {
		parent::setUp();

		$this->request_data      = Mockery::mock( RequestData::class );
		$this->tokens_endpoint   = Mockery::mock( PaymentMethodTokensEndpoint::class );
		$this->wc_payment_tokens = Mockery::mock( WooCommercePaymentTokens::class );
		$this->free_trial_helper = Mockery::mock( FreeTrialSubscriptionHelper::class );
		$this->free_trial_helper->shouldReceive( 'is_free_trial_cart' )->andReturn( false )->byDefault();

		$this->setup_token_binding = Mockery::mock( SetupTokenBinding::class );
		$this->setup_token_binding->shouldReceive( 'consume' )->andReturn( true )->byDefault();

		$this->logger = Mockery::mock( LoggerInterface::class )->shouldIgnoreMissing();

		$this->session_handler = Mockery::mock( SessionHandler::class );
		$this->session_handler->shouldReceive( 'mark_free_trial_vaulted_with_paypal' )->byDefault();

		$this->sut = $this->create_sut( $this->free_trial_helper );

		// Common WP stubs. A first-time customer has no stored PayPal customer id.
		when( 'get_current_user_id' )->justReturn( 42 );
		when( 'get_user_meta' )->justReturn( '' );
		when( 'get_users' )->justReturn( array() );
		when( 'is_user_logged_in' )->justReturn( true );
	}

	private function create_sut( FreeTrialSubscriptionHelper $free_trial_helper ): CreatePaymentToken {
		return new CreatePaymentToken(
			$this->request_data,
			$this->tokens_endpoint,
			$this->wc_payment_tokens,
			$free_trial_helper,
			$this->setup_token_binding,
			new VaultCustomerOwnership( $this->logger ),
			$this->session_handler,
			$this->logger
		);
	}

	// -------------------------------------------------------------------------
	// Tests
	// -------------------------------------------------------------------------

	/**
	 * GIVEN a logged-in user whose cart is (or is not) a free trial
	 * WHEN handle_request() saves the given payment source, with or without the free-trial continuation flag
	 * THEN the session is marked as having a vaulted free trial only for a PayPal account on a free-trial cart
	 *      when the request asks for the free-trial continuation
	 *
	 * @dataProvider free_trial_vaulting_provider
	 */
	public function test_free_trial_vaulting_is_marked_only_for_paypal_account_on_free_trial_cart( bool $free_trial_cart, string $source, bool $continuation, bool $expect_marked ): void {
		$store = array();
		$this->use_stateful_wc_session( $store );
		$this->session_handler = new SessionHandler();

		$free_trial_helper = Mockery::mock( FreeTrialSubscriptionHelper::class );
		$free_trial_helper->shouldReceive( 'is_free_trial_cart' )->andReturn( $free_trial_cart );
		$this->sut = $this->create_sut( $free_trial_helper );

		$request = array( 'vault_setup_token' => 'setup-tok-030' );
		if ( $continuation ) {
			$request['free_trial_continuation'] = '1';
		}
		$this->request_data->shouldReceive( 'read_request' )->andReturn( $request );

		if ( $source === 'paypal' ) {
			$this->tokens_endpoint->shouldReceive( 'create_payment_token' )->andReturn( $this->paypal_result_fixture() );
			$this->wc_payment_tokens->shouldReceive( 'create_payment_token_paypal' )->andReturn( 7001 );
		} else {
			$this->tokens_endpoint->shouldReceive( 'create_payment_token' )->andReturn( $this->card_result_fixture() );
			$this->wc_payment_tokens->shouldReceive( 'create_payment_token_card' )->andReturn( 7002 );
		}

		when( 'update_user_meta' )->justReturn( true );
		when( 'wp_send_json_success' )->justReturn( null );

		$this->sut->handle_request();

		$this->assertSame( $expect_marked, $this->session_handler->is_free_trial_vaulted() );
	}

	public function free_trial_vaulting_provider(): array {
		return array(
			'paypal account on a free-trial cart with continuation' => array( true, 'paypal', true, true ),
			'paypal account on a free-trial cart without continuation' => array( true, 'paypal', false, false ),
			'paypal account on a regular cart with continuation' => array( false, 'paypal', true, false ),
			'card on a free-trial cart with continuation' => array( true, 'card', true, false ),
		);
	}

	/**
	 * Replaces WC()->session with one that keeps what is set, so a real SessionHandler can be used.
	 *
	 * @param array<string, mixed> $store Receives the session values.
	 */
	private function use_stateful_wc_session( array &$store ): void {
		$session = Mockery::mock();
		$session->shouldReceive( 'get' )->andReturnUsing(
			static function ( string $key ) use ( &$store ) {
				return $store[ $key ] ?? null;
			}
		);
		$session->shouldReceive( 'set' )->andReturnUsing(
			static function ( string $key, $value ) use ( &$store ): void {
				$store[ $key ] = $value;
			}
		);
		when( 'WC' )->justReturn( (object) array( 'session' => $session ) );
	}

	/**
	 * GIVEN a logged-in user and create_payment_token() returns a card vault result
	 * WHEN handle_request() is called with a vault_setup_token
	 * THEN create_payment_token_card() is called with the current user id and result
	 * AND update_user_meta() persists the PayPal customer id from the result
	 * AND wp_send_json_success() receives the WC token id returned by create_payment_token_card()
	 */
	public function test_card_success_calls_create_card_token_and_sends_wc_token_id(): void {
		$this->request_data
			->shouldReceive( 'read_request' )
			->once()
			->with( CreatePaymentToken::ENDPOINT )
			->andReturn( array( 'vault_setup_token' => 'setup-tok-001' ) );

		$fixture = $this->card_result_fixture();

		$this->tokens_endpoint
			->shouldReceive( 'create_payment_token' )
			->once()
			->andReturn( $fixture );

		$this->wc_payment_tokens
			->shouldReceive( 'create_payment_token_card' )
			->once()
			->with( 42, $fixture )
			->andReturn( 4242 );

		$this->wc_payment_tokens->shouldNotReceive( 'create_payment_token_paypal' );

		// Capture the value sent to wp_send_json_success.
		$sent_value = null;
		expect( 'wp_send_json_success' )
			->once()
			->andReturnUsing( function ( $value ) use ( &$sent_value ): void {
				$sent_value = $value;
			} );

		// update_user_meta must be called with the customer id from the result.
		expect( 'update_user_meta' )
			->once()
			->with( 42, '_ppcp_target_customer_id', 'LYraJLIEfz' );

		$this->sut->handle_request();

		$this->assertSame( 4242, $sent_value, 'wp_send_json_success should receive the WC token id from create_payment_token_card()' );
	}

	/**
	 * Builds a WC() session stub that records set() calls under a given key.
	 *
	 * @return \Mockery\MockInterface
	 */
	private function wc_session_spy() {
		$session = Mockery::mock();
		when( 'WC' )->justReturn( (object) array( 'session' => $session ) );

		return $session;
	}

	/**
	 * GIVEN a FreeTrialSubscriptionHelper reporting the cart as a free trial
	 * WHEN handle_request() saves a card token, regardless of what the request body claims
	 * THEN the ppcp_card_payment_token_for_free_trial session value is set to the new WC token id -
	 *      the server holds the real cart state, so a coupon applied after the page rendered
	 *      cannot leave a stale request claim in charge of this decision
	 * AND the posted is_free_trial_cart flag is ignored entirely
	 *
	 * @dataProvider request_body_free_trial_claim_provider
	 */
	public function test_card_success_sets_free_trial_session_value_ignoring_posted_flag( array $request_data ): void {
		$free_trial_helper = Mockery::mock( FreeTrialSubscriptionHelper::class );
		$free_trial_helper->shouldReceive( 'is_free_trial_cart' )->andReturn( true );

		$this->sut = $this->create_sut( $free_trial_helper );

		$this->request_data
			->shouldReceive( 'read_request' )
			->once()
			->andReturn( array_merge( array( 'vault_setup_token' => 'setup-tok-010' ), $request_data ) );

		$fixture = $this->card_result_fixture();
		$this->tokens_endpoint->shouldReceive( 'create_payment_token' )->once()->andReturn( $fixture );
		$this->wc_payment_tokens->shouldReceive( 'create_payment_token_card' )->once()->andReturn( 5151 );

		$session = $this->wc_session_spy();
		$session->shouldReceive( 'set' )
			->once()
			->with( 'ppcp_card_payment_token_for_free_trial', 5151 );

		expect( 'wp_send_json_success' )->once();
		expect( 'update_user_meta' )->once();

		$this->sut->handle_request();
	}

	public function request_body_free_trial_claim_provider(): array {
		return array(
			'request body claims not a free trial' => array( array( 'is_free_trial_cart' => '0' ) ),
			'request body omits the field entirely' => array( array() ),
		);
	}

	/**
	 * GIVEN a FreeTrialSubscriptionHelper reporting the cart as not a free trial
	 * WHEN handle_request() saves a card token, even though the request body claims '1'
	 * THEN the ppcp_card_payment_token_for_free_trial session value is never set - a stale
	 *      client-side claim cannot override the server's own read of the cart
	 */
	public function test_card_success_does_not_set_free_trial_session_value_ignoring_posted_flag(): void {
		$free_trial_helper = Mockery::mock( FreeTrialSubscriptionHelper::class );
		$free_trial_helper->shouldReceive( 'is_free_trial_cart' )->andReturn( false );

		$this->sut = $this->create_sut( $free_trial_helper );

		$this->request_data
			->shouldReceive( 'read_request' )
			->once()
			->andReturn(
				array(
					'vault_setup_token'  => 'setup-tok-011',
					'is_free_trial_cart' => '1',
				)
			);

		$fixture = $this->card_result_fixture();
		$this->tokens_endpoint->shouldReceive( 'create_payment_token' )->once()->andReturn( $fixture );
		$this->wc_payment_tokens->shouldReceive( 'create_payment_token_card' )->once()->andReturn( 6161 );

		$session = $this->wc_session_spy();
		$session->shouldNotReceive( 'set' );

		expect( 'wp_send_json_success' )->once();
		expect( 'update_user_meta' )->once();

		$this->sut->handle_request();
	}

	/**
	 * GIVEN a logged-in user and create_payment_token() returns a PayPal vault result
	 * WHEN handle_request() is called
	 * THEN create_payment_token_paypal() is called with user id, result id, and email
	 * AND create_payment_token_card() is NOT called
	 * AND wp_send_json_success() receives the WC token id returned by create_payment_token_paypal()
	 */
	public function test_paypal_success_calls_create_paypal_token_not_card(): void {
		$this->request_data
			->shouldReceive( 'read_request' )
			->once()
			->andReturn( array( 'vault_setup_token' => 'setup-tok-002' ) );

		$fixture = $this->paypal_result_fixture( 'buyer@paypal.com' );

		$this->tokens_endpoint
			->shouldReceive( 'create_payment_token' )
			->once()
			->andReturn( $fixture );

		$this->wc_payment_tokens
			->shouldReceive( 'create_payment_token_paypal' )
			->once()
			->with( 42, 'paypal-token-id-999', 'buyer@paypal.com' )
			->andReturn( 7777 );

		$this->wc_payment_tokens->shouldNotReceive( 'create_payment_token_card' );

		$sent_value = null;
		expect( 'wp_send_json_success' )
			->once()
			->andReturnUsing( function ( $value ) use ( &$sent_value ): void {
				$sent_value = $value;
			} );

		expect( 'update_user_meta' )
			->once()
			->with( 42, '_ppcp_target_customer_id', 'CustPayPal01' );

		$this->sut->handle_request();

		$this->assertSame( 7777, $sent_value );
	}

	/**
	 * GIVEN read_request() throws a NonceValidationException
	 * WHEN handle_request() is called
	 * THEN wp_send_json_error() is called with a message array and HTTP 400
	 * AND no token is persisted
	 */
	public function test_nonce_failure_returns_400_and_no_token_persisted(): void {
		$this->request_data
			->shouldReceive( 'read_request' )
			->once()
			->andThrow( new NonceValidationException( 'Invalid nonce.' ) );

		$this->tokens_endpoint->shouldNotReceive( 'create_payment_token' );
		$this->wc_payment_tokens->shouldNotReceive( 'create_payment_token_card' );
		$this->wc_payment_tokens->shouldNotReceive( 'create_payment_token_paypal' );

		$error_data   = null;
		$error_status = null;
		expect( 'wp_send_json_error' )
			->once()
			->andReturnUsing( function ( $data, $status ) use ( &$error_data, &$error_status ): void {
				$error_data   = $data;
				$error_status = $status;
			} );

		$this->sut->handle_request();

		$this->assertIsArray( $error_data );
		$this->assertArrayHasKey( 'message', $error_data );
		$this->assertSame( 400, $error_status );
	}

	/**
	 * GIVEN create_payment_token() throws a PayPalApiException
	 * WHEN handle_request() is called
	 * THEN wp_send_json_error() is called with no arguments
	 * AND no WC token is persisted
	 */
	public function test_api_exception_calls_wp_send_json_error_with_no_args(): void {
		$this->request_data
			->shouldReceive( 'read_request' )
			->once()
			->andReturn( array( 'vault_setup_token' => 'setup-tok-003' ) );

		$this->tokens_endpoint
			->shouldReceive( 'create_payment_token' )
			->once()
			->andThrow( new PayPalApiException() );

		$this->wc_payment_tokens->shouldNotReceive( 'create_payment_token_card' );
		$this->wc_payment_tokens->shouldNotReceive( 'create_payment_token_paypal' );

		expect( 'wp_send_json_error' )->once()->withNoArgs();

		$this->sut->handle_request();
	}

	/**
	 * GIVEN the setup token was not created by the current customer and session
	 * WHEN handle_request() is called with that token
	 * THEN the request is rejected with HTTP 403
	 * AND PayPal is never asked to exchange the token
	 * AND no customer id is stored and no WC token is created
	 */
	public function test_token_not_created_by_current_customer_is_rejected_without_exchange(): void {
		$this->request_data
			->shouldReceive( 'read_request' )
			->once()
			->andReturn( array( 'vault_setup_token' => 'foreign-token' ) );

		$this->setup_token_binding
			->shouldReceive( 'consume' )
			->with( 'foreign-token' )
			->andReturn( false );

		$this->tokens_endpoint->shouldNotReceive( 'create_payment_token' );
		$this->wc_payment_tokens->shouldNotReceive( 'create_payment_token_card' );
		$this->wc_payment_tokens->shouldNotReceive( 'create_payment_token_paypal' );

		expect( 'update_user_meta' )->never();
		expect( 'wp_send_json_success' )->never();
		expect( 'wp_send_json_error' )
			->once()
			->with( null, 403 )
			->andReturnUsing( $this->abort_request() );

		$this->expectExceptionMessage( 'wp_send_json_error' );

		$this->sut->handle_request();
	}

	/**
	 * Makes wp_send_json_error() end the request the way it does in production.
	 */
	private function abort_request(): callable {
		return static function (): void {
			throw new \Error( 'wp_send_json_error' );
		};
	}

	/**
	 * GIVEN the user already has a stored PayPal customer id
	 * AND PayPal returns a token belonging to a different PayPal customer
	 * WHEN handle_request() is called
	 * THEN the request is rejected with HTTP 403
	 * AND the stored customer id is not overwritten
	 * AND no WC token is created
	 *
	 * @dataProvider payment_result_provider
	 */
	public function test_token_belonging_to_a_different_paypal_customer_is_rejected( string $result_type ): void {
		$this->request_data
			->shouldReceive( 'read_request' )
			->once()
			->andReturn( array( 'vault_setup_token' => 'setup-tok-020' ) );

		when( 'get_user_meta' )->justReturn( 'cust-existing' );

		$result = $result_type === 'card' ? $this->card_result_fixture() : $this->paypal_result_fixture();
		$this->tokens_endpoint->shouldReceive( 'create_payment_token' )->once()->andReturn( $result );

		$this->wc_payment_tokens->shouldNotReceive( 'create_payment_token_card' );
		$this->wc_payment_tokens->shouldNotReceive( 'create_payment_token_paypal' );

		expect( 'update_user_meta' )->never();
		expect( 'wp_send_json_success' )->never();
		expect( 'wp_send_json_error' )
			->once()
			->with( null, 403 )
			->andReturnUsing( $this->abort_request() );

		$this->expectExceptionMessage( 'wp_send_json_error' );

		$this->sut->handle_request();
	}

	public function payment_result_provider(): array {
		return array(
			'card token'   => array( 'card' ),
			'paypal token' => array( 'paypal' ),
		);
	}

	/**
	 * GIVEN the user has no stored PayPal customer id
	 * AND PayPal returns a token for a PayPal customer that another user already holds
	 * WHEN handle_request() is called
	 * THEN the request is rejected with HTTP 403
	 * AND no customer id is stored and no WC token is created
	 *
	 * @dataProvider payment_result_provider
	 */
	public function test_token_for_a_paypal_customer_held_by_another_user_is_rejected( string $result_type ): void {
		$this->request_data
			->shouldReceive( 'read_request' )
			->once()
			->andReturn( array( 'vault_setup_token' => 'setup-tok-022' ) );

		when( 'get_users' )->justReturn( array( 8 ) );

		$result = $result_type === 'card' ? $this->card_result_fixture() : $this->paypal_result_fixture();
		$this->tokens_endpoint->shouldReceive( 'create_payment_token' )->once()->andReturn( $result );

		$this->wc_payment_tokens->shouldNotReceive( 'create_payment_token_card' );
		$this->wc_payment_tokens->shouldNotReceive( 'create_payment_token_paypal' );

		expect( 'update_user_meta' )->never();
		expect( 'wp_send_json_success' )->never();
		expect( 'wp_send_json_error' )
			->once()
			->with( null, 403 )
			->andReturnUsing( $this->abort_request() );

		$this->expectExceptionMessage( 'wp_send_json_error' );

		$this->sut->handle_request();
	}

	/**
	 * GIVEN the user already has a stored PayPal customer id
	 * AND PayPal returns a token for that same PayPal customer
	 * WHEN handle_request() is called
	 * THEN the WC token is created and its id is sent back as success
	 * AND the stored PayPal customer id is left as is
	 */
	public function test_token_for_the_stored_paypal_customer_is_accepted(): void {
		$this->request_data
			->shouldReceive( 'read_request' )
			->once()
			->andReturn( array( 'vault_setup_token' => 'setup-tok-021' ) );

		when( 'get_user_meta' )->justReturn( 'LYraJLIEfz' );

		$fixture = $this->card_result_fixture();
		$this->tokens_endpoint->shouldReceive( 'create_payment_token' )->once()->andReturn( $fixture );
		$this->wc_payment_tokens
			->shouldReceive( 'create_payment_token_card' )
			->once()
			->with( 42, $fixture )
			->andReturn( 4343 );

		expect( 'update_user_meta' )->never();
		expect( 'wp_send_json_error' )->never();

		$sent_value = null;
		expect( 'wp_send_json_success' )
			->once()
			->andReturnUsing( function ( $value ) use ( &$sent_value ): void {
				$sent_value = $value;
			} );

		$this->sut->handle_request();

		$this->assertSame( 4343, $sent_value );
	}
}
