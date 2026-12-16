<?php
declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\SavePaymentMethods;

use Mockery;
use Psr\Log\LoggerInterface;
use RuntimeException;
use WC_Order;
use WooCommerce\PayPalCommerce\WcPaymentTokens\VaultCustomerOwnership;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Order;
use WooCommerce\PayPalCommerce\ApiClient\Entity\PaymentSource;
use WooCommerce\PayPalCommerce\WcPaymentTokens\WooCommercePaymentTokens;
use WooCommerce\PayPalCommerce\Settings\Data\SettingsProvider;
use WooCommerce\PayPalCommerce\TestCase;
use WooCommerce\PayPalCommerce\Vendor\Psr\Container\ContainerInterface;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\CreditCardGateway;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\PayPalGateway;
use WooCommerce\PayPalCommerce\WcSubscriptions\Helper\SubscriptionHelper;
use function Brain\Monkey\Actions\expectAdded as expectActionAdded;
use function Brain\Monkey\Filters\expectAdded as expectFilterAdded;
use function Brain\Monkey\Functions\when;

/**
 * @covers \WooCommerce\PayPalCommerce\SavePaymentMethods\SavePaymentMethodsModule
 */
class SavePaymentMethodsModuleTest extends TestCase
{
	private $container;
	private $settings;
	private $subscription_helper;
	private $ownership;

	public function setUp(): void
	{
		parent::setUp();

		when('get_current_user_id')->justReturn(0);
		when('get_user_meta')->justReturn('');

		$this->settings            = Mockery::mock(SettingsProvider::class);
		$this->subscription_helper = Mockery::mock(SubscriptionHelper::class);

		$this->container = Mockery::mock(ContainerInterface::class);
		$this->container->shouldReceive('get')->with('save-payment-methods.eligible')->andReturn(true);
		$this->container->shouldReceive('get')->with('settings.settings-provider')->andReturn($this->settings);
		$this->container->shouldReceive('get')->with('wc-subscriptions.helper')->andReturn($this->subscription_helper);

		$this->ownership = new VaultCustomerOwnership(Mockery::mock(LoggerInterface::class)->shouldIgnoreMissing());
		$this->container->shouldReceive('get')
			->with('wc-payment-tokens.vault-customer-ownership')
			->andReturnUsing(fn () => $this->ownership);
	}

	/**
	 * Runs the module, fires the deferred `after_setup_theme` registration (gated by the save
	 * settings), and returns the callback the module registered for the given filter hook so it
	 * can be invoked directly in assertions.
	 */
	private function captured_filter( string $hook ): callable
	{
		return $this->captured_registration($hook, false);
	}

	/**
	 * Same as captured_filter(), for a callback the module registered with add_action().
	 */
	private function captured_action( string $hook ): callable
	{
		return $this->captured_registration($hook, true);
	}

	private function captured_registration( string $hook, bool $is_action ): callable
	{
		$captured_setup    = null;
		$captured_callback = null;

		expectActionAdded('after_setup_theme')
			->once()
			->whenHappen(
				static function ( $callback ) use ( &$captured_setup ) {
					$captured_setup = $callback;
				}
			);

		$expectation = $is_action ? expectActionAdded($hook) : expectFilterAdded($hook);
		$expectation
			->once()
			->whenHappen(
				static function ( $callback ) use ( &$captured_callback ) {
					$captured_callback = $callback;
				}
			);

		( new SavePaymentMethodsModule() )->run( $this->container );

		$this->assertIsCallable($captured_setup);

		// Fires the deferred registration that adds the hook callback.
		$captured_setup();

		$this->assertIsCallable($captured_callback);

		return $captured_callback;
	}

	public function can_save_paypal_provider(): array
	{
		return array(
			'setting on and vault scope granted'    => array( true, true, true ),
			'setting on but vault scope missing'    => array( true, false, false ),
			'setting off even with vault scope'     => array( false, true, false ),
		);
	}

