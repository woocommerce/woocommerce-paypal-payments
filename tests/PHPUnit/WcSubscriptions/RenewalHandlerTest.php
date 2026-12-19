<?php

declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\WcSubscriptions;

use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Psr\Log\LoggerInterface;
use WC_Order;
use WC_Subscription;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\OrderEndpoint;
use WooCommerce\PayPalCommerce\ApiClient\Entity\ExperienceContext;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Order;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Payer;
use WooCommerce\PayPalCommerce\ApiClient\Entity\PaymentSource;
use WooCommerce\PayPalCommerce\ApiClient\Entity\PurchaseUnit;
use WooCommerce\PayPalCommerce\ApiClient\Factory\ExperienceContextBuilder;
use WooCommerce\PayPalCommerce\ApiClient\Factory\PayerFactory;
use WooCommerce\PayPalCommerce\ApiClient\Factory\PurchaseUnitFactory;
use WooCommerce\PayPalCommerce\ApiClient\Factory\ShippingPreferenceFactory;
use WooCommerce\PayPalCommerce\Settings\Data\SettingsProvider;
use WooCommerce\PayPalCommerce\TestCase;
use WooCommerce\PayPalCommerce\WcGateway\FundingSource\FundingSourceRenderer;
use WooCommerce\PayPalCommerce\WcGateway\Helper\Environment;
use WooCommerce\PayPalCommerce\WcGateway\Processor\AuthorizedPaymentsProcessor;
use WooCommerce\PayPalCommerce\WcPaymentTokens\PaymentTokenApplePay;
use WooCommerce\PayPalCommerce\WcPaymentTokens\PaymentTokenPayPal;
use WooCommerce\PayPalCommerce\WcPaymentTokens\PaymentTokenVenmo;
use WooCommerce\PayPalCommerce\WcPaymentTokens\WooCommercePaymentTokens;
use WooCommerce\PayPalCommerce\WcSubscriptions\Helper\RealTimeAccountUpdaterHelper;
use WooCommerce\PayPalCommerce\WcSubscriptions\Helper\SubscriptionHelper;
use function Brain\Monkey\Functions\when;

/**
 * @covers \WooCommerce\PayPalCommerce\WcSubscriptions\RenewalHandler
 */
class RenewalHandlerTest extends TestCase
{
	use MockeryPHPUnitIntegration;

	private const USER_ID         = 7;
	private const PARENT_ORDER_ID = 500;
	private const GATEWAY_ID      = 'ppcp-gateway';

	private RenewalHandler $sut;

	/** @var WC_Order&MockInterface */
	private $renewal_order;

	/** @var WC_Subscription&MockInterface */
	private $subscription;

	/** @var WC_Order&MockInterface */
	private $parent_order;

	/** @var array<int, int> */
	private array $subscription_token_ids = array();

	/** @var array<int, int> */
	private array $parent_token_ids = array();

	/** @var array<int, MockInterface> WooCommerce token rows by row id, in customer order. */
	private array $wc_tokens = array();

	/** @var array<int, int> */
	private array $deleted_token_ids = array();

	/** @var array<string, string> PayPal's customer token list: vault id => payment source name. */
	private array $paypal_listing = array();

	/** @var LoggerInterface&MockInterface */
	private $logger;

	private string $renewal_payment_method = self::GATEWAY_ID;

	private int $create_calls = 0;

	private ?PaymentSource $sent_source = null;

	/**
	 * A failed assertion keeps this test case in its stack trace. In an isolated process the
	 * trace is serialized, and the mocks held in the properties cannot be.
	 */
	public function __sleep(): array
	{
		return array();
	}

	public function setUp(): void
	{
		parent::setUp();

		Mockery::mock( 'overload:WC_Customer' )->shouldIgnoreMissing();

		$this->stub_wc_token_store();
		$this->stub_subscription_and_orders();

		$this->logger = Mockery::mock( LoggerInterface::class )->shouldIgnoreMissing();

		$this->sut = new RenewalHandler(
			$this->logger,
			$this->order_endpoint(),
			$this->purchase_unit_factory(),
			$this->shipping_preference_factory(),
			$this->payer_factory(),
			Mockery::mock( Environment::class )->shouldIgnoreMissing(),
			$this->settings_provider(),
			Mockery::mock( AuthorizedPaymentsProcessor::class )->shouldIgnoreMissing(),
			Mockery::mock( FundingSourceRenderer::class )->shouldIgnoreMissing(),
			Mockery::mock( RealTimeAccountUpdaterHelper::class )->shouldIgnoreMissing(),
			Mockery::mock( SubscriptionHelper::class )->shouldIgnoreMissing(),
			$this->paypal_token_list(),
			$this->experience_context_builder()
		);
	}

