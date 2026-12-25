<?php
declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\SdkV6\Assets;

use Mockery;
use WooCommerce\PayPalCommerce\Applepay\ApplePayGateway;
use WooCommerce\PayPalCommerce\ApiClient\Helper\PartnerAttribution;
use WooCommerce\PayPalCommerce\Assets\AssetGetter;
use WooCommerce\PayPalCommerce\Button\Endpoint\ApproveSubscriptionEndpoint;
use WooCommerce\PayPalCommerce\Button\Endpoint\CreateSubscriptionEndpoint;
use WooCommerce\PayPalCommerce\Button\Endpoint\GetSubscriptionEndpoint;
use WooCommerce\PayPalCommerce\Button\Endpoint\ValidateCheckoutEndpoint;
use WooCommerce\PayPalCommerce\Button\Helper\Context;
use WooCommerce\PayPalCommerce\Button\Helper\DisabledFundingSources;
use WooCommerce\PayPalCommerce\Googlepay\GooglePayGateway;
use WooCommerce\PayPalCommerce\SavePaymentMethods\Endpoint\CreatePaymentToken;
use WooCommerce\PayPalCommerce\SavePaymentMethods\Endpoint\CreatePaymentTokenForGuest;
use WooCommerce\PayPalCommerce\SavePaymentMethods\Endpoint\CreateSetupToken;
use WooCommerce\PayPalCommerce\SdkV6\Blocks\V6PaymentMethod;
use WooCommerce\PayPalCommerce\SdkV6\Endpoint\ClientTokenEndpoint;
use WooCommerce\PayPalCommerce\SdkV6\Helper\ApplePayConfig;
use WooCommerce\PayPalCommerce\SdkV6\Helper\ButtonStyleMapper;
use WooCommerce\PayPalCommerce\SdkV6\Helper\CardFieldStyles;
use WooCommerce\PayPalCommerce\SdkV6\Helper\FastlaneConfig;
use WooCommerce\PayPalCommerce\SdkV6\Helper\GooglePayConfig;
use WooCommerce\PayPalCommerce\SdkV6\Helper\MessagesEligibility;
use WooCommerce\PayPalCommerce\SdkV6\Helper\MessageStyleMapper;
use WooCommerce\PayPalCommerce\Session\Cancellation\CancelView;
use WooCommerce\PayPalCommerce\Session\SessionHandler;
use WooCommerce\PayPalCommerce\TestCase;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\CardButtonGateway;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\CreditCardGateway;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\PayPalGateway;
use WooCommerce\PayPalCommerce\WcGateway\Helper\CardPaymentsConfiguration;
use WooCommerce\PayPalCommerce\WcGateway\Helper\Environment;
use WooCommerce\PayPalCommerce\WcGateway\Helper\SettingsStatus;
use WooCommerce\PayPalCommerce\WcSubscriptions\Helper\FreeTrialSubscriptionHelper;
use WooCommerce\PayPalCommerce\WcSubscriptions\Helper\SubscriptionHelper;
use WC_Payment_Gateway;
use WC_Product;
use WC_Product_Variable;
use WC_Product_Variation;
use function Brain\Monkey\Actions\expectDone;
use function Brain\Monkey\Filters\expectApplied;
use function Brain\Monkey\Functions\expect;
use function Brain\Monkey\Functions\when;

class SdkV6ManagerTest extends TestCase
{
    private $asset_getter;
    private $environment;
    private $style_mapper;
    private $settings_status;
    private $context;
    private $session_handler;
    private $cancel_view;
    private $card_payments_configuration;
    private $subscription_helper;
	private $free_trial_helper;
	private $credit_card_icons;
	private $message_style_mapper;
	private $messages_eligibility;
	private $google_pay_config;
	private $apple_pay_config;
	private $fastlane_config;
	private $card_field_styles;
	private $disabled_funding_sources;

    public function setUp(): void
    {
        parent::setUp();

        $this->asset_getter = Mockery::mock(AssetGetter::class);
        $this->environment = Mockery::mock(Environment::class);
        $this->style_mapper = Mockery::mock(ButtonStyleMapper::class);
        $this->settings_status = Mockery::mock(SettingsStatus::class);
        // script_data() asks for this on every resolved page context.
        $this->settings_status->shouldReceive('is_pay_later_button_enabled_for_location')->andReturn(false)->byDefault();
        $this->context = Mockery::mock(Context::class);
        $this->session_handler = Mockery::mock(SessionHandler::class);
        $this->cancel_view = Mockery::mock(CancelView::class);
        $this->card_payments_configuration = Mockery::mock(CardPaymentsConfiguration::class);
		// script_data() reads this on every call.
		$this->card_payments_configuration->shouldReceive('is_bcdc_enabled')->andReturn(false)->byDefault();
		$this->subscription_helper = Mockery::mock(SubscriptionHelper::class);
        $this->subscription_helper->shouldReceive('cart_contains_subscription')->andReturn(false)->byDefault();
        $this->subscription_helper->shouldReceive('current_product_is_subscription')->andReturn(false)->byDefault();
        $this->subscription_helper->shouldReceive('order_pay_contains_subscription')->andReturn(false)->byDefault();
        $this->subscription_helper->shouldReceive('checkout_subscription_product_allowed')->andReturn(false)->byDefault();
        $this->subscription_helper->shouldReceive('paypal_subscription_id')->andReturn('')->byDefault();
        $this->subscription_helper->shouldReceive('paypal_subscription_variation_from_cart')->andReturn('')->byDefault();
        $this->subscription_helper->shouldReceive('variable_paypal_subscription_variations')->andReturn([])->byDefault();
        $this->subscription_helper->shouldReceive('is_subscription_change_payment')->andReturn(false)->byDefault();
		$this->free_trial_helper = Mockery::mock(FreeTrialSubscriptionHelper::class);
		$this->free_trial_helper->shouldReceive('is_free_trial_cart')->andReturn(false)->byDefault();
		$this->free_trial_helper->shouldReceive('cart_requires_vaulting')->andReturn(false)->byDefault();
		$this->credit_card_icons = [];

		$this->message_style_mapper = Mockery::mock(MessageStyleMapper::class);
		$this->message_style_mapper->shouldReceive('styles_for_location')->andReturn([
			'logoType'     => 'WORDMARK',
			'logoPosition' => 'LEFT',
			'textColor'    => 'BLACK',
			'fontSize'     => '',
		])->byDefault();

		$this->messages_eligibility = Mockery::mock(MessagesEligibility::class);
		$this->messages_eligibility->shouldReceive('is_enabled_for_location')->andReturn(false)->byDefault();
		$this->messages_eligibility->shouldReceive('is_hidden')->andReturn(false)->byDefault();

		$this->context->shouldReceive('location')->andReturn('')->byDefault();

		when('is_admin')->justReturn(false);
		// No viewed product unless a test names one.
		when('wc_get_product')->justReturn(false);

		$this->google_pay_config = Mockery::mock(GooglePayConfig::class);
		$this->google_pay_config->shouldReceive('should_render')->andReturn(false)->byDefault();

		$this->apple_pay_config = Mockery::mock(ApplePayConfig::class);
		$this->apple_pay_config->shouldReceive('should_render')->andReturn(false)->byDefault();
		$this->apple_pay_config->shouldReceive('display_name')->andReturn('Test Store')->byDefault();

		$this->fastlane_config = Mockery::mock(FastlaneConfig::class);
		$this->fastlane_config->shouldReceive('should_render')->andReturn(false)->byDefault();

		$this->card_field_styles = Mockery::mock(CardFieldStyles::class);
		$this->card_field_styles->shouldReceive('overrides')->andReturn([])->byDefault();

		$this->disabled_funding_sources = Mockery::mock(DisabledFundingSources::class);
		$this->disabled_funding_sources->shouldReceive('sources')->andReturn([])->byDefault();

		// Reached unconditionally by script_data()'s Apple Pay validation block.
		when('admin_url')->justReturn('https://example.com/wp-admin/admin-ajax.php');
		when('wp_create_nonce')->justReturn('nonce');
		when('is_user_logged_in')->justReturn(false);
    }

    /**
     * A WC() stub with an empty cart/customer, a payment-gateways registry and
     * a countries service. Defaults to no gateways available, so a scenario
     * that needs one (e.g. CardButtonGateway::ID) names it explicitly, and to
     * an empty shipping-country list, so tests that reach shipping_countries()
     * incidentally (without asserting on it) need no setup of their own.
     */
    private function create_wc_stub(array $available_gateways = []): object
    {
        $payment_gateways = Mockery::mock();
        $payment_gateways->shouldReceive('get_available_payment_gateways')->andReturn($available_gateways)->byDefault();

        $countries = Mockery::mock();
        $countries->shouldReceive('get_shipping_countries')->andReturn([])->byDefault();

        $wc = Mockery::mock();
        $wc->customer = null;
        $wc->cart = null;
        $wc->countries = $countries;
        $wc->shouldReceive('payment_gateways')->andReturn($payment_gateways)->byDefault();

        return $wc;
    }

    /**
     * A WC_Product stub carrying the given virtual/downloadable flags, used to
     * probe the product-page branch of the wallet shipping check.
     */
    private function create_product_stub(bool $is_virtual, bool $is_downloadable): object
    {
        $product = Mockery::mock(\WC_Product::class);
        $product->shouldReceive('is_virtual')->andReturn($is_virtual);
        $product->shouldReceive('is_downloadable')->andReturn($is_downloadable);
        // pay_later_product_context() reads the price on every product page.
        $product->shouldReceive('get_price')->with('raw')->andReturn('10.00')->byDefault();

        return $product;
    }

    /**
     * @param bool[] $variation_stock In-stock flag of each available variation (variable products only).
     */
    private function create_product(string $type, bool $in_stock, array $variation_stock = [], bool $purchasable = true): object
    {
        $class = 'variable' === $type ? WC_Product_Variable::class : WC_Product::class;

        $product = Mockery::mock($class);
        $product->shouldReceive('is_type')
            ->andReturnUsing(static fn($types): bool => in_array($type, (array) $types, true));
        $product->shouldReceive('is_purchasable')->andReturn($purchasable);
        $product->shouldReceive('is_in_stock')->andReturn($in_stock);
        $product->shouldReceive('needs_shipping')->andReturn(false)->byDefault();

        if ('variable' === $type) {
            $variations = array_map(
                static function (bool $variation_in_stock): WC_Product_Variation {
                    $variation = Mockery::mock(WC_Product_Variation::class);
                    $variation->shouldReceive('is_in_stock')->andReturn($variation_in_stock);

                    return $variation;
                },
                $variation_stock
            );
            $product->shouldReceive('get_available_variations')->andReturn($variations);
        }

        return $product;
    }

    /**
     * Stubs the collaborators and WP functions that script_data() always
     * touches, so a test only has to set up what it is actually verifying.
     */
    private function stub_common_script_data_dependencies(): void
    {
        $this->context->shouldReceive('context')->andReturn('checkout')->byDefault();
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false)->byDefault();
        $this->card_payments_configuration->shouldReceive('gateway_title')->andReturn('Credit Card')->byDefault();
        $this->card_payments_configuration->shouldReceive('show_name_on_card')->andReturn('no')->byDefault();

        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(false)->byDefault();
        $this->session_handler->shouldReceive('order')->andReturn(null)->byDefault();
        $this->context->shouldReceive('is_paypal_continuation')->andReturn(false)->byDefault();
        $this->environment->shouldReceive('is_sandbox')->andReturn(false)->byDefault();
        $this->style_mapper->shouldReceive('styles_for_context')
            ->andReturn(['colorClass' => 'paypal-gold', 'borderRadius' => '24px'])
            ->byDefault();