	/**
	 * GIVEN a merchant whose "save PayPal" setting and vault scope vary
	 * WHEN the available payment gateways are listed on the Add payment method page
	 * THEN PayPal is only listed when the setting is on and the vault scope is granted
	 * AND the card gateway is always listed
	 *
	 * @dataProvider can_save_paypal_provider
	 */
	public function test_add_payment_method_page_lists_paypal_only_when_it_can_be_saved(
		bool $setting_enabled,
		bool $has_vault_scope,
		bool $expected_listed
	): void {
		when('is_add_payment_method_page')->justReturn(true);
		$this->settings->shouldReceive('save_paypal_and_venmo')->andReturn($setting_enabled);
		$this->settings->shouldReceive('save_card_details')->andReturn(true);
		$this->container->shouldReceive('get')->with('wcgateway.helper.vaulting-scope')->andReturn($has_vault_scope);

		$filter = $this->captured_filter('woocommerce_available_payment_gateways');

		$result = $filter(
			array(
				PayPalGateway::ID     => 'paypal',
				CreditCardGateway::ID => 'card',
			)
		);

		$this->assertSame($expected_listed, array_key_exists(PayPalGateway::ID, $result));
		$this->assertSame('card', $result[ CreditCardGateway::ID ]);
	}

	/**
	 * GIVEN PayPal cannot be saved because the vault scope is missing
	 * WHEN the available payment gateways are listed outside the Add payment method page
	 * THEN PayPal stays listed, as it is still valid for regular checkout
	 */
	public function test_paypal_stays_listed_outside_add_payment_method_page_when_it_cannot_be_saved(): void
	{
		when('is_add_payment_method_page')->justReturn(false);
		$this->settings->shouldReceive('save_paypal_and_venmo')->andReturn(true);
		$this->settings->shouldReceive('save_card_details')->andReturn(true);
		$this->container->shouldReceive('get')->with('wcgateway.helper.vaulting-scope')->andReturn(false);

		$filter = $this->captured_filter('woocommerce_available_payment_gateways');

		$result = $filter(
			array(
				PayPalGateway::ID     => 'paypal',
				CreditCardGateway::ID => 'card',
			)
		);

		$this->assertSame(
			array(
				PayPalGateway::ID     => 'paypal',
				CreditCardGateway::ID => 'card',
			),
			$result
		);
	}

	/**
	 * GIVEN a logged-in customer on the Add payment method page
	 * WHEN the bottom of the add payment method form is rendered
	 * THEN the PayPal save button placeholder is printed only when PayPal can be saved
	 *
	 * @dataProvider can_save_paypal_provider
	 */
	public function test_add_payment_method_form_prints_paypal_button_only_when_it_can_be_saved(
		bool $setting_enabled,
		bool $has_vault_scope,
		bool $expected_printed
	): void {
		when('is_user_logged_in')->justReturn(true);
		when('is_add_payment_method_page')->justReturn(true);
		$this->settings->shouldReceive('save_paypal_and_venmo')->andReturn($setting_enabled);
		$this->settings->shouldReceive('save_card_details')->andReturn(true);
		$this->container->shouldReceive('get')->with('wcgateway.helper.vaulting-scope')->andReturn($has_vault_scope);

		$action = $this->captured_action('woocommerce_add_payment_method_form_bottom');

		$this->expectOutputString(
			$expected_printed ? '<div id="ppc-button-' . PayPalGateway::ID . '-save-payment-method"></div>' : ''
		);

		$action();
	}

	private function apple_pay_order_data(): array
	{
		return array(
			'payment_source' => array(
				'apple_pay' => array(
					'experience_context' => array( 'return_url' => 'https://example.test' ),
				),
			),
		);
	}

	/**
	 * @scenario Apple Pay purchase of a subscription must request vaulting so a payment token is
	 *           stored for later merchant-initiated renewals.
	 */
	public function testAddsVaultAttributesForApplePaySubscription(): void
	{
		$this->settings->shouldReceive('save_paypal_and_venmo')->andReturn(true);
		$this->settings->shouldReceive('save_card_details')->andReturn(false);
		$this->subscription_helper->shouldReceive('cart_contains_subscription')->andReturn(true);
		$this->subscription_helper->shouldReceive('current_product_is_subscription')->andReturn(false);
		$this->subscription_helper->shouldReceive('order_pay_contains_subscription')->andReturn(false);

		$filter = $this->captured_filter('ppcp_create_order_request_body_data');

		$result = $filter(
			$this->apple_pay_order_data(),
			PayPalGateway::ID,
			array( 'funding_source' => 'apple_pay' )
		);

		$this->assertSame(
			'ON_SUCCESS',
			$result['payment_source']['apple_pay']['attributes']['vault']['store_in_vault']
		);
		// experience_context must be preserved.
		$this->assertArrayHasKey('experience_context', $result['payment_source']['apple_pay']);
		// PayPal-wallet-specific attributes must NOT be added for Apple Pay.
		$this->assertArrayNotHasKey('usage_type', $result['payment_source']['apple_pay']['attributes']['vault']);
	}

