<?php
declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\WcSubscriptions\Helper;

use Mockery;
use WC_Order;
use WC_Subscription;
use WooCommerce\PayPalCommerce\Settings\Data\SettingsProvider;
use WooCommerce\PayPalCommerce\Settings\DTO\MerchantConnectionDTO;
use WooCommerce\PayPalCommerce\TestCase;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\CreditCardGateway;
use function Brain\Monkey\Filters\expectApplied;
use function Brain\Monkey\Functions\when;

class SubscriptionHelperTest extends TestCase
{
	public function testPreviousTransaction()
	{
		$subscription = Mockery::mock(WC_Subscription::class);
		$subscription->shouldReceive('get_related_orders')
			->andReturn(
				[
					1 => 1,
					3 => 3,
					2 => 2,
				]
			);



		$token = Mockery::mock( \WC_Payment_Token::class);
		$token->shouldReceive('get_token')->andReturn('token12345');

		$tokens = Mockery::mock( 'overload:' . \WC_Payment_Tokens::class );
		$tokens->shouldReceive('get')->andReturn( $token );

		$wc_order = Mockery::mock(WC_Order::class);
		$wc_order->shouldReceive('get_status')->andReturn('processing');
		$wc_order->shouldReceive('get_transaction_id')->andReturn('ABC123');
		$wc_order->shouldReceive('get_payment_method')->andReturn(CreditCardGateway::ID);
		$wc_order->shouldReceive('get_payment_tokens')->andReturn(['token12345']);

		when('wc_get_order')->justReturn($wc_order);

		$this->assertSame(
			'ABC123',
			(new SubscriptionHelper())->previous_transaction($subscription, 'token12345')
		);
	}

	public function testCartContainsRenewalReturnsFalseWhenSubscriptionsPluginNotActive()
	{
		// Neither WC_Subscriptions nor WC_Subscriptions_Product exist in the test environment,
		// so plugin_is_active() is reliably false here without needing to mock it.
		$this->assertFalse((new SubscriptionHelper())->cart_contains_renewal());
	}

	public function testLocationsWithSubscriptionProductWhenNothingIsPresent()
	{
		when('is_product')->justReturn(false);
		when('is_wc_endpoint_url')->justReturn(false);

		$helper = $this->partialSubscriptionHelper(false, false, false, false);

		$this->assertSame(
			[
				'product'  => false,
				'payorder' => false,
				'cart'     => false,
			],
			$helper->locations_with_subscription_product()
		);
	}

	public function testLocationsWithSubscriptionProductOnProductPage()
	{
		when('is_product')->justReturn(true);
		when('is_wc_endpoint_url')->justReturn(false);

		$helper = $this->partialSubscriptionHelper(true, false, false, false);

		$this->assertSame(
			[
				'product'  => true,
				'payorder' => false,
				'cart'     => false,
			],
			$helper->locations_with_subscription_product()
		);
	}

	public function testLocationsWithSubscriptionProductOnClassicOrderPayEndpoint()
	{
		when('is_product')->justReturn(false);
		when('is_wc_endpoint_url')->justReturn(true);

		$helper = $this->partialSubscriptionHelper(false, true, false, false);

		$this->assertSame(
			[
				'product'  => false,
				'payorder' => true,
				'cart'     => false,
			],
			$helper->locations_with_subscription_product()
		);
	}

	/**
	 * @scenario Regression test for PCP-2649. WooCommerce Subscriptions can route a manual
	 *           renewal through the cart/Checkout block instead of the classic order-pay
	 *           endpoint, so a cart-based renewal must be classified as "payorder", not "cart" -
	 *           otherwise Google Pay incorrectly treats it as a brand-new subscription and hides
	 *           itself even when manual renewals are accepted.
	 */
	public function testLocationsWithSubscriptionProductWhenCartContainsRenewal()
	{
		when('is_product')->justReturn(false);
		when('is_wc_endpoint_url')->justReturn(false);

		$helper = $this->partialSubscriptionHelper(false, false, true, true);

		$this->assertSame(
			[
				'product'  => false,
				'payorder' => true,
				'cart'     => false,
			],
			$helper->locations_with_subscription_product()
		);
	}

	public function testLocationsWithSubscriptionProductWhenCartContainsNewSubscription()
	{
		when('is_product')->justReturn(false);
		when('is_wc_endpoint_url')->justReturn(false);

		$helper = $this->partialSubscriptionHelper(false, false, true, false);

		$this->assertSame(
			[
				'product'  => false,
				'payorder' => false,
				'cart'     => true,
			],
			$helper->locations_with_subscription_product()
		);
	}

