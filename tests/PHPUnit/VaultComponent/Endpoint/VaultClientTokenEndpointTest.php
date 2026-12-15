<?php
declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\VaultComponent\Endpoint;

use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Psr\Log\LoggerInterface;
use WooCommerce\PayPalCommerce\ApiClient\Exception\PayPalApiException;
use WooCommerce\PayPalCommerce\ApiClient\Exception\RuntimeException;
use WooCommerce\PayPalCommerce\Button\Exception\NonceValidationException;
use WooCommerce\PayPalCommerce\OrderEndpoints\Endpoint\RequestData;
use WooCommerce\PayPalCommerce\TestCase;
use WooCommerce\PayPalCommerce\VaultComponent\Authentication\VaultClientToken;
use WooCommerce\PayPalCommerce\VaultComponent\VaultComponentData;
use WooCommerce\PayPalCommerce\WcPaymentTokens\PaymentTokenPayPal;
use function Brain\Monkey\Functions\expect;
use function Brain\Monkey\Functions\when;

class VaultClientTokenEndpointTest extends TestCase {
	use MockeryPHPUnitIntegration;

	private $request_data;
	private $vault_data;
	private $client_token;
	private $logger;
	private VaultClientTokenEndpoint $endpoint;

	public function setUp(): void {
		parent::setUp();

		when( 'nocache_headers' )->justReturn( null );

		$this->request_data = Mockery::mock( RequestData::class );
		$this->vault_data   = Mockery::mock( VaultComponentData::class );
		$this->client_token = Mockery::mock( VaultClientToken::class );
		$this->logger       = Mockery::mock( LoggerInterface::class )->shouldIgnoreMissing();

		$this->endpoint = new VaultClientTokenEndpoint(
			$this->request_data,
			$this->vault_data,
			$this->client_token,
			$this->logger
		);
	}

	private function saved_token( string $vault_id ): PaymentTokenPayPal {
		$token = Mockery::mock( PaymentTokenPayPal::class );
		$token->shouldReceive( 'get_token' )->andReturn( $vault_id );

		return $token;
	}

	/**
	 * GIVEN a request whose nonce is invalid
	 * WHEN the request is handled
	 * THEN it is answered with 403
	 * AND no saved token is looked up and no client token is requested
	 */
	public function test_invalid_nonce_answers_403_without_requesting_a_token(): void {
		$this->request_data->shouldReceive( 'read_request' )
			->with( VaultClientTokenEndpoint::nonce() )
			->andThrow( new NonceValidationException( 'Invalid nonce.' ) );

		$this->vault_data->shouldNotReceive( 'primary_paypal_token' );
		$this->client_token->shouldNotReceive( 'client_token_data' );

		expect( 'wp_send_json_error' )
			->once()
			->with( array( 'message' => 'Invalid request.' ), 403 );
		expect( 'wp_send_json_success' )->never();

		$this->endpoint->handle_request();
	}

	/**
	 * GIVEN a buyer without a saved PayPal payment method, such as a guest
	 * WHEN the client token is requested
	 * THEN it is answered with 404
	 * AND no client token is requested from PayPal
	 */
	public function test_buyer_without_saved_paypal_token_answers_404(): void {
		$this->request_data->shouldReceive( 'read_request' );
		$this->vault_data->shouldReceive( 'primary_paypal_token' )->andReturn( null );

		$this->client_token->shouldNotReceive( 'client_token_data' );

		expect( 'wp_send_json_error' )
			->once()
			->with( array( 'message' => 'No saved PayPal payment method.' ), 404 );
		expect( 'wp_send_json_success' )->never();

		$this->endpoint->handle_request();
	}

