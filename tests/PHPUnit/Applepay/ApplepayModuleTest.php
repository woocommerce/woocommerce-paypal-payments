<?php
declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\Applepay;

use Mockery;
use WooCommerce\PayPalCommerce\Applepay\Assets\ApplePayButton;
use WooCommerce\PayPalCommerce\Applepay\Helper\AvailabilityNotice;
use WooCommerce\PayPalCommerce\Button\Helper\Context;
use WooCommerce\PayPalCommerce\Settings\Data\SettingsProvider;
use WooCommerce\PayPalCommerce\Settings\DTO\LocationStylingDTO;
use WooCommerce\PayPalCommerce\TestCase;
use WooCommerce\PayPalCommerce\WcSubscriptions\Helper\SubscriptionHelper;
use WooCommerce\PayPalCommerce\Vendor\Psr\Container\ContainerInterface;
use WooCommerce\PayPalCommerce\WcGateway\Helper\Environment;
use function Brain\Monkey\Actions\expectAdded as expectActionAdded;
use function Brain\Monkey\Filters\expectAdded;
use function Brain\Monkey\Functions\when;

/**
 * @covers \WooCommerce\PayPalCommerce\Applepay\ApplepayModule
 */
class ApplepayModuleTest extends TestCase
{
	private $container;
	private $settings;
	private $context;

	public function setUp(): void
	{
		parent::setUp();

		$this->settings = Mockery::mock(SettingsProvider::class);
		$this->context  = Mockery::mock(Context::class);

		$this->container = Mockery::mock(ContainerInterface::class);
		$this->container->shouldReceive('get')->with('settings.settings-provider')->andReturn($this->settings);
		$this->container->shouldReceive('get')->with('button.helper.context')->andReturn($this->context);
	}

	/**
	 * Runs the module and captures the closure registered for
	 * `woocommerce_available_payment_gateways`, so it can be invoked directly in assertions.
	 */
	private function captured_available_payment_gateways_filter(): callable
	{
		$captured = null;

		expectAdded('woocommerce_available_payment_gateways')
			->once()
			->whenHappen(
				static function ( $callback ) use ( &$captured ) {
					$captured = $callback;
				}
			);

		( new ApplepayModule() )->run( $this->container );

		$this->assertIsCallable($captured);

		return $captured;
	}

	/**
	 * @scenario Regression test for PCP-4084. Merchant unchecked "Enable payment methods in
	 *           this location" for Classic Checkout, but Apple Pay is still selected in that
	 *           location's method list. WooCommerce would otherwise keep listing Apple Pay as
	 *           a selectable radio-button gateway; the filter must strip it out.
	 */
	public function testGatewayRemovedWhenLocationDisabledEvenIfMethodSelected(): void
	{
		$filter = $this->captured_available_payment_gateways_filter();

		$this->context->shouldReceive('context')->andReturn('checkout');
		$this->settings->shouldReceive('button_styling')->with('checkout')->andReturn(
			new LocationStylingDTO('classic_checkout', false, array(ApplePayGateway::ID))
		);

		$methods = array( ApplePayGateway::ID => Mockery::mock('WC_Payment_Gateway') );

		$result = $filter($methods);

		$this->assertArrayNotHasKey(ApplePayGateway::ID, $result);
	}

	public function testGatewayKeptWhenLocationEnabledAndMethodSelected(): void
	{
		$filter = $this->captured_available_payment_gateways_filter();

		$this->context->shouldReceive('context')->andReturn('checkout');
		$this->settings->shouldReceive('button_styling')->with('checkout')->andReturn(
			new LocationStylingDTO('classic_checkout', true, array(ApplePayGateway::ID))
		);

		$gateway = Mockery::mock('WC_Payment_Gateway');
		$methods = array( ApplePayGateway::ID => $gateway );

		$result = $filter($methods);

		$this->assertSame($gateway, $result[ApplePayGateway::ID]);
	}