	private function experience_context_builder(): ExperienceContextBuilder
	{
		$context = Mockery::mock( ExperienceContext::class );
		$context->allows( 'to_array' )->andReturn( array() );

		$builder = Mockery::mock( ExperienceContextBuilder::class );
		$builder->allows( 'with_endpoint_return_urls' )->andReturn( $builder );
		$builder->allows( 'build' )->andReturn( $context );

		return $builder;
	}

	/**
	 * GIVEN a customer whose saved token matches the payment source PayPal lists for its vault ID
	 * WHEN the renewal runs
	 * THEN the vault ID is sent under that payment source
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider matching_token_provider
	 */
	public function test_vault_id_is_sent_under_the_listed_source_when_token_class_matches( string $token_class, string $listed_source ): void
	{
		$this->add_wc_token( $token_class, 11, 'VAULT-1' );
		$this->paypal_lists( array( 'VAULT-1' => $listed_source ) );

		$this->sut->renew( $this->renewal_order );

		$this->assertSame( 1, $this->create_calls );
		$this->assertSame( $listed_source, $this->sent_source->name() );
		$this->assertSame( 'VAULT-1', $this->sent_source->properties()->vault_id );
	}

	public function matching_token_provider(): array
	{
		return array(
			'paypal row listed as paypal'      => array( PaymentTokenPayPal::class, 'paypal' ),
			'venmo row listed as venmo'        => array( PaymentTokenVenmo::class, 'venmo' ),
			'apple pay row listed as apple_pay' => array( PaymentTokenApplePay::class, 'apple_pay' ),
		);
	}

	/**
	 * GIVEN a saved token whose WooCommerce row class differs from the source PayPal lists for its vault ID
	 * WHEN the renewal runs
	 * THEN the vault ID is sent under the source PayPal lists
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider mismatching_token_provider
	 */
	public function test_vault_id_is_sent_under_the_listed_source_when_token_class_differs( string $token_class, string $listed_source ): void
	{
		$this->add_wc_token( $token_class, 11, 'VAULT-1' );
		$this->paypal_lists( array( 'VAULT-1' => $listed_source ) );

		$this->sut->renew( $this->renewal_order );

		$this->assertSame( 1, $this->create_calls );
		$this->assertSame( $listed_source, $this->sent_source->name() );
		$this->assertSame( 'VAULT-1', $this->sent_source->properties()->vault_id );
	}

	public function mismatching_token_provider(): array
	{
		return array(
			'paypal row listed as apple_pay' => array( PaymentTokenPayPal::class, 'apple_pay' ),
			'paypal row listed as venmo'     => array( PaymentTokenPayPal::class, 'venmo' ),
			'venmo row listed as paypal'     => array( PaymentTokenVenmo::class, 'paypal' ),
			'apple pay row listed as paypal' => array( PaymentTokenApplePay::class, 'paypal' ),
		);
	}

	/**
	 * GIVEN a saved token that PayPal lists under a given payment source
	 * WHEN the renewal runs
	 * THEN only an Apple Pay source carries the merchant-initiated recurring stored credential
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider stored_credential_provider
	 */
	public function test_stored_credential_is_sent_only_for_apple_pay( string $token_class, string $listed_source, array $expected_properties ): void
	{
		$this->add_wc_token( $token_class, 11, 'VAULT-1' );
		$this->paypal_lists( array( 'VAULT-1' => $listed_source ) );

		$this->sut->renew( $this->renewal_order );

		$this->assertEquals( (object) $expected_properties, $this->sent_source->properties() );
	}

	public function stored_credential_provider(): array
	{
		return array(
			'apple pay carries stored credential' => array(
				PaymentTokenApplePay::class,
				'apple_pay',
				array(
					'vault_id'          => 'VAULT-1',
					'stored_credential' => array(
						'payment_initiator' => 'MERCHANT',
						'payment_type'      => 'RECURRING',
						'usage'             => 'SUBSEQUENT',
					),
				),
			),
			'paypal carries none'                 => array( PaymentTokenPayPal::class, 'paypal', array( 'vault_id' => 'VAULT-1' ) ),
			'venmo carries none'                  => array( PaymentTokenVenmo::class, 'venmo', array( 'vault_id' => 'VAULT-1' ) ),
		);
	}