	public function testNeedSubscriptionIntentFalseWhenNotInSubscriptionsApiMode()
	{
		$helper = $this->partialSubscriptionHelperForIntent(true, false, '');

		$this->assertFalse($helper->need_subscription_intent('vaulting_api'));
	}

	public function testNeedSubscriptionIntentTrueForSubscriptionProductWithConnectedPlan()
	{
		$helper = $this->partialSubscriptionHelperForIntent(true, true, 'PLAN-1');

		$this->assertTrue($helper->need_subscription_intent('subscriptions_api'));
	}

	/**
	 * @scenario Regression test for PCP-6696. A subscription product without a connected
	 *           PayPal plan, with manual renewals enabled and vaulting disabled, must use
	 *           the standard checkout flow - forcing subscription intent here made the SDK
	 *           script incompatible with the standard button render that follows, since
	 *           PayPal's SDK requires createSubscription whenever intent=subscription.
	 */
	public function testNeedSubscriptionIntentFalseForSubscriptionProductWithManualRenewalsAndNoPlan()
	{
		$helper = $this->partialSubscriptionHelperForIntent(true, true, '');

		$this->assertFalse($helper->need_subscription_intent('subscriptions_api'));
	}

	public function testNeedSubscriptionIntentTrueForSubscriptionProductWithNoPlanAndNoManualRenewals()
	{
		$helper = $this->partialSubscriptionHelperForIntent(true, false, '');

		$this->assertTrue($helper->need_subscription_intent('subscriptions_api'));
	}

	public function testNeedSubscriptionIntentTrueOnCartContainingSubscription()
	{
		when('is_cart')->justReturn(true);
		when('is_checkout')->justReturn(false);
		$helper = $this->partialSubscriptionHelperForIntent(false, false, '');
		$helper->shouldReceive('cart_contains_subscription')->andReturn(true);

		$this->assertTrue($helper->need_subscription_intent('subscriptions_api'));
	}

	public function testNeedSubscriptionIntentFalseWhenNotASubscriptionContext()
	{
		when('is_cart')->justReturn(false);
		when('is_checkout')->justReturn(false);
		$helper = $this->partialSubscriptionHelperForIntent(false, false, '');

		$this->assertFalse($helper->need_subscription_intent('subscriptions_api'));
	}

	/**
	 * Builds a partial mock of SubscriptionHelper so `need_subscription_intent()` runs for
	 * real while the signals it reads from other methods on the same class are fixed.
	 */
	private function partialSubscriptionHelperForIntent(
		bool $current_product_is_subscription,
		bool $accept_manual_renewals,
		string $paypal_subscription_id
	): SubscriptionHelper {
		$helper = Mockery::mock(SubscriptionHelper::class)->makePartial();
		$helper->shouldReceive('current_product_is_subscription')->andReturn($current_product_is_subscription);
		$helper->shouldReceive('accept_manual_renewals')->andReturn($accept_manual_renewals);
		$helper->shouldReceive('paypal_subscription_id')->andReturn($paypal_subscription_id);

		return $helper;
	}

	/**
	 * GIVEN WooCommerce Subscriptions is not active
	 * WHEN resolve_subscription_mode() is called
	 * THEN it returns an empty string, since there is no subscriptions mode to resolve
	 */
	public function test_resolve_subscription_mode_returns_empty_string_when_plugin_not_active(): void {
		$settings_provider = Mockery::mock( SettingsProvider::class );

		$helper = Mockery::mock( SubscriptionHelper::class )->makePartial();
		$helper->shouldReceive( 'plugin_is_active' )->andReturn( false );

		$this->assertSame( '', $helper->resolve_subscription_mode( $settings_provider ) );
	}

	/**
	 * GIVEN WooCommerce Subscriptions is active
	 * AND the woocommerce_paypal_payments_subscription_mode_disabled filter forces the disabled mode
	 * WHEN resolve_subscription_mode() is called
	 * THEN it returns 'disable_paypal_subscriptions' regardless of manual renewals or vaulting settings
	 */
	public function test_resolve_subscription_mode_returns_disabled_when_forced_by_filter(): void {
		expectApplied( 'woocommerce_paypal_payments_subscription_mode_disabled' )
			->once()
			->with( false )
			->andReturn( true );

		$settings_provider = Mockery::mock( SettingsProvider::class );

		$helper = Mockery::mock( SubscriptionHelper::class )->makePartial();
		$helper->shouldReceive( 'plugin_is_active' )->andReturn( true );

		$this->assertSame(
			SubscriptionHelper::SUBSCRIPTION_MODE_VALUE_DISABLED,
			$helper->resolve_subscription_mode( $settings_provider )
		);
	}

