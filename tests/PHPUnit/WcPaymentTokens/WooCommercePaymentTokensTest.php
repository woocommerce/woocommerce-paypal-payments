<?php
declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\WcPaymentTokens;

use Mockery;
use Psr\Log\LoggerInterface;
use WC_Order;
use WC_Payment_Token;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\PaymentTokensEndpoint;
use WooCommerce\PayPalCommerce\ApiClient\Exception\RuntimeException;
use WooCommerce\PayPalCommerce\TestCase;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\CreditCardGateway;
use function Brain\Monkey\Functions\when;

/**
 * @scenario customer_tokens() looks up the PayPal customer id from usermeta and must not
 *           call payment_tokens_for_customer() when neither meta key holds one (e.g. after
 *           the usermeta row was deleted) — PayPal always rejects that request with 400. It
 *           bails out early instead, matching the same guard already used at the other two
 *           call sites of payment_tokens_for_customer() (PayPalGateway,
 *           PaymentMethodTokensChecker).
 */
class WooCommercePaymentTokensTest extends TestCase
{
	/**
	 * @var PaymentTokensEndpoint|Mockery\MockInterface
	 */
	private $payment_tokens_endpoint;

	/**
	 * @var LoggerInterface|Mockery\MockInterface
	 */
	private $logger;

	private WooCommercePaymentTokens $sut;

	public function setUp(): void
	{
		parent::setUp();

		$this->payment_tokens_endpoint = Mockery::mock(PaymentTokensEndpoint::class);
		$this->logger                  = Mockery::mock(LoggerInterface::class)->shouldIgnoreMissing();

		$this->sut = new WooCommercePaymentTokens(
			$this->payment_tokens_endpoint,
			$this->logger
		);
	}

	/**
	 * Stubs get_user_meta() to return the given value only for the given meta key.
	 *
	 * @param array<string, string> $metaByKey Meta value keyed by meta key.
	 */
	private function stubUserMeta(array $metaByKey): void
	{
		when('get_user_meta')->alias(
			static fn (int $user_id, string $key, bool $single = false) => $metaByKey[$key] ?? ''
		);
	}

	public function testReturnsEmptyArrayWithoutCallingTheEndpointWhenNoCustomerIdIsStored()
	{
		// GIVEN a user with neither the current nor the legacy customer-id meta key set
		// (e.g. the usermeta row was deleted).
		$this->stubUserMeta([]);

		// WHEN the customer's PayPal tokens are requested.
		$result = $this->sut->customer_tokens(42);

		// THEN no request is made, and an empty array is returned as if there were none.
		$this->payment_tokens_endpoint->shouldNotHaveReceived('payment_tokens_for_customer');
		$this->assertSame([], $result);
	}

	public function testUsesTheCurrentCustomerIdMetaKeyWhenPresent()
	{
		// GIVEN a user with the current customer-id meta key set.
		$this->stubUserMeta(['_ppcp_target_customer_id' => 'CUST-1']);
		$tokens = [['id' => 'TOKEN-1']];
		$this->payment_tokens_endpoint
			->shouldReceive('payment_tokens_for_customer')
			->with('CUST-1')
			->andReturn($tokens);

		// WHEN the customer's PayPal tokens are requested.
		$result = $this->sut->customer_tokens(42);

		// THEN the tokens for that customer id are returned.
		$this->assertSame($tokens, $result);
	}

	public function testFallsBackToTheLegacyCustomerIdMetaKey()
	{
		// GIVEN a user with only the legacy customer-id meta key set.
		$this->stubUserMeta(['ppcp_customer_id' => 'CUST-LEGACY']);
		$tokens = [['id' => 'TOKEN-1']];
		$this->payment_tokens_endpoint
			->shouldReceive('payment_tokens_for_customer')
			->with('CUST-LEGACY')
			->andReturn($tokens);

		// WHEN the customer's PayPal tokens are requested.
		$result = $this->sut->customer_tokens(42);

		// THEN the tokens for the legacy customer id are returned.
		$this->assertSame($tokens, $result);
	}

