<?php
declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\VaultComponent;

use Mockery;
use stdClass;
use WC_Payment_Token;
use WooCommerce\PayPalCommerce\TestCase;
use WooCommerce\PayPalCommerce\Vendor\Psr\Container\ContainerInterface;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\PayPalGateway;
use WooCommerce\PayPalCommerce\WcPaymentTokens\PaymentTokenPayPal;
use WooCommerce\PayPalCommerce\WcSubscriptions\Helper\FreeTrialSubscriptionHelper;
use function Brain\Monkey\Filters\expectAdded;
use function Brain\Monkey\Functions\when;

class VaultComponentModuleTest extends TestCase {

	private const HOOK = 'woocommerce_payment_gateway_get_saved_payment_method_option_html';

	private const HTML = '<li class="woocommerce-SavedPaymentMethods-token"><input type="radio" /><label for="x">PayPal</label></li>';

	private const INJECTED_HTML = '<li class="woocommerce-SavedPaymentMethods-token"><input type="radio" /><label style="display:none" for="x">PayPal</label><div id="ppcp-vault-component"></div></li>';

	/**
	 * @var callable
	 */
	private $filter;

	private bool $free_trial_cart = false;

	/**
	 * A null $v6_owns_page means the container has no `sdk-v6.owns-current-page` service.
	 */
	private function boot_module( bool $eligible = true, ?bool $v6_owns_page = null ): void {
		$container = Mockery::mock( ContainerInterface::class );

		$container->allows( 'get' )->with( 'vault-component.eligibility.check' )->andReturn(
			static fn(): bool => $eligible
		);

		$free_trial_helper = Mockery::mock( FreeTrialSubscriptionHelper::class );
		$free_trial_helper->allows( 'is_free_trial_cart' )->andReturnUsing(
			fn(): bool => $this->free_trial_cart
		);
		$container->allows( 'get' )->with( 'wc-subscriptions.free-trial-subscription-helper' )->andReturn( $free_trial_helper );

		$container->allows( 'has' )->with( 'sdk-v6.owns-current-page' )->andReturn( null !== $v6_owns_page );
		if ( null !== $v6_owns_page ) {
			$container->allows( 'get' )->with( 'sdk-v6.owns-current-page' )->andReturn(
				static fn(): bool => $v6_owns_page
			);
		}

		expectAdded( self::HOOK )->whenHappen(
			function ( callable $callback ): void {
				$this->filter = $callback;
			}
		);

		( new VaultComponentModule() )->run( $container );
	}

	private function paypal_token(): PaymentTokenPayPal {
		return Mockery::mock( PaymentTokenPayPal::class );
	}

	private function gateway( string $id ): stdClass {
		$gateway     = new stdClass();
		$gateway->id = $id;

		return $gateway;
	}

	private function render( WC_Payment_Token $token, string $gateway_id = PayPalGateway::ID ): string {
		return ( $this->filter )( self::HTML, $token, $this->gateway( $gateway_id ) );
	}

	/**
	 * GIVEN an eligible buyer on the checkout page with a saved PayPal token
	 * WHEN the saved payment method HTML is rendered
	 * THEN the vault component container is added to the list item
	 * AND the native label is hidden
	 */
	public function test_injects_vault_component_for_paypal_token_on_checkout(): void {
		when( 'is_checkout_pay_page' )->justReturn( false );
		$this->boot_module();

		$this->assertSame( self::INJECTED_HTML, $this->render( $this->paypal_token() ) );
	}

	/**
	 * GIVEN the order-pay page that SDK v6 owns
	 * WHEN the saved payment method HTML is rendered
	 * THEN the native HTML is returned unchanged
	 */
	public function test_keeps_native_label_on_order_pay_page_owned_by_sdk_v6(): void {
		when( 'is_checkout_pay_page' )->justReturn( true );
		$this->boot_module( true, true );

		$this->assertSame( self::HTML, $this->render( $this->paypal_token() ) );
	}

	/**
	 * GIVEN the order-pay page that SDK v6 does not own
	 * WHEN the saved payment method HTML is rendered
	 * THEN the vault component container is still injected
	 */
	public function test_injects_on_order_pay_page_when_sdk_v6_does_not_own_the_page(): void {
		when( 'is_checkout_pay_page' )->justReturn( true );
		$this->boot_module( true, false );

		$this->assertSame( self::INJECTED_HTML, $this->render( $this->paypal_token() ) );
	}

	/**
	 * GIVEN the order-pay page and no SDK v6 module registered
	 * WHEN the saved payment method HTML is rendered
	 * THEN the vault component container is still injected
	 */
	public function test_injects_on_order_pay_page_when_sdk_v6_is_not_available(): void {
		when( 'is_checkout_pay_page' )->justReturn( true );
		$this->boot_module( true, null );

		$this->assertSame( self::INJECTED_HTML, $this->render( $this->paypal_token() ) );
	}

	/**
	 * GIVEN a free-trial subscription cart
	 * WHEN the saved payment method HTML is rendered
	 * THEN the native HTML is returned unchanged
	 */
	public function test_keeps_native_label_for_free_trial_cart(): void {
		when( 'is_checkout_pay_page' )->justReturn( false );
		$this->free_trial_cart = true;
		$this->boot_module();

		$this->assertSame( self::HTML, $this->render( $this->paypal_token() ) );
	}

	/**
	 * GIVEN a buyer not eligible for the vault component
	 * WHEN the saved payment method HTML is rendered
	 * THEN the native HTML is returned unchanged
	 */
	public function test_keeps_native_label_when_vault_component_is_not_eligible(): void {
		when( 'is_checkout_pay_page' )->justReturn( false );
		$this->boot_module( false );

		$this->assertSame( self::HTML, $this->render( $this->paypal_token() ) );
	}

	/**
	 * GIVEN a saved token of another gateway
	 * WHEN the saved payment method HTML is rendered
	 * THEN the native HTML is returned unchanged
	 */
	public function test_keeps_native_label_for_non_paypal_gateway(): void {
		when( 'is_checkout_pay_page' )->justReturn( false );
		$this->boot_module();

		$this->assertSame( self::HTML, $this->render( $this->paypal_token(), 'ppcp-credit-card-gateway' ) );
	}

	/**
	 * GIVEN a saved token of the PayPal gateway that is not a PayPal wallet token
	 * WHEN the saved payment method HTML is rendered
	 * THEN the native HTML is returned unchanged
	 */
	public function test_keeps_native_label_for_non_paypal_token_type(): void {
		when( 'is_checkout_pay_page' )->justReturn( false );
		$this->boot_module();

		$this->assertSame( self::HTML, $this->render( Mockery::mock( WC_Payment_Token::class ) ) );
	}

	/**
	 * GIVEN two saved PayPal tokens listed on checkout
	 * WHEN both are rendered
	 * THEN only the first one receives the vault component container
	 */
	public function test_injects_vault_component_only_for_first_saved_token(): void {
		when( 'is_checkout_pay_page' )->justReturn( false );
		$this->boot_module();

		$first  = $this->render( $this->paypal_token() );
		$second = $this->render( $this->paypal_token() );

		$this->assertSame( [ self::INJECTED_HTML, self::HTML ], [ $first, $second ] );
	}
}