	/**
	 * GIVEN a subscription or its parent order linked to a token
	 * AND the customer has another saved token that comes first
	 * AND PayPal lists both tokens
	 * WHEN the renewal runs
	 * THEN the linked token is charged
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider linked_token_location_provider
	 */
	public function test_linked_token_is_charged_when_other_tokens_come_first( array $subscription_ids, array $parent_ids ): void
	{
		$this->add_wc_token( PaymentTokenPayPal::class, 11, 'VAULT-FIRST' );
		$this->add_wc_token( PaymentTokenPayPal::class, 12, 'VAULT-LINKED' );
		$this->paypal_lists( array( 'VAULT-FIRST' => 'paypal', 'VAULT-LINKED' => 'paypal' ) );
		$this->subscription_token_ids = $subscription_ids;
		$this->parent_token_ids       = $parent_ids;

		$this->sut->renew( $this->renewal_order );

		$this->assertSame( 1, $this->create_calls );
		$this->assertSame( 'VAULT-LINKED', $this->sent_source->properties()->vault_id );
	}

	public function linked_token_location_provider(): array
	{
		return array(
			'linked on the subscription'                      => array( array( 12 ), array() ),
			'linked on the parent order only'                 => array( array(), array( 12 ) ),
		);
	}

	/**
	 * GIVEN the subscription and its parent order are linked to different tokens
	 * WHEN the renewal runs
	 * THEN the token linked to the subscription is charged
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_subscription_link_wins_over_parent_order_link(): void
	{
		$this->add_wc_token( PaymentTokenPayPal::class, 11, 'VAULT-PARENT' );
		$this->add_wc_token( PaymentTokenPayPal::class, 12, 'VAULT-SUBSCRIPTION' );
		$this->paypal_lists( array( 'VAULT-PARENT' => 'paypal', 'VAULT-SUBSCRIPTION' => 'paypal' ) );
		$this->subscription_token_ids = array( 12 );
		$this->parent_token_ids       = array( 11 );

		$this->sut->renew( $this->renewal_order );

		$this->assertSame( 'VAULT-SUBSCRIPTION', $this->sent_source->properties()->vault_id );
	}

	/**
	 * GIVEN a linked token that PayPal does not list, or that no longer exists in WooCommerce
	 * AND the customer has another valid saved token
	 * WHEN the renewal runs
	 * THEN no PayPal order is created
	 * AND the renewal order is marked failed
	 * AND an error is logged
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider unusable_linked_token_provider
	 */
	public function test_renewal_fails_without_charging_another_token_when_linked_token_is_unusable( array $paypal_listing, array $linked_ids ): void
	{
		$this->add_wc_token( PaymentTokenPayPal::class, 11, 'VAULT-OTHER' );
		$this->add_wc_token( PaymentTokenPayPal::class, 12, 'VAULT-LINKED' );
		$this->paypal_lists( $paypal_listing );
		$this->subscription_token_ids = $linked_ids;
		$this->renewal_order->shouldReceive( 'update_status' )->once()->with( 'failed', Mockery::type( 'string' ) );
		$this->logger->shouldReceive( 'error' )->atLeast()->once();

		$this->sut->renew( $this->renewal_order );

		$this->assertSame( 0, $this->create_calls );
	}

	public function unusable_linked_token_provider(): array
	{
		return array(
			'linked token is not listed at PayPal'    => array( array( 'VAULT-OTHER' => 'paypal' ), array( 12 ) ),
			'linked token no longer exists in WooCommerce' => array(
				array( 'VAULT-OTHER' => 'paypal', 'VAULT-LINKED' => 'paypal' ),
				array( 99 ),
			),
		);
	}