	/**
	 * GIVEN WooCommerce Subscriptions is active and the disabled-mode filter is not applied
	 * WHEN resolve_subscription_mode() is called
	 * THEN a manual-renewal-only subscription with vaulting disabled resolves to
	 *      'disable_paypal_subscriptions'
	 * AND vaulting enabled resolves to 'vaulting_api'
	 * AND vaulting disabled with automatic renewal required resolves to 'subscriptions_api'
	 *
	 * @dataProvider subscription_mode_provider
	 */
	public function test_resolve_subscription_mode_decides_between_disabled_vaulting_and_subscriptions_api(
		bool $accept_manual_renewals,
		bool $save_paypal_and_venmo,
		string $expected_mode
	): void {
		expectApplied( 'woocommerce_paypal_payments_subscription_mode_disabled' )
			->once()
			->with( false )
			->andReturn( false );

		$settings_provider = Mockery::mock( SettingsProvider::class );
		$settings_provider->allows( 'save_paypal_and_venmo' )->andReturn( $save_paypal_and_venmo );

		$helper = Mockery::mock( SubscriptionHelper::class )->makePartial();
		$helper->shouldReceive( 'plugin_is_active' )->andReturn( true );
		$helper->shouldReceive( 'accept_manual_renewals' )->andReturn( $accept_manual_renewals );

		$this->assertSame( $expected_mode, $helper->resolve_subscription_mode( $settings_provider ) );
	}

	public function subscription_mode_provider(): array {
		return array(
			'manual renewal accepted and vaulting disabled disables PayPal subscriptions' => array( true, false, SubscriptionHelper::SUBSCRIPTION_MODE_VALUE_DISABLED ),
			'vaulting enabled resolves to vaulting API'                                    => array( false, true, SubscriptionHelper::SUBSCRIPTION_MODE_VALUE_VAULTING ),
			'automatic renewal required and vaulting disabled keeps subscriptions API'     => array( false, false, SubscriptionHelper::SUBSCRIPTION_MODE_VALUE_SUBSCRIPTIONS ),
		);
	}

	/**
	 * GIVEN a store with WooCommerce Subscriptions in various plugin, filter and settings states
	 * WHEN is_mode_disabled_for_manual_renewals() is called
	 * THEN it is true only when manual renewals are accepted and "Save PayPal and Venmo" is off,
	 *      and neither the inactive plugin nor the disable filter has already taken over
	 *
	 * @dataProvider manual_renewals_disabled_mode_provider
	 */
	public function test_is_mode_disabled_for_manual_renewals_reflects_settings(
		bool $plugin_active,
		bool $disabled_by_filter,
		bool $accept_manual_renewals,
		bool $save_paypal_and_venmo,
		bool $expected
	): void {
		expectApplied( 'woocommerce_paypal_payments_subscription_mode_disabled' )
			->zeroOrMoreTimes()
			->with( false )
			->andReturn( $disabled_by_filter );

		$settings_provider = Mockery::mock( SettingsProvider::class );
		$settings_provider->allows( 'save_paypal_and_venmo' )->andReturn( $save_paypal_and_venmo );

		$helper = Mockery::mock( SubscriptionHelper::class )->makePartial();
		$helper->shouldReceive( 'plugin_is_active' )->andReturn( $plugin_active );
		$helper->shouldReceive( 'accept_manual_renewals' )->andReturn( $accept_manual_renewals );

		$this->assertSame( $expected, $helper->is_mode_disabled_for_manual_renewals( $settings_provider ) );
	}

	public function manual_renewals_disabled_mode_provider(): array {
		return array(
			'manual renewals accepted and vaulting off'    => array( true, false, true, false, true ),
			'manual renewals not accepted'                 => array( true, false, false, false, false ),
			'vaulting on'                                  => array( true, false, true, true, false ),
			'disabled mode forced by filter'               => array( true, true, true, false, false ),
			'subscriptions plugin inactive'                => array( false, false, true, false, false ),
		);
	}