	/**
	 * @scenario The saved PayPal customer id must be attached so the token is vaulted against the
	 *           right customer for returning subscribers.
	 */
	public function testAddsCustomerIdWhenAvailable(): void
	{
		when('get_current_user_id')->justReturn(1);
		when('get_user_meta')->alias(
			static function ( $user_id, $key ) {
				return '_ppcp_target_customer_id' === $key ? 'CUST-123' : '';
			}
		);

		$this->settings->shouldReceive('save_paypal_and_venmo')->andReturn(true);
		$this->settings->shouldReceive('save_card_details')->andReturn(false);
		$this->subscription_helper->shouldReceive('cart_contains_subscription')->andReturn(true);
		$this->subscription_helper->shouldReceive('current_product_is_subscription')->andReturn(false);
		$this->subscription_helper->shouldReceive('order_pay_contains_subscription')->andReturn(false);

		$filter = $this->captured_filter('ppcp_create_order_request_body_data');

		$result = $filter(
			$this->apple_pay_order_data(),
			PayPalGateway::ID,
			array( 'funding_source' => 'apple_pay' )
		);

		$this->assertSame(
			'CUST-123',
			$result['payment_source']['apple_pay']['attributes']['customer']['id']
		);
	}

	/**
	 * @scenario A one-off (non-subscription) Apple Pay purchase must NOT be vaulted, per Apple
	 *           guidelines against reusing Apple Pay for returning-buyer checkout.
	 */
	public function testDoesNotVaultApplePayWithoutSubscription(): void
	{
		$this->settings->shouldReceive('save_paypal_and_venmo')->andReturn(true);
		$this->settings->shouldReceive('save_card_details')->andReturn(false);
		$this->subscription_helper->shouldReceive('cart_contains_subscription')->andReturn(false);
		$this->subscription_helper->shouldReceive('current_product_is_subscription')->andReturn(false);
		$this->subscription_helper->shouldReceive('order_pay_contains_subscription')->andReturn(false);

		$filter = $this->captured_filter('ppcp_create_order_request_body_data');

		$result = $filter(
			$this->apple_pay_order_data(),
			PayPalGateway::ID,
			array( 'funding_source' => 'apple_pay' )
		);

		$this->assertArrayNotHasKey('attributes', $result['payment_source']['apple_pay']);
	}

	/**
	 * @scenario When wallet vaulting is disabled, Apple Pay must not be vaulted even for a
	 *           subscription.
	 */
	public function testDoesNotVaultApplePayWhenSaveDisabled(): void
	{
		// Gate passes via card saving, but wallet saving is off.
		$this->settings->shouldReceive('save_paypal_and_venmo')->andReturn(false);
		$this->settings->shouldReceive('save_card_details')->andReturn(true);

		$filter = $this->captured_filter('ppcp_create_order_request_body_data');

		$result = $filter(
			$this->apple_pay_order_data(),
			PayPalGateway::ID,
			array( 'funding_source' => 'apple_pay' )
		);

		$this->assertArrayNotHasKey('attributes', $result['payment_source']['apple_pay']);
	}

	private function venmo_order_data(): array
	{
		return array(
			'payment_source' => array(
				'venmo' => array(
					'experience_context' => array( 'return_url' => 'https://example.test' ),
				),
			),
		);
	}

	private function paypal_order_data(): array
	{
		return array(
			'payment_source' => array(
				'paypal' => array(
					'experience_context' => array( 'return_url' => 'https://example.test' ),
				),
			),
		);
	}