	public function testReturnsEmptyArrayWhenTheEndpointFails()
	{
		// GIVEN a stored customer id, but the PayPal API call fails.
		$this->stubUserMeta(['_ppcp_target_customer_id' => 'CUST-1']);
		$this->payment_tokens_endpoint
			->shouldReceive('payment_tokens_for_customer')
			->andThrow(new RuntimeException('Bad Request'));

		// WHEN the customer's PayPal tokens are requested.
		$result = $this->sut->customer_tokens(42);

		// THEN the failure is treated the same as having no tokens.
		$this->assertSame([], $result);
	}

	/**
	 * Builds a customer token whose payment_source reports the given name, matching the
	 * shape returned by PaymentTokensEndpoint::payment_tokens_for_customer().
	 *
	 * @param string $payment_source_name Name reported by the token's payment source.
	 */
	private function tokenWithPaymentSourceName(string $payment_source_name): array
	{
		return ['payment_source' => Mockery::mock(['name' => $payment_source_name])];
	}

	/**
	 * GIVEN a customer whose stored payment tokens include one with the given payment
	 *      source name
	 * WHEN has_paypal_or_venmo_token() is called
	 * THEN it reports whether a PayPal or Venmo token is present among them
	 *
	 * @dataProvider payment_source_name_provider
	 */
	public function testHasPaypalOrVenmoTokenDetectsMatchingPaymentSource(string $payment_source_name, bool $expected)
	{
		$this->stubUserMeta(['_ppcp_target_customer_id' => 'CUST-1']);
		$this->payment_tokens_endpoint
			->shouldReceive('payment_tokens_for_customer')
			->with('CUST-1')
			->andReturn([$this->tokenWithPaymentSourceName($payment_source_name)]);

		$result = $this->sut->has_paypal_or_venmo_token(42);

		$this->assertSame($expected, $result);
	}

	public function payment_source_name_provider(): array
	{
		return [
			'paypal token present' => ['paypal', true],
			'venmo token present'  => ['venmo', true],
			'only a card token'    => ['card', false],
		];
	}

	public function testHasPaypalOrVenmoTokenReturnsFalseWhenThereIsNoResolvableCustomerId()
	{
		// GIVEN a user with no stored PayPal customer id, so no tokens can be looked up.
		$this->stubUserMeta([]);

		// WHEN checking whether the user has a saved PayPal or Venmo token.
		$result = $this->sut->has_paypal_or_venmo_token(42);

		// THEN the endpoint is never called and the user is treated as having no such token.
		$this->payment_tokens_endpoint->shouldNotHaveReceived('payment_tokens_for_customer');
		$this->assertFalse($result);
	}

	private function vaultedCard(): object
	{
		return (object) [
			'last_digits' => '4242',
			'expiry'      => '2028-06',
			'brand'       => 'VISA',
		];
	}

	private function orderOfCustomer(int $customer_id): WC_Order
	{
		$order = Mockery::mock(WC_Order::class);
		$order->allows('get_customer_id')->andReturn($customer_id);

		return $order;
	}

	private function savedCardToken(string $vault_id): WC_Payment_Token
	{
		$token = Mockery::mock(WC_Payment_Token::class);
		$token->allows('get_token')->andReturn($vault_id);

		return $token;
	}