	/**
	 * GIVEN a buyer with a saved PayPal payment method
	 * WHEN the client token is requested
	 * THEN the token is minted for the vault id stored server-side
	 * AND the shopper is answered with it, the seconds until the browser refreshes it
	 * AND the seconds until the browser retries after a failed refresh
	 */
	public function test_valid_request_answers_with_a_client_token_for_the_saved_vault_id(): void {
		$this->request_data->shouldReceive( 'read_request' )->with( VaultClientTokenEndpoint::nonce() );
		$this->vault_data->shouldReceive( 'primary_paypal_token' )->andReturn( $this->saved_token( 'vault-id-1' ) );

		$this->client_token->shouldReceive( 'client_token_data' )
			->with( 'vault-id-1' )
			->andReturn(
				array(
					'token'      => 'a-vault-client-token',
					'expires_in' => 3600,
				)
			);

		expect( 'wp_send_json_success' )
			->once()
			->with(
				array(
					'client_token' => 'a-vault-client-token',
					'refresh_in'   => 3480,
					'retry_in'     => 10,
				)
			);
		expect( 'wp_send_json_error' )->never();

		$this->endpoint->handle_request();
	}

	/**
	 * GIVEN a buyer with a saved PayPal payment method and a token with a given lifetime
	 * WHEN the client token is requested
	 * THEN the browser refreshes the token 120 seconds before it expires
	 * AND never sooner than 10 seconds from now
	 *
	 * @dataProvider token_lifetime_provider
	 */
	public function test_refresh_happens_shortly_before_the_token_expires( int $expires_in, int $expected_refresh_in ): void {
		$this->request_data->shouldReceive( 'read_request' );
		$this->vault_data->shouldReceive( 'primary_paypal_token' )->andReturn( $this->saved_token( 'vault-id-1' ) );
		$this->client_token->shouldReceive( 'client_token_data' )
			->andReturn(
				array(
					'token'      => 'a-vault-client-token',
					'expires_in' => $expires_in,
				)
			);

		expect( 'wp_send_json_success' )
			->once()
			->with(
				array(
					'client_token' => 'a-vault-client-token',
					'refresh_in'   => $expected_refresh_in,
					'retry_in'     => 10,
				)
			);

		$this->endpoint->handle_request();
	}

	public function token_lifetime_provider(): array {
		return array(
			'lifetime minus 120 seconds'         => array( 3600, 3480 ),
			'lifetime just above the minimum'    => array( 131, 11 ),
			'lifetime giving exactly 10 seconds' => array( 130, 10 ),
			'lifetime below 120 seconds'         => array( 30, 10 ),
			'an already expired lifetime'        => array( 0, 10 ),
		);
	}

	/**
	 * GIVEN a buyer with a saved PayPal payment method
	 * WHEN generating the client token fails
	 * THEN the shopper is answered with a generic 500 error, never the exception detail
	 * AND the failure is written to the error log
	 *
	 * @dataProvider token_generation_failure_provider
	 */
	public function test_token_generation_failure_answers_500_and_logs_the_error( string $exception_class, string $detail ): void {
		$this->request_data->shouldReceive( 'read_request' );
		$this->vault_data->shouldReceive( 'primary_paypal_token' )->andReturn( $this->saved_token( 'vault-id-1' ) );
		$this->client_token->shouldReceive( 'client_token_data' )->andThrow( $this->build_failure( $exception_class, $detail ) );

		$this->logger->shouldReceive( 'error' )
			->once()
			->with(
				Mockery::on(
					static function ( $message ) use ( $detail ): bool {
						return is_string( $message ) && false !== strpos( $message, $detail );
					}
				)
			);

		expect( 'wp_send_json_error' )
			->once()
			->with( array( 'message' => 'Failed to generate client token.' ), 500 );
		expect( 'wp_send_json_success' )->never();

		$this->endpoint->handle_request();
	}

	public function token_generation_failure_provider(): array {
		return array(
			'a PayPal API error is hidden from the shopper' => array( PayPalApiException::class, 'Insufficient scope for client token.' ),
			'a runtime error is hidden from the shopper'    => array( RuntimeException::class, 'Connection to PayPal timed out.' ),
		);
	}

	/**
	 * Built here rather than in the provider: PayPalApiException's constructor
	 * calls the WordPress __() stub, which exists only after setUp().
	 */
	private function build_failure( string $exception_class, string $detail ): \Throwable {
		if ( PayPalApiException::class === $exception_class ) {
			$response          = new \stdClass();
			$response->message = $detail;

			return new PayPalApiException( $response, 400 );
		}

		return new RuntimeException( $detail );
	}
}