	/**
	 * GIVEN WooCommerce Subscriptions is active and a cart with a given number of lines and units
	 * AND a filtered cart count that always reports one unit
	 * WHEN cart_contains_only_one_item() is called
	 * THEN it is true only for a single line holding a single unit
	 * AND a single line with several units counts as more than one item
	 * AND the filtered count does not change the result
	 *
	 * @dataProvider cart_contents_provider
	 */
	public function test_cart_contains_only_one_item_counts_units_not_lines(
		array $quantities,
		bool $expected
	): void {
		$lines = array_map(
			static fn( int $quantity ): array => array( 'quantity' => $quantity ),
			$quantities
		);

		$cart = Mockery::mock( \WC_Cart::class );
		$cart->allows( 'is_empty' )->andReturn( empty( $quantities ) );
		$cart->allows( 'get_cart' )->andReturn( $lines );
		// A filter can report fewer units than the cart holds. Verify it does not change the result.
		$cart->allows( 'get_cart_contents_count' )->andReturn( 1 );

		$wc       = new \stdClass();
		$wc->cart = $cart;
		when( 'WC' )->justReturn( $wc );

		$helper = Mockery::mock( SubscriptionHelper::class )->makePartial();
		$helper->shouldReceive( 'plugin_is_active' )->andReturn( true );

		$this->assertSame( $expected, $helper->cart_contains_only_one_item() );
	}

	public function cart_contents_provider(): array {
		return array(
			'empty cart'                       => array( array(), false ),
			'one line with one unit'           => array( array( 1 ), true ),
			'one line with ten units'          => array( array( 10 ), false ),
			'two lines with one unit each'     => array( array( 1, 1 ), false ),
		);
	}

	/**
	 * Builds a partial mock of SubscriptionHelper so `locations_with_subscription_product()`
	 * runs for real while its individual signal methods return fixed, arranged values.
	 */
	private function partialSubscriptionHelper(
		bool $current_product_is_subscription,
		bool $order_pay_contains_subscription,
		bool $cart_contains_subscription,
		bool $cart_contains_renewal
	): SubscriptionHelper {
		$helper = Mockery::mock(SubscriptionHelper::class)->makePartial();
		$helper->shouldReceive('current_product_is_subscription')->andReturn($current_product_is_subscription);
		$helper->shouldReceive('order_pay_contains_subscription')->andReturn($order_pay_contains_subscription);
		$helper->shouldReceive('cart_contains_subscription')->andReturn($cart_contains_subscription);
		$helper->shouldReceive('cart_contains_renewal')->andReturn($cart_contains_renewal);

		return $helper;
	}

	/**
	 * GIVEN the cart does not contain a subscription
	 * WHEN subscription_cart_processable() is called
	 * THEN it returns true without resolving the subscription mode or checking button eligibility,
	 *      since a non-subscription cart is always processable
	 */
	public function test_subscription_cart_processable_returns_true_when_cart_has_no_subscription(): void {
		$settings_provider = Mockery::mock( SettingsProvider::class );

		$helper = Mockery::mock( SubscriptionHelper::class )->makePartial();
		$helper->shouldReceive( 'cart_contains_subscription' )->andReturn( false );
		$helper->shouldNotReceive( 'resolve_subscription_mode' );
		$helper->shouldNotReceive( 'paypal_subscription_button_allowed' );

		$this->assertTrue( $helper->subscription_cart_processable( $settings_provider ) );
	}

	/**
	 * GIVEN a subscription is in the cart
	 * WHEN subscription_cart_processable() is called
	 * THEN it resolves whether PayPal Subscriptions mode applies and whether a vault token can be
	 *      saved, then defers the final decision to paypal_subscription_button_allowed()
	 * AND a vault token can only be saved when both a connected merchant (client_id) and
	 *     "Save PayPal and Venmo" are present - one without the other keeps it un-savable
	 *
	 * @dataProvider subscription_cart_processable_wiring_provider
	 */
	public function test_subscription_cart_processable_wires_mode_and_vault_token_signals(
		string $resolved_mode,
		bool $save_paypal_and_venmo,
		string $client_id,
		bool $expected_is_paypal_subscription,
		bool $expected_can_save_vault_token,
		bool $button_allowed_result
	): void {
		$settings_provider = Mockery::mock( SettingsProvider::class );
		$settings_provider->allows( 'save_paypal_and_venmo' )->andReturn( $save_paypal_and_venmo );
		$settings_provider->allows( 'merchant_data' )->andReturn(
			new MerchantConnectionDTO( false, $client_id, '', '' )
		);

		$helper = Mockery::mock( SubscriptionHelper::class )->makePartial();
		$helper->shouldReceive( 'cart_contains_subscription' )->andReturn( true );
		$helper->shouldReceive( 'resolve_subscription_mode' )
			->with( $settings_provider )
			->andReturn( $resolved_mode );
		$helper->shouldReceive( 'paypal_subscription_button_allowed' )
			->with( $expected_is_paypal_subscription, $expected_can_save_vault_token )
			->andReturn( $button_allowed_result );

		$this->assertSame(
			$button_allowed_result,
			$helper->subscription_cart_processable( $settings_provider )
		);
	}

