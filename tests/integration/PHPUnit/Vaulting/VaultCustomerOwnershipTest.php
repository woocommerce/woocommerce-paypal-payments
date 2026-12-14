<?php
declare( strict_types=1 );

namespace WooCommerce\PayPalCommerce\Tests\Integration\Vaulting;

use Mockery;
use WC_Order;
use WC_Payment_Tokens;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Order;
use WooCommerce\PayPalCommerce\ApiClient\Entity\PaymentSource;
use WooCommerce\PayPalCommerce\Settings\Data\SettingsModel;
use WooCommerce\PayPalCommerce\Tests\Integration\IntegrationMockedTestCase;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\PayPalGateway;

class VaultCustomerOwnershipTest extends IntegrationMockedTestCase {
	private const NOT_SAVED_NOTE = 'The payment method was not saved for the customer.';

	private int $owner_id;
	private int $payer_id;
	private WC_Order $wc_order;

	/** @var mixed */
	private $original_settings;

	public function setUp(): void {
		parent::setUp();

		require_once ABSPATH . 'wp-admin/includes/user.php';

		$this->original_settings = get_option( SettingsModel::OPTION_KEY, null );

		$this->owner_id = $this->create_user( 'vault_owner' );
		$this->payer_id = $this->create_user( 'vault_payer' );
		update_user_meta( $this->owner_id, '_ppcp_target_customer_id', 'CUST-OWNER' );

		$this->wc_order = new WC_Order();
		$this->wc_order->set_customer_id( $this->owner_id );
		$this->wc_order->set_payment_method( PayPalGateway::ID );
		$this->wc_order->save();
	}

	public function tearDown(): void {
		$this->wc_order->delete( true );
		wp_delete_user( $this->owner_id );
		wp_delete_user( $this->payer_id );

		if ( null === $this->original_settings ) {
			delete_option( SettingsModel::OPTION_KEY );
		} else {
			update_option( SettingsModel::OPTION_KEY, $this->original_settings );
		}

		parent::tearDown();
	}

	/**
	 * GIVEN a customer with a stored vault customer and a saved PayPal token, who owns an order
	 * AND another logged-in user who pays that order and returns a vault customer of their own
	 * WHEN the order has been processed
	 * THEN the owner's stored vault customer is not overwritten
	 * AND the owner's saved payment tokens are unchanged
	 * AND the order carries a note that the payment method was not saved
	 */
	public function test_vault_customer_of_another_payer_is_not_saved_for_the_order_customer(): void {
		$this->create_saved_paypal_token_for( $this->owner_id );
		$tokens_before = $this->token_ids_of( $this->owner_id );

		$this->activate_save_payment_methods_hooks();
		wp_set_current_user( $this->payer_id );

		do_action(
			'woocommerce_paypal_payments_after_order_processor',
			$this->wc_order,
			$this->paypal_order_vaulted_for( 'CUST-PAYER', 'TOKEN-PAYER' )
		);

		$this->assertSame( 'CUST-OWNER', get_user_meta( $this->owner_id, '_ppcp_target_customer_id', true ) );
		$this->assertSame( $tokens_before, $this->token_ids_of( $this->owner_id ) );
		$this->assertContains( self::NOT_SAVED_NOTE, $this->note_contents_of( $this->wc_order ) );
	}

	private function create_user( string $prefix ): int {
		$login   = $prefix . '_' . uniqid();
		$user_id = wp_create_user( $login, 'password', $login . '@example.com' );
		$this->assertIsInt( $user_id );

		return $user_id;
	}

	private function create_saved_paypal_token_for( int $user_id ): void {
		$this->createAPaymentTokenForTheCustomer( $user_id, PayPalGateway::ID );
	}

	/**
	 * @return int[]
	 */
	private function token_ids_of( int $user_id ): array {
		$ids = array_keys( WC_Payment_Tokens::get_customer_tokens( $user_id, PayPalGateway::ID ) );
		sort( $ids );

		return $ids;
	}

	/**
	 * Registers only the save-payment-methods hooks: the handlers of the boot-time container
	 * are removed first, and WordPress' own `after_setup_theme` has already run by now.
	 */
	private function activate_save_payment_methods_hooks(): void {
		$settings = get_option( SettingsModel::OPTION_KEY, array() );
		update_option(
			SettingsModel::OPTION_KEY,
			array_merge( is_array( $settings ) ? $settings : array(), array( 'save_paypal_and_venmo' => true ) )
		);

		remove_all_actions( 'after_setup_theme' );
		remove_all_actions( 'woocommerce_paypal_payments_after_order_processor' );

		$this->bootstrapModule(
			array(
				'save-payment-methods.eligible' => static function (): bool {
					return true;
				},
			)
		);

		do_action( 'after_setup_theme' );
	}

	private function paypal_order_vaulted_for( string $paypal_customer_id, string $token_id ): Order {
		$payment_source = new PaymentSource(
			'paypal',
			(object) array(
				'email_address' => 'payer@example.com',
				'attributes'    => (object) array(
					'vault' => (object) array(
						'id'       => $token_id,
						'customer' => (object) array( 'id' => $paypal_customer_id ),
					),
				),
			)
		);

		$order = Mockery::mock( Order::class );
		$order->allows( 'payment_source' )->andReturn( $payment_source );

		return $order;
	}

	/**
	 * @return string[]
	 */
	private function note_contents_of( WC_Order $wc_order ): array {
		$notes = wc_get_order_notes( array( 'order_id' => $wc_order->get_id() ) );

		return array_map(
			static function ( $note ): string {
				return (string) $note->content;
			},
			$notes
		);
	}
}
