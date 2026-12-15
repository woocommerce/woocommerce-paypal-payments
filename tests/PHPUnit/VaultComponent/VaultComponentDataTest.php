<?php
declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\VaultComponent;

use Mockery;
use Psr\Log\LoggerInterface;
use WooCommerce\PayPalCommerce\TestCase;
use WooCommerce\PayPalCommerce\VaultComponent\Authentication\VaultClientToken;
use WooCommerce\PayPalCommerce\VaultComponent\Endpoint\CreateVaultOrderEndpoint;
use WooCommerce\PayPalCommerce\VaultComponent\Endpoint\VaultClientTokenEndpoint;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\PayPalGateway;
use WooCommerce\PayPalCommerce\WcPaymentTokens\PaymentTokenPayPal;
use WooCommerce\PayPalCommerce\WcPaymentTokens\PaymentTokenVenmo;
use function Brain\Monkey\Functions\when;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class VaultComponentDataTest extends TestCase {

	private VaultComponentData $sut;

	public function setUp(): void {
		parent::setUp();

		$this->sut = new VaultComponentData(
			Mockery::mock( VaultClientToken::class ),
			Mockery::mock( LoggerInterface::class )->shouldIgnoreMissing()
		);
	}

	private function logged_in_buyer_with_tokens( array $tokens ): void {
		when( 'is_user_logged_in' )->justReturn( true );
		when( 'get_current_user_id' )->justReturn( 7 );

		Mockery::mock( 'alias:WC_Payment_Tokens' )
			->shouldReceive( 'get_customer_tokens' )
			->with( 7, PayPalGateway::ID )
			->andReturn( $tokens );
	}

	private function paypal_token( int $id, string $vault_id = 'vault-id' ): PaymentTokenPayPal {
		$token = Mockery::mock( PaymentTokenPayPal::class );
		$token->shouldReceive( 'get_id' )->andReturn( $id );
		$token->shouldReceive( 'get_token' )->andReturn( $vault_id );

		return $token;
	}

	private function stub_endpoint_helpers(): void {
		when( 'wp_create_nonce' )->alias(
			static function ( string $action ): string {
				return 'nonce-for-' . $action;
			}
		);
	}

	/**
	 * GIVEN a guest
	 * WHEN the saved PayPal token is looked up
	 * THEN there is none
	 * AND no saved-payment-methods data is produced
	 */
	public function test_guest_has_no_saved_token_and_no_data(): void {
		when( 'is_user_logged_in' )->justReturn( false );

		$this->assertNull( $this->sut->primary_paypal_token() );
		$this->assertSame( array(), $this->sut->sdk_v6_data() );
	}

	/**
	 * GIVEN a logged-in buyer with no saved PayPal token
	 * WHEN the saved-payment-methods data is requested
	 * THEN it is empty
	 */
	public function test_buyer_without_paypal_token_has_no_data(): void {
		$this->logged_in_buyer_with_tokens( array() );

		$this->assertNull( $this->sut->primary_paypal_token() );
		$this->assertSame( array(), $this->sut->sdk_v6_data() );
	}

	/**
	 * GIVEN a logged-in buyer whose saved tokens start with a Venmo token and hold two PayPal tokens
	 * WHEN the saved PayPal token is looked up
	 * THEN the first PayPal token is used, skipping the Venmo one
	 */
	public function test_first_paypal_token_is_used_and_other_token_types_are_skipped(): void {
		$first_paypal  = $this->paypal_token( 11 );
		$second_paypal = $this->paypal_token( 12 );
		$this->logged_in_buyer_with_tokens( array( Mockery::mock( PaymentTokenVenmo::class ), $first_paypal, $second_paypal ) );

		$this->assertSame( $first_paypal, $this->sut->primary_paypal_token() );
	}

	/**
	 * GIVEN a logged-in buyer with a saved PayPal token
	 * WHEN the saved-payment-methods data is requested
	 * THEN it carries the WooCommerce token id
	 * AND the client-token and create-order endpoints, each with its own nonce
	 * AND neither the vault id nor a client token, which stay on the server
	 */
	public function test_data_carries_token_id_and_endpoints_but_no_vault_id(): void {
		$this->logged_in_buyer_with_tokens( array( $this->paypal_token( 42, 'secret-vault-id' ) ) );
		$this->stub_endpoint_helpers();

		$data = $this->sut->sdk_v6_data();

		$this->assertSame(
			array(
				'wc_token_id' => '42',
				'ajax'        => array(
					'client_token' => array(
						'endpoint' => VaultClientTokenEndpoint::ENDPOINT,
						'nonce'    => 'nonce-for-' . VaultClientTokenEndpoint::nonce(),
					),
					'create_order' => array(
						'endpoint' => CreateVaultOrderEndpoint::ENDPOINT,
						'nonce'    => 'nonce-for-' . CreateVaultOrderEndpoint::nonce(),
					),
				),
			),
			$data
		);
		$this->assertStringNotContainsString( 'secret-vault-id', (string) json_encode( $data ) );
	}
}