	private function stub_pay_now_subscription_order(): void
	{
		$wc_order = Mockery::mock(WC_Order::class);
		$wc_order->allows('get_customer_id')->andReturn(7);
		when('wc_get_order')->justReturn($wc_order);
		when('get_current_user_id')->justReturn(7);

		$this->settings->allows('save_paypal_and_venmo')->andReturn(true);
		$this->settings->allows('save_card_details')->andReturn(false);
		$this->subscription_helper->allows('cart_contains_subscription')->andReturn(false);
		$this->subscription_helper->allows('current_product_is_subscription')->andReturn(false);
		$this->subscription_helper->allows('order_pay_contains_subscription')->andReturn(false);
		$this->subscription_helper->allows('plugin_is_active')->andReturn(true);
		$this->subscription_helper->allows('has_subscription')->with(123)->andReturn(true);
	}

	/**
	 * GIVEN Venmo vaulting is enabled and the cart holds a one-off product
	 * WHEN the order is created with Venmo
	 * THEN no vault attributes are requested, as PayPal rejects vaulting on one-time Venmo purchases
	 */
	public function testDoesNotVaultVenmoWithoutSubscription(): void
	{
		$this->settings->shouldReceive('save_paypal_and_venmo')->andReturn(true);
		$this->settings->shouldReceive('save_card_details')->andReturn(false);
		$this->subscription_helper->shouldReceive('cart_contains_subscription')->andReturn(false);
		$this->subscription_helper->shouldReceive('current_product_is_subscription')->andReturn(false);
		$this->subscription_helper->shouldReceive('order_pay_contains_subscription')->andReturn(false);

		$filter = $this->captured_filter('ppcp_create_order_request_body_data');

		$result = $filter(
			$this->venmo_order_data(),
			PayPalGateway::ID,
			array( 'funding_source' => 'venmo' )
		);

		$this->assertArrayNotHasKey('attributes', $result['payment_source']['venmo']);
	}

	/**
	 * GIVEN the cart contains a subscription
	 * WHEN the order is created with Venmo
	 * THEN the Venmo payment source is vaulted for merchant-initiated renewals
	 */
	public function testVaultsVenmoWhenCartContainsSubscription(): void
	{
		$this->settings->shouldReceive('save_paypal_and_venmo')->andReturn(true);
		$this->settings->shouldReceive('save_card_details')->andReturn(false);
		$this->subscription_helper->shouldReceive('cart_contains_subscription')->andReturn(true);
		$this->subscription_helper->shouldReceive('current_product_is_subscription')->andReturn(false);
		$this->subscription_helper->shouldReceive('order_pay_contains_subscription')->andReturn(false);

		$filter = $this->captured_filter('ppcp_create_order_request_body_data');

		$result = $filter(
			$this->venmo_order_data(),
			PayPalGateway::ID,
			array( 'funding_source' => 'venmo' )
		);

		$vault = $result['payment_source']['venmo']['attributes']['vault'];
		$this->assertSame('ON_SUCCESS', $vault['store_in_vault']);
		$this->assertSame('MERCHANT', $vault['usage_type']);
		$this->assertFalse($vault['permit_multiple_payment_tokens']);
		$this->assertArrayHasKey('experience_context', $result['payment_source']['venmo']);
	}

	/**
	 * GIVEN a customer paying their own existing order that contains a subscription
	 * WHEN the order is created with Venmo
	 * THEN the Venmo payment source is vaulted
	 */
	public function testVaultsVenmoOnPayNowForSubscriptionOrder(): void
	{
		$this->stub_pay_now_subscription_order();

		$filter = $this->captured_filter('ppcp_create_order_request_body_data');

		$result = $filter(
			$this->venmo_order_data(),
			PayPalGateway::ID,
			array(
				'funding_source' => 'venmo',
				'context'        => 'pay-now',
				'order_id'       => '123',
			)
		);

		$vault = $result['payment_source']['venmo']['attributes']['vault'];
		$this->assertSame('ON_SUCCESS', $vault['store_in_vault']);
		$this->assertSame('MERCHANT', $vault['usage_type']);
	}