	/**
	 * Runs the module and executes the captured `init` callback against a container where
	 * Apple Pay passes every eligibility, server and availability check.
	 */
	private function run_init_callback(
		bool $sdk_v6_loaded,
		ApplePayButton $button,
		string $subscriptions_mode = ''
	): void {
		$this->container->allows('get')->with('button.subscriptions-mode')
			->andReturn(
				static function () use ( $subscriptions_mode ): string {
					return $subscriptions_mode;
				}
			);

		$environment = Mockery::mock(Environment::class);
		$environment->allows('is_sandbox')->andReturn(false);

		$this->container->allows('get')->with('applepay.eligible')->andReturn(true);
		$this->container->allows('get')->with('applepay.button')->andReturn($button);
		$this->container->allows('get')->with('applepay.availability_notice')
			->andReturn(Mockery::mock(AvailabilityNotice::class)->shouldIgnoreMissing());
		$this->container->allows('get')->with('applepay.server_supported')->andReturn(true);
		$this->container->allows('get')->with('applepay.available')->andReturn(true);
		$this->container->allows('get')->with('settings.environment')->andReturn($environment);
		$this->container->allows('has')->with('sdk-v6.owns-current-page')->andReturn($sdk_v6_loaded);

		when('wp_doing_cron')->justReturn(false);

		$captured = null;
		expectActionAdded('init')
			->once()
			->whenHappen(
				static function ( $callback ) use ( &$captured ) {
					$captured = $callback;
				}
			);

		( new ApplepayModule() )->run($this->container);

		$this->assertIsCallable($captured);
		$captured();
	}

	/**
	 * GIVEN Apple Pay is available and the SDK v6 module is not loaded
	 * WHEN the init callback runs
	 * THEN the merchant validation and the v5 payment sheet AJAX actions are both registered
	 */
	public function testV5PaymentSheetActionsRegisteredWhenSdkV6NotLoaded(): void
	{
		$button = Mockery::mock(ApplePayButton::class)->shouldIgnoreMissing();
		$button->shouldReceive('register_merchant_validation_action')->once();
		$button->shouldReceive('register_v5_payment_sheet_actions')->once();

		$this->run_init_callback(false, $button);

		$this->addToAssertionCount(1);
	}

	public function non_native_subscriptions_mode_provider(): array
	{
		return array(
			'PayPal vaulting mode'               => array( 'vaulting_api' ),
			'PayPal subscriptions disabled mode' => array( 'disable_paypal_subscriptions' ),
			'WooCommerce Subscriptions inactive' => array( '' ),
		);
	}

	/**
	 * GIVEN Apple Pay is available, the SDK v6 module is loaded and subscriptions are not native PayPal Subscriptions
	 * WHEN the init callback runs
	 * THEN the merchant validation action is still registered
	 * AND the v5 payment sheet AJAX actions are not
	 *
	 * @dataProvider non_native_subscriptions_mode_provider
	 */
	public function testOnlyMerchantValidationRegisteredWhenSdkV6LoadedWithoutNativeSubscriptions( string $mode ): void
	{
		$button = Mockery::mock(ApplePayButton::class)->shouldIgnoreMissing();
		$button->shouldReceive('register_merchant_validation_action')->once();
		$button->shouldReceive('register_v5_payment_sheet_actions')->never();

		$this->run_init_callback(true, $button, $mode);

		$this->addToAssertionCount(1);
	}

	/**
	 * GIVEN Apple Pay is available, the SDK v6 module is loaded and the store uses native PayPal Subscriptions
	 * WHEN the init callback runs
	 * THEN the merchant validation and the v5 payment sheet AJAX actions are both registered
	 * AND subscription pages handed back to the v5 stack can create the order
	 */
	public function testV5PaymentSheetActionsRegisteredWhenSdkV6LoadedWithNativeSubscriptions(): void
	{
		$button = Mockery::mock(ApplePayButton::class)->shouldIgnoreMissing();
		$button->shouldReceive('register_merchant_validation_action')->once();
		$button->shouldReceive('register_v5_payment_sheet_actions')->once();

		$this->run_init_callback(true, $button, SubscriptionHelper::SUBSCRIPTION_MODE_VALUE_SUBSCRIPTIONS);

		$this->addToAssertionCount(1);
	}

	public function testGatewayUntouchedOutsideCheckoutContext(): void
	{
		$filter = $this->captured_available_payment_gateways_filter();

		$this->context->shouldReceive('context')->andReturn('product');

		$gateway = Mockery::mock('WC_Payment_Gateway');
		$methods = array( ApplePayGateway::ID => $gateway );

		$result = $filter($methods);

		$this->assertSame($gateway, $result[ApplePayGateway::ID]);
	}
}