	public function subscription_cart_processable_wiring_provider(): array {
		return array(
			'vaulting mode with vaulting enabled and connected merchant allows the button' => array(
				SubscriptionHelper::SUBSCRIPTION_MODE_VALUE_VAULTING,
				true,
				'client-id-123',
				false,
				true,
				true,
			),
			'subscriptions API mode with a PayPal plan allows the button'                  => array(
				SubscriptionHelper::SUBSCRIPTION_MODE_VALUE_SUBSCRIPTIONS,
				false,
				'',
				true,
				false,
				true,
			),
			'subscriptions API mode without a plan and vaulting disabled hides the button' => array(
				SubscriptionHelper::SUBSCRIPTION_MODE_VALUE_SUBSCRIPTIONS,
				false,
				'',
				true,
				false,
				false,
			),
			'manual-renewal-only subscription allows the button'                           => array(
				SubscriptionHelper::SUBSCRIPTION_MODE_VALUE_DISABLED,
				false,
				'',
				false,
				false,
				true,
			),
			'vaulting enabled but no connected merchant keeps the vault token un-savable'   => array(
				SubscriptionHelper::SUBSCRIPTION_MODE_VALUE_VAULTING,
				true,
				'',
				false,
				false,
				false,
			),
		);
	}

	/**
	 * GIVEN a subscription requiring a PayPal plan is in the cart
	 * AND no PayPal plan is linked to the product
	 * AND vaulting ("Save PayPal and Venmo") is disabled
	 * WHEN subscription_cart_processable() runs end-to-end (mode resolution and button
	 *      eligibility are not stubbed)
	 * THEN it returns false, so the PayPal gateway is hidden instead of shown disabled
	 */
	public function test_subscription_cart_processable_end_to_end_hides_gateway_when_vaulting_disabled_and_no_plan(): void {
		expectApplied( 'woocommerce_paypal_payments_subscription_mode_disabled' )
			->once()
			->with( false )
			->andReturn( false );

		$settings_provider = Mockery::mock( SettingsProvider::class );
		$settings_provider->allows( 'save_paypal_and_venmo' )->andReturn( false );
		$settings_provider->allows( 'merchant_data' )->andReturn(
			new MerchantConnectionDTO( false, '', '', '' )
		);

		$helper = Mockery::mock( SubscriptionHelper::class )->makePartial();
		$helper->shouldReceive( 'cart_contains_subscription' )->andReturn( true );
		$helper->shouldReceive( 'plugin_is_active' )->andReturn( true );
		$helper->shouldReceive( 'accept_manual_renewals' )->andReturn( false );
		$helper->shouldReceive( 'checkout_subscription_product_allowed' )->andReturn( false );

		$this->assertFalse( $helper->subscription_cart_processable( $settings_provider ) );
	}

	/**
	 * GIVEN a PayPal subscription
	 * WHEN paypal_subscription_pays_for_plan() inspects its status and billing terms
	 * THEN it returns true only if the subscription is ACTIVE, billing started with the activation
	 *      and the plan is not overridden
	 *
	 * @dataProvider paypal_subscription_terms_provider
	 */
	public function test_paypal_subscription_pays_for_plan( array $terms, bool $expected ): void {
		$this->assertSame( $expected, ( new SubscriptionHelper() )->paypal_subscription_pays_for_plan( (object) $terms ) );
	}