        when('WC')->justReturn($this->create_wc_stub());
        when('wc_get_base_location')->justReturn(['country' => 'US']);
        when('get_woocommerce_currency')->justReturn('USD');
        when('get_locale')->justReturn('en_US');
        when('is_product')->justReturn(false);
        when('rest_url')->justReturn('https://example.com/wp-json/wc/store/v1/cart');
        when('wc_get_checkout_url')->justReturn('https://example.com/checkout');
    }

    private function createTestee(array $credit_card_icons = [], bool $card_vaulting_enabled = true, string $merchant_country = 'US', bool $final_review_enabled = false, string $three_d_secure_contingency = 'SCA_WHEN_REQUIRED', ?callable $get_subscriptions_mode = null, bool $wcs_plugin_active = false, array $pay_now_contexts = ['checkout', 'pay-now'], string $bn_code = 'Woo_PPCP', bool $early_checkout_validation = false, ?callable $saved_payment_methods_data = null): SdkV6Manager
    {
        $class_name = $wcs_plugin_active ? TestableSdkV6ManagerWithWcsActive::class : SdkV6Manager::class;

        return new $class_name(
            $this->asset_getter,
            '1.0.0',
            $this->environment,
            $this->style_mapper,
            $this->settings_status,
            $this->context,
            $this->session_handler,
            $this->cancel_view,
            $final_review_enabled,
            false,
            $this->card_payments_configuration,
	        $card_vaulting_enabled,
	        $this->subscription_helper,
	        $this->free_trial_helper,
	        $get_subscriptions_mode ?? static fn (): string => SubscriptionHelper::SUBSCRIPTION_MODE_VALUE_VAULTING,
	        $three_d_secure_contingency,
	        $credit_card_icons,
	        $this->message_style_mapper,
	        $this->messages_eligibility,
	        $merchant_country,
	        $this->google_pay_config,
	        $this->apple_pay_config,
	        $this->fastlane_config,
	        $this->card_field_styles,
	        $this->disabled_funding_sources,
	        $pay_now_contexts,
	        Mockery::mock(PartnerAttribution::class, ['get_bn_code' => $bn_code]),
	        $early_checkout_validation,
	        $saved_payment_methods_data
        );
    }

    private function subscriptions_mode_testee(bool $early_checkout_validation = false): SdkV6Manager
    {
        return $this->createTestee(
            [],
            true,
            'US',
            false,
            'SCA_WHEN_REQUIRED',
            static fn (): string => SubscriptionHelper::SUBSCRIPTION_MODE_VALUE_SUBSCRIPTIONS,
            false,
            ['checkout', 'pay-now'],
            'Woo_PPCP',
            $early_checkout_validation
        );
    }

    /**
     * Describes what the page holds for native PayPal Subscriptions.
     *
     * @param array{
     *     cart?: bool,
     *     product?: bool,
     *     order_pay?: bool,
     *     allowed?: bool,
     *     id?: string,
     *     variations?: array
     * } $state cart: the cart holds a subscription; product: the viewed product is one;
     *          order_pay: the order being paid holds one; allowed: the cart may check out
     *          the subscription; id and variations: the PayPal plans of the viewed product.
     */
    private function stub_native_subscription_page(array $state): void
    {
        $this->subscription_helper->shouldReceive('cart_contains_subscription')->andReturn($state['cart'] ?? false);
        $this->subscription_helper->shouldReceive('current_product_is_subscription')->andReturn($state['product'] ?? false);
        $this->subscription_helper->shouldReceive('order_pay_contains_subscription')->andReturn($state['order_pay'] ?? false);
        $this->subscription_helper->shouldReceive('checkout_subscription_product_allowed')->andReturn($state['allowed'] ?? false);
        $this->subscription_helper->shouldReceive('paypal_subscription_id')->andReturn($state['id'] ?? '');
        $this->subscription_helper->shouldReceive('variable_paypal_subscription_variations')
            ->andReturn($state['variations'] ?? []);
    }

    private function stub_cart_needing_payment(): void
    {
        $cart = Mockery::mock();
        $cart->shouldReceive('needs_payment')->andReturn(true);
        when('WC')->justReturn((object) ['cart' => $cart]);
    }

    private function stubScriptDataBaseline(string $page_context, string $location): void
    {
        $this->context->shouldReceive('context')->andReturn($page_context);
        $this->context->shouldReceive('location')->andReturn($location);
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->card_payments_configuration->shouldReceive('gateway_title')->andReturn('Credit Card');
        $this->card_payments_configuration->shouldReceive('show_name_on_card')->andReturn('no');
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(false);
        $this->session_handler->shouldReceive('order')->andReturn(null);
        $this->context->shouldReceive('is_paypal_continuation')->andReturn(false);
        $this->environment->shouldReceive('is_sandbox')->andReturn(false);
        $this->style_mapper->shouldReceive('styles_for_context')
            ->andReturn(['colorClass' => 'paypal-gold', 'borderRadius' => '24px']);

        when('WC')->justReturn($this->create_wc_stub());
        when('wc_get_base_location')->justReturn(['country' => 'US']);
        when('get_woocommerce_currency')->justReturn('USD');
        when('get_locale')->justReturn('en_US');
        when('is_product')->justReturn(false);
        when('rest_url')->justReturn('https://example.com/wp-json/wc/store/v1/cart');
        when('wp_create_nonce')->justReturn('nonce');
        when('wc_get_checkout_url')->justReturn('https://example.com/checkout');
    }

    public function tearDown(): void
    {
        global $wp;
        $wp = null;
        unset($_GET['key']);
        unset($GLOBALS['post']);

        parent::tearDown();
    }

    /**
     * GIVEN the buyer is on a page context where card fields could render
     * WHEN checking whether the v6 Advanced Card Fields should render
     * THEN the result depends on both the page context and the ACDC configuration
     *
     * @dataProvider card_fields_enablement_provider
     */
    public function testIsCardFieldsEnabled(string $page_context, bool $acdc_enabled, bool $expected): void
    {
        $this->context->shouldReceive('context')->andReturn($page_context);
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn($acdc_enabled);

        $testee = $this->createTestee();

        $this->assertSame($expected, $testee->is_card_fields_enabled());
    }

    public function card_fields_enablement_provider(): array
    {
        return [
            'checkout-block with ACDC enabled renders card fields' => ['checkout-block', true, true],
            'classic checkout with ACDC enabled renders card fields' => ['checkout', true, true],
            'checkout-block with ACDC disabled does not render card fields' => ['checkout-block', false, false],
            'classic checkout with ACDC disabled does not render card fields' => ['checkout', false, false],
            'cart-block is never eligible for card fields' => ['cart-block', true, false],
            'product page is never eligible for card fields' => ['product', true, false],
            'pay-now with ACDC enabled renders card fields' => ['pay-now', true, true],
            'pay-now with ACDC disabled does not render card fields' => ['pay-now', false, false],
        ];
    }

    /**
     * GIVEN a merchant with smart buttons enabled for every location
     * WHEN determining which locations should render on the current page
     * THEN the cart and checkout wallet buttons are suppressed whenever the cart
     *      does not need payment (e.g. a $0 order from a full-value coupon)
     * AND the product, pay-now and mini-cart locations render regardless of the cart's payment
     *     status, since pay-now is driven by an existing WC order rather than the cart, and the
     *     mini-cart checks the cart when its wrapper prints
     *
     * AND determine_render_places() does not call Context::init_context() itself — that
     *     initialization now happens once in SdkV6Module's 'wp' callback, before both the
     *     button and message hook registrars run, so neither registrar depends on the other
     *     running first to trip it as a side effect. Reintroducing the call here would restore
     *     that ordering coupling.
     *
     * @dataProvider render_places_needs_payment_provider
     */
    public function testDetermineRenderPlacesGatedByCartNeedsPayment(?bool $cart_needs_payment, array $expected): void
    {
        $this->context->shouldReceive('init_context')->never();
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(true);

        if (null === $cart_needs_payment) {
            when('WC')->justReturn((object) ['cart' => null]);
        } else {
            $cart = Mockery::mock();
            $cart->shouldReceive('needs_payment')->andReturn($cart_needs_payment);
            when('WC')->justReturn((object) ['cart' => $cart]);
        }

        $testee = $this->createTestee();

        $this->assertSame($expected, $testee->determine_render_places());
    }

    public function render_places_needs_payment_provider(): array
    {
        return [
            'cart needing payment enables cart, checkout and mini-cart' => [
                true,
                ['product' => true, 'cart' => true, 'checkout' => true, 'pay-now' => true, 'mini-cart' => true],
            ],
            'zero-total cart not needing payment suppresses checkout only' => [
                false,
                ['product' => true, 'cart' => true, 'checkout' => false, 'pay-now' => true, 'mini-cart' => true],
            ],
            'no cart present is treated as needing payment' => [
                null,
                ['product' => true, 'cart' => true, 'checkout' => true, 'pay-now' => true, 'mini-cart' => true],
            ],
        ];
    }

    /**
     * GIVEN a subscription cart on a free trial ($0 today), which therefore needs no
     *       one-time payment
     * WHEN determining which locations should render on the current page
     * THEN the checkout still renders, because it must offer the PayPal
     *      save-without-purchase button for the vaulted token backing the future
     *      recurring payment
     * AND the cart and mini-cart follow their settings alone, since their wrappers
     *     check the cart when they print
     * AND a $0 cart that is NOT a free trial (e.g. a full-value coupon) keeps the
     *     checkout suppressed too, same as before the fix
     *
     * @dataProvider free_trial_checkout_provider
     */
    public function testDetermineRenderPlacesCheckoutOnFreeTrialCart(bool $needs_payment, bool $is_free_trial_cart, bool $expected_checkout): void
    {
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(true);
        $this->free_trial_helper->shouldReceive('is_free_trial_cart')->andReturn($is_free_trial_cart);

        $cart = Mockery::mock();
        $cart->shouldReceive('needs_payment')->andReturn($needs_payment);
        when('WC')->justReturn((object) ['cart' => $cart]);

        $testee = $this->createTestee();
        $result = $testee->determine_render_places();

        $this->assertSame($expected_checkout, $result['checkout']);
        $this->assertTrue($result['cart']);
        $this->assertTrue($result['mini-cart']);
    }

    /**
     * GIVEN the cart was determined to need payment when the render places were determined
     * WHEN the cart total changes (e.g. free shipping selected via AJAX) and the cart
     *      button wrapper is rendered afterwards
     * THEN the wrapper prints when the cart still needs payment at render time
     * AND nothing prints when the cart needs no payment, e.g. a $0 total
     *
     * @dataProvider cart_wrapper_provider
     */
    public function testRenderCartWrapperFollowsCartStateAtRenderTime(bool $needs_payment_at_render, string $expected_output): void
    {
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(true);

        $needs_payment = true;
        $cart          = Mockery::mock();
        $cart->shouldReceive('needs_payment')->andReturnUsing(static function () use (&$needs_payment): bool {
            return $needs_payment;
        });
        when('WC')->justReturn((object) ['cart' => $cart]);

        $testee = $this->createTestee();
        $places = $testee->determine_render_places();

        $needs_payment = $needs_payment_at_render;
        $testee->render_cart_wrapper();

        $this->assertTrue($places['cart']);
        $this->expectOutputString($expected_output);
    }

    public function cart_wrapper_provider(): array
    {
        return [
            'cart that needs payment at render time prints the wrapper' => [
                true,
                '<div class="ppc-button-wrapper"><div id="' . SdkV6Manager::WRAPPER_ID . '"></div></div>',
            ],
            'zero-total cart at render time prints nothing' => [
                false,
                '',
            ],
        ];
    }

    /**
     * GIVEN the cart was empty (needing no payment) when the render places were determined
     * WHEN the cart changes and the mini-cart button wrapper is rendered afterwards
     * THEN the wrapper prints when the cart needs payment at render time
     * AND nothing prints when the cart still needs no payment, e.g. a $0 cart
     *
     * @dataProvider mini_cart_wrapper_provider
     */
    public function testRenderMiniCartWrapperFollowsCartStateAtRenderTime(bool $needs_payment_at_render, string $expected_output): void
    {
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(true);

        $needs_payment = false;
        $cart          = Mockery::mock();
        $cart->shouldReceive('needs_payment')->andReturnUsing(static function () use (&$needs_payment): bool {
            return $needs_payment;
        });
        when('WC')->justReturn((object) ['cart' => $cart]);

        $testee = $this->createTestee();
        $places = $testee->determine_render_places();

        $needs_payment = $needs_payment_at_render;
        $testee->render_mini_cart_wrapper();

        $this->assertTrue($places['mini-cart']);
        $this->expectOutputString($expected_output);
    }

    public function mini_cart_wrapper_provider(): array
    {
        return [
            'cart that needs payment at render time prints the wrapper' => [
                true,
                '<p class="woocommerce-mini-cart__buttons buttons"><span id="' . SdkV6Manager::MINI_CART_WRAPPER_ID . '"></span></p>',
            ],
            'zero-total cart at render time prints nothing' => [
                false,
                '',
            ],
        ];
    }

    /**
     * GIVEN the buyer is on the Block Checkout page
     * AND the checkout buttons, card fields, Fastlane and Checkout Pay Later messaging are all off
     * AND the Mini Cart buttons are on
     * WHEN checking whether the block payment method is active
     * THEN it is active, so the PayPal payment row and the continuation review keep working
     */
    public function testBlockPaymentMethodStaysActiveOnCheckoutBlockWhenOnlyMiniCartButtonsAreOn(): void
    {
        $this->context->shouldReceive('context')->andReturn('checkout-block');
        $this->context->shouldReceive('location')->andReturn('checkout-block');
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->card_payments_configuration->shouldReceive('is_bcdc_enabled')->andReturn(false);
        $this->fastlane_config->shouldReceive('should_render')->andReturn(false);
        $this->messages_eligibility->shouldReceive('is_enabled_for_location')->andReturn(false);
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')
            ->andReturnUsing(static fn (string $location): bool => 'mini-cart' === $location);

        $payment_method = new V6PaymentMethod(
            $this->createTestee(),
            $this->asset_getter,
            '1.0.0',
            Mockery::mock(PayPalGateway::class),
            Mockery::mock(CreditCardGateway::class),
            null,
            null,
            ''
        );

        $this->assertTrue($payment_method->is_active());
    }

    /**
     * GIVEN a page and the set of smart button locations the merchant enabled
     * WHEN the SDK bootstrap data is generated
     * THEN buttons_enabled is true only when the page's own location has smart buttons on
     * AND it is false when only another location, such as the mini-cart, has them on
     * AND it is false on a page with no page context
     *
     * @dataProvider buttons_enabled_provider
     */
    public function testScriptDataButtonsEnabledFollowsThePagesOwnLocation(string $page_context, array $enabled_locations, bool $expected): void
    {
        $this->stub_common_script_data_dependencies();
        $this->context->shouldReceive('context')->andReturn($page_context);
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')
            ->andReturnUsing(static function (string $location) use ($enabled_locations): bool {
                return in_array($location, $enabled_locations, true);
            });

        $data = $this->createTestee()->script_data();

        $this->assertSame($expected, $data['buttons_enabled']);
    }

    public function buttons_enabled_provider(): array
    {
        return [
            'checkout page with checkout buttons on'              => ['checkout', ['checkout'], true],
            'checkout page with only mini cart buttons on'        => ['checkout', ['mini-cart'], false],
            'checkout page with checkout buttons off'             => ['checkout', [], false],
            'cart block page with only mini cart buttons on'      => ['cart-block', ['mini-cart'], false],
            'page without context even with mini cart buttons on' => ['', ['mini-cart', 'checkout', 'cart'], false],
        ];
    }

    public function free_trial_checkout_provider(): array
    {
        return [
            'free-trial cart needing no payment still enables checkout' => [false, true, true],
            'zero-total non-free-trial cart keeps checkout suppressed'  => [false, false, false],
            'ordinary cart needing payment enables checkout regardless of free trial' => [true, false, true],
        ];
    }

    /**
     * GIVEN the mini-cart smart button location is enabled sitewide
     * WHEN checking whether the v6 SDK should load on a page with no matching page context
     *      (e.g. the shop or home page, where a block Mini-Cart may still appear)
     * THEN the SDK loads sitewide purely because the mini-cart location is enabled,
     *      without requiring the classic mini-cart widget to be active
     */
    public function testShouldLoadSitewideWhenMiniCartEnabledRegardlessOfWidget(): void
    {
        $this->context->shouldReceive('context')->andReturn('');
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')
            ->with('mini-cart')
            ->andReturn(true);

        $testee = $this->createTestee();

        $this->assertTrue($testee->should_load_on_current_page());
    }

    /**
     * GIVEN the mini-cart smart button location is disabled, the page has no matching
     *       context, and Pay Later messaging is explicitly ineligible for the resolved
     *       (empty) location
     * WHEN checking whether the v6 SDK should load on the current page
     * THEN the SDK does not load
     */
    public function testShouldNotLoadWhenMiniCartDisabledAndNoMatchingPageContext(): void
    {
        $this->context->shouldReceive('context')->andReturn('');
        $this->context->shouldReceive('location')->andReturn('');
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')
            ->with('mini-cart')
            ->andReturn(false);
        $this->messages_eligibility->shouldReceive('is_enabled_for_location')->with('')->andReturn(false);

        $testee = $this->createTestee();

        $this->assertFalse($testee->should_load_on_current_page());
    }

    /**
     * GIVEN native PayPal Subscriptions mode is active and the page holds a subscription
     *       that the buyer may not check out with PayPal
     * WHEN checking whether the v6 SDK should load on the current page
     * THEN the SDK loads like on any other page, since v6 handles every native subscription page
     *
     * @dataProvider native_subscription_pages_provider
     */
    public function testShouldLoadOnNativeSubscriptionPages(string $page_context, array $state): void
    {
        $this->context->shouldReceive('context')->andReturn($page_context);
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(true);
        $this->stub_native_subscription_page($state);

        $testee = $this->subscriptions_mode_testee();

        $this->assertTrue($testee->should_load_on_current_page());
    }

    public function native_subscription_pages_provider(): array
    {
        return [
            'classic checkout with a subscription in the cart' => ['checkout', ['cart' => true]],
            'classic cart with a subscription in the cart'     => ['cart', ['cart' => true]],
            'checkout block with a subscription in the cart'   => ['checkout-block', ['cart' => true]],
            'cart block with a subscription in the cart'       => ['cart-block', ['cart' => true]],
            'product page of a subscription without a plan'    => ['product', ['product' => true]],
            'pay-for-order page of a subscription order'       => ['pay-now', ['order_pay' => true]],
        ];
    }

    /**
     * GIVEN native PayPal Subscriptions mode is active but no subscription is present in the
     *      current product, cart or pay-for-order context
     * WHEN checking whether the v6 SDK should load on the current page
     * THEN the SDK follows the normal button location gating
     */
    public function testShouldLoadWhenSubscriptionsModeActiveButNoSubscriptionPresent(): void
    {
        $this->context->shouldReceive('context')->andReturn('checkout');
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(true);

        $testee = $this->createTestee(
            [],
            true,
            'US',
            false,
            'SCA_WHEN_REQUIRED',
            static fn (): string => SubscriptionHelper::SUBSCRIPTION_MODE_VALUE_SUBSCRIPTIONS
        );

        $this->assertTrue($testee->should_load_on_current_page());
    }

    /**
     * GIVEN the merchant uses the vaulting subscriptions mode (not native PayPal Subscriptions)
     *      and the cart carries a subscription
     * WHEN checking whether the v6 SDK should load on the current page
     * THEN the SDK is not forced off, since v6 can carry a vaulted subscription itself
     */
    public function testShouldLoadWhenVaultingModeWithSubscriptionInCart(): void
    {
        $this->context->shouldReceive('context')->andReturn('checkout');
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(true);
        $this->subscription_helper->shouldReceive('cart_contains_subscription')->andReturn(true);

        $testee = $this->createTestee(
            [],
            true,
            'US',
            false,
            'SCA_WHEN_REQUIRED',
            static fn (): string => SubscriptionHelper::SUBSCRIPTION_MODE_VALUE_VAULTING
        );

        $this->assertTrue($testee->should_load_on_current_page());
    }

    /**
     * GIVEN native PayPal Subscriptions mode is active with smart buttons enabled everywhere
     * WHEN determining which locations should render on a page holding a subscription
     * THEN a location the buyer may not check out the subscription in renders no button
     * AND the other locations keep their normal answer
     * AND block pages leave the render locations to the block bundle
     *
     * @dataProvider native_subscription_places_provider
     */
    public function testDetermineRenderPlacesFollowsNativeSubscriptionAllowance(string $page_context, array $state, array $expected): void
    {
        $this->context->shouldReceive('context')->andReturn($page_context);
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(true);
        $this->stub_native_subscription_page($state);
        $this->stub_cart_needing_payment();

        $this->assertSame($expected, $this->subscriptions_mode_testee()->determine_render_places());
    }

    public function native_subscription_places_provider(): array
    {
        $all_on = ['product' => true, 'cart' => true, 'checkout' => true, 'pay-now' => true, 'mini-cart' => true];

        return [
            'product with a plan on the product renders'              => ['product', ['product' => true, 'id' => 'P-PRODUCT'], $all_on],
            'product with a plan on one variation renders'            => ['product', ['product' => true, 'variations' => [['subscription_plan' => ''], ['subscription_plan' => 'P-VARIATION']]], $all_on],
            'product without any plan renders nothing'                => ['product', ['product' => true], array_merge($all_on, ['product' => false])],
            'product whose variations have no plan renders nothing'   => ['product', ['product' => true, 'variations' => [['subscription_plan' => ''], []]], array_merge($all_on, ['product' => false])],
            'cart with an allowed subscription renders'               => ['cart', ['cart' => true, 'allowed' => true], $all_on],
            'cart with a disallowed subscription renders nothing'     => ['cart', ['cart' => true], array_merge($all_on, ['cart' => false, 'mini-cart' => false])],
            'checkout with an allowed subscription renders'           => ['checkout', ['cart' => true, 'allowed' => true], $all_on],
            'checkout with a disallowed subscription renders nothing' => ['checkout', ['cart' => true], array_merge($all_on, ['checkout' => false, 'mini-cart' => false])],
            'pay-for-order of a subscription renders nothing'         => ['pay-now', ['order_pay' => true], array_merge($all_on, ['pay-now' => false])],
            'cart block with a disallowed subscription only turns the mini-cart off' => ['cart-block', ['cart' => true], array_merge($all_on, ['mini-cart' => false])],
            'checkout block with an allowed subscription changes nothing' => ['checkout-block', ['cart' => true, 'allowed' => true], $all_on],
        ];
    }

    /**
     * GIVEN native PayPal Subscriptions mode is active and the cart is a free trial that needs
     *       no payment today
     * WHEN determining which locations should render on the cart page
     * THEN the cart and mini-cart render when the subscription may be checked out, because a
     *      native subscription pays its plan rather than the zero cart total
     * AND they stay off when it may not
     *
     * @dataProvider free_trial_native_subscription_provider
     */
    public function testDetermineRenderPlacesIgnoresZeroTotalForNativeSubscription(bool $allowed): void
    {
        $this->context->shouldReceive('context')->andReturn('cart');
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(true);
        $this->free_trial_helper->shouldReceive('is_free_trial_cart')->andReturn(true);
        $this->stub_native_subscription_page(['cart' => true, 'allowed' => $allowed]);

        $cart = Mockery::mock();
        $cart->shouldReceive('needs_payment')->andReturn(false);
        when('WC')->justReturn((object) ['cart' => $cart]);

        $places = $this->subscriptions_mode_testee()->determine_render_places();

        $this->assertSame($allowed, $places['cart']);
        $this->assertSame($allowed, $places['mini-cart']);
    }

    public function free_trial_native_subscription_provider(): array
    {
        return [
            'allowed subscription renders despite the zero total' => [true],
            'disallowed subscription renders nothing'             => [false],
        ];
    }

    /**
     * GIVEN the merchant uses the vaulting subscriptions mode and the cart carries a subscription
     * WHEN the cart button wrapper is rendered on the cart page with a zero total
     * THEN nothing is printed, since the subscription is not native and the zero-total rule applies
     */
    public function testRenderCartWrapperPrintsNothingForZeroTotalCartOutsideSubscriptionsMode(): void
    {
        $this->context->shouldReceive('context')->andReturn('cart');
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(true);
        $this->stub_native_subscription_page(['cart' => true, 'allowed' => true]);

        $cart = Mockery::mock();
        $cart->shouldReceive('needs_payment')->andReturn(false);
        when('WC')->justReturn((object) ['cart' => $cart]);

        $this->createTestee()->render_cart_wrapper();

        $this->expectOutputString('');
    }

    /**
     * GIVEN native PayPal Subscriptions mode is active on the cart page and the cart total is zero
     * WHEN the cart button wrapper is rendered
     * THEN the wrapper prints when the subscription may be checked out, because a native
     *      subscription pays its plan rather than the zero cart total
     * AND nothing prints when it may not
     *
     * @dataProvider free_trial_native_subscription_provider
     */
    public function testRenderCartWrapperFollowsNativeSubscriptionAllowanceDespiteZeroTotal(bool $allowed): void
    {
        $this->context->shouldReceive('context')->andReturn('cart');
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(true);
        $this->stub_native_subscription_page(['cart' => true, 'allowed' => $allowed]);

        $cart = Mockery::mock();
        $cart->shouldReceive('needs_payment')->andReturn(false);
        when('WC')->justReturn((object) ['cart' => $cart]);

        $this->subscriptions_mode_testee()->render_cart_wrapper();

        $this->expectOutputString(
            $allowed ? '<div class="ppc-button-wrapper"><div id="' . SdkV6Manager::WRAPPER_ID . '"></div></div>' : ''
        );
    }

    /**
     * GIVEN native PayPal Subscriptions mode is active on the page of a subscription product
     *       that has a PayPal plan but cannot be bought, e.g. because it is out of stock
     * WHEN determining which locations should render
     * THEN the product location renders no button
     * AND the SDK bootstrap data maps the native product subscription to false
     */
    public function testUnsupportedNativeSubscriptionProductRendersNoButton(): void
    {
        $this->stub_common_script_data_dependencies();
        $this->context->shouldReceive('context')->andReturn('product');
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(true);
        $this->stub_native_subscription_page(['product' => true, 'id' => 'P-PRODUCT']);

        $product = $this->create_product('subscription', false);
        $product->shouldReceive('get_price')->with('raw')->andReturn('10.00');
        when('wc_get_product')->justReturn($product);
        when('wc_get_price_including_tax')->justReturn(10.0);
        when('wc_shipping_enabled')->justReturn(false);

        $testee = $this->subscriptions_mode_testee();

        $this->assertFalse($testee->determine_render_places()['product']);
        $this->assertSame(['product' => false], $testee->script_data()['native_subscription']);
    }

    /**
     * GIVEN native PayPal Subscriptions mode is active on a page with a plan, but the smart
     *       button is disabled for the page's location
     * WHEN determining which locations should render
     * THEN that location renders nothing, since the location setting still applies
     */
    public function testDetermineRenderPlacesKeepsLocationSettingForAllowedNativeSubscription(): void
    {
        $this->context->shouldReceive('context')->andReturn('cart');
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')
            ->andReturnUsing(static fn (string $location): bool => 'cart' !== $location);
        $this->stub_native_subscription_page(['cart' => true, 'allowed' => true]);
        $this->stub_cart_needing_payment();

        $places = $this->subscriptions_mode_testee()->determine_render_places();

        $this->assertFalse($places['cart']);
        $this->assertTrue($places['mini-cart']);
    }

    /**
     * GIVEN a page and what it holds for native PayPal Subscriptions
     * WHEN the SDK bootstrap data is generated
     * THEN native_subscription maps each native context to whether its subscription button may
     *      render, the mini-cart included whenever the cart holds a subscription
     * AND it is empty when the merchant does not use the PayPal Subscriptions API mode
     *
     * @dataProvider script_data_native_subscription_provider
     */
    public function testScriptDataNativeSubscriptionMapsContextsToAllowance(bool $subscriptions_mode, string $page_context, array $state, array $expected): void
    {
        $this->stub_common_script_data_dependencies();
        $this->context->shouldReceive('context')->andReturn($page_context);
        $this->stub_native_subscription_page($state);

        $testee = $subscriptions_mode
            ? $this->subscriptions_mode_testee()
            : $this->createTestee();
        $data = $testee->script_data();

        $this->assertSame($expected, $data['native_subscription']);
    }

    public function script_data_native_subscription_provider(): array
    {
        return [
            'cart with an allowed subscription'              => [true, 'cart', ['cart' => true, 'allowed' => true], ['cart' => true, 'mini-cart' => true]],
            'cart with a disallowed subscription'            => [true, 'cart', ['cart' => true], ['cart' => false, 'mini-cart' => false]],
            'checkout with an allowed subscription'          => [true, 'checkout', ['cart' => true, 'allowed' => true], ['checkout' => true, 'mini-cart' => true]],
            'checkout with a disallowed subscription'        => [true, 'checkout', ['cart' => true], ['checkout' => false, 'mini-cart' => false]],
            'cart block with an allowed subscription'        => [true, 'cart-block', ['cart' => true, 'allowed' => true], ['cart-block' => true, 'mini-cart' => true]],
            'checkout block with a disallowed subscription'  => [true, 'checkout-block', ['cart' => true], ['checkout-block' => false, 'mini-cart' => false]],
            'page without context still maps the mini-cart'  => [true, '', ['cart' => true, 'allowed' => true], ['mini-cart' => true]],
            'cart without a subscription'                    => [true, 'cart', [], []],
            'vaulting mode even with a subscription'         => [false, 'cart', ['cart' => true, 'allowed' => true], []],
        ];
    }

    /**
     * GIVEN the early checkout validation setting on or off
     * WHEN the SDK bootstrap data is generated
     * THEN early_validation carries that setting
     *
     * @dataProvider early_validation_provider
     */
    public function testScriptDataEarlyValidationFollowsSetting(bool $enabled): void
    {
        $this->stub_common_script_data_dependencies();

        $testee = $this->createTestee([], true, 'US', false, 'SCA_WHEN_REQUIRED', null, false, ['checkout', 'pay-now'], 'Woo_PPCP', $enabled);
        $data   = $testee->script_data();

        $this->assertSame($enabled, $data['early_validation']);
    }

    public function early_validation_provider(): array
    {
        return [
            'enabled'  => [true],
            'disabled' => [false],
        ];
    }

    /**
     * GIVEN the SDK bootstrap data for a checkout page
     * WHEN it is generated
     * THEN the ajax payload carries the create-subscription, approve-subscription,
     *      get-subscription and validate-checkout endpoints, each with its own nonce
     */
    public function testScriptDataIncludesSubscriptionAndValidationAjaxEndpoints(): void
    {
        $this->stub_common_script_data_dependencies();
        when('wp_create_nonce')->alias(static fn (string $action) => 'nonce-' . $action);

        $data = $this->createTestee()->script_data();

        $expected = [
            'create_subscription'  => [CreateSubscriptionEndpoint::ENDPOINT, CreateSubscriptionEndpoint::nonce()],
            'approve_subscription' => [ApproveSubscriptionEndpoint::ENDPOINT, ApproveSubscriptionEndpoint::nonce()],
            'get_subscription'     => [GetSubscriptionEndpoint::ENDPOINT, GetSubscriptionEndpoint::nonce()],
            'validate_checkout'    => [ValidateCheckoutEndpoint::ENDPOINT, ValidateCheckoutEndpoint::nonce()],
        ];
        foreach ($expected as $key => [$endpoint, $nonce_action]) {
            $this->assertSame($endpoint, $data['ajax'][$key]['endpoint']);
            $this->assertSame('nonce-' . $nonce_action, $data['ajax'][$key]['nonce']);
        }
    }

    /**
     * GIVEN a buyer on the WooCommerce Subscriptions change-payment-method page (an order-pay URL)
     *      with ACDC and smart buttons enabled
     * WHEN checking whether the v6 SDK should load on the current page
     * THEN the SDK does not load, because AddPaymentMethodManager owns that page and two
     *      scripts mounting into the same card inputs break the submit
     */
    public function testShouldNotLoadOnSubscriptionChangePaymentPage(): void
    {
        $this->context->shouldReceive('context')->andReturn('pay-now');
        $this->context->shouldReceive('is_paypal_continuation')->andReturn(false);
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(true);
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(true);
        $this->subscription_helper->shouldReceive('is_subscription_change_payment')->andReturn(true);

        $testee = $this->createTestee();

        $this->assertFalse($testee->should_load_on_current_page());
    }

    /**
     * GIVEN a buyer on a regular pay-for-order page (not a change-payment-method page)
     *      with ACDC and smart buttons enabled
     * WHEN checking whether the v6 SDK should load on the current page
     * THEN the SDK loads as usual
     */
    public function testShouldLoadOnPayNowPageWhenNotSubscriptionChangePayment(): void
    {
        $this->context->shouldReceive('context')->andReturn('pay-now');
        $this->context->shouldReceive('is_paypal_continuation')->andReturn(false);
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(true);
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(true);

        $testee = $this->createTestee();

        $this->assertTrue($testee->should_load_on_current_page());
    }

    /**
     * GIVEN a buyer on the WooCommerce Subscriptions change-payment-method page
     * WHEN determining which locations should render on the current page
     * THEN no v6 location renders, leaving the page entirely to the v5 stack
     */
    public function testDetermineRenderPlacesEmptyOnSubscriptionChangePaymentPage(): void
    {
        $this->subscription_helper->shouldReceive('is_subscription_change_payment')->andReturn(true);

        $testee = $this->createTestee();

        $this->assertSame(
            [
                'product'   => false,
                'cart'      => false,
                'checkout'  => false,
                'pay-now'   => false,
                'mini-cart' => false,
            ],
            $testee->determine_render_places()
        );
    }

    /**
     * GIVEN a buyer on the pay-for-order page for an existing WC order
     * WHEN the SDK bootstrap data is generated
     * THEN the pay_now identifiers (order id and order key) are forwarded so the front end
     *      can create the PayPal order from the existing WC order
     * AND shipping is not collected on the pay-now page while the order's cart has nothing
     *     to ship
     */
    public function testScriptDataIncludesPayNowIdentifiers(): void
    {
        global $wp;
        $wp = (object) ['query_vars' => ['order-pay' => 123]];
        $_GET['key'] = 'wc_order_abc123';

        $order = Mockery::mock(\WC_Order::class);
        $order->shouldReceive('get_order_key')->andReturn('wc_order_abc123');
        $order->shouldReceive('get_total')->andReturn('49.99');

        $this->context->shouldReceive('context')->andReturn('pay-now');
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->card_payments_configuration->shouldReceive('gateway_title')->andReturn('Credit Card');
        $this->card_payments_configuration->shouldReceive('show_name_on_card')->andReturn('no');

        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(false);
        $this->session_handler->shouldReceive('order')->andReturn(null);
        $this->context->shouldReceive('is_paypal_continuation')->andReturn(false);
        $this->environment->shouldReceive('is_sandbox')->andReturn(false);
        $this->style_mapper->shouldReceive('styles_for_context')->andReturn(['borderRadius' => '4px']);

        when('WC')->justReturn($this->create_wc_stub());
        when('wc_get_order')->justReturn($order);
        when('wc_get_base_location')->justReturn(['country' => 'US']);
        when('get_woocommerce_currency')->justReturn('USD');
        when('get_locale')->justReturn('en_US');
        when('is_product')->justReturn(false);
        when('rest_url')->justReturn('https://example.com/wp-json/wc/store/v1/cart');
        when('wc_get_checkout_url')->justReturn('https://example.com/checkout');

        $testee = $this->createTestee();
        $data   = $testee->script_data();

        $this->assertSame(
            ['order_id' => 123, 'order_key' => 'wc_order_abc123'],
            $data['pay_now']
        );
        $this->assertSame('49.99', $data['amount']);
        $this->assertFalse($data['shipping']['in_context']['pay-now']);
    }

    /**
     * GIVEN a merchant whose PayPal processing country differs from the buyer's
     *       billing country
     * WHEN the SDK bootstrap data is generated
     * THEN merchant_country carries the merchant's own country, not the buyer's,
     *      since a wallet sheet states where the payment is processed
     */
    public function testScriptDataIncludesMerchantCountryIndependentOfBuyerCountry(): void
    {
        $this->context->shouldReceive('context')->andReturn('checkout');
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->card_payments_configuration->shouldReceive('gateway_title')->andReturn('Credit Card');
        $this->card_payments_configuration->shouldReceive('show_name_on_card')->andReturn('no');

        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(false);
        $this->session_handler->shouldReceive('order')->andReturn(null);
        $this->context->shouldReceive('is_paypal_continuation')->andReturn(false);
        $this->environment->shouldReceive('is_sandbox')->andReturn(false);
        $this->style_mapper->shouldReceive('styles_for_context')->andReturn(['borderRadius' => '4px']);

        $wc = $this->create_wc_stub();
        $wc->customer = Mockery::mock();
        $wc->customer->shouldReceive('get_billing_country')->andReturn('DE');

        when('WC')->justReturn($wc);
        when('wc_get_base_location')->justReturn(['country' => 'US']);
        when('get_woocommerce_currency')->justReturn('USD');
        when('get_locale')->justReturn('en_US');
        when('is_product')->justReturn(false);
        when('rest_url')->justReturn('https://example.com/wp-json/wc/store/v1/cart');
        when('wc_get_checkout_url')->justReturn('https://example.com/checkout');

        $testee = $this->createTestee([], true, 'FR');
        $data   = $testee->script_data();

        $this->assertSame('FR', $data['merchant_country']);
        $this->assertSame('DE', $data['buyer_country']);
    }

    /**
     * GIVEN a merchant whose partner attribution BN code is configured
     * WHEN the SDK bootstrap data is generated
     * THEN bn_code carries that BN code so the frontend can pass it to the SDK as partnerAttributionId
     */
    public function testScriptDataIncludesBnCode(): void
    {
        $this->stub_common_script_data_dependencies();

        $testee = $this->createTestee([], true, 'US', false, 'SCA_WHEN_REQUIRED', null, false, ['checkout', 'pay-now'], 'WooPPCP_Ecom_PS_CoreProfiler');
        $data   = $testee->script_data();

        $this->assertSame('WooPPCP_Ecom_PS_CoreProfiler', $data['bn_code']);
    }

    /**
     * GIVEN the buyer saved their PayPal account for a free-trial cart and must still place the order
     * WHEN the SDK bootstrap data is generated
     * THEN the continuation is flagged as a free trial with PayPal as funding source
     * AND it carries the cancel link markup
     * AND it carries no PayPal order, as none exists for a free trial
     */
    public function testScriptDataContinuationForFreeTrialCarriesNoOrder(): void
    {
        $this->stub_common_script_data_dependencies();
        $this->context->shouldReceive('is_paypal_continuation')->andReturn(true);
        $this->context->shouldReceive('is_free_trial_continuation')->andReturn(true);
        $this->session_handler->shouldReceive('funding_source')->andReturn('paypal');
        $this->cancel_view->shouldReceive('render_session_cancellation')->andReturn('<a>Cancel</a>');
        when('add_query_arg')->justReturn('https://example.com/checkout?cancel=1');

        $data = $this->createTestee()->script_data();

        $this->assertSame(
            [
                'free_trial'     => true,
                'funding_source' => 'paypal',
                'cancel'         => ['html' => '<a>Cancel</a>'],
            ],
            $data['continuation']
        );
    }

    /**
     * GIVEN the buyer is not in a PayPal continuation
     * WHEN the SDK bootstrap data is generated
     * THEN no continuation payload is sent
     */
    public function testScriptDataOmitsContinuationOutsideContinuation(): void
    {
        $this->stub_common_script_data_dependencies();

        $data = $this->createTestee()->script_data();

        $this->assertArrayNotHasKey('continuation', $data);
    }

    /**
     * GIVEN a buyer with a saved PayPal payment method
     * WHEN the SDK bootstrap data is generated for a checkout page
     * THEN the saved payment method configuration is exposed as provided
     *
     * @dataProvider saved_payment_methods_checkout_context_provider
     */
    public function testScriptDataExposesSavedPaymentMethodsOnCheckoutContexts(string $page_context): void
    {
        $this->stub_common_script_data_dependencies();
        $this->context->shouldReceive('context')->andReturn($page_context);
        $saved = ['wc_token_id' => '42', 'ajax' => ['client_token' => ['endpoint' => '/ct', 'nonce' => 'nonce']]];

        $data = $this->createTestee([], true, 'US', false, 'SCA_WHEN_REQUIRED', null, false, ['checkout', 'pay-now'], 'Woo_PPCP', false, static fn (): array => $saved)->script_data();

        $this->assertSame($saved, $data['saved_payment_methods']);
    }

    public function saved_payment_methods_checkout_context_provider(): array
    {
        return [
            'classic checkout' => ['checkout'],
            'block checkout'   => ['checkout-block'],
        ];
    }

    /**
     * GIVEN a buyer with a saved PayPal payment method
     * WHEN the SDK bootstrap data is generated for a page that is not a checkout
     * THEN no saved payment method configuration is exposed
     */
    public function testScriptDataOmitsSavedPaymentMethodsOutsideCheckout(): void
    {
        $this->stub_common_script_data_dependencies();
        $this->context->shouldReceive('context')->andReturn('cart');

        $data = $this->createTestee([], true, 'US', false, 'SCA_WHEN_REQUIRED', null, false, ['checkout', 'pay-now'], 'Woo_PPCP', false, static fn (): array => ['wc_token_id' => '42'])->script_data();

        $this->assertArrayNotHasKey('saved_payment_methods', $data);
    }

    /**
     * GIVEN a buyer with a saved PayPal payment method who is in a free-trial PayPal continuation
     * WHEN the SDK bootstrap data is generated for the checkout
     * THEN no saved payment method configuration is exposed
     */
    public function testScriptDataOmitsSavedPaymentMethodsDuringContinuation(): void
    {
        $this->stub_common_script_data_dependencies();
        $this->context->shouldReceive('is_paypal_continuation')->andReturn(true);
        $this->context->shouldReceive('is_free_trial_continuation')->andReturn(true);
        $this->session_handler->shouldReceive('funding_source')->andReturn('paypal');
        $this->cancel_view->shouldReceive('render_session_cancellation')->andReturn('<a>Cancel</a>');
        when('add_query_arg')->justReturn('https://example.com/checkout?cancel=1');

        $data = $this->createTestee([], true, 'US', false, 'SCA_WHEN_REQUIRED', null, false, ['checkout', 'pay-now'], 'Woo_PPCP', false, static fn (): array => ['wc_token_id' => '42'])->script_data();

        $this->assertArrayNotHasKey('saved_payment_methods', $data);
    }

    /**
     * GIVEN a guest or a buyer without a saved PayPal payment method
     * WHEN the SDK bootstrap data is generated for the checkout
     * THEN no saved payment method configuration is exposed
     */
    public function testScriptDataOmitsSavedPaymentMethodsWhenBuyerHasNone(): void
    {
        $this->stub_common_script_data_dependencies();

        $data = $this->createTestee([], true, 'US', false, 'SCA_WHEN_REQUIRED', null, false, ['checkout', 'pay-now'], 'Woo_PPCP', false, static fn (): array => [])->script_data();

        $this->assertArrayNotHasKey('saved_payment_methods', $data);
    }

    /**
     * GIVEN a merchant whose PayPal country code may be a non-ISO code such as C2 (China)
     * WHEN the SDK bootstrap data is generated
     * THEN merchant_country carries a valid ISO 3166-1 code, so wallet sheets accept it
     * AND codes that are already ISO codes, or empty, are passed through unchanged
     *
     * @dataProvider merchantCountryProvider
     */
    public function testScriptDataMapsPayPalMerchantCountryToIsoCode(string $paypal_country, string $expected): void
    {
        $this->context->shouldReceive('context')->andReturn('checkout');
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->card_payments_configuration->shouldReceive('gateway_title')->andReturn('Credit Card');
        $this->card_payments_configuration->shouldReceive('show_name_on_card')->andReturn('no');

        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(false);
        $this->session_handler->shouldReceive('order')->andReturn(null);
        $this->context->shouldReceive('is_paypal_continuation')->andReturn(false);
        $this->environment->shouldReceive('is_sandbox')->andReturn(false);
        $this->style_mapper->shouldReceive('styles_for_context')->andReturn(['borderRadius' => '4px']);

        $wc = $this->create_wc_stub();
        $wc->customer = Mockery::mock();
        $wc->customer->shouldReceive('get_billing_country')->andReturn('US');

        when('WC')->justReturn($wc);
        when('wc_get_base_location')->justReturn(['country' => 'US']);
        when('get_woocommerce_currency')->justReturn('USD');
        when('get_locale')->justReturn('en_US');
        when('is_product')->justReturn(false);
        when('rest_url')->justReturn('https://example.com/wp-json/wc/store/v1/cart');
        when('wc_get_checkout_url')->justReturn('https://example.com/checkout');

        $testee = $this->createTestee([], true, $paypal_country);
        $data   = $testee->script_data();

        $this->assertSame($expected, $data['merchant_country']);
    }

    public function merchantCountryProvider(): array
    {
        return [
            'PayPal China code C2 maps to CN' => ['C2', 'CN'],
            'ISO code DE passes through'      => ['DE', 'DE'],
            'ISO code CN passes through'      => ['CN', 'CN'],
            'empty country stays empty'       => ['', ''],
        ];
    }

    /**
     * GIVEN a configured list of contexts in which the PayPal popup commits the payment
     * WHEN the SDK bootstrap data is generated
     * THEN pay_now_contexts carries that list exactly as configured, so the front end can
     *      decide the popup's commit flag per context
     */
    public function testScriptDataIncludesPayNowContextsAsConfigured(): void
    {
        $pay_now_contexts = ['checkout', 'pay-now', 'cart', 'product', 'mini-cart'];
        $this->stubScriptDataBaseline('checkout', 'checkout');

        $testee = $this->createTestee([], true, 'US', false, 'SCA_WHEN_REQUIRED', null, false, $pay_now_contexts);
        $data   = $testee->script_data();

        $this->assertSame($pay_now_contexts, $data['pay_now_contexts']);
    }

    /**
     * GIVEN a store whose WordPress locale is a formal variant (de_DE_formal)
     * WHEN the SDK bootstrap data is generated
     * THEN the locale is normalised to the SDK-supported de-DE
     */
    public function testScriptDataNormalisesWordPressLocaleVariantToSupportedSdkLocale(): void
    {
        $this->stub_common_script_data_dependencies();
        when('get_locale')->justReturn('de_DE_formal');

        $data = $this->createTestee()->script_data();

        $this->assertSame('de-DE', $data['locale']);
    }

    /**
     * GIVEN a checkout block page with Advanced Card Fields enabled for the merchant
     * WHEN the SDK bootstrap data is generated
     * THEN card_fields.enabled is true, unless Fastlane renders on the same page
     * AND the gateway title is carried into the payload
     * AND is_vaulting_enabled reflects the card vaulting setting
     * AND has_subscriptions reflects whether the cart contains a subscription
     * AND the merchant's card field style overrides are carried into the payload
     * AND card_fields.fields only ever exposes number, expiry and cvv
     *
     * @dataProvider script_data_card_fields_provider
     */
    public function testScriptDataCardFields(
        string $page_context,
        bool $acdc_enabled,
        string $gateway_title,
        bool $card_vaulting_enabled,
        bool $cart_contains_subscription,
        bool $fastlane_renders,
        bool $expected_enabled
    ): void {
        $this->context->shouldReceive('context')->andReturn($page_context);
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn($acdc_enabled);
        $this->card_payments_configuration->shouldReceive('gateway_title')->andReturn($gateway_title);
        $this->subscription_helper->shouldReceive('cart_contains_subscription')->andReturn($cart_contains_subscription);
        $this->fastlane_config->shouldReceive('should_render')->andReturn($fastlane_renders);

        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(false);
        $this->session_handler->shouldReceive('order')->andReturn(null);
        $this->context->shouldReceive('is_paypal_continuation')->andReturn(false);
        $this->environment->shouldReceive('is_sandbox')->andReturn(false);
        $this->style_mapper->shouldReceive('styles_for_context')->andReturn([
            'colorClass'   => 'paypal-gold',
            'borderRadius' => '24px',
        ]);

        when('WC')->justReturn($this->create_wc_stub());
        when('wc_get_base_location')->justReturn(['country' => 'US']);
        when('get_woocommerce_currency')->justReturn('USD');
        when('get_locale')->justReturn('en_US');
        when('is_product')->justReturn(false);
        when('rest_url')->justReturn('https://example.com/wp-json/wc/store/v1/cart');
        when('wc_get_checkout_url')->justReturn('https://example.com/checkout');

        $card_field_styles = ['fontSize' => '18px'];
        $this->card_field_styles->shouldReceive('overrides')->andReturn($card_field_styles);

        $testee = $this->createTestee([], $card_vaulting_enabled);
        $data   = $testee->script_data();

        $this->assertSame($expected_enabled, $data['card_fields']['enabled']);
        $this->assertSame($gateway_title, $data['card_fields']['title']);
        $this->assertSame(CreditCardGateway::ID, $data['card_fields']['payment_method']);
        $this->assertSame($card_vaulting_enabled, $data['card_fields']['is_vaulting_enabled']);
        $this->assertSame($cart_contains_subscription, $data['has_subscriptions']);
        $this->assertSame($card_field_styles, $data['card_fields']['styles']);
        $this->assertSame(['number', 'expiry', 'cvv'], array_keys($data['card_fields']['fields']));
        $this->assertArrayNotHasKey('name_field', $data['card_fields']);
    }

    public function script_data_card_fields_provider(): array
    {
        return [
            'checkout-block with ACDC enabled' => [
                'checkout-block', true, 'Credit Card', false, false, false, true,
            ],
            'checkout-block with ACDC disabled' => [
                'checkout-block', false, 'Credit Card', false, false, false, false,
            ],
            'classic checkout with ACDC enabled' => [
                'checkout', true, 'Credit Card', false, false, false, true,
            ],
            'checkout-block with card vaulting enabled' => [
                'checkout-block', true, 'Credit Card', true, false, false, true,
            ],
            'checkout-block with a subscription in the cart' => [
                'checkout-block', true, 'Credit Card', false, true, false, true,
            ],
            'checkout-block with ACDC enabled but Fastlane renders' => [
                'checkout-block', true, 'Credit Card', false, false, true, false,
            ],
            'classic checkout with ACDC enabled but Fastlane renders' => [
                'checkout', true, 'Credit Card', false, false, true, false,
            ],
            'checkout-block with ACDC disabled and Fastlane renders' => [
                'checkout-block', false, 'Credit Card', false, false, true, false,
            ],
        ];
    }

    /**
     * GIVEN the merchant has configured a set of credit-card brand icons to display
     * WHEN the SDK bootstrap data is generated
     * THEN each icon is mapped into the card_fields.card_icons payload with its id, alt text and src URL
     * AND an empty icon configuration produces an empty card_icons list
     *
     * @dataProvider credit_card_icons_provider
     */
    public function testScriptDataCardFieldsIncludesCreditCardIcons(array $credit_card_icons, array $expected_card_icons): void
    {
        $this->context->shouldReceive('context')->andReturn('checkout-block');
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(true);
        $this->card_payments_configuration->shouldReceive('gateway_title')->andReturn('Credit Card');
        $this->card_payments_configuration->shouldReceive('show_name_on_card')->andReturn('yes');

        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(false);
        $this->session_handler->shouldReceive('order')->andReturn(null);
        $this->context->shouldReceive('is_paypal_continuation')->andReturn(false);
        $this->environment->shouldReceive('is_sandbox')->andReturn(false);
        $this->style_mapper->shouldReceive('styles_for_context')->andReturn(['borderRadius' => '4px']);

        when('WC')->justReturn($this->create_wc_stub());
        when('wc_get_base_location')->justReturn(['country' => 'US']);
        when('get_woocommerce_currency')->justReturn('USD');
        when('get_locale')->justReturn('en_US');
        when('is_product')->justReturn(false);
        when('rest_url')->justReturn('https://example.com/wp-json/wc/store/v1/cart');
        when('wc_get_checkout_url')->justReturn('https://example.com/checkout');

        $testee = $this->createTestee($credit_card_icons);
        $data   = $testee->script_data();

        $this->assertSame($expected_card_icons, $data['card_fields']['card_icons']);
    }

    public function credit_card_icons_provider(): array
    {
        return [
            'configured icons are mapped to id, alt and src' => [
                [['type' => 'visa', 'title' => 'Visa', 'url' => 'https://x/visa.svg']],
                [['id' => 'visa', 'alt' => 'Visa', 'src' => 'https://x/visa.svg']],
            ],
            'no configured icons produces an empty list' => [
                [],
                [],
            ],
        ];
    }

    // -------------------------------------------------------------------------
    // should_load_on_current_page(): button, ACDC and messaging conditions
    // -------------------------------------------------------------------------

    /**
     * GIVEN a WooCommerce Blocks cart or checkout page, where should_load_on_current_page()
     *       is only allowed to answer for the payment-method surface (button locations and
     *       ACDC), never for Pay Later messaging alone
     * WHEN checking whether the v6 SDK should load a payment-method-owning surface,
     *      once with Pay Later messaging eligible for the page and once with it ineligible
     * THEN should_load_on_current_page() returns the same result either way
     *
     * Two callers narrow this predicate further with is_block_context():
     * V6PaymentMethod::is_active() and the v5 block-method unregistration in SdkV6Module
     * (`&& is_block_context()`). Both rely on seeing only the payment-method answer in
     * block contexts. If this invariant ever breaks, v6 express buttons get registered on
     * block pages where the merchant disabled them, and the v5 Google Pay, Apple Pay and
     * Fastlane block methods get unregistered with no v6 replacement behind them.
     *
     * Context::location() is stubbed here (not just context()) so the messaging chain is
     * genuinely exercised down to MessagesEligibility::is_enabled_for_location(), called
     * with the normalized location — otherwise this reduces to false === false for a
     * reason unrelated to block contexts.
     *
     * Block contexts are excluded from messaging by two independent mechanisms in
     * production: should_load_messages()'s own is_block_context() early-out, and
     * messages_render_hook() returning null for block locations (its switch has no block
     * cases). This test only fails when BOTH are undone at once; removing either alone
     * still leaves the other vetoing messaging, so it cannot pin one mechanism in
     * isolation. That redundancy is deliberate today, but it is exactly what the future
     * "make block messaging claim a page on its own" change would need to undo, and
     * that change must revisit both should_load_messages() and messages_render_hook()
     * together. testMessagesRenderHookReturnsNullForBlockLocations() pins the second
     * mechanism (messages_render_hook()) on its own; the first (is_block_context()) has
     * no standalone test — see that test's docblock for why.
     *
     * @dataProvider blockContextProvider
     */
    public function testShouldLoadOnCurrentPageInBlockContextsIsUnaffectedByMessagingEligibility(
        string $page_context,
        string $normalized_location
    ): void {
        $this->context->shouldReceive('context')->andReturn($page_context);
        $this->context->shouldReceive('location')->andReturn($page_context);
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(false);

        $this->messages_eligibility->shouldReceive('is_enabled_for_location')
            ->with($normalized_location)
            ->andReturn(true);
        $withMessagingEnabled = $this->createTestee()->should_load_on_current_page();

        $this->messages_eligibility->shouldReceive('is_enabled_for_location')
            ->with($normalized_location)
            ->andReturn(false);
        $withMessagingDisabled = $this->createTestee()->should_load_on_current_page();

        $this->assertSame($withMessagingEnabled, $withMessagingDisabled);
    }

    public function blockContextProvider(): array
    {
        return [
            'cart block'     => ['cart-block', 'cart'],
            'checkout block' => ['checkout-block', 'checkout'],
        ];
    }

    /**
     * GIVEN a page context on which Fastlane's own config would allow it to render
     * WHEN checking whether Fastlane is enabled for the current page
     * THEN the answer follows FastlaneConfig::should_render() for that context
     *
     * @dataProvider fastlane_enablement_provider
     */
    public function testIsFastlaneEnabledDelegatesToFastlaneConfig(bool $should_render, bool $expected): void
    {
        $this->context->shouldReceive('context')->andReturn('checkout');
        $this->fastlane_config->shouldReceive('should_render')->with('checkout')->andReturn($should_render);

        $testee = $this->createTestee();

        $this->assertSame($expected, $testee->is_fastlane_enabled());
    }

    public function fastlane_enablement_provider(): array
    {
        return [
            'FastlaneConfig allowing render enables Fastlane' => [true, true],
            'FastlaneConfig refusing render disables Fastlane' => [false, false],
        ];
    }

    /**
     * GIVEN a page whose location has smart buttons enabled
     * WHEN checking whether the v6 SDK should load on the current page, for any reason
     * THEN it loads
     */
    public function testShouldLoadOnCurrentPageTrueWhenButtonLocationEnabled(): void
    {
        $this->context->shouldReceive('context')->andReturn('checkout');
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->with('checkout')->andReturn(true);

        $testee = $this->createTestee();

        $this->assertTrue($testee->should_load_on_current_page());
    }

    /**
     * GIVEN a classic checkout page with no smart button enabled anywhere, but Pay Later
     *       messaging eligible on that page
     * WHEN checking whether the v6 SDK should load on the current page
     * THEN it still loads, purely to render the message
     */
    public function testShouldLoadOnCurrentPageTrueWhenOnlyMessagingIsEnabledOnAClassicPage(): void
    {
        $this->context->shouldReceive('context')->andReturn('checkout');
        $this->context->shouldReceive('location')->andReturn('checkout');
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(false);
        $this->messages_eligibility->shouldReceive('is_enabled_for_location')->with('checkout')->andReturn(true);

        $testee = $this->createTestee();

        $this->assertTrue($testee->should_load_on_current_page());
    }

    /**
     * GIVEN a WooCommerce Blocks cart or checkout page, with Pay Later messaging eligible
     * WHEN checking whether the v6 SDK should load on the current page
     * THEN it does not load through the messaging path — block pages get the SDK through
     *      the block payment method instead, gated on the button/ACDC conditions alone
     *
     * Context::location() is stubbed to the block location (not just context()) and
     * MessagesEligibility::is_enabled_for_location() is stubbed to true for the
     * normalized location, so the false result genuinely comes from the block-context
     * exclusion rather than from an unstubbed location() defaulting to null/empty.
     *
     * This is a concrete instance of the invariant pinned by
     * testShouldLoadOnCurrentPageInBlockContextsIsUnaffectedByMessagingEligibility()
     * (messaging eligibility never changes the block-context answer); kept alongside it
     * because it also documents the specific value (false) that answer takes, which the
     * invariant test deliberately leaves unspecified. Like that test, it is only
     * mutation-sensitive to should_load_messages()'s and messages_render_hook()'s block
     * exclusions being removed together, not to either alone — see the redundancy note
     * there.
     *
     * @dataProvider blockContextProvider
     */
    public function testShouldLoadOnCurrentPageFalseInBlockContextsEvenWhenMessagingEnabled(
        string $page_context,
        string $normalized_location
    ): void {
        $this->context->shouldReceive('context')->andReturn($page_context);
        $this->context->shouldReceive('location')->andReturn($page_context);
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(false);
        $this->messages_eligibility->shouldReceive('is_enabled_for_location')
            ->with($normalized_location)
            ->andReturn(true);

        $testee = $this->createTestee();

        $this->assertFalse($testee->should_load_on_current_page());
    }

    /**
     * GIVEN a page whose location resolves to shop, home or no location at all
     * WHEN checking whether the v6 SDK should load on the current page
     * THEN it does not load — this module never places a message on these pages, so
     *      messages_render_hook() returning null must veto the messaging-only claim
     *
     * @dataProvider unsupportedMessageLocationProvider
     */
    public function testShouldLoadOnCurrentPageFalseWhenMessagesRenderHookIsNull(string $location): void
    {
        $this->context->shouldReceive('context')->andReturn('');
        $this->context->shouldReceive('location')->andReturn($location);
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(false);
        // Off, so the hand-over to v5 is not what vetoes the claim here.
        $this->settings_status->shouldReceive('is_pay_later_messaging_enabled_for_location')->andReturn(false);
        $this->messages_eligibility->shouldReceive('is_enabled_for_location')->andReturn(true);

        $testee = $this->createTestee();

        $this->assertFalse($testee->should_load_on_current_page());
    }

    public function unsupportedMessageLocationProvider(): array
    {
        return [
            'shop page'    => ['shop'],
            'home page'    => ['home'],
            'no location'  => [''],
        ];
    }

    /**
     * GIVEN a page location this module does not otherwise place a message on (shop,
     *       home, or none), but an enabled Pay Later block sits on that exact page
     * WHEN checking whether the v6 SDK should load on the current page
     * THEN it loads anyway - the block prints its own `.ppcp-messages` placeholder, so
     *      messages_render_hook() returning null does not veto it here, unlike the
     *      counterpart test where no such block is present
     *
     * @dataProvider unsupportedMessageLocationProvider
     */
    public function testShouldLoadOnCurrentPageTrueWhenPayLaterBlockSitsOnAnUnsupportedMessageLocation(string $location): void
    {
        $this->context->shouldReceive('context')->andReturn('');
        $this->context->shouldReceive('location')->andReturn($location);
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(false);
        $this->settings_status->shouldReceive('is_pay_later_messaging_enabled_for_location')
            ->with('custom_placement')
            ->andReturn(true);
        $this->messages_eligibility->shouldReceive('is_enabled_for_location')
            ->with('custom_placement')
            ->andReturn(true);

        when('did_action')->justReturn(true);
        when('has_block')->justReturn(true);
        $GLOBALS['post'] = new \WP_Post();

        $testee = $this->createTestee();

        $this->assertTrue($testee->should_load_on_current_page());
    }

    /**
     * GIVEN a page location this module does not otherwise place a message on, and no
     *       Pay Later block is present on the page (has_block() reports false)
     * WHEN checking whether the v6 SDK should load on the current page
     * THEN it does not load - an eligible-but-blockless custom placement is not enough,
     *      distinguishing this from the block-present case above
     *
     * @dataProvider unsupportedMessageLocationProvider
     */
    public function testShouldLoadOnCurrentPageFalseWhenNoPayLaterBlockSitsOnAnUnsupportedMessageLocation(string $location): void
    {
        $this->context->shouldReceive('context')->andReturn('');
        $this->context->shouldReceive('location')->andReturn($location);
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(false);
        $this->settings_status->shouldReceive('is_pay_later_messaging_enabled_for_location')
            ->with('custom_placement')
            ->andReturn(true);
        // Off for the page's own location, so the hand-over to v5 does not apply.
        $this->settings_status->shouldReceive('is_pay_later_messaging_enabled_for_location')
            ->with($location)
            ->andReturn(false);
        // No block present, so has_paylater_block() resolves false and
        // messages_settings_location() falls back to the empty location, not
        // 'custom_placement' - the eligibility lookup below reflects that.
        $this->messages_eligibility->shouldReceive('is_enabled_for_location')
            ->with('')
            ->andReturn(true);

        when('did_action')->justReturn(true);
        when('has_block')->justReturn(false);
        $GLOBALS['post'] = new \WP_Post();

        $testee = $this->createTestee();

        $this->assertFalse($testee->should_load_on_current_page());
    }

    /**
     * GIVEN no v6 page context (home or shop), the mini-cart smart-button location
     *       disabled so nothing else would claim the page, and v5 Pay Later messaging
     *       enabled for the resolved page location
     * WHEN checking whether the v6 SDK should load on the current page
     * THEN it loads, claiming the page so the v5 stack stands down there — v6 owns
     *      messaging wherever it is active, and withholds the message on home and shop
     *      until it has a hook of its own rather than letting v5 draw it
     * AND with messaging disabled for that same location nothing claims the page, so it
     *     does not load — the claim is made only where v5 would otherwise have drawn a
     *     banner
     *
     * @dataProvider homeShopMessagingClaimProvider
     */
    public function testShouldLoadOnCurrentPageClaimsHomeAndShopWhereV5WouldOtherwiseRenderAMessage(
        string $location,
        bool $messaging_enabled,
        bool $expected
    ): void {
        $this->context->shouldReceive('context')->andReturn('');
        $this->context->shouldReceive('location')->andReturn($location);
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        // Off, so the sitewide fallback cannot claim the page and the messaging
        // decision below is the only thing that can.
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')
            ->andReturn(false);
        // Catch-all so an incidental call for 'custom_placement' (reachable through
        // messages_settings_location()'s has_paylater_block() check) does not throw.
        $this->settings_status->shouldReceive('is_pay_later_messaging_enabled_for_location')
            ->andReturn(false)
            ->byDefault();
        $this->settings_status->shouldReceive('is_pay_later_messaging_enabled_for_location')
            ->with($location)
            ->andReturn($messaging_enabled);

        $testee = $this->createTestee();

        $this->assertSame($expected, $testee->should_load_on_current_page());
    }

    public function homeShopMessagingClaimProvider(): array
    {
        return [
            'home page is claimed when v5 has a message there' => ['home', true, true],
            'shop page is claimed when v5 has a message there' => ['shop', true, true],
            'home page is left alone when v5 has no message'   => ['home', false, false],
            'shop page is left alone when v5 has no message'   => ['shop', false, false],
        ];
    }

    /**
     * GIVEN a classic page in wp-admin, one where Pay Later messaging would otherwise be
     *       eligible
     * WHEN checking whether the v6 SDK should load on the current page
     * THEN it does not load, even though nothing else would have vetoed messaging
     *
     * Messaging is stubbed eligible for the checkout location so the false result is not
     * an accident of an unstubbed location() silently keeping messaging off.
     *
     * is_admin() is checked twice in production — once in should_load_messages() and
     * again, independently, inside messages_enabled() — so this test is only
     * mutation-sensitive to both checks being removed together, not to either alone.
     * That duplication is real redundancy in the production code, not a test defect.
     */
    public function testShouldLoadOnCurrentPageFalseUnderIsAdmin(): void
    {
        when('is_admin')->justReturn(true);
        $this->context->shouldReceive('context')->andReturn('checkout');
        $this->context->shouldReceive('location')->andReturn('checkout');
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(false);
        $this->messages_eligibility->shouldReceive('is_enabled_for_location')->with('checkout')->andReturn(true);

        $testee = $this->createTestee();

        $this->assertFalse($testee->should_load_on_current_page());
    }

    // -------------------------------------------------------------------------
    // Block location normalization for the messaging eligibility lookup
    // -------------------------------------------------------------------------

    /**
     * GIVEN the current page resolves to a block cart/checkout location, or to pay-now
     * WHEN checking whether Pay Later messaging is enabled
     * THEN MessagesEligibility::is_enabled_for_location() is called with the normalized
     *      messaging-settings location, not the raw block/page location
     *
     * SettingsStatus::normalize_location() would turn 'checkout-block' into
     * 'checkout-block-express', a location the messaging settings never contain, so
     * skipping this normalization would silently disable messaging on block checkout.
     *
     * @dataProvider blockLocationNormalizationProvider
     */
    public function testMessagesEnabledNormalizesBlockLocationsForEligibilityLookup(string $raw_location, string $expected_location): void
    {
        $this->context->shouldReceive('location')->andReturn($raw_location);
        $this->messages_eligibility
            ->shouldReceive('is_enabled_for_location')
            ->once()
            ->with($expected_location)
            ->andReturn(true);

        $testee = $this->createTestee();

        $this->assertTrue($testee->messages_enabled());
    }

    public function blockLocationNormalizationProvider(): array
    {
        return [
            'checkout-block normalizes to checkout, not checkout-block-express' => ['checkout-block', 'checkout'],
            'cart-block normalizes to cart'                                      => ['cart-block', 'cart'],
            'pay-now normalizes to checkout'                                     => ['pay-now', 'checkout'],
        ];
    }

    // -------------------------------------------------------------------------
    // script_data()['messages']
    // -------------------------------------------------------------------------

    /**
     * GIVEN Pay Later messaging is not enabled for the current page
     * WHEN the SDK bootstrap data is generated
     * THEN the messages payload still carries all seven documented keys, with enabled: false
     *      rather than the key being omitted — so the bootstrap can branch on it directly
     */
    public function testScriptDataMessagesShapeIncludesAllKeysEvenWhenDisabled(): void
    {
        $this->stubScriptDataBaseline('checkout', 'checkout');
        $this->messages_eligibility->shouldReceive('is_enabled_for_location')->andReturn(false);
        $this->messages_eligibility->shouldReceive('is_hidden')->with('checkout')->andReturn(false);
        $this->message_style_mapper->shouldReceive('styles_for_location')->with('checkout')->andReturn([
            'logoType' => 'WORDMARK', 'logoPosition' => 'LEFT', 'textColor' => 'BLACK', 'fontSize' => '',
        ]);

        $testee = $this->createTestee();
        $data   = $testee->script_data();

        $this->assertSame(
            ['enabled', 'wrapper', 'is_hidden', 'amount', 'page_type', 'style', 'use_cart_simulation'],
            array_keys($data['messages'])
        );
        $this->assertFalse($data['messages']['enabled']);
    }

    /**
     * GIVEN no merchant filter overrides whether Pay Later messaging re-prices a product
     *       page through the cart-simulation endpoint
     * WHEN the SDK bootstrap data is generated
     * THEN use_cart_simulation defaults to false, since the message now prices locally
     *      from the product form
     */
    public function testScriptDataMessagesUseCartSimulationDefaultsToFalse(): void
    {
        $this->stubScriptDataBaseline('checkout', 'checkout');
        $this->messages_eligibility->shouldReceive('is_enabled_for_location')->andReturn(false);
        $this->messages_eligibility->shouldReceive('is_hidden')->with('checkout')->andReturn(false);
        $this->message_style_mapper->shouldReceive('styles_for_location')->with('checkout')->andReturn([]);

        $testee = $this->createTestee();
        $data   = $testee->script_data();

        $this->assertFalse($data['messages']['use_cart_simulation']);
    }

    /**
     * GIVEN a merchant filter opts back into pricing Pay Later messaging through the
     *       cart-simulation endpoint
     * WHEN the SDK bootstrap data is generated
     * THEN use_cart_simulation is true, and carries a real boolean rather than the
     *      filter's raw truthy return value
     */
    public function testScriptDataMessagesUseCartSimulationTrueWhenFilterEnablesIt(): void
    {
        $this->stubScriptDataBaseline('checkout', 'checkout');
        $this->messages_eligibility->shouldReceive('is_enabled_for_location')->andReturn(false);
        $this->messages_eligibility->shouldReceive('is_hidden')->with('checkout')->andReturn(false);
        $this->message_style_mapper->shouldReceive('styles_for_location')->with('checkout')->andReturn([]);

        expectApplied('woocommerce_paypal_payments_sdk_v6_messages_use_cart_simulation')
            ->once()
            ->andReturn('yes');

        $testee = $this->createTestee();
        $data   = $testee->script_data();

        $this->assertTrue($data['messages']['use_cart_simulation']);
        $this->assertIsBool($data['messages']['use_cart_simulation']);
    }

    // -------------------------------------------------------------------------
    // messages_amount() — product-first, unlike transaction_amount()
    // -------------------------------------------------------------------------

    /**
     * GIVEN a product page while the cart already holds other, different-priced items
     * WHEN the SDK bootstrap data is generated
     * THEN the Pay Later message prices the product being viewed, not the cart total
     * AND the button-eligibility amount (transaction_amount) remains cart-first,
     *     the opposite behaviour
     */
    public function testMessagesAmountIsProductFirstOnProductPageEvenWithNonEmptyCart(): void
    {
        $this->stubScriptDataBaseline('product', 'product');

        // Physical, non-virtual/non-downloadable: this test is about the priced
        // amount, not shipping, so shipping_for_context('product') is given an
        // incidental-but-answerable product rather than one that trips its
        // is_virtual()/is_downloadable() calls.
        $product = $this->create_product_stub(false, false);
        when('wc_get_product')->justReturn($product);
        when('wc_get_price_including_tax')->justReturn(29.99);
        when('wc_shipping_enabled')->justReturn(true);
        when('wc_get_shipping_method_count')->justReturn(1);

        $cart = Mockery::mock();
        $cart->shouldReceive('is_empty')->andReturn(false);
        $cart->shouldReceive('get_total')->with('edit')->andReturn('99.99');
        $cart->shouldReceive('needs_shipping')->andReturn(false);

        $wc = $this->create_wc_stub();
        $wc->cart = $cart;
        when('WC')->justReturn($wc);

        $this->messages_eligibility->shouldReceive('is_enabled_for_location')->andReturn(false);
        $this->messages_eligibility->shouldReceive('is_hidden')->andReturn(false);
        $this->message_style_mapper->shouldReceive('styles_for_location')->andReturn([]);

        $testee = $this->createTestee();
        $data   = $testee->script_data();

        $this->assertSame('29.99', $data['messages']['amount']);
        $this->assertSame('99.99', $data['amount']);
    }

    /**
     * GIVEN a buyer on the pay-for-order page for an existing WC order
     * WHEN the SDK bootstrap data is generated
     * THEN the Pay Later message prices the validated order total
     */
    public function testMessagesAmountUsesValidatedOrderTotalOnPayNowPage(): void
    {
        global $wp;
        $wp = (object) ['query_vars' => ['order-pay' => 42]];
        $_GET['key'] = 'order-key-abc';

        $order = Mockery::mock(\WC_Order::class);
        $order->shouldReceive('get_order_key')->andReturn('order-key-abc');
        $order->shouldReceive('get_total')->andReturn('150.00');

        $this->stubScriptDataBaseline('pay-now', 'pay-now');
        when('wc_get_order')->justReturn($order);

        $this->messages_eligibility->shouldReceive('is_enabled_for_location')->andReturn(false);
        $this->messages_eligibility->shouldReceive('is_hidden')->andReturn(false);
        $this->message_style_mapper->shouldReceive('styles_for_location')->andReturn([]);

        $testee = $this->createTestee();
        $data   = $testee->script_data();

        $this->assertSame('150.00', $data['messages']['amount']);
    }

    /**
     * GIVEN neither a product, a cart, nor a pay-for-order order is available
     * WHEN the SDK bootstrap data is generated
     * THEN the Pay Later message amount falls back to an empty string
     */
    public function testMessagesAmountFallsBackToEmptyStringWhenNothingIsAvailable(): void
    {
        $this->stubScriptDataBaseline('checkout', 'checkout');
        when('wc_get_product')->justReturn(null);

        $this->messages_eligibility->shouldReceive('is_enabled_for_location')->andReturn(false);
        $this->messages_eligibility->shouldReceive('is_hidden')->andReturn(false);
        $this->message_style_mapper->shouldReceive('styles_for_location')->andReturn([]);

        $testee = $this->createTestee();
        $data   = $testee->script_data();

        $this->assertSame('', $data['messages']['amount']);
    }

    // -------------------------------------------------------------------------
    // messages_render_hook()
    // -------------------------------------------------------------------------

    /**
     * GIVEN a page location this module places a message on
     * WHEN resolving the message render hook, with no merchant filter overriding it
     * THEN the documented default hook name and priority are returned
     *
     * @dataProvider defaultMessagesRenderHookProvider
     */
    public function testMessagesRenderHookReturnsDocumentedDefaults(string $location, string $expected_name, int $expected_priority): void
    {
        $this->context->shouldReceive('location')->andReturn($location);

        $testee = $this->createTestee();
        $hook   = $testee->messages_render_hook();

        $this->assertSame(['name' => $expected_name, 'priority' => $expected_priority], $hook);
    }

    public function defaultMessagesRenderHookProvider(): array
    {
        return [
            'checkout' => ['checkout', 'woocommerce_review_order_before_payment', 10],
            'cart'     => ['cart', 'woocommerce_proceed_to_checkout', 19],
            'product'  => ['product', 'woocommerce_single_product_summary', 30],
            'pay-now'  => ['pay-now', 'woocommerce_pay_order_before_submit', 10],
        ];
    }

    /**
     * GIVEN a location this module does not place a message on (shop, home, or none)
     * WHEN resolving the message render hook
     * THEN null is returned, so this module stays out of the way and leaves the page to v5
     *
     * @dataProvider unsupportedRenderHookLocationProvider
     */
    public function testMessagesRenderHookReturnsNullForPagesThisModuleDoesNotServe(string $location): void
    {
        $this->context->shouldReceive('location')->andReturn($location);

        $testee = $this->createTestee();

        $this->assertNull($testee->messages_render_hook());
    }

    public function unsupportedRenderHookLocationProvider(): array
    {
        return [
            'shop'  => ['shop'],
            'home'  => ['home'],
            'empty' => [''],
        ];
    }

    /**
     * GIVEN the current page resolves to a block cart or checkout location
     * WHEN resolving the message render hook
     * THEN null is returned — the switch in messages_render_hook() has no case for
     *      'cart-block' or 'checkout-block', so block pages never get a message wrapper
     *      from this module
     *
     * This pins, on its own, the second of should_load_messages()'s two independent
     * block exclusions (see should_load_on_current_page()'s docblock and
     * testShouldLoadOnCurrentPageInBlockContextsIsUnaffectedByMessagingEligibility()).
     * The first exclusion — should_load_messages()'s own is_block_context() early-out —
     * has no equivalent standalone test here: any test of should_load_on_current_page()
     * still routes through the real messages_render_hook(), so removing the
     * is_block_context() check alone would still be masked by this second exclusion.
     * Isolating it would require a testable subclass overriding messages_render_hook(),
     * which is out of scope for this fix.
     *
     * @dataProvider blockContextProvider
     */
    public function testMessagesRenderHookReturnsNullForBlockLocations(string $location): void
    {
        $this->context->shouldReceive('location')->andReturn($location);

        $testee = $this->createTestee();

        $this->assertNull($testee->messages_render_hook());
    }

    /**
     * GIVEN a merchant has overridden the per-location message renderer hook and priority
     * WHEN resolving the message render hook
     * THEN the overridden values are returned
     * AND the pay-now location uses the 'pay_order' filter name segment, not 'pay-now'
     *
     * @dataProvider renderHookFilterProvider
     */
    public function testMessagesRenderHookIsOverriddenByPerLocationFilters(string $location, string $filter_segment): void
    {
        $this->context->shouldReceive('location')->andReturn($location);

        expectApplied("woocommerce_paypal_payments_{$filter_segment}_messages_renderer_hook")
            ->once()
            ->andReturn('custom_hook');
        expectApplied("woocommerce_paypal_payments_{$filter_segment}_messages_renderer_priority")
            ->once()
            ->andReturn(99);

        $testee = $this->createTestee();
        $hook   = $testee->messages_render_hook();

        $this->assertSame(['name' => 'custom_hook', 'priority' => 99], $hook);
    }

    public function renderHookFilterProvider(): array
    {
        return [
            'checkout uses the checkout filter segment'          => ['checkout', 'checkout'],
            'cart uses the cart filter segment'                  => ['cart', 'cart'],
            'product uses the product filter segment'            => ['product', 'product'],
            'pay-now uses the pay_order filter segment, not pay-now' => ['pay-now', 'pay_order'],
        ];
    }

    /**
     * GIVEN the cart or product default message hook, with a merchant override of the
     *       corresponding button relocation filter
     * WHEN resolving the message render hook, with no messaging-specific hook override
     * THEN the relocated button hook is used as the message hook's default, keeping the
     *      message attached to a button the merchant moved
     *
     * @dataProvider relocatedButtonHookProvider
     */
    public function testMessagesRenderHookDefaultUsesRelocatedButtonHookFirst(string $location, string $relocation_filter, string $relocated_hook): void
    {
        $this->context->shouldReceive('location')->andReturn($location);

        expectApplied($relocation_filter)->once()->andReturn($relocated_hook);

        $testee = $this->createTestee();
        $hook   = $testee->messages_render_hook();

        $this->assertSame($relocated_hook, $hook['name']);
    }

    public function relocatedButtonHookProvider(): array
    {
        return [
            'cart passes through the proceed-to-checkout button relocation filter first' => [
                'cart', 'woocommerce_paypal_payments_proceed_to_checkout_button_renderer_hook', 'my_custom_proceed_hook',
            ],
            'product passes through the single-product button relocation filter first' => [
                'product', 'woocommerce_paypal_payments_single_product_renderer_hook', 'my_custom_product_hook',
            ],
        ];
    }

    // -------------------------------------------------------------------------
    // render_message_wrapper()
    // -------------------------------------------------------------------------

    /**
     * GIVEN a page location this module places a message on
     * WHEN the message wrapper is rendered
     * THEN the .ppcp-messages wrapper is echoed between the location's
     *      "before" and "after" actions, in that order
     * AND the pay-now location uses the 'pay_order' action name segment, not 'pay-now'
     *
     * @dataProvider renderMessageWrapperProvider
     */
    public function testRenderMessageWrapperEchoesWrapperBetweenBeforeAndAfterActions(string $location, string $action_segment): void
    {
        $this->context->shouldReceive('location')->andReturn($location);

        $order = [];
        expectDone("ppcp_before_{$action_segment}_message_wrapper")
            ->once()
            ->whenHappen(function () use (&$order): void {
                $order[] = 'before';
            });
        expectDone("ppcp_after_{$action_segment}_message_wrapper")
            ->once()
            ->whenHappen(function () use (&$order): void {
                $order[] = 'after';
            });

        $testee = $this->createTestee();

        ob_start();
        $testee->render_message_wrapper();
        $output = ob_get_clean();

        $this->assertSame('<div class="ppcp-messages"></div>', $output);
        $this->assertSame(['before', 'after'], $order);
    }

    public function renderMessageWrapperProvider(): array
    {
        return [
            'checkout'                        => ['checkout', 'checkout'],
            'cart'                             => ['cart', 'cart'],
            'product'                          => ['product', 'product'],
            'pay-now uses pay_order segment'  => ['pay-now', 'pay_order'],
        ];
    }

    /**
     * GIVEN the product page location
     * WHEN the message wrapper is rendered for the viewed product
     * THEN the Pay Later message wrapper is printed only if the product can be bought
     *
     * @dataProvider product_buyability_provider
     */
    public function testRenderMessageWrapperOnProductPageFollowsWhetherProductCanBeBought(
        string $type,
        bool $in_stock,
        array $variation_stock,
        bool $expected
    ): void {
        $this->context->shouldReceive('location')->andReturn('product');
        when('wc_get_product')->justReturn($this->create_product($type, $in_stock, $variation_stock));

        ob_start();
        $this->createTestee()->render_message_wrapper();
        $output = ob_get_clean();

        $this->assertSame($expected ? '<div class="ppcp-messages"></div>' : '', $output);
    }

    /**
     * GIVEN the product page location and a merchant filter on PayPal button support
     * WHEN the message wrapper is rendered for an in-stock simple product
     * THEN the Pay Later message wrapper follows the filter result
     *
     * @dataProvider payment_support_filter_provider
     */
    public function testRenderMessageWrapperOnProductPageFollowsPaymentSupportFilter(bool $filter_result): void
    {
        expectApplied('woocommerce_paypal_payments_product_supports_payment_request_button')
            ->andReturn($filter_result);
        $this->context->shouldReceive('location')->andReturn('product');
        when('wc_get_product')->justReturn($this->create_product('simple', true));

        ob_start();
        $this->createTestee()->render_message_wrapper();
        $output = ob_get_clean();

        $this->assertSame($filter_result ? '<div class="ppcp-messages"></div>' : '', $output);
    }

    // -------------------------------------------------------------------------
    // enqueue()
    // -------------------------------------------------------------------------

    /**
     * GIVEN the v6 SDK should load on the current classic checkout page
     * WHEN the bootstrap script is enqueued
     * THEN it is registered with the dependencies and version webpack recorded for the
     *      compiled bundle, not an empty dependency list and not just the plugin version.
     * AND its JS translations are loaded for the plugin text domain.
     */
    public function testEnqueueRegistersScriptWithAssetDataDependenciesAndVersion(): void
    {
        $this->context->shouldReceive('context')->andReturn('checkout');
        $this->context->shouldReceive('location')->andReturn('checkout');
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->card_payments_configuration->shouldReceive('gateway_title')->andReturn('Credit Card');
        $this->card_payments_configuration->shouldReceive('show_name_on_card')->andReturn('no');
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')
            ->with('checkout')->andReturn(true);
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')
            ->with('mini-cart')->andReturn(false);
        $this->session_handler->shouldReceive('order')->andReturn(null);
        $this->context->shouldReceive('is_paypal_continuation')->andReturn(false);
        $this->environment->shouldReceive('is_sandbox')->andReturn(false);
        $this->style_mapper->shouldReceive('styles_for_context')
            ->andReturn(['colorClass' => 'paypal-gold', 'borderRadius' => '24px']);

        when('WC')->justReturn($this->create_wc_stub());
        when('wc_get_base_location')->justReturn(['country' => 'US']);
        when('get_woocommerce_currency')->justReturn('USD');
        when('get_locale')->justReturn('en_US');
        when('is_product')->justReturn(false);
        when('rest_url')->justReturn('https://example.com/wp-json/wc/store/v1/cart');
        when('wc_get_checkout_url')->justReturn('https://example.com/checkout');

        $this->asset_getter->shouldReceive('get_asset_url')
            ->with('boot.js')
            ->andReturn('https://example.com/assets/boot.js');
        $this->asset_getter->shouldReceive('get_asset_data')
            ->with('boot.js', '1.0.0')
            ->andReturn(['dependencies' => ['wp-data'], 'version' => 'deadbeef']);
        $this->asset_getter->shouldReceive('get_asset_url')
            ->with('gateway.css')
            ->andReturn('https://example.com/assets/gateway.css');
        $this->asset_getter->shouldReceive('get_asset_data')
            ->with('gateway.css', '1.0.0')
            ->andReturn(['dependencies' => [], 'version' => 'cafebabe']);

        expect('wp_register_script')
            ->once()
            ->with(
                'wc-ppcp-sdk-v6-boot',
                'https://example.com/assets/boot.js',
                ['wp-data'],
                'deadbeef',
                true
            );
        expect('wp_set_script_translations')
            ->once()
            ->with('wc-ppcp-sdk-v6-boot', 'woocommerce-paypal-payments');
        expect('wp_localize_script')->once();
        expect('wp_enqueue_script')->once()->with('wc-ppcp-sdk-v6-boot');
        expect('wp_enqueue_style')
            ->once()
            ->with(
                'wc-ppcp-sdk-v6-gateway',
                'https://example.com/assets/gateway.css',
                [],
                'cafebabe'
            );

        $testee = $this->createTestee();
        $testee->enqueue();

        $this->addToAssertionCount(1);
    }

    /**
     * GIVEN the v6 SDK does not load on the current page
     * WHEN enqueue() is called
     * THEN no script is registered — the method returns before touching the asset getter
     */
    public function testEnqueueDoesNothingWhenShouldNotLoadOnCurrentPage(): void
    {
        $this->context->shouldReceive('context')->andReturn('');
        $this->context->shouldReceive('location')->andReturn('');
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(false);
        $this->messages_eligibility->shouldReceive('is_enabled_for_location')->with('')->andReturn(false);

        expect('wp_register_script')->never();

        $testee = $this->createTestee();
        $testee->enqueue();

        $this->addToAssertionCount(1);
    }

    /**
     * GIVEN the current page resolves to no supported page context (e.g. the shop
     *       or home page)
     * WHEN checking whether Fastlane is enabled for the current page
     * THEN it is reported as disabled without asking FastlaneConfig, since there is
     *      no context to evaluate
     */
    public function testIsFastlaneEnabledGuardsAgainstEmptyPageContext(): void
    {
        $this->context->shouldReceive('context')->andReturn('');
        $this->fastlane_config->shouldReceive('should_render')->never();

        $testee = $this->createTestee();

        $this->assertFalse($testee->is_fastlane_enabled());
    }

    /**
     * GIVEN Fastlane's own configuration allows or refuses it for the current page
     * WHEN the SDK bootstrap data is generated
     * THEN the fastlane subtree carries a matching enabled flag and the ppcp-axo
     *      gateway id the ppcp-axo modules register under
     *
     * @dataProvider fastlane_enablement_provider
     */
    public function testScriptDataIncludesFastlaneSubtree(bool $should_render, bool $expected_enabled): void
    {
        $this->context->shouldReceive('context')->andReturn('checkout');
        $this->fastlane_config->shouldReceive('should_render')->with('checkout')->andReturn($should_render);

        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->card_payments_configuration->shouldReceive('gateway_title')->andReturn('Credit Card');
        $this->card_payments_configuration->shouldReceive('show_name_on_card')->andReturn('no');

        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(false);
        $this->session_handler->shouldReceive('order')->andReturn(null);
        $this->context->shouldReceive('is_paypal_continuation')->andReturn(false);
        $this->environment->shouldReceive('is_sandbox')->andReturn(false);
        $this->style_mapper->shouldReceive('styles_for_context')
            ->andReturn(['colorClass' => 'paypal-gold', 'borderRadius' => '24px']);

        when('WC')->justReturn($this->create_wc_stub());
        when('wc_get_base_location')->justReturn(['country' => 'US']);
        when('get_woocommerce_currency')->justReturn('USD');
        when('get_locale')->justReturn('en_US');
        when('is_product')->justReturn(false);
        when('rest_url')->justReturn('https://example.com/wp-json/wc/store/v1/cart');
        when('wc_get_checkout_url')->justReturn('https://example.com/checkout');

        $testee = $this->createTestee();
        $data   = $testee->script_data();

        $this->assertSame(
            ['enabled' => $expected_enabled, 'payment_method' => 'ppcp-axo-gateway'],
            $data['fastlane']
        );
    }

    /**
     * GIVEN a cart that may or may not be a free trial subscription (e.g. a $0
     *       initial total from a trial period or delayed sync)
     * WHEN the SDK bootstrap data is generated
     * THEN is_free_trial_cart mirrors the free-trial helper's answer, so the
     *      frontend knows whether to switch to the vault "save without
     *      purchase" flow instead of creating a $0 PayPal order
     *
     * @dataProvider free_trial_cart_provider
     */
    public function testScriptDataReflectsFreeTrialCartState(bool $is_free_trial_cart): void
    {
        $this->stub_common_script_data_dependencies();
        $this->free_trial_helper->shouldReceive('is_free_trial_cart')->andReturn($is_free_trial_cart);

        $testee = $this->createTestee();
        $data   = $testee->script_data();

        $this->assertSame($is_free_trial_cart, $data['is_free_trial_cart']);
    }

    public function free_trial_cart_provider(): array
    {
        return [
            'a free trial cart is reported as such' => [true],
            'a regular cart is not reported as a free trial' => [false],
        ];
    }

    /**
     * GIVEN a cart that may or may not hold a subscription paid from a vaulted
     *       payment method rather than billed by PayPal against a plan
     * WHEN the SDK bootstrap data is generated
     * THEN cart_needs_vaulting mirrors the helper's cart_requires_vaulting(),
     *      independently of is_free_trial_cart, so the frontend can re-answer
     *      the free-trial question against a live total after a coupon changes it
     *
     * @dataProvider cart_requires_vaulting_provider
     */
    public function testScriptDataReflectsCartRequiresVaultingIndependentlyOfTotal(bool $cart_requires_vaulting): void
    {
        $this->stub_common_script_data_dependencies();
        $this->free_trial_helper->shouldReceive('cart_requires_vaulting')->andReturn($cart_requires_vaulting);
        // The total-dependent flag must not influence cart_needs_vaulting.
        $this->free_trial_helper->shouldReceive('is_free_trial_cart')->andReturn(false);

        $testee = $this->createTestee();
        $data   = $testee->script_data();

        $this->assertSame($cart_requires_vaulting, $data['cart_needs_vaulting']);
    }

    public function cart_requires_vaulting_provider(): array
    {
        return [
            'a cart requiring vaulting is reported as such' => [true],
            'a cart not requiring vaulting is reported as such' => [false],
        ];
    }

    /**
     * GIVEN a buyer who may or may not have an active WordPress session
     * WHEN the SDK bootstrap data is generated
     * THEN user.is_logged mirrors whether the buyer is logged in, so the
     *      free-trial save flow picks the logged-in create-payment-token
     *      endpoint versus the guest one
     *
     * @dataProvider logged_in_state_provider
     */
    public function testScriptDataReflectsBuyerLoginState(bool $is_logged_in): void
    {
        $this->stub_common_script_data_dependencies();
        when('is_user_logged_in')->justReturn($is_logged_in);

        $testee = $this->createTestee();
        $data   = $testee->script_data();

        $this->assertSame($is_logged_in, $data['user']['is_logged']);
    }

    public function logged_in_state_provider(): array
    {
        return [
            'a logged-in buyer is reported as logged in' => [true],
            'a guest buyer is reported as not logged in' => [false],
        ];
    }

    /**
     * GIVEN a merchant-configured 3D Secure contingency for the free-trial
     *       card-save (setup-token) flow
     * WHEN the SDK bootstrap data is generated
     * THEN verification_method carries the value produced by the
     *      woocommerce_paypal_payments_three_d_secure_contingency filter,
     *      matching the add-payment-method page's own filtering
     */
    public function testScriptDataAppliesThreeDSecureContingencyFilter(): void
    {
        $this->stub_common_script_data_dependencies();

        when('apply_filters')->alias(
            static function (string $filter, $value) {
                if ('woocommerce_paypal_payments_three_d_secure_contingency' === $filter) {
                    return 'SCA_ALWAYS';
                }
                return $value;
            }
        );

        $testee = $this->createTestee([], true, 'US', false, 'SCA_WHEN_REQUIRED');
        $data   = $testee->script_data();

        $this->assertSame('SCA_ALWAYS', $data['verification_method']);
    }

    /**
     * GIVEN a page whose HTML a full-page cache may keep for longer than a nonce lives
     * WHEN the SDK bootstrap data is generated
     * THEN the client token endpoint is printed without a nonce
     */
    public function testScriptDataPrintsTheClientTokenEndpointWithoutANonce(): void
    {
        $this->stub_common_script_data_dependencies();
        when('wp_create_nonce')->alias(static fn (string $action) => 'nonce-' . $action);

        $data = $this->createTestee()->script_data();

        $this->assertSame(ClientTokenEndpoint::ENDPOINT, $data['ajax']['client_token']['endpoint']);
        $this->assertArrayNotHasKey('nonce', $data['ajax']['client_token']);
    }

    /**
     * GIVEN card vaulting available through the vault v3 "save without
     *       purchase" endpoints
     * WHEN the SDK bootstrap data is generated
     * THEN the ajax payload carries the setup-token, logged-in
     *      payment-token and guest payment-token endpoints and nonces the
     *      free-trial checkout flow needs
     */
    public function testScriptDataIncludesFreeTrialVaultAjaxEndpoints(): void
    {
        $this->stub_common_script_data_dependencies();
        when('wp_create_nonce')->alias(static fn (string $action) => 'nonce-' . $action);

        $testee = $this->createTestee();
        $data   = $testee->script_data();

        $this->assertSame(CreateSetupToken::ENDPOINT, $data['ajax']['create_setup_token']['endpoint']);
        $this->assertSame(
            'nonce-' . CreateSetupToken::nonce(),
            $data['ajax']['create_setup_token']['nonce']
        );

        $this->assertSame(CreatePaymentToken::ENDPOINT, $data['ajax']['create_payment_token']['endpoint']);
        $this->assertSame(
            'nonce-' . CreatePaymentToken::nonce(),
            $data['ajax']['create_payment_token']['nonce']
        );

        $this->assertSame(
            CreatePaymentTokenForGuest::ENDPOINT,
            $data['ajax']['create_payment_token_for_guest']['endpoint']
        );
        $this->assertSame(
            'nonce-' . CreatePaymentTokenForGuest::nonce(),
            $data['ajax']['create_payment_token_for_guest']['nonce']
        );
    }

    /**
     * GIVEN a page context and a BCDC (Basic Credit and Debit Cards) setting
     * WHEN checking whether the v6 Basic Card button is enabled for that location
     * THEN the result depends on both the page context and the BCDC setting
     * AND checkout-block is eligible too, since BCDC now offers a block-checkout
     *     payment method alongside its classic payment-method row
     *
     * @dataProvider card_button_enablement_provider
     */
    public function testIsCardButtonEnabled(string $page_context, bool $bcdc_enabled, bool $expected): void
    {
        $this->context->shouldReceive('context')->andReturn($page_context);
        $this->card_payments_configuration->shouldReceive('is_bcdc_enabled')->andReturn($bcdc_enabled);

        $testee = $this->createTestee();

        $this->assertSame($expected, $testee->is_card_button_enabled());
    }

    public function card_button_enablement_provider(): array
    {
        return [
            'classic checkout with BCDC enabled renders the card button' => ['checkout', true, true],
            'classic checkout with BCDC disabled does not render the card button' => ['checkout', false, false],
            'pay-now with BCDC enabled renders the card button' => ['pay-now', true, true],
            'pay-now with BCDC disabled does not render the card button' => ['pay-now', false, false],
            'checkout-block with BCDC enabled is eligible for the block payment method' => ['checkout-block', true, true],
            'checkout-block with BCDC disabled is not eligible' => ['checkout-block', false, false],
            'product page is never eligible for the card button' => ['product', true, false],
            'cart page is never eligible for the card button' => ['cart', true, false],
        ];
    }

    /**
     * GIVEN BCDC configured for checkout/pay-now, with every smart-button
     *       location and ACDC turned off
     * WHEN checking whether the v6 SDK should load on the current page
     * THEN the SDK loads on checkout, pay-now and checkout-block purely because
     *      BCDC is enabled there, now that the button offers a block-checkout
     *      payment method alongside its classic row
     * AND it does not load on product or cart, since settings alone never
     *     enable it there
     *
     * @dataProvider should_load_for_card_button_provider
     */
    public function testShouldLoadOnCurrentPageForCardButton(string $page_context, bool $bcdc_enabled, bool $expected): void
    {
        $this->context->shouldReceive('context')->andReturn($page_context);
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->card_payments_configuration->shouldReceive('is_bcdc_enabled')->andReturn($bcdc_enabled);
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(false);

        $testee = $this->createTestee();

        $this->assertSame($expected, $testee->should_load_on_current_page());
    }

    public function should_load_for_card_button_provider(): array
    {
        return [
            'checkout with BCDC enabled loads the SDK' => ['checkout', true, true],
            'pay-now with BCDC enabled loads the SDK' => ['pay-now', true, true],
            'checkout with BCDC disabled does not load for the card button' => ['checkout', false, false],
            'product page never loads for the card button' => ['product', true, false],
            'cart page never loads for the card button' => ['cart', true, false],
            'checkout-block with BCDC enabled loads the SDK for the block payment method' => ['checkout-block', true, true],
        ];
    }

    /**
     * GIVEN a classic checkout page where BCDC is enabled for the settings-only gate
     * WHEN the SDK bootstrap data is generated
     * THEN card_button.row is true only when the CardButtonGateway is also among
     *      WooCommerce's available payment gateways
     * AND it is false whenever the gateway is unavailable — the same signal
     *     WooCommerce gives for ACDC-active-outside-Mexico, a free-trial cart,
     *     or a zero-total cart, since each of those removes the gateway itself
     * AND it is false for a cart containing a subscription, since BCDC is
     *     withheld there regardless of gateway availability
     * AND card_button.block_method is always false here, since the classic page
     *     has no block-checkout payment method to render
     *
     * @dataProvider card_button_row_provider
     */
    public function testScriptDataCardButtonRowReflectsAvailabilityOnClassicCheckout(bool $cart_contains_subscription, bool $gateway_available, bool $expected): void
    {
        $this->context->shouldReceive('context')->andReturn('checkout');
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->card_payments_configuration->shouldReceive('is_bcdc_enabled')->andReturn(true);
        $this->card_payments_configuration->shouldReceive('gateway_title')->andReturn('Credit Card');
        $this->card_payments_configuration->shouldReceive('show_name_on_card')->andReturn('no');
        $this->subscription_helper->shouldReceive('cart_contains_subscription')->andReturn($cart_contains_subscription);

        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(false);
        $this->session_handler->shouldReceive('order')->andReturn(null);
        $this->context->shouldReceive('is_paypal_continuation')->andReturn(false);
        $this->environment->shouldReceive('is_sandbox')->andReturn(false);
        $this->style_mapper->shouldReceive('styles_for_context')->andReturn(['borderRadius' => '4px']);

        when('WC')->justReturn($this->create_wc_stub($gateway_available ? [CardButtonGateway::ID => true] : []));
        when('wc_get_base_location')->justReturn(['country' => 'US']);
        when('get_woocommerce_currency')->justReturn('USD');
        when('get_locale')->justReturn('en_US');
        when('is_product')->justReturn(false);
        when('rest_url')->justReturn('https://example.com/wp-json/wc/store/v1/cart');
        when('wc_get_checkout_url')->justReturn('https://example.com/checkout');

        $testee = $this->createTestee();
        $data   = $testee->script_data();

        $this->assertSame($expected, $data['card_button']['row']);
        $this->assertFalse($data['card_button']['block_method']);
    }

    public function card_button_row_provider(): array
    {
        return [
            'gateway available and no subscription renders the row' => [false, true, true],
            'gateway unavailable never renders the row (ACDC-active, free trial, or zero-total cart)' => [false, false, false],
            'subscription cart withholds the row even though the gateway is available' => [true, true, false],
        ];
    }

    /**
     * GIVEN a WooCommerce Blocks checkout page where BCDC is enabled for the
     *       settings-only gate
     * WHEN the SDK bootstrap data is generated
     * THEN card_button.block_method is true only when the CardButtonGateway is
     *      also among WooCommerce's available payment gateways
     * AND it is false for a cart containing a subscription, since the shared
     *     availability policy withholds BCDC there regardless of the surface
     * AND card_button.row is always false here, since Blocks has no gateway
     *     row for the button to occupy
     *
     * @dataProvider card_button_row_provider
     */
    public function testScriptDataCardButtonBlockMethodReflectsAvailabilityOnBlockCheckout(bool $cart_contains_subscription, bool $gateway_available, bool $expected): void
    {
        $this->context->shouldReceive('context')->andReturn('checkout-block');
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->card_payments_configuration->shouldReceive('is_bcdc_enabled')->andReturn(true);
        $this->card_payments_configuration->shouldReceive('gateway_title')->andReturn('Credit Card');
        $this->card_payments_configuration->shouldReceive('show_name_on_card')->andReturn('no');
        $this->subscription_helper->shouldReceive('cart_contains_subscription')->andReturn($cart_contains_subscription);

        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(false);
        $this->session_handler->shouldReceive('order')->andReturn(null);
        $this->context->shouldReceive('is_paypal_continuation')->andReturn(false);
        $this->environment->shouldReceive('is_sandbox')->andReturn(false);
        $this->style_mapper->shouldReceive('styles_for_context')->andReturn(['borderRadius' => '4px']);

        when('WC')->justReturn($this->create_wc_stub($gateway_available ? [CardButtonGateway::ID => true] : []));
        when('wc_get_base_location')->justReturn(['country' => 'US']);
        when('get_woocommerce_currency')->justReturn('USD');
        when('get_locale')->justReturn('en_US');
        when('is_product')->justReturn(false);
        when('rest_url')->justReturn('https://example.com/wp-json/wc/store/v1/cart');
        when('wc_get_checkout_url')->justReturn('https://example.com/checkout');

        $testee = $this->createTestee();
        $data   = $testee->script_data();

        $this->assertSame($expected, $data['card_button']['block_method']);
        $this->assertFalse($data['card_button']['row']);
    }

    /**
     * GIVEN the CardButtonGateway is available, exposing its own title and
     *       supports list
     * WHEN the SDK bootstrap data is generated
     * THEN card_button.title carries that gateway's own user-facing title
     * AND card_button.supported_features carries that gateway's own supports
     *     list, never a borrowed one
     * AND both degrade to '' and ['products'] respectively when the gateway is
     *     unavailable, offering the button on no more carts than a registered
     *     gateway would
     * AND card_button.description carries that gateway's own description,
     *     unchanged (not entity-decoded, unlike the title), degrading to ''
     *     when the gateway is unavailable
     *
     * @dataProvider card_button_title_and_features_provider
     */
    public function testScriptDataCardButtonTitleAndSupportedFeaturesReflectOwnGateway(
        bool $gateway_available,
        string $expected_title,
        array $expected_supported_features,
        string $expected_description
    ): void {
        $this->stubScriptDataBaseline('checkout', 'checkout');
        $this->card_payments_configuration->shouldReceive('is_bcdc_enabled')->andReturn(true);

        $gateways = [];
        if ($gateway_available) {
            $gateway = Mockery::mock('WC_Payment_Gateway');
            $gateway->shouldReceive('get_title')->andReturn('Debit or Credit Card');
            $gateway->shouldReceive('get_description')->andReturn('Pay with your <strong>debit</strong> or credit card.');
            $gateway->supports = ['products', 'refunds'];
            $gateways[CardButtonGateway::ID] = $gateway;
        }

        when('WC')->justReturn($this->create_wc_stub($gateways));

        $testee = $this->createTestee();
        $data   = $testee->script_data();

        $this->assertSame($expected_title, $data['card_button']['title']);
        $this->assertSame($expected_supported_features, $data['card_button']['supported_features']);
        $this->assertSame($expected_description, $data['card_button']['description']);
    }

    public function card_button_title_and_features_provider(): array
    {
        return [
            'gateway available carries its own title and supports list' => [
                true, 'Debit or Credit Card', ['products', 'refunds'], 'Pay with your <strong>debit</strong> or credit card.',
            ],
            'gateway unavailable degrades to an empty title and products-only supports' => [
                false, '', ['products'], '',
            ],
        ];
    }

    /**
     * GIVEN block checkout with BCDC enabled and the CardButtonGateway available
     * AND the gateway's title is HTML-entity-encoded, the way
     *     WC_Payment_Gateway::get_title() returns it on a real store (e.g.
     *     "Debit &amp; Credit Cards")
     * WHEN the SDK bootstrap data is generated
     * THEN card_button.title is HTML-entity-decoded, since Blocks renders this
     *      value as plain text in the block payment method's label, aria-label
     *      and editor description — an undecoded title would display a literal
     *      "&amp;" and be read aloud as "ampersand" by a screen reader
     *
     * @dataProvider card_button_title_entity_decoding_provider
     */
    public function testScriptDataCardButtonTitleIsEntityDecodedOnBlockCheckout(string $encoded_title, string $expected_title): void
    {
        $this->context->shouldReceive('context')->andReturn('checkout-block');
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->card_payments_configuration->shouldReceive('is_bcdc_enabled')->andReturn(true);
        $this->card_payments_configuration->shouldReceive('gateway_title')->andReturn('Credit Card');
        $this->card_payments_configuration->shouldReceive('show_name_on_card')->andReturn('no');

        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(false);
        $this->session_handler->shouldReceive('order')->andReturn(null);
        $this->context->shouldReceive('is_paypal_continuation')->andReturn(false);
        $this->environment->shouldReceive('is_sandbox')->andReturn(false);
        $this->style_mapper->shouldReceive('styles_for_context')->andReturn(['borderRadius' => '4px']);

        $gateway = Mockery::mock('WC_Payment_Gateway');
        $gateway->shouldReceive('get_title')->andReturn($encoded_title);
        $gateway->shouldReceive('get_description')->andReturn('');
        $gateway->supports = ['products'];

        when('WC')->justReturn($this->create_wc_stub([CardButtonGateway::ID => $gateway]));
        when('wc_get_base_location')->justReturn(['country' => 'US']);
        when('get_woocommerce_currency')->justReturn('USD');
        when('get_locale')->justReturn('en_US');
        when('is_product')->justReturn(false);
        when('rest_url')->justReturn('https://example.com/wp-json/wc/store/v1/cart');
        when('wc_get_checkout_url')->justReturn('https://example.com/checkout');

        $testee = $this->createTestee();
        $data   = $testee->script_data();

        $this->assertSame($expected_title, $data['card_button']['title']);
    }

    public function card_button_title_entity_decoding_provider(): array
    {
        return [
            'ampersand entity decodes to a literal ampersand' => [
                'Debit &amp; Credit Cards', 'Debit & Credit Cards',
            ],
            'apostrophe entity decodes under ENT_QUOTES' => [
                "Merchant&#039;s Card", "Merchant's Card",
            ],
        ];
    }

    /**
     * GIVEN BCDC enabled and the CardButtonGateway available at checkout
     * WHEN the SDK bootstrap data is generated
     * THEN the card_button payload carries the payment method id, funding source,
     *      wrapper selector and button styling alongside its enabled flag
     * AND the front-end labels payload carries a card_declined key for the SDK to
     *     show when a card is declined — only the key's presence is pinned, not
     *     its wording, since the frontend renders whatever text arrives and this
     *     project revises user-facing copy independently of this test
     */
    public function testScriptDataCardButtonShapeAndCardDeclinedLabel(): void
    {
        $this->context->shouldReceive('context')->andReturn('checkout');
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->card_payments_configuration->shouldReceive('is_bcdc_enabled')->andReturn(true);
        $this->card_payments_configuration->shouldReceive('gateway_title')->andReturn('Credit Card');
        $this->card_payments_configuration->shouldReceive('show_name_on_card')->andReturn('no');

        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(false);
        $this->session_handler->shouldReceive('order')->andReturn(null);
        $this->context->shouldReceive('is_paypal_continuation')->andReturn(false);
        $this->environment->shouldReceive('is_sandbox')->andReturn(false);
        $this->style_mapper->shouldReceive('styles_for_context')->andReturn(['borderRadius' => '8px']);

        when('WC')->justReturn($this->create_wc_stub([CardButtonGateway::ID => true]));
        when('wc_get_base_location')->justReturn(['country' => 'US']);
        when('get_woocommerce_currency')->justReturn('USD');
        when('get_locale')->justReturn('en_US');
        when('is_product')->justReturn(false);
        when('rest_url')->justReturn('https://example.com/wp-json/wc/store/v1/cart');
        when('wc_get_checkout_url')->justReturn('https://example.com/checkout');

        $testee = $this->createTestee();
        $data   = $testee->script_data();

        $this->assertSame(CardButtonGateway::ID, $data['card_button']['payment_method']);
        $this->assertSame('card', $data['card_button']['funding_source']);
        $this->assertSame('#' . SdkV6Manager::CARD_BUTTON_WRAPPER_ID, $data['card_button']['wrapper']);
        $this->assertSame(
            [
                'borderRadius' => '8px',
                'height'       => SdkV6Manager::PAYMENT_BUTTON_HEIGHT,
                'width'        => '100%',
            ],
            $data['card_button']['styles']
        );
        $this->assertArrayHasKey('card_declined', $data['labels']);
        $this->assertNotSame('', $data['labels']['card_declined']);
    }

    /**
     * GIVEN a checkout page where the mini-cart smart button location is also enabled
     * WHEN the SDK bootstrap data is generated
     * THEN button_styles carries a shorter height for the mini-cart entry, since the
     *      mini-cart column is narrower than a page column and a full-height button
     *      there renders oversized
     * AND the checkout page's own entry keeps the full page-width button height, so the
     *     two heights differ within the same payload rather than both falling back to
     *     one hardcoded value
     */
    public function testScriptDataButtonStylesMiniCartHeightDiffersFromPageContext(): void
    {
        $this->stub_common_script_data_dependencies();
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')
            ->with('mini-cart')->andReturn(true);

        $testee = $this->createTestee();
        $data   = $testee->script_data();

        $this->assertSame(SdkV6Manager::PAYMENT_BUTTON_HEIGHT, $data['button_styles']['checkout']['height']);
        $this->assertSame(SdkV6Manager::MINI_CART_BUTTON_HEIGHT, $data['button_styles']['mini-cart']['height']);
    }

    /**
     * GIVEN the BCDC row is eligible to print (checkout, BCDC enabled, the
     *       gateway available, no subscription in the cart)
     * WHEN the card button wrapper is rendered
     * THEN exactly one hide-style for the CardButtonGateway payment method
     *      and one wrapper div with the BCDC wrapper id are printed
     */
    public function testRenderCardButtonWrapperPrintsHideStyleAndWrapperWhenRowApplies(): void
    {
        $this->context->shouldReceive('context')->andReturn('checkout');
        $this->card_payments_configuration->shouldReceive('is_bcdc_enabled')->andReturn(true);
        $this->subscription_helper->shouldReceive('cart_contains_subscription')->andReturn(false);

        when('WC')->justReturn($this->create_wc_stub([CardButtonGateway::ID => true]));

        $testee = $this->createTestee();

        ob_start();
        $testee->render_card_button_wrapper();
        $output = ob_get_clean();

        $this->assertSame(1, substr_count($output, "<style data-hide-gateway='" . CardButtonGateway::ID . "'>"));
        $this->assertSame(1, substr_count($output, '<div id="' . SdkV6Manager::CARD_BUTTON_WRAPPER_ID . '"></div>'));
        $this->assertStringContainsString('.wc_payment_method.payment_method_' . CardButtonGateway::ID, $output);
    }

    /**
     * GIVEN a page where the BCDC row does not apply (BCDC disabled for the
     *       current location)
     * WHEN the card button wrapper is rendered
     * THEN nothing is printed
     */
    public function testRenderCardButtonWrapperPrintsNothingWhenRowDoesNotApply(): void
    {
        $this->context->shouldReceive('context')->andReturn('checkout');
        $this->card_payments_configuration->shouldReceive('is_bcdc_enabled')->andReturn(false);

        $testee = $this->createTestee();

        ob_start();
        $testee->render_card_button_wrapper();
        $output = ob_get_clean();

        $this->assertSame('', $output);
    }

    /**
     * GIVEN a buyer on the pay-for-order page, where an available wallet gateway
     *       now gets its own payment-method row alongside BCDC
     * WHEN the SDK bootstrap data is generated
     * THEN each wallet's gateway subtree carries its id and wrapper selector,
     *      since is_method_gateway() tests CONTEXTS_WITH_GATEWAY_ROWS, which now
     *      includes 'pay-now' alongside 'checkout' so the pay-for-order page's
     *      payment-method list can offer wallets the same way checkout does
     */
    public function testScriptDataWalletGatewayPopulatedOnPayNow(): void
    {
        global $wp;
        $wp = (object) ['query_vars' => ['order-pay' => 123]];
        $_GET['key'] = 'wc_order_abc123';

        $order = Mockery::mock(\WC_Order::class);
        $order->shouldReceive('get_order_key')->andReturn('wc_order_abc123');
        $order->shouldReceive('get_total')->andReturn('49.99');

        $this->context->shouldReceive('context')->andReturn('pay-now');
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->card_payments_configuration->shouldReceive('gateway_title')->andReturn('Credit Card');
        $this->card_payments_configuration->shouldReceive('show_name_on_card')->andReturn('no');

        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(false);
        $this->session_handler->shouldReceive('order')->andReturn(null);
        $this->context->shouldReceive('is_paypal_continuation')->andReturn(false);
        $this->environment->shouldReceive('is_sandbox')->andReturn(false);
        $this->style_mapper->shouldReceive('styles_for_context')->andReturn(['borderRadius' => '4px']);

        when('WC')->justReturn($this->create_wc_stub([
            GooglePayGateway::ID => true,
            ApplePayGateway::ID  => true,
        ]));
        when('wc_get_order')->justReturn($order);
        when('wc_get_base_location')->justReturn(['country' => 'US']);
        when('get_woocommerce_currency')->justReturn('USD');
        when('get_locale')->justReturn('en_US');
        when('is_product')->justReturn(false);
        when('rest_url')->justReturn('https://example.com/wp-json/wc/store/v1/cart');
        when('wc_get_checkout_url')->justReturn('https://example.com/checkout');

        $testee = $this->createTestee();
        $data   = $testee->script_data();

        $this->assertSame(
            ['id' => GooglePayGateway::ID, 'wrapper' => '#' . SdkV6Manager::GOOGLE_PAY_WRAPPER_ID],
            $data['google_pay']['gateway']
        );
        $this->assertSame(
            ['id' => ApplePayGateway::ID, 'wrapper' => '#' . SdkV6Manager::APPLE_PAY_WRAPPER_ID],
            $data['apple_pay']['gateway']
        );
    }

    // -------------------------------------------------------------------------
    // script_data()[wallet]['supported_features']
    // -------------------------------------------------------------------------

    /**
     * GIVEN a wallet's own gateway is available, declaring its own supports list
     * WHEN the SDK bootstrap data is generated
     * THEN supported_features carries that gateway's supports, never a borrowed
     *      list, which is what keeps the wallet off a cart it cannot pay for
     *
     * @dataProvider wallet_supported_features_present_provider
     */
    public function testScriptDataWalletSupportedFeaturesReflectsOwnGatewayWhenAvailable(
        string $wallet_key,
        string $gateway_id,
        array $gateway_supports
    ): void {
        $this->stubScriptDataBaseline('checkout', 'checkout');

        $gateway = new WC_Payment_Gateway();
        $gateway->supports = $gateway_supports;

        when('WC')->justReturn($this->create_wc_stub([$gateway_id => $gateway]));

        $testee = $this->createTestee();
        $data   = $testee->script_data();

        $this->assertSame($gateway_supports, $data[$wallet_key]['supported_features']);
    }

    public function wallet_supported_features_present_provider(): array
    {
        return [
            'Apple Pay carries its own gateway supports' => ['apple_pay', ApplePayGateway::ID, ['products']],
            'Google Pay carries its own gateway supports, including subscriptions when vaulting is on' => [
                'google_pay', GooglePayGateway::ID, ['products', 'subscriptions'],
            ],
        ];
    }

    /**
     * GIVEN a wallet's gateway is unavailable, its v5 module not being loaded
     * WHEN the SDK bootstrap data is generated
     * THEN supported_features falls back to ['products'], offering the wallet on
     *      no more carts than a registered gateway would
     *
     * @dataProvider wallet_supported_features_absent_provider
     */
    public function testScriptDataWalletSupportedFeaturesFallsBackWhenGatewayAbsent(string $wallet_key): void
    {
        $this->stubScriptDataBaseline('checkout', 'checkout');

        when('WC')->justReturn($this->create_wc_stub([]));

        $testee = $this->createTestee();
        $data   = $testee->script_data();

        $this->assertSame(['products'], $data[$wallet_key]['supported_features']);
    }

    public function wallet_supported_features_absent_provider(): array
    {
        return [
            'Apple Pay falls back to products alone when its gateway is unavailable'  => ['apple_pay'],
            'Google Pay falls back to products alone when its gateway is unavailable' => ['google_pay'],
        ];
    }

    /**
     * GIVEN Apple Pay's gateway is available and Google Pay's is not
     * WHEN the SDK bootstrap data is generated
     * THEN each wallet resolves its own supported_features in the same call,
     *      rather than the two sharing one answer
     */
    public function testScriptDataWalletSupportedFeaturesResolvedIndependentlyPerWallet(): void
    {
        $this->stubScriptDataBaseline('checkout', 'checkout');

        $apple_pay_gateway = new WC_Payment_Gateway();
        $apple_pay_gateway->supports = ['products', 'subscriptions'];

        when('WC')->justReturn($this->create_wc_stub([ApplePayGateway::ID => $apple_pay_gateway]));

        $testee = $this->createTestee();
        $data   = $testee->script_data();

        $this->assertSame(['products', 'subscriptions'], $data['apple_pay']['supported_features']);
        $this->assertSame(['products'], $data['google_pay']['supported_features']);
    }

    /**
     * GIVEN the merchant's final-review setting, the buyer's page context, and (on the
     *       product page) the viewed product
     * WHEN the SDK bootstrap data is generated
     * THEN shipping.in_context reports, per context, whether that page should collect a
     *      shipping address and offer shipping options for every surface that consumes it
     *      (the PayPal popup, wallet sheets, and block express buttons): a final-review page
     *      always disables it; classic checkout and the pay-for-order page always disable it
     *      too, since checkout builds the WC order from its own posted address/shipping fields
     *      and the pay-for-order page pays an order already priced from itself, so neither page
     *      can let a wallet sheet collect a destination or total the order can't use; the block
     *      cart/checkout contexts enable it unconditionally, since the block components already
     *      gate on their own live cart state; the product page needs the store to ship at all
     *      and the viewed product to be physical and non-downloadable; and every remaining
     *      context (cart) falls back to whether the cart needs shipping at all
     * AND the mini-cart entry is always present alongside the current page's own entry,
     *     since the mini-cart can render on any page independently of it
     *
     * @dataProvider shipping_in_context_provider
     */
    public function testScriptDataShippingInContextPerContext(
        bool $final_review_enabled,
        string $page_context,
        bool $cart_needs_shipping,
        string $product_state,
        array $expected_in_context,
        bool $shipping_enabled = true,
        int $shipping_method_count = 1
    ): void {
        $this->context->shouldReceive('context')->andReturn($page_context);
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->card_payments_configuration->shouldReceive('gateway_title')->andReturn('Credit Card');
        $this->card_payments_configuration->shouldReceive('show_name_on_card')->andReturn('no');

        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(false);
        $this->session_handler->shouldReceive('order')->andReturn(null);
        $this->context->shouldReceive('is_paypal_continuation')->andReturn(false);
        $this->environment->shouldReceive('is_sandbox')->andReturn(false);
        $this->style_mapper->shouldReceive('styles_for_context')
            ->andReturn(['colorClass' => 'paypal-gold', 'borderRadius' => '24px']);

        $wc = $this->create_wc_stub();
        $cart = Mockery::mock();
        $cart->shouldReceive('needs_shipping')->andReturn($cart_needs_shipping);
        $cart->shouldReceive('is_empty')->andReturn(true);
        // Incidental to this test: script_data() always prices the Pay Later
        // message too, and the messaging location isn't 'product' here since
        // $this->context->location() stays unstubbed, so messages_amount()
        // falls through to the cart total for every non-pay-now context.
        $cart->shouldReceive('get_total')->with('edit')->andReturn('10.00');
        $wc->cart = $cart;

        $product = null;
        if ('virtual' === $product_state) {
            $product = $this->create_product_stub(true, false);
        } elseif ('downloadable' === $product_state) {
            $product = $this->create_product_stub(false, true);
        } elseif ('physical' === $product_state) {
            $product = $this->create_product_stub(false, false);
        }

        when('WC')->justReturn($wc);
        when('wc_get_base_location')->justReturn(['country' => 'US']);
        when('get_woocommerce_currency')->justReturn('USD');
        when('get_locale')->justReturn('en_US');
        when('is_product')->justReturn(false);
        when('rest_url')->justReturn('https://example.com/wp-json/wc/store/v1/cart');
        when('wc_get_checkout_url')->justReturn('https://example.com/checkout');
        when('wc_get_product')->justReturn($product);
        when('wc_shipping_enabled')->justReturn($shipping_enabled);
        when('wc_get_shipping_method_count')->justReturn($shipping_method_count);

        $testee = $this->createTestee([], true, 'US', $final_review_enabled);
        $data   = $testee->script_data();

        $this->assertSame($expected_in_context, $data['shipping']['in_context']);
    }

    public function shipping_in_context_provider(): array
    {
        return [
            'a final review page disables shipping everywhere' => [
                true, 'cart', true, 'none',
                ['cart' => false, 'mini-cart' => false],
            ],
            'classic checkout never collects shipping even when the cart needs it' => [
                false, 'checkout', true, 'none',
                ['checkout' => false, 'mini-cart' => true],
            ],
            'classic checkout stays disabled when the cart needs no shipping either' => [
                false, 'checkout', false, 'none',
                ['checkout' => false, 'mini-cart' => false],
            ],
            'the pay-for-order page never collects shipping even when the cart needs it' => [
                false, 'pay-now', true, 'none',
                ['pay-now' => false, 'mini-cart' => true],
            ],
            'the pay-for-order page stays disabled when the cart needs no shipping either' => [
                false, 'pay-now', false, 'none',
                ['pay-now' => false, 'mini-cart' => false],
            ],
            'cart page with a cart needing shipping enables shipping' => [
                false, 'cart', true, 'none',
                ['cart' => true, 'mini-cart' => true],
            ],
            'cart page with a cart that does not need shipping disables shipping' => [
                false, 'cart', false, 'none',
                ['cart' => false, 'mini-cart' => false],
            ],
            'product page with a physical product enables shipping even with an empty cart' => [
                false, 'product', false, 'physical',
                ['product' => true, 'mini-cart' => false],
            ],
            'product page with a physical product and a cart needing shipping enables shipping' => [
                false, 'product', true, 'physical',
                ['product' => true, 'mini-cart' => true],
            ],
            'product page with a virtual product disables shipping only for the product context' => [
                false, 'product', true, 'virtual',
                ['product' => false, 'mini-cart' => true],
            ],
            'product page with a downloadable product disables shipping only for the product context' => [
                false, 'product', true, 'downloadable',
                ['product' => false, 'mini-cart' => true],
            ],
            'product page with no resolvable product disables shipping only for the product context' => [
                false, 'product', true, 'none',
                ['product' => false, 'mini-cart' => true],
            ],
            'product page with a physical product disables shipping when the store has shipping disabled' => [
                false, 'product', true, 'physical',
                ['product' => false, 'mini-cart' => true],
                false, 1,
            ],
            'product page with a physical product disables shipping when the store has no shipping methods' => [
                false, 'product', true, 'physical',
                ['product' => false, 'mini-cart' => true],
                true, 0,
            ],
            'cart-block context enables shipping without consulting the cart' => [
                false, 'cart-block', false, 'none',
                ['cart-block' => true, 'mini-cart' => false],
            ],
            'checkout-block context enables shipping without consulting the cart' => [
                false, 'checkout-block', false, 'none',
                ['checkout-block' => true, 'mini-cart' => false],
            ],
            'a final review page disables the block contexts too' => [
                true, 'checkout-block', true, 'none',
                ['checkout-block' => false, 'mini-cart' => false],
            ],
        ];
    }

    /**
     * GIVEN whether any context collects a shipping address, and whether WooCommerce's
     *       countries service is available
     * WHEN the SDK bootstrap data is generated
     * THEN shipping.countries hands Google Pay the store's full shipping-country list
     *      whenever at least one context needs shipping, matching the classic
     *      integration, which always sent the whole list rather than trimming it to a
     *      restricted subset
     * AND it is empty when no context needs shipping, or when the countries service itself
     *     is unavailable
     *
     * @dataProvider shipping_countries_provider
     */
    public function testScriptDataShippingCountries(
        bool $final_review_enabled,
        bool $cart_needs_shipping,
        ?array $shipping_countries,
        array $expected_countries
    ): void {
        $this->context->shouldReceive('context')->andReturn('cart');
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->card_payments_configuration->shouldReceive('gateway_title')->andReturn('Credit Card');
        $this->card_payments_configuration->shouldReceive('show_name_on_card')->andReturn('no');

        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(false);
        $this->session_handler->shouldReceive('order')->andReturn(null);
        $this->context->shouldReceive('is_paypal_continuation')->andReturn(false);
        $this->environment->shouldReceive('is_sandbox')->andReturn(false);
        $this->style_mapper->shouldReceive('styles_for_context')
            ->andReturn(['colorClass' => 'paypal-gold', 'borderRadius' => '24px']);

        $wc = $this->create_wc_stub();
        $cart = Mockery::mock();
        $cart->shouldReceive('needs_shipping')->andReturn($cart_needs_shipping);
        $cart->shouldReceive('is_empty')->andReturn(true);
        // Incidental to this test: script_data() always prices the Pay Later
        // message too, and on this 'cart' page context messages_amount() falls
        // through to the cart total.
        $cart->shouldReceive('get_total')->with('edit')->andReturn('10.00');
        $wc->cart = $cart;

        if (null !== $shipping_countries) {
            $wc->countries = Mockery::mock();
            $wc->countries->shouldReceive('get_shipping_countries')->andReturn($shipping_countries);
        } else {
            $wc->countries = null;
        }

        when('WC')->justReturn($wc);
        when('wc_get_base_location')->justReturn(['country' => 'US']);
        when('get_woocommerce_currency')->justReturn('USD');
        when('get_locale')->justReturn('en_US');
        when('is_product')->justReturn(false);
        when('rest_url')->justReturn('https://example.com/wp-json/wc/store/v1/cart');
        when('wc_get_checkout_url')->justReturn('https://example.com/checkout');

        $testee = $this->createTestee([], true, 'US', $final_review_enabled);
        $data   = $testee->script_data();

        $this->assertSame($expected_countries, $data['shipping']['countries']);
    }

    public function shipping_countries_provider(): array
    {
        return [
            'no context needing shipping yields an empty country list' => [
                true, true, ['US' => 'United States'], [],
            ],
            'a context needing shipping returns the store\'s full shipping country list' => [
                false, true, ['US' => 'United States', 'CA' => 'Canada'], ['US', 'CA'],
            ],
            'no countries service available yields an empty list even though shipping is enabled' => [
                false, true, null, [],
            ],
        ];
    }

    /**
     * GIVEN the SDK bootstrap data is generated
     * WHEN reading the labels payload
     * THEN it carries exactly the expected keys, since a missing or renamed
     *      key breaks the frontend consumers, not the wording
     * AND every label is a non-empty string, since the exact copy is not the
     *     contract: the frontend renders whatever text arrives, and this project
     *     revises user-facing copy independently of this test
     */
    public function testScriptDataLabelsHaveTheExpectedKeys(): void
    {
        $this->context->shouldReceive('context')->andReturn('checkout-block');
        $this->card_payments_configuration->shouldReceive('is_acdc_enabled')->andReturn(false);
        $this->card_payments_configuration->shouldReceive('gateway_title')->andReturn('Credit Card');
        $this->card_payments_configuration->shouldReceive('show_name_on_card')->andReturn('no');

        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(false);
        $this->session_handler->shouldReceive('order')->andReturn(null);
        $this->context->shouldReceive('is_paypal_continuation')->andReturn(false);
        $this->environment->shouldReceive('is_sandbox')->andReturn(false);
        $this->style_mapper->shouldReceive('styles_for_context')
            ->andReturn(['colorClass' => 'paypal-gold', 'borderRadius' => '24px']);

        when('WC')->justReturn($this->create_wc_stub());
        when('wc_get_base_location')->justReturn(['country' => 'US']);
        when('get_woocommerce_currency')->justReturn('USD');
        when('get_locale')->justReturn('en_US');
        when('is_product')->justReturn(false);
        when('rest_url')->justReturn('https://example.com/wp-json/wc/store/v1/cart');
        when('wc_get_checkout_url')->justReturn('https://example.com/checkout');

        $testee = $this->createTestee();
        $data   = $testee->script_data();

        $this->assertSame(
            [
                'generic_error',
                'card_declined',
                'shipping_unserviceable',
                'fields_empty',
                'fields_not_valid',
                'subtotal',
                'shipping',
                'tax',
                'discount',
            ],
            array_keys($data['labels'])
        );

        foreach ($data['labels'] as $label) {
            $this->assertIsString($label);
            $this->assertNotSame('', $label);
        }
    }

    // -------------------------------------------------------------------------
    // determine_render_places()['product'] and the free-trial guard
    // -------------------------------------------------------------------------

    /**
     * GIVEN the smart button is enabled for the product location
     * WHEN determining which locations should render, for a range of viewed-product
     *      free-trial situations
     * THEN the product location is suppressed only when the viewed product is a genuine
     *      free-trial subscription — not merely a subscription, and not one carrying the
     *      native-PayPal-Subscriptions product meta
     *
     * @dataProvider free_trial_product_provider
     */
    public function testDetermineRenderPlacesProductGatedByFreeTrialProduct(
        bool $is_subscription,
        string $native_subscription_meta,
        int $trial_length,
        bool $is_synced,
        bool $expected_product
    ): void {
        $this->context->shouldReceive('init_context')->never();
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(true);

        $cart = Mockery::mock();
        $cart->shouldReceive('needs_payment')->andReturn(true);
        when('WC')->justReturn((object) ['cart' => $cart]);

        $product = Mockery::mock();
        when('wc_get_product')->justReturn($product);

        // One alias mock per class: a second Mockery::mock('alias:…') for the same
        // name leaves its expectations off the class the code actually calls.
        $subscriptions_product = Mockery::mock('alias:WC_Subscriptions_Product');
        $subscriptions_product->shouldReceive('is_subscription')
            ->andReturn($is_subscription);

        if ($is_subscription) {
            $product->shouldReceive('get_meta')
                ->with('_ppcp_enable_subscription_product')
                ->andReturn($native_subscription_meta);

            if ('yes' !== $native_subscription_meta) {
                $subscriptions_product->shouldReceive('get_trial_length')
                    ->andReturn($trial_length);

                if ($trial_length <= 0) {
                    Mockery::mock('alias:WC_Subscriptions_Synchroniser')
                        ->shouldReceive('is_product_synced')
                        ->andReturn($is_synced);
                }
            }
        }

        $testee = $this->createTestee([], true, 'US', false, 'SCA_WHEN_REQUIRED', null, true);

        $this->assertSame($expected_product, $testee->determine_render_places()['product']);
    }

    public function free_trial_product_provider(): array
    {
        return [
            'free-trial subscription product suppresses the product location' => [
                true, '', 5, false, false,
            ],
            'subscription product with no trial keeps the product location enabled' => [
                true, '', 0, false, true,
            ],
            'ordinary non-subscription product keeps the product location enabled' => [
                false, '', 0, false, true,
            ],
            'native-PayPal-Subscriptions product is not treated as a free trial' => [
                true, 'yes', 5, false, true,
            ],
        ];
    }

    // -------------------------------------------------------------------------
    // add_variation_message_amount() — woocommerce_available_variation filter
    // -------------------------------------------------------------------------

    /**
     * GIVEN a variable product's variation priced 200 including tax
     * WHEN the woocommerce_available_variation filter data is assembled for that variation
     * THEN ppcp_message_amount is added as a 2-decimal string taken from the
     *      tax-inclusive price, not a float
     * AND the rest of the incoming data (e.g. display_price) survives unchanged
     */
    public function testAddVariationMessageAmountAddsTaxInclusiveAmountAsString(): void
    {
        $variation = Mockery::mock(\WC_Product::class);
        when('wc_get_price_including_tax')->justReturn(200.0);

        $testee = $this->createTestee();
        $result = $testee->add_variation_message_amount(
            ['display_price' => 180.0, 'sku' => 'VAR-1'],
            null,
            $variation
        );

        $this->assertSame('200.00', $result['ppcp_message_amount']);
        $this->assertIsString($result['ppcp_message_amount']);
        $this->assertSame(180.0, $result['display_price']);
        $this->assertSame('VAR-1', $result['sku']);
    }

    /**
     * GIVEN a value that is not a WC_Product standing in for $variation (null, or an
     *       unrelated object), which the filter's callers cannot be trusted to avoid
     * WHEN the variation data is assembled
     * THEN the data is returned untouched, since there is no variation to price
     *
     * @dataProvider non_product_variation_provider
     */
    public function testAddVariationMessageAmountLeavesDataUntouchedWithoutAWcProductVariation($variation): void
    {
        $testee = $this->createTestee();
        $data   = ['display_price' => 180.0];

        $result = $testee->add_variation_message_amount($data, null, $variation);

        $this->assertSame($data, $result);
    }

    public function non_product_variation_provider(): array
    {
        return [
            'null variation' => [null],
            'a plain stdClass standing in for the variation' => [new \stdClass()],
        ];
    }

    /**
     * GIVEN the product-location smart button setting itself is off
     * WHEN determining which locations should render, even for a viewed product that would
     *      otherwise qualify as a free trial
     * THEN the product location stays suppressed by the location setting alone — the
     *      free-trial guard adds a restriction on top of the setting, it never overrides it
     */
    public function testDetermineRenderPlacesProductFalseWhenLocationDisabledRegardlessOfFreeTrialProduct(): void
    {
        $this->context->shouldReceive('init_context')->never();
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')
            ->with('product')
            ->andReturn(false);
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')
            ->andReturn(true)
            ->byDefault();

        $cart = Mockery::mock();
        $cart->shouldReceive('needs_payment')->andReturn(true);
        when('WC')->justReturn((object) ['cart' => $cart]);

        // No product/WC_Subscriptions_* stubbing at all: PHP's && short-circuit means
        // is_free_trial_product() must never be reached once the location setting is
        // off, so an unstubbed wc_get_product() call would fail this test if it were.
        $testee = $this->createTestee([], true, 'US', false, 'SCA_WHEN_REQUIRED', null, true);

        $this->assertFalse($testee->determine_render_places()['product']);
    }

    /**
     * GIVEN a free-trial subscription product is being viewed, which suppresses only the
     *       product location
     * WHEN determining which locations should render
     * THEN the checkout location keeps following its own, unrelated cart-based rule —
     *      proving the free-trial-product guard is scoped to 'product' and does not leak
     *      into the other returned locations
     */
    public function testDetermineRenderPlacesFreeTrialProductDoesNotAffectOtherLocations(): void
    {
        $this->context->shouldReceive('init_context')->never();
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(true);

        $cart = Mockery::mock();
        $cart->shouldReceive('needs_payment')->andReturn(true);
        when('WC')->justReturn((object) ['cart' => $cart]);

        $product = Mockery::mock();
        when('wc_get_product')->justReturn($product);
        $product->shouldReceive('get_meta')
            ->with('_ppcp_enable_subscription_product')
            ->andReturn('');

        $subscriptions_product = Mockery::mock('alias:WC_Subscriptions_Product');
        $subscriptions_product->shouldReceive('is_subscription')->andReturn(true);
        $subscriptions_product->shouldReceive('get_trial_length')->andReturn(5);

        $testee = $this->createTestee([], true, 'US', false, 'SCA_WHEN_REQUIRED', null, true);
        $result = $testee->determine_render_places();

        $this->assertFalse($result['product']);
        $this->assertTrue($result['checkout']);
    }

    /**
     * GIVEN the smart button is enabled for every location and the viewed product is
     *       priced, free, or a variable product whose cheapest variation is free
     * WHEN determining which locations should render
     * THEN the product location is suppressed only when the product is free and has
     *      no possible shipping cost, since PayPal rejects a zero-total order
     * AND a free product that still needs paid shipping keeps its button
     * AND the cart, checkout, mini-cart and pay-now locations are unaffected
     *
     * @dataProvider unpayable_free_product_provider
     */
    public function testDetermineRenderPlacesProductSuppressedOnlyForFreeProductWithoutShippingCost(
        bool $is_variable,
        float $price,
        bool $needs_shipping,
        bool $shipping_enabled,
        bool $expected_product
    ): void {
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(true);

        $cart = Mockery::mock();
        $cart->shouldReceive('needs_payment')->andReturn(true);
        when('WC')->justReturn((object) ['cart' => $cart]);

        $product = $this->create_product($is_variable ? 'variable' : 'simple', true, [true]);
        $product->shouldReceive('needs_shipping')->andReturn($needs_shipping);
        when('wc_get_product')->justReturn($product);
        when('wc_get_price_including_tax')->justReturn($price);
        when('wc_shipping_enabled')->justReturn($shipping_enabled);

        $this->assertSame(
            [
                'product'   => $expected_product,
                'cart'      => true,
                'checkout'  => true,
                'pay-now'   => true,
                'mini-cart' => true,
            ],
            $this->createTestee()->determine_render_places()
        );
    }

    public function unpayable_free_product_provider(): array
    {
        return [
            'free product needing no shipping is suppressed' => [false, 0.0, false, true, false],
            'free product needing shipping with shipping enabled keeps the button' => [false, 0.0, true, true, true],
            'free product needing shipping with shipping disabled is suppressed' => [false, 0.0, true, false, false],
            'priced product keeps the button' => [false, 10.0, false, true, true],
            'variable product priced at zero keeps the button' => [true, 0.0, false, true, true],
        ];
    }

    public function product_buyability_provider(): array
    {
        return [
            'in-stock simple product can be bought' => ['simple', true, [], true],
            'out-of-stock simple product cannot be bought' => ['simple', false, [], false],
            'external product cannot be bought' => ['external', true, [], false],
            'grouped product cannot be bought' => ['grouped', true, [], false],
            'variable product with an in-stock variation can be bought' => ['variable', false, [false, true], true],
            'variable product with only out-of-stock variations cannot be bought' => ['variable', true, [false, false], false],
            'variable product without variations cannot be bought' => ['variable', true, [], false],
        ];
    }

    /**
     * GIVEN the smart button is enabled for the product location
     * WHEN determining which locations should render for the viewed product
     * THEN the product location renders only if the product can be bought
     *
     * @dataProvider product_buyability_provider
     */
    public function testDetermineRenderPlacesProductFollowsWhetherProductCanBeBought(
        string $type,
        bool $in_stock,
        array $variation_stock,
        bool $expected
    ): void {
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(true);

        $cart = Mockery::mock();
        $cart->shouldReceive('needs_payment')->andReturn(true);
        when('WC')->justReturn((object) ['cart' => $cart]);

        when('wc_get_product')->justReturn($this->create_product($type, $in_stock, $variation_stock));
        when('wc_get_price_including_tax')->justReturn(10.0);

        $this->assertSame($expected, $this->createTestee()->determine_render_places()['product']);
    }

    /**
     * GIVEN a product page where a merchant filter decides if the product supports PayPal buttons
     * WHEN determining which locations should render for an in-stock simple product
     * THEN the product location follows the filter result
     *
     * @dataProvider payment_support_filter_provider
     */
    public function testDetermineRenderPlacesProductFollowsPaymentSupportFilter(bool $filter_result): void
    {
        expectApplied('woocommerce_paypal_payments_product_supports_payment_request_button')
            ->andReturn($filter_result);
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->andReturn(true);

        $cart = Mockery::mock();
        $cart->shouldReceive('needs_payment')->andReturn(true);
        when('WC')->justReturn((object) ['cart' => $cart]);

        when('wc_get_product')->justReturn($this->create_product('simple', true));
        when('wc_get_price_including_tax')->justReturn(10.0);

        $this->assertSame($filter_result, $this->createTestee()->determine_render_places()['product']);
    }

    public function payment_support_filter_provider(): array
    {
        return [
            'filter denies support' => [false],
            'filter allows support' => [true],
        ];
    }

    /**
     * GIVEN an earlier callback on the filter returned something other than an array
     *       (e.g. a string, or null)
     * WHEN the variation data is assembled
     * THEN the value is returned untouched rather than being coerced or causing a fatal
     *
     * @dataProvider non_array_data_provider
     */
    public function testAddVariationMessageAmountLeavesNonArrayDataUntouched($data): void
    {
        $variation = Mockery::mock(\WC_Product::class);

        $testee = $this->createTestee();
        $result = $testee->add_variation_message_amount($data, null, $variation);

        $this->assertSame($data, $result);
    }

    public function non_array_data_provider(): array
    {
        return [
            'a string returned by an earlier callback' => ['not-an-array'],
            'null returned by an earlier callback' => [null],
        ];
    }

    /**
     * GIVEN a merchant filter switches Pay Later messaging over to pricing through the
     *       cart-simulation endpoint
     * WHEN the variation data is assembled
     * THEN the data is returned untouched, since the front end does not read this value
     *      while simulation is on
     */
    public function testAddVariationMessageAmountLeavesDataUntouchedUnderCartSimulation(): void
    {
        expectApplied('woocommerce_paypal_payments_sdk_v6_messages_use_cart_simulation')
            ->once()
            ->andReturn(true);

        $variation = Mockery::mock(\WC_Product::class);
        $data      = ['display_price' => 180.0];

        $testee = $this->createTestee();
        $result = $testee->add_variation_message_amount($data, null, $variation);

        $this->assertSame($data, $result);
    }

    /**
     * GIVEN the disabled funding sources of a location do or do not contain venmo
     * WHEN the SDK bootstrap data is generated on that page
     * THEN the Venmo button is enabled for the page context only when venmo is not disabled
     *
     * @dataProvider venmo_page_context_provider
     */
    public function testScriptDataVenmoButtonFollowsDisabledFundingSourcesOfPageContext(string $page_context, array $disabled_sources, bool $expected): void
    {
        $this->stub_common_script_data_dependencies();
        $this->context->shouldReceive('context')->andReturn($page_context);
        $this->context->shouldReceive('location')->andReturn($page_context);
        $this->disabled_funding_sources->shouldReceive('sources')->with($page_context)->andReturn($disabled_sources);

        $data = $this->createTestee()->script_data();

        $this->assertSame([$page_context => $expected], $data['venmo_button']);
    }

    public function venmo_page_context_provider(): array
    {
        return [
            'checkout with no disabled sources shows venmo' => ['checkout', [], true],
            'checkout with venmo disabled hides venmo' => ['checkout', ['venmo'], false],
            'cart with only other sources disabled shows venmo' => ['cart', ['card', 'credit'], true],
            'cart with venmo among disabled sources hides venmo' => ['cart', ['card', 'venmo'], false],
        ];
    }

    /**
     * GIVEN the mini-cart button is enabled and venmo is disabled for the mini-cart only
     * WHEN the SDK bootstrap data is generated on the checkout page
     * THEN the Venmo button is decided separately per location
     *      (shown on the checkout, hidden in the mini-cart)
     */
    public function testScriptDataVenmoButtonIsDecidedSeparatelyForMiniCart(): void
    {
        $this->stub_common_script_data_dependencies();
        $this->context->shouldReceive('context')->andReturn('checkout');
        $this->context->shouldReceive('location')->andReturn('checkout');
        $this->settings_status->shouldReceive('is_smart_button_enabled_for_location')->with('mini-cart')->andReturn(true);
        $this->disabled_funding_sources->shouldReceive('sources')->with('checkout')->andReturn([]);
        $this->disabled_funding_sources->shouldReceive('sources')->with('mini-cart')->andReturn(['venmo']);

        $data = $this->createTestee()->script_data();

        $this->assertSame(['checkout' => true, 'mini-cart' => false], $data['venmo_button']);
    }

    /**
     * GIVEN the mini-cart button is disabled and the page has no button context
     * WHEN the SDK bootstrap data is generated
     * THEN no Venmo decision is sent for any location
     */
    public function testScriptDataVenmoButtonIsEmptyWithoutButtonLocations(): void
    {
        $this->stub_common_script_data_dependencies();
        $this->context->shouldReceive('context')->andReturn('');
        $this->context->shouldReceive('location')->andReturn('');

        $data = $this->createTestee()->script_data();

        $this->assertSame([], $data['venmo_button']);
    }

    private function stub_customer_with_billing_country(?string $billing_country): void
    {
        $wc = $this->create_wc_stub();

        if (null !== $billing_country) {
            $customer = Mockery::mock(\WC_Customer::class);
            $customer->shouldReceive('get_billing_country')->andReturn($billing_country);
            $wc->customer = $customer;
        }

        when('WC')->justReturn($wc);
    }

    /**
     * GIVEN a live (production) PayPal environment and a buyer with a billing country
     * WHEN the SDK bootstrap data is generated
     * THEN no test buyer country is sent, so real buyers are never relocated
     */
    public function testScriptDataSendsNoTestBuyerCountryInProduction(): void
    {
        $this->stub_common_script_data_dependencies();
        $this->environment->shouldReceive('is_sandbox')->andReturn(false);
        $this->stub_customer_with_billing_country('DE');

        $data = $this->createTestee()->script_data();

        $this->assertSame('', $data['test_buyer_country']);
    }

    /**
     * GIVEN the sandbox environment on a site where WP_DEBUG is not defined
     * AND a buyer with a billing country
     * WHEN the SDK bootstrap data is generated
     * THEN no test buyer country is sent
     */
    public function testScriptDataSendsNoTestBuyerCountryInSandboxWithoutWpDebug(): void
    {
        if (defined('WP_DEBUG')) {
            $this->markTestSkipped('WP_DEBUG is already defined in this process.');
        }

        $this->stub_common_script_data_dependencies();
        $this->environment->shouldReceive('is_sandbox')->andReturn(true);
        $this->stub_customer_with_billing_country('DE');

        $data = $this->createTestee()->script_data();

        $this->assertSame('', $data['test_buyer_country']);
    }

    /**
     * GIVEN the sandbox environment with WP_DEBUG on
     * AND a customer whose billing country is set, empty or malformed, or no customer at all
     * WHEN the SDK bootstrap data is generated
     * THEN the test buyer country is the billing country only when it is a two-letter code
     * AND it is empty otherwise
     *
     * WP_DEBUG is a constant that cannot be undefined again, so each case runs in its own process.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     * @dataProvider test_buyer_country_in_sandbox_provider
     */
    public function testScriptDataTestBuyerCountryInSandboxWithWpDebug(?string $billing_country, string $expected): void
    {
        define('WP_DEBUG', true);

        $this->stub_common_script_data_dependencies();
        $this->environment->shouldReceive('is_sandbox')->andReturn(true);
        $this->stub_customer_with_billing_country($billing_country);

        $data = $this->createTestee()->script_data();

        $this->assertSame($expected, $data['test_buyer_country']);
    }

    public function test_buyer_country_in_sandbox_provider(): array
    {
        return [
            'two-letter billing country is simulated'    => ['US', 'US'],
            'empty billing country sends nothing'        => ['', ''],
            'three-letter billing country sends nothing' => ['USA', ''],
            'one-letter billing country sends nothing'   => ['U', ''],
            'no customer sends nothing'                  => [null, ''],
        ];
    }

    /**
     * GIVEN the sandbox environment with WP_DEBUG defined but false
     * AND a buyer with a billing country
     * WHEN the SDK bootstrap data is generated
     * THEN no test buyer country is sent
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testScriptDataSendsNoTestBuyerCountryInSandboxWhenWpDebugIsFalse(): void
    {
        define('WP_DEBUG', false);

        $this->stub_common_script_data_dependencies();
        $this->environment->shouldReceive('is_sandbox')->andReturn(true);
        $this->stub_customer_with_billing_country('DE');

        $data = $this->createTestee()->script_data();

        $this->assertSame('', $data['test_buyer_country']);
    }
}

/**
 * Testable subclass overriding the protected WCS-active check so the free-trial-product
 * tests can exercise FreeTrialHandlerTrait's real logic without depending on whether the
 * real WC_Subscriptions class happens to be loaded.
 */
class TestableSdkV6ManagerWithWcsActive extends SdkV6Manager
{
    protected function is_wcs_plugin_active(): bool
    {
        return true;
    }
}