	/**
	 * GIVEN the cart holds a one-off product
	 * WHEN the order is created with PayPal
	 * THEN the PayPal wallet is still vaulted, as PayPal vaulting does not depend on subscriptions
	 */
	public function testVaultsPayPalWithoutSubscription(): void
	{
		$this->settings->shouldReceive('save_paypal_and_venmo')->andReturn(true);
		$this->settings->shouldReceive('save_card_details')->andReturn(false);
		$this->subscription_helper->shouldReceive('cart_contains_subscription')->andReturn(false);
		$this->subscription_helper->shouldReceive('current_product_is_subscription')->andReturn(false);
		$this->subscription_helper->shouldReceive('order_pay_contains_subscription')->andReturn(false);

		$filter = $this->captured_filter('ppcp_create_order_request_body_data');

		$result = $filter(
			$this->paypal_order_data(),
			PayPalGateway::ID,
			array( 'funding_source' => 'paypal' )
		);

		$vault = $result['payment_source']['paypal']['attributes']['vault'];
		$this->assertSame('ON_SUCCESS', $vault['store_in_vault']);
		$this->assertSame('MERCHANT', $vault['usage_type']);
		$this->assertFalse($vault['permit_multiple_payment_tokens']);
	}

	/**
	 * GIVEN a customer paying their own existing order that contains a subscription
	 * WHEN the order is created with Apple Pay
	 * THEN the Apple Pay payment source is vaulted
	 */
	public function testVaultsApplePayOnPayNowForSubscriptionOrder(): void
	{
		$this->stub_pay_now_subscription_order();

		$filter = $this->captured_filter('ppcp_create_order_request_body_data');

		$result = $filter(
			$this->apple_pay_order_data(),
			PayPalGateway::ID,
			array(
				'funding_source' => 'apple_pay',
				'context'        => 'pay-now',
				'order_id'       => '123',
			)
		);

		$this->assertSame(
			'ON_SUCCESS',
			$result['payment_source']['apple_pay']['attributes']['vault']['store_in_vault']
		);
	}

	private function stub_pay_for_order(int $order_customer_id): void
	{
		$wc_order = Mockery::mock(WC_Order::class);
		$wc_order->allows('get_customer_id')->andReturn($order_customer_id);
		when('wc_get_order')->justReturn($wc_order);

		$this->settings->allows('save_paypal_and_venmo')->andReturn(true);
		$this->settings->allows('save_card_details')->andReturn(false);
		$this->subscription_helper->allows('cart_contains_subscription')->andReturn(false);
		$this->subscription_helper->allows('current_product_is_subscription')->andReturn(false);
		$this->subscription_helper->allows('order_pay_contains_subscription')->andReturn(false);
	}

	public function other_payer_provider(): array
	{
		return array(
			'another logged-in user pays the order' => array(5, 1),
			'a guest pays the order'                => array(5, 0),
			'a logged-in user pays a guest order'   => array(0, 1),
		);
	}

	/**
	 * GIVEN an order that is not paid by its own registered customer
	 * WHEN the PayPal order is created to pay it
	 * THEN no vault attributes are requested, so the payer's account is not bound to the customer
	 *
	 * @dataProvider other_payer_provider
	 */
	public function testDoesNotVaultWhenPayingAnotherUsersOrder(int $order_customer_id, int $current_user_id): void
	{
		when('get_current_user_id')->justReturn($current_user_id);
		$this->stub_pay_for_order($order_customer_id);

		$filter = $this->captured_filter('ppcp_create_order_request_body_data');
		$data   = $this->paypal_order_data();

		$result = $filter(
			$data,
			PayPalGateway::ID,
			array( 'funding_source' => 'paypal', 'order_id' => '123' )
		);

		$this->assertSame($data, $result);
	}

	/**
	 * GIVEN an order that belongs to the registered customer paying it
	 * WHEN the customer creates the PayPal order
	 * THEN vault attributes are still requested
	 */
	public function testVaultsWhenPayingOwnOrder(): void
	{
		when('get_current_user_id')->justReturn(5);
		$this->stub_pay_for_order(5);

		$filter = $this->captured_filter('ppcp_create_order_request_body_data');

		$result = $filter(
			$this->paypal_order_data(),
			PayPalGateway::ID,
			array( 'funding_source' => 'paypal', 'order_id' => '123' )
		);

		$this->assertSame(
			'ON_SUCCESS',
			$result['payment_source']['paypal']['attributes']['vault']['store_in_vault']
		);
	}