	/**
	 * GIVEN a customer's order and a vault ID that is not yet saved as a WC card token
	 * WHEN the card is saved for the order
	 * THEN a card token with that vault ID is created for the customer
	 * AND the saved token is attached to the order
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_save_card_for_order_creates_the_token_and_attaches_it_when_vault_id_is_new(): void
	{
		$saved_token = $this->savedCardToken('VAULT-NEW');
		Mockery::mock('alias:WC_Payment_Tokens')
			->allows('get_customer_tokens')
			->with(42, CreditCardGateway::ID)
			->andReturn([], [$saved_token]);

		$new_token = Mockery::mock('overload:WC_Payment_Token_CC')->shouldIgnoreMissing();
		$new_token->allows('get_id')->andReturn(77);
		$new_token->shouldReceive('set_token')->once()->with('VAULT-NEW');
		$new_token->shouldReceive('set_user_id')->once()->with(42);
		$new_token->shouldReceive('save')->once();

		$order = $this->orderOfCustomer(42);
		$order->shouldReceive('add_payment_token')->once()->with($saved_token);
		$this->logger->shouldNotReceive('warning');

		$this->sut->save_card_for_order($order, 'VAULT-NEW', $this->vaultedCard());

		$this->addToAssertionCount(1);
	}

	/**
	 * GIVEN a customer who already has a card token with the same vault ID
	 * WHEN the card is saved for the order
	 * THEN no second token is created
	 * AND the existing token is attached to the order
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_save_card_for_order_attaches_the_existing_token_without_duplicating_it(): void
	{
		$other_token    = $this->savedCardToken('VAULT-OTHER');
		$existing_token = $this->savedCardToken('VAULT-EXISTING');
		Mockery::mock('alias:WC_Payment_Tokens')
			->allows('get_customer_tokens')
			->with(42, CreditCardGateway::ID)
			->andReturn([$other_token, $existing_token]);

		$new_token = Mockery::mock('overload:WC_Payment_Token_CC')->shouldIgnoreMissing();
		$new_token->shouldNotReceive('save');

		$order = $this->orderOfCustomer(42);
		$order->shouldReceive('add_payment_token')->once()->with($existing_token);
		$this->logger->shouldNotReceive('warning');

		$this->sut->save_card_for_order($order, 'VAULT-EXISTING', $this->vaultedCard());

		$this->addToAssertionCount(1);
	}

	/**
	 * GIVEN a customer's order and a vault ID for which no card token can be found
	 *      (e.g. the token could not be saved)
	 * WHEN the card is saved for the order
	 * THEN nothing is attached to the order
	 * AND one warning names the order ID, the vault ID and the customer ID
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_save_card_for_order_warns_and_attaches_nothing_when_no_token_has_the_vault_id(): void
	{
		Mockery::mock('alias:WC_Payment_Tokens')
			->allows('get_customer_tokens')
			->with(42, CreditCardGateway::ID)
			->andReturn([$this->savedCardToken('VAULT-OTHER')]);

		$failed_token = Mockery::mock('overload:WC_Payment_Token_CC')->shouldIgnoreMissing();
		$failed_token->allows('get_id')->andReturn(0);

		$order = $this->orderOfCustomer(42);
		$order->allows('get_id')->andReturn(1234);
		$order->shouldNotReceive('add_payment_token');

		$this->logger
			->shouldReceive('warning')
			->once()
			->with(Mockery::on(
				static fn ($message): bool => is_string($message)
					&& strpos($message, '1234') !== false
					&& strpos($message, 'VAULT-MISSING') !== false
					&& strpos($message, '42') !== false
			));

		$this->sut->save_card_for_order($order, 'VAULT-MISSING', $this->vaultedCard());

		$this->addToAssertionCount(1);
	}

	/**
	 * GIVEN a guest order (customer ID 0)
	 * WHEN the card is saved for the order
	 * THEN no token is created or looked up
	 * AND nothing is attached to the order
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_save_card_for_order_does_nothing_for_a_guest_order(): void
	{
		Mockery::mock('alias:WC_Payment_Tokens')->shouldNotReceive('get_customer_tokens');
		$new_token = Mockery::mock('overload:WC_Payment_Token_CC')->shouldIgnoreMissing();
		$new_token->shouldNotReceive('save');

		$order = $this->orderOfCustomer(0);
		$order->shouldNotReceive('add_payment_token');

		$this->sut->save_card_for_order($order, 'VAULT-GUEST', $this->vaultedCard());

		$this->addToAssertionCount(1);
	}
}