	public function paypal_subscription_terms_provider(): array {
		return array(
			'recorded sandbox response: regular plan, first payment taken at checkout' => array(
				array(
					'status'             => 'ACTIVE',
					'start_time'         => '2026-11-16T15:03:41Z',
					'status_update_time' => '2026-11-16T15:03:55Z',
					'plan_overridden'    => false,
				),
				true,
			),
			'started and activated at once'         => array(
				array(
					'status'             => 'ACTIVE',
					'start_time'         => '2026-01-10T10:00:40Z',
					'status_update_time' => '2026-01-10T10:00:40Z',
				),
				true,
			),
			'starts a month after the activation'   => array(
				array(
					'status'             => 'ACTIVE',
					'start_time'         => '2026-02-10T10:00:00Z',
					'status_update_time' => '2026-01-10T10:00:40Z',
					'plan_overridden'    => false,
				),
				false,
			),
			'starts a minute after the activation'  => array(
				array(
					'status'             => 'ACTIVE',
					'start_time'         => '2026-01-10T10:01:40Z',
					'status_update_time' => '2026-01-10T10:00:40Z',
				),
				false,
			),
			'activation time missing'               => array(
				array(
					'status'     => 'ACTIVE',
					'start_time' => '2026-01-10T10:00:00Z',
				),
				false,
			),
			'start time missing'                    => array(
				array(
					'status'             => 'ACTIVE',
					'status_update_time' => '2026-01-10T10:00:40Z',
				),
				false,
			),
			'plan overridden'                       => array(
				array(
					'status'             => 'ACTIVE',
					'start_time'         => '2026-01-10T10:00:00Z',
					'status_update_time' => '2026-01-10T10:00:40Z',
					'plan_overridden'    => true,
				),
				false,
			),
			'approved but not yet active'           => array(
				array(
					'status'             => 'APPROVED',
					'start_time'         => '2026-01-10T10:00:00Z',
					'status_update_time' => '2026-01-10T10:00:40Z',
					'plan_overridden'    => false,
				),
				false,
			),
			'status missing'                        => array(
				array(
					'start_time'         => '2026-01-10T10:00:00Z',
					'status_update_time' => '2026-01-10T10:00:40Z',
					'plan_overridden'    => false,
				),
				false,
			),
		);
	}

	/**
	 * GIVEN the current page is a subscription product connected to a PayPal plan
	 * AND the cart holds a product without a plan
	 * WHEN the plan id is looked up
	 * THEN paypal_subscription_id() returns the plan of the page
	 * AND paypal_plan_id_from_cart() ignores the page and returns no plan
	 */
	public function test_paypal_plan_id_from_cart_ignores_current_page_product(): void {
		$page_product = Mockery::mock( \WC_Product::class );
		$page_product->shouldReceive( 'get_type' )->andReturn( 'subscription' );
		$page_product->shouldReceive( 'meta_exists' )->with( 'ppcp_subscription_plan' )->andReturn( true );
		$page_product->shouldReceive( 'get_meta' )->with( 'ppcp_subscription_plan' )->andReturn( array( 'id' => 'PLAN-PAGE' ) );

		$cart_product = Mockery::mock( \WC_Product::class );
		$cart_product->shouldReceive( 'get_type' )->andReturn( 'simple' );

		when( 'wc_get_product' )->alias(
			static function ( $product_id = false ) use ( $page_product, $cart_product ) {
				return $product_id ? $cart_product : $page_product;
			}
		);

		$cart = Mockery::mock( \WC_Cart::class );
		$cart->shouldReceive( 'is_empty' )->andReturn( false );
		$cart->shouldReceive( 'get_cart_contents' )->andReturn( array( array( 'product_id' => 12 ) ) );

		$wc       = Mockery::mock();
		$wc->cart = $cart;
		when( 'WC' )->justReturn( $wc );

		$helper = Mockery::mock( SubscriptionHelper::class )->makePartial();
		$helper->shouldReceive( 'current_product_is_subscription' )->andReturn( true );

		$this->assertSame( 'PLAN-PAGE', $helper->paypal_subscription_id() );
		$this->assertSame( '', $helper->paypal_plan_id_from_cart() );
	}