	/**
	 * GIVEN the subscription is linked to a token of another gateway
	 * AND nothing else is linked
	 * WHEN the renewal runs
	 * THEN the link is ignored
	 * AND the first valid PayPal gateway token is charged
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_link_to_another_gateways_token_is_ignored(): void
	{
		$this->add_wc_token( PaymentTokenPayPal::class, 11, 'VAULT-FIRST' );
		$this->add_wc_token( PaymentTokenPayPal::class, 12, 'VAULT-SECOND' );
		$this->add_wc_token( PaymentTokenPayPal::class, 20, 'VAULT-CARD', 'ppcp-credit-card-gateway' );
		$this->paypal_lists( array( 'VAULT-FIRST' => 'paypal', 'VAULT-SECOND' => 'paypal', 'VAULT-CARD' => 'card' ) );
		$this->subscription_token_ids = array( 20 );

		$this->sut->renew( $this->renewal_order );

		$this->assertSame( 'VAULT-FIRST', $this->sent_source->properties()->vault_id );
	}

	/**
	 * GIVEN the subscription is linked to a token of another gateway
	 * AND its parent order is linked to a PayPal gateway token that is not the first saved token
	 * WHEN the renewal runs
	 * THEN the parent order's token is charged
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_parent_order_link_is_used_when_subscription_link_is_another_gateways_token(): void
	{
		$this->add_wc_token( PaymentTokenPayPal::class, 11, 'VAULT-FIRST' );
		$this->add_wc_token( PaymentTokenPayPal::class, 12, 'VAULT-PARENT' );
		$this->add_wc_token( PaymentTokenPayPal::class, 20, 'VAULT-CARD', 'ppcp-credit-card-gateway' );
		$this->paypal_lists( array( 'VAULT-FIRST' => 'paypal', 'VAULT-PARENT' => 'paypal', 'VAULT-CARD' => 'card' ) );
		$this->subscription_token_ids = array( 20 );
		$this->parent_token_ids       = array( 12 );

		$this->sut->renew( $this->renewal_order );

		$this->assertSame( 'VAULT-PARENT', $this->sent_source->properties()->vault_id );
	}

	/**
	 * GIVEN the subscription is linked to two PayPal gateway tokens
	 * WHEN the renewal runs
	 * THEN the last linked token is charged
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_most_recent_link_is_charged_when_subscription_has_two_links(): void
	{
		$this->add_wc_token( PaymentTokenPayPal::class, 11, 'VAULT-OLD' );
		$this->add_wc_token( PaymentTokenPayPal::class, 12, 'VAULT-NEW' );
		$this->paypal_lists( array( 'VAULT-OLD' => 'paypal', 'VAULT-NEW' => 'paypal' ) );
		$this->subscription_token_ids = array( 11, 12 );

		$this->sut->renew( $this->renewal_order );

		$this->assertSame( 'VAULT-NEW', $this->sent_source->properties()->vault_id );
	}

	/**
	 * GIVEN a renewal order paid with the card gateway
	 * AND the customer has several saved card tokens that PayPal lists
	 * WHEN the renewal runs
	 * THEN the last saved card token is charged as a card source
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_card_gateway_renewal_charges_the_last_saved_card_token(): void
	{
		$this->renewal_payment_method = 'ppcp-credit-card-gateway';
		$this->add_wc_token( 'WC_Payment_Token_CC', 11, 'VAULT-CARD-OLD', 'ppcp-credit-card-gateway' );
		$this->add_wc_token( 'WC_Payment_Token_CC', 12, 'VAULT-CARD-NEW', 'ppcp-credit-card-gateway' );
		$this->paypal_lists( array( 'VAULT-CARD-OLD' => 'card', 'VAULT-CARD-NEW' => 'card' ) );

		$this->sut->renew( $this->renewal_order );

		$this->assertSame( 1, $this->create_calls );
		$this->assertSame( 'card', $this->sent_source->name() );
		$this->assertSame( 'VAULT-CARD-NEW', $this->sent_source->properties()->vault_id );
	}

	/**
	 * GIVEN neither the subscription nor its parent order is linked to a token
	 * AND the customer has several saved tokens that PayPal lists
	 * WHEN the renewal runs
	 * THEN the first valid token is charged
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_first_valid_token_is_charged_when_nothing_is_linked(): void
	{
		$this->add_wc_token( PaymentTokenPayPal::class, 11, 'VAULT-FIRST' );
		$this->add_wc_token( PaymentTokenPayPal::class, 12, 'VAULT-SECOND' );
		$this->paypal_lists( array( 'VAULT-FIRST' => 'paypal', 'VAULT-SECOND' => 'paypal' ) );

		$this->sut->renew( $this->renewal_order );

		$this->assertSame( 1, $this->create_calls );
		$this->assertSame( 'VAULT-FIRST', $this->sent_source->properties()->vault_id );
	}

	/**
	 * GIVEN a saved token that PayPal lists under a source the gateway cannot renew with, such as a card
	 * AND it is the only saved token
	 * WHEN the renewal runs
	 * THEN no PayPal order is created
	 * AND the renewal order is marked failed
	 * AND a warning is logged
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_unsupported_listed_source_is_not_sent(): void
	{
		$this->add_wc_token( PaymentTokenPayPal::class, 11, 'VAULT-CARD' );
		$this->paypal_lists( array( 'VAULT-CARD' => 'card' ) );
		$this->renewal_order->shouldReceive( 'update_status' )->once()->with( 'failed', Mockery::type( 'string' ) );
		$this->logger->shouldReceive( 'warning' )->atLeast()->once();

		$this->sut->renew( $this->renewal_order );

		$this->assertSame( 0, $this->create_calls );
	}

	/**
	 * GIVEN the subscription is linked to a token that PayPal lists under an unsupported source, such as a card
	 * AND the customer has other valid saved tokens
	 * WHEN the renewal runs
	 * THEN no PayPal order is created
	 * AND the renewal order is marked failed
	 * AND a warning is logged
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_linked_token_with_unsupported_listed_source_fails_the_renewal(): void
	{
		$this->add_wc_token( PaymentTokenPayPal::class, 11, 'VAULT-OTHER' );
		$this->add_wc_token( PaymentTokenPayPal::class, 12, 'VAULT-LINKED-CARD' );
		$this->paypal_lists( array( 'VAULT-OTHER' => 'paypal', 'VAULT-LINKED-CARD' => 'card' ) );
		$this->subscription_token_ids = array( 12 );
		$this->renewal_order->shouldReceive( 'update_status' )->once()->with( 'failed', Mockery::type( 'string' ) );
		$this->logger->shouldReceive( 'warning' )->atLeast()->once();

		$this->sut->renew( $this->renewal_order );

		$this->assertSame( 0, $this->create_calls );
	}

	/**
	 * GIVEN nothing is linked to a token
	 * AND the first saved token is listed by PayPal under an unsupported source
	 * AND a second saved token is listed under a supported source
	 * WHEN the renewal runs
	 * THEN the second token is charged
	 * AND a warning is logged
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_selection_continues_past_unsupported_listed_source(): void
	{
		$this->add_wc_token( PaymentTokenPayPal::class, 11, 'VAULT-CARD' );
		$this->add_wc_token( PaymentTokenPayPal::class, 12, 'VAULT-PAYPAL' );
		$this->paypal_lists( array( 'VAULT-CARD' => 'card', 'VAULT-PAYPAL' => 'paypal' ) );
		$this->logger->shouldReceive( 'warning' )->atLeast()->once();

		$this->sut->renew( $this->renewal_order );

		$this->assertSame( 1, $this->create_calls );
		$this->assertSame( 'paypal', $this->sent_source->name() );
		$this->assertSame( 'VAULT-PAYPAL', $this->sent_source->properties()->vault_id );
	}

	/**
	 * GIVEN saved WooCommerce tokens of which PayPal lists only some
	 * WHEN the renewal runs
	 * THEN the tokens PayPal does not list are deleted
	 * AND the listed tokens are kept
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_tokens_not_listed_at_paypal_are_deleted(): void
	{
		$this->add_wc_token( PaymentTokenPayPal::class, 11, 'VAULT-GONE' );
		$this->add_wc_token( PaymentTokenPayPal::class, 12, 'VAULT-ALSO-GONE' );
		$this->add_wc_token( PaymentTokenPayPal::class, 13, 'VAULT-LISTED' );
		$this->paypal_lists( array( 'VAULT-LISTED' => 'paypal' ) );

		$this->sut->renew( $this->renewal_order );

		$this->assertSame( array( 11, 12 ), $this->deleted_token_ids );
		$this->assertSame( array( 13 ), array_keys( $this->wc_tokens ) );
	}

	private function add_wc_token( string $class, int $id, string $vault_id, string $gateway_id = self::GATEWAY_ID ): void
	{
		$token = Mockery::mock( $class )->makePartial();
		$token->allows( 'get_id' )->andReturn( $id );
		$token->allows( 'get_token' )->andReturn( $vault_id );
		$token->allows( 'get_gateway_id' )->andReturn( $gateway_id );
		$token->allows( 'delete' )->andReturnUsing(
			function () use ( $id ): bool {
				unset( $this->wc_tokens[ $id ] );
				$this->deleted_token_ids[] = $id;
				return true;
			}
		);

		$this->wc_tokens[ $id ] = $token;
	}

	private function paypal_lists( array $vault_id_to_source ): void
	{
		$this->paypal_listing = $vault_id_to_source;
	}

	private function stub_wc_token_store(): void
	{
		$store = Mockery::mock( 'alias:WC_Payment_Tokens' );
		$store->allows( 'get_customer_tokens' )->andReturnUsing(
			fn( $user_id = 0, $gateway_id = '' ): array => array_values(
				array_filter(
					$this->wc_tokens,
					static fn( $token ): bool => $gateway_id === '' || $token->get_gateway_id() === $gateway_id
				)
			)
		);
		$store->allows( 'get' )->andReturnUsing(
			fn( $id ) => $this->wc_tokens[ (int) $id ] ?? null
		);
	}

	private function stub_subscription_and_orders(): void
	{
		$this->parent_order = Mockery::mock( WC_Order::class )->shouldIgnoreMissing();
		$this->parent_order->allows( 'get_payment_tokens' )->andReturnUsing( fn(): array => $this->parent_token_ids );

		$this->subscription = Mockery::mock( WC_Subscription::class )->shouldIgnoreMissing();
		$this->subscription->allows( 'get_meta' )->andReturn( '' );
		$this->subscription->allows( 'get_payment_tokens' )->andReturnUsing( fn(): array => $this->subscription_token_ids );
		$this->subscription->allows( 'get_parent' )->andReturn( $this->parent_order );
		$this->subscription->allows( 'get_parent_id' )->andReturn( self::PARENT_ORDER_ID );

		$this->renewal_order = Mockery::mock( WC_Order::class )->shouldIgnoreMissing();
		$this->renewal_order->allows( 'get_customer_id' )->andReturn( self::USER_ID );
		$this->renewal_order->allows( 'get_payment_method' )->andReturnUsing( fn(): string => $this->renewal_payment_method );
		$this->renewal_order->allows( 'get_payment_tokens' )->andReturn( array() );

		when( 'wcs_get_subscriptions_for_renewal_order' )->justReturn( array( $this->subscription ) );
		when( 'wc_get_order' )->alias(
			fn( $id ) => (int) $id === self::PARENT_ORDER_ID ? $this->parent_order : false
		);
	}

	private function paypal_token_list(): WooCommercePaymentTokens
	{
		$tokens = Mockery::mock( WooCommercePaymentTokens::class )->shouldIgnoreMissing();
		$tokens->allows( 'customer_tokens' )->andReturnUsing(
			function (): array {
				$list = array();
				foreach ( $this->paypal_listing as $vault_id => $source ) {
					$list[] = array(
						'id'             => (string) $vault_id,
						'payment_source' => new PaymentSource( $source, (object) array() ),
					);
				}
				return $list;
			}
		);

		return $tokens;
	}

	private function order_endpoint(): OrderEndpoint
	{
		$paypal_order = Mockery::mock( Order::class );
		$paypal_order->allows( 'id' )->andReturn( 'ORDER-1' );
		$paypal_order->allows( 'intent' )->andReturn( 'CAPTURE' );
		$paypal_order->allows( 'payer' )->andReturn( null );
		$paypal_order->allows( 'purchase_units' )->andReturn( array() );
		$paypal_order->allows( 'payment_source' )->andReturn( null );

		$endpoint = Mockery::mock( OrderEndpoint::class );
		$endpoint->allows( 'create' )->andReturnUsing(
			function ( $items, $shipping_preference, $payer, $payment_method, $request_data, $payment_source = null ) use ( $paypal_order ): Order {
				++$this->create_calls;
				$this->sent_source = $payment_source;
				return $paypal_order;
			}
		);

		return $endpoint;
	}

	private function purchase_unit_factory(): PurchaseUnitFactory
	{
		$factory = Mockery::mock( PurchaseUnitFactory::class );
		$factory->allows( 'from_wc_order' )->andReturn( Mockery::mock( PurchaseUnit::class ) );

		return $factory;
	}

	private function payer_factory(): PayerFactory
	{
		$factory = Mockery::mock( PayerFactory::class );
		$factory->allows( 'from_customer' )->andReturn( Mockery::mock( Payer::class ) );

		return $factory;
	}

	private function shipping_preference_factory(): ShippingPreferenceFactory
	{
		$factory = Mockery::mock( ShippingPreferenceFactory::class );
		$factory->allows( 'from_state' )->andReturn( 'GET_FROM_FILE' );

		return $factory;
	}

	private function settings_provider(): SettingsProvider
	{
		$provider = Mockery::mock( SettingsProvider::class );
		$provider->allows( 'capture_virtual_orders' )->andReturn( false );

		return $provider;
	}
}
