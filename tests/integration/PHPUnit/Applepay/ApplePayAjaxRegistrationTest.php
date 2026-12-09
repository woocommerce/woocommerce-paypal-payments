<?php
declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\Tests\Integration\Applepay;

use Closure;
use Mockery;
use ReflectionFunction;
use WooCommerce\PayPalCommerce\Applepay\ApplepayModule;
use WooCommerce\PayPalCommerce\Applepay\Helper\AvailabilityNotice;
use WooCommerce\PayPalCommerce\Tests\Integration\IntegrationMockedTestCase;

/**
 * @covers \WooCommerce\PayPalCommerce\Applepay\ApplepayModule
 */
class ApplePayAjaxRegistrationTest extends IntegrationMockedTestCase
{
	private const SDK_V6_FLAG   = 'woocommerce.feature-flags.woocommerce_paypal_payments.sdk_v6_enabled';
	private const APPLEPAY_FLAG = 'woocommerce.feature-flags.woocommerce_paypal_payments.applepay_enabled';

	private const NATIVE_SUBSCRIPTIONS_MODE   = 'subscriptions_api';
	private const VAULTING_SUBSCRIPTIONS_MODE = 'vaulting_api';

	private const MERCHANT_VALIDATION_ACTION = 'ppcp_validate';

	private const V5_PAYMENT_SHEET_ACTIONS = array(
		'ppcp_create_order',
		'ppcp_update_shipping_contact',
		'ppcp_update_shipping_method',
	);

	public function ajax_action_prefix_provider(): array
	{
		return array(
			'for logged-in users' => array( 'wp_ajax_' ),
			'for guests'          => array( 'wp_ajax_nopriv_' ),
		);
	}

	/**
	 * GIVEN the SDK v6 module is loaded and Apple Pay is available on the store
	 * WHEN the Apple Pay module runs its init callback
	 * THEN ppcp_validate has a handler
	 *
	 * @dataProvider ajax_action_prefix_provider
	 */
	public function test_merchant_validation_has_a_handler_when_sdk_v6_is_loaded( string $prefix ): void
	{
		$this->boot_and_run_apple_pay_init( true );

		$this->assertNotFalse( has_action( $prefix . self::MERCHANT_VALIDATION_ACTION ) );
	}

	/**
	 * GIVEN the SDK v6 module is loaded and Apple Pay is available on the store
	 * WHEN the Apple Pay module runs its init callback
	 * THEN ppcp_create_order, the shipping contact update and the shipping method update have no handler
	 *
	 * @dataProvider v5_payment_sheet_action_provider
	 */
	public function test_v5_payment_sheet_action_has_no_handler_when_sdk_v6_is_loaded( string $hook ): void
	{
		$this->boot_and_run_apple_pay_init( true );

		$this->assertFalse( has_action( $hook ) );
	}

	/**
	 * GIVEN the SDK v6 module is not loaded and Apple Pay is available on the store
	 * WHEN the Apple Pay module runs its init callback
	 * THEN merchant validation and every v5 payment sheet action have a handler, for users and guests
	 *
	 * @dataProvider all_ajax_hook_provider
	 */
	public function test_every_apple_pay_action_has_a_handler_when_sdk_v6_is_not_loaded( string $hook ): void
	{
		$this->boot_and_run_apple_pay_init( false );

		$this->assertNotFalse( has_action( $hook ) );
	}

	/**
	 * GIVEN the SDK v6 module is loaded, the store uses native PayPal Subscriptions and Apple Pay is available
	 * WHEN the Apple Pay module runs its init callback
	 * THEN merchant validation and every v5 payment sheet action have a handler, for users and guests
	 *
	 * @dataProvider all_ajax_hook_provider
	 */
	public function test_every_apple_pay_action_has_a_handler_when_sdk_v6_is_loaded_with_native_subscriptions( string $hook ): void
	{
		$this->boot_and_run_apple_pay_init( true, self::NATIVE_SUBSCRIPTIONS_MODE );

		$this->assertNotFalse( has_action( $hook ) );
	}

	public function v5_payment_sheet_action_provider(): array
	{
		return $this->hook_cases( self::V5_PAYMENT_SHEET_ACTIONS );
	}

	public function all_ajax_hook_provider(): array
	{
		return $this->hook_cases(
			array_merge( array( self::MERCHANT_VALIDATION_ACTION ), self::V5_PAYMENT_SHEET_ACTIONS )
		);
	}

	private function hook_cases( array $actions ): array
	{
		$cases = array();
		foreach ( $actions as $action ) {
			foreach ( array( 'wp_ajax_', 'wp_ajax_nopriv_' ) as $prefix ) {
				$cases[ $prefix . $action ] = array( $prefix . $action );
			}
		}

		return $cases;
	}

	/**
	 * The real `init` has already fired when a test runs, so the callback the Apple Pay module
	 * registers on a fresh boot never executes on its own. The test runs exactly that callback,
	 * with eligibility, server support and availability resolved to true, because
	 * the integration site has no onboarded merchant, no HTTPS and no Apple Pay product status.
	 */
	private function boot_and_run_apple_pay_init(
		bool $sdk_v6_loaded,
		string $subscriptions_mode = self::VAULTING_SUBSCRIPTIONS_MODE
	): void {
		add_filter( self::SDK_V6_FLAG, $sdk_v6_loaded ? '__return_true' : '__return_false' );
		add_filter( self::APPLEPAY_FLAG, '__return_true' );

		remove_all_actions( 'init' );
		$actions = array_merge( array( self::MERCHANT_VALIDATION_ACTION ), self::V5_PAYMENT_SHEET_ACTIONS );
		foreach ( $actions as $action ) {
			remove_all_actions( 'wp_ajax_' . $action );
			remove_all_actions( 'wp_ajax_nopriv_' . $action );
		}

		$container = $this->bootstrapModule(
			array(
				'applepay.eligible'            => static function (): bool {
					return true;
				},
				'applepay.server_supported'    => static function (): bool {
					return true;
				},
				'applepay.available'           => static function (): bool {
					return true;
				},
				'applepay.availability_notice' => static function (): AvailabilityNotice {
					return Mockery::mock( AvailabilityNotice::class )->shouldIgnoreMissing();
				},
				'button.subscriptions-mode'    => static function () use ( $subscriptions_mode ): callable {
					return static function () use ( $subscriptions_mode ): string {
						return $subscriptions_mode;
					};
				},
			)
		);

		$this->assertSame( $sdk_v6_loaded, $container->has( 'sdk-v6.owns-current-page' ) );

		$this->assertSame( 1, $this->run_apple_pay_init_callbacks() );
	}

	private function run_apple_pay_init_callbacks(): int
	{
		$ran = 0;
		foreach ( $GLOBALS['wp_filter']['init']->callbacks[1] ?? array() as $registered ) {
			$callback = $registered['function'];
			if ( ! $callback instanceof Closure ) {
				continue;
			}

			$scope = ( new ReflectionFunction( $callback ) )->getClosureScopeClass();
			if ( $scope && ApplepayModule::class === $scope->getName() ) {
				$callback();
				++$ran;
			}
		}

		return $ran;
	}
}