	/**
	 * GIVEN a variable subscription whose first variation is connected to a PayPal plan
	 * AND whose second variation is not
	 * WHEN the plan of the cart is looked up with one of the variations in the cart
	 * THEN the plan of that variation is returned, never the plan of a sibling variation
	 *
	 * @dataProvider variation_in_cart_provider
	 */
	public function test_paypal_plan_id_from_cart_uses_the_variation_in_the_cart( int $variation_id, string $expected ): void {
		$parent = Mockery::mock( \WC_Product_Variable::class );
		$parent->allows( 'get_type' )->andReturn( 'variable-subscription' );
		// Walking the siblings would find the connected variation first for both cases.
		$parent->allows( 'get_available_variations' )->andReturn(
			array(
				array( 'variation_id' => 21 ),
				array( 'variation_id' => 22 ),
			)
		);

		$connected = Mockery::mock( \WC_Product::class );
		$connected->allows( 'meta_exists' )->with( 'ppcp_subscription_plan' )->andReturn( true );
		$connected->allows( 'get_meta' )->with( 'ppcp_subscription_plan' )->andReturn( array( 'id' => 'PLAN-BASIC' ) );

		$not_connected = Mockery::mock( \WC_Product::class );
		$not_connected->allows( 'meta_exists' )->with( 'ppcp_subscription_plan' )->andReturn( false );

		$this->stub_products(
			array(
				20 => $parent,
				21 => $connected,
				22 => $not_connected,
			)
		);

		$cart = Mockery::mock( \WC_Cart::class );
		$cart->allows( 'is_empty' )->andReturn( false );
		$cart->allows( 'get_cart_contents' )->andReturn(
			array(
				array(
					'product_id'   => 20,
					'variation_id' => $variation_id,
				),
			)
		);

		$wc       = new \stdClass();
		$wc->cart = $cart;
		when( 'WC' )->justReturn( $wc );

		$helper = Mockery::mock( SubscriptionHelper::class )->makePartial();
		$helper->allows( 'current_product_is_subscription' )->andReturn( false );

		$this->assertSame( $expected, $helper->paypal_plan_id_from_cart() );
		$this->assertSame( $expected, $helper->paypal_subscription_id() );
	}

	public function variation_in_cart_provider(): array {
		return array(
			'variation connected to a plan' => array( 21, 'PLAN-BASIC' ),
			'variation without a plan'      => array( 22, '' ),
		);
	}

	/**
	 * GIVEN a cart that is missing, holds several lines, or holds a line of more than one unit
	 * WHEN the plan of the only cart item is looked up
	 * THEN no plan is returned, so no approval can match it
	 *
	 * @dataProvider carts_without_a_single_unit_line_provider
	 */
	public function test_paypal_plan_id_of_only_cart_item_is_empty_unless_cart_holds_one_unit( ?array $cart_lines ): void {
		$this->stub_cart_lines( $cart_lines );
		$this->stub_products(
			array(
				12 => $this->product_with_plan( 'PLAN-12' ),
				13 => $this->product_with_plan( 'PLAN-13' ),
			)
		);

		$this->assertSame( '', ( new SubscriptionHelper() )->paypal_plan_id_of_only_cart_item() );
	}

	public function carts_without_a_single_unit_line_provider(): array {
		return array(
			'no cart available'                         => array( null ),
			'empty cart'                                => array( array() ),
			'two lines that both hold a plan product'   => array(
				array(
					'a' => array( 'product_id' => 12, 'variation_id' => 0, 'quantity' => 1 ),
					'b' => array( 'product_id' => 13, 'variation_id' => 0, 'quantity' => 1 ),
				),
			),
			'one line with a quantity of two'           => array(
				array( 'a' => array( 'product_id' => 12, 'variation_id' => 0, 'quantity' => 2 ) ),
			),
			'one line with a fractional quantity'       => array(
				array( 'a' => array( 'product_id' => 12, 'variation_id' => 0, 'quantity' => 1.5 ) ),
			),
		);
	}

	/**
	 * GIVEN a cart with one unit of a subscription product connected to a PayPal plan
	 * WHEN the plan of the only cart item is looked up
	 * THEN the plan id of that product is returned
	 * AND a quantity given as the float 1.0 counts as one unit
	 *
	 * @dataProvider single_unit_quantity_provider
	 *
	 * @param int|float $quantity
	 */
	public function test_paypal_plan_id_of_only_cart_item_returns_plan_of_single_unit_product( $quantity ): void {
		$this->stub_cart_lines( array( 'a' => array( 'product_id' => 12, 'variation_id' => 0, 'quantity' => $quantity ) ) );
		$this->stub_products( array( 12 => $this->product_with_plan( 'PLAN-12' ) ) );

		$this->assertSame( 'PLAN-12', ( new SubscriptionHelper() )->paypal_plan_id_of_only_cart_item() );
	}

	public function single_unit_quantity_provider(): array {
		return array(
			'integer quantity of one' => array( 1 ),
			'float quantity of one'   => array( 1.0 ),
		);
	}