	private function captured_after_order_handler(): callable
	{
		$captured_setup   = null;
		$captured_handler = null;

		expectActionAdded('after_setup_theme')
			->once()
			->whenHappen(
				static function ( $callback ) use ( &$captured_setup ) {
					$captured_setup = $callback;
				}
			);

		expectActionAdded('woocommerce_paypal_payments_after_order_processor')
			->once()
			->whenHappen(
				static function ( $callback ) use ( &$captured_handler ) {
					$captured_handler = $callback;
				}
			);

		( new SavePaymentMethodsModule() )->run( $this->container );

		$this->assertIsCallable($captured_setup);
		$captured_setup();
		$this->assertIsCallable($captured_handler);

		return $captured_handler;
	}

	private function vaulted_paypal_order(): Order
	{
		$payment_source = new PaymentSource(
			'paypal',
			(object) array(
				'email_address' => 'buyer@example.com',
				'attributes'    => (object) array(
					'vault' => (object) array(
						'id'       => 'TOKEN-1',
						'customer' => (object) array( 'id' => 'CUST-1' ),
					),
				),
			)
		);

		$order = Mockery::mock(Order::class);
		$order->allows('payment_source')->andReturn($payment_source);

		return $order;
	}

	private function paid_wc_order(): WC_Order
	{
		$wc_order = Mockery::mock(WC_Order::class);
		$wc_order->allows('get_payment_method')->andReturn(PayPalGateway::ID);
		$wc_order->allows('get_customer_id')->andReturn(5);
		$wc_order->allows('get_id')->andReturn(42);

		return $wc_order;
	}

	/**
	 * GIVEN a processed order whose returned vault customer may not be saved for the order's customer
	 * WHEN the after-order handler runs
	 * THEN no WooCommerce payment token is created
	 * AND the order gets a note that the payment method was not saved
	 */
	public function testCreatesNoPaymentTokenWhenVaultCustomerIsRefused(): void
	{
		$this->settings->allows('save_paypal_and_venmo')->andReturn(true);
		$this->settings->allows('save_card_details')->andReturn(false);

		$wc_order = $this->paid_wc_order();
		$wc_order->shouldReceive('add_order_note')
			->once()
			->with('The payment method was not saved for the customer.');
		$this->ownership = Mockery::mock(VaultCustomerOwnership::class);
		$this->ownership->allows('assign_for_order')
			->with($wc_order, 'CUST-1')
			->andThrow(new RuntimeException('refused'));
		$tokens = Mockery::mock(WooCommercePaymentTokens::class);
		$tokens->shouldNotReceive('create_payment_token_paypal');
		$tokens->shouldNotReceive('create_payment_token_venmo');
		$tokens->shouldNotReceive('create_payment_token_card');
		$tokens->shouldNotReceive('create_payment_token_applepay');
		$this->container->allows('get')->with('wc-payment-tokens.wc-payment-tokens')->andReturn($tokens);

		$handler = $this->captured_after_order_handler();
		$handler($wc_order, $this->vaulted_paypal_order());

		$this->addToAssertionCount(1);
	}

	/**
	 * GIVEN a processed order whose returned vault customer may be saved for the order's customer
	 * WHEN the after-order handler runs
	 * THEN a PayPal payment token is created for the order's customer
	 */
	public function testCreatesPaymentTokenWhenVaultCustomerIsAccepted(): void
	{
		$this->settings->allows('save_paypal_and_venmo')->andReturn(true);
		$this->settings->allows('save_card_details')->andReturn(false);

		$wc_order = $this->paid_wc_order();
		$this->ownership = Mockery::mock(VaultCustomerOwnership::class);
		$this->ownership->allows('assign_for_order')->with($wc_order, 'CUST-1');
		$tokens = Mockery::mock(WooCommercePaymentTokens::class);
		$tokens->shouldReceive('create_payment_token_paypal')
			->once()
			->with(5, 'TOKEN-1', 'buyer@example.com');
		$this->container->allows('get')->with('wc-payment-tokens.wc-payment-tokens')->andReturn($tokens);

		$handler = $this->captured_after_order_handler();
		$handler($wc_order, $this->vaulted_paypal_order());

		$this->addToAssertionCount(1);
	}
}