	/**
	 * GIVEN a cart with one unit of a variation that has its own PayPal plan
	 * AND the parent product is connected to a different plan
	 * WHEN the plan of the only cart item is looked up
	 * THEN the plan of the variation is returned, not the plan of the parent
	 */
	public function test_paypal_plan_id_of_only_cart_item_prefers_plan_of_the_variation(): void {
		$this->stub_cart_lines( array( 'a' => array( 'product_id' => 20, 'variation_id' => 21, 'quantity' => 1 ) ) );
		$this->stub_products(
			array(
				20 => $this->product_with_plan( 'PLAN-PARENT' ),
				21 => $this->product_with_plan( 'PLAN-VARIATION' ),
			)
		);

		$this->assertSame( 'PLAN-VARIATION', ( new SubscriptionHelper() )->paypal_plan_id_of_only_cart_item() );
	}

	/**
	 * GIVEN a cart with one unit of a variation that has no PayPal plan
	 * AND a sibling variation and the parent product are connected to plans
	 * WHEN the plan of the only cart item is looked up
	 * THEN no plan is returned, since only the variation in the cart is consulted
	 */
	public function test_paypal_plan_id_of_only_cart_item_ignores_plans_of_siblings_and_parent(): void {
		$this->stub_cart_lines( array( 'a' => array( 'product_id' => 20, 'variation_id' => 22, 'quantity' => 1 ) ) );
		$this->stub_products(
			array(
				20 => $this->product_with_plan( 'PLAN-PARENT' ),
				21 => $this->product_with_plan( 'PLAN-SIBLING' ),
				22 => $this->product_with_plan( null ),
			)
		);

		$this->assertSame( '', ( new SubscriptionHelper() )->paypal_plan_id_of_only_cart_item() );
	}

	/**
	 * GIVEN a cart with one unit of a product that is not connected to a PayPal plan
	 * WHEN the plan of the only cart item is looked up
	 * THEN no plan is returned
	 */
	public function test_paypal_plan_id_of_only_cart_item_is_empty_for_product_without_plan(): void {
		$this->stub_cart_lines( array( 'a' => array( 'product_id' => 12, 'variation_id' => 0, 'quantity' => 1 ) ) );
		$this->stub_products( array( 12 => $this->product_with_plan( null ) ) );

		$this->assertSame( '', ( new SubscriptionHelper() )->paypal_plan_id_of_only_cart_item() );
	}

	/**
	 * @param array<string, array<string, mixed>>|null $lines Cart lines, or null when WC()->cart is not available.
	 */
	private function stub_cart_lines( ?array $lines ): void {
		$cart = null;
		if ( null !== $lines ) {
			$cart = Mockery::mock( \WC_Cart::class );
			$cart->allows( 'get_cart' )->andReturn( $lines );
		}

		$wc       = new \stdClass();
		$wc->cart = $cart;
		when( 'WC' )->justReturn( $wc );
	}

	/**
	 * @param array<int, \WC_Product> $products Products by id.
	 */
	private function stub_products( array $products ): void {
		when( 'wc_get_product' )->alias(
			static function ( $product_id = false ) use ( $products ) {
				return $products[ $product_id ] ?? false;
			}
		);
	}

	private function product_with_plan( ?string $plan_id ): \WC_Product {
		$product = Mockery::mock( \WC_Product::class );
		$product->allows( 'get_meta' )
			->with( 'ppcp_subscription_plan' )
			->andReturn( null === $plan_id ? '' : array( 'id' => $plan_id ) );

		return $product;
	}

	/**
	 * GIVEN a PayPal subscription ID
	 * WHEN paypal_subscription_is_linked() looks up WC subscriptions by their ppcp_subscription meta
	 * THEN it returns true only if a WC subscription carries that ID
	 */
	public function test_paypal_subscription_is_linked_looks_up_wc_subscriptions_by_meta(): void {
		when( 'wcs_get_subscriptions' )->alias(
			static function ( array $args ): array {
				$query = $args['meta_query'][0];

				return 'ppcp_subscription' === $query['key'] && 'I-USED' === $query['value']
					? array( 1 => Mockery::mock( WC_Subscription::class ) )
					: array();
			}
		);

		$helper = new SubscriptionHelper();

		$this->assertTrue( $helper->paypal_subscription_is_linked( 'I-USED' ) );
		$this->assertFalse( $helper->paypal_subscription_is_linked( 'I-NEW' ) );
	}

}
