<?php
declare( strict_types = 1 );

namespace WooCommerce\PayPalCommerce\OrderEndpoints\Helper;

use Error;
use Mockery;
use ReflectionMethod;
use WC_Customer;
use WC_Order;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;
use WC_Product;
use Brain\Monkey\Filters;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Money;
use WooCommerce\PayPalCommerce\ApiClient\Entity\ShippingOption;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Address;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Order;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Payer;
use WooCommerce\PayPalCommerce\ApiClient\Entity\PayerName;
use WooCommerce\PayPalCommerce\ApiClient\Entity\PaymentSource;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Phone;
use WooCommerce\PayPalCommerce\ApiClient\Entity\PhoneWithType;
use WooCommerce\PayPalCommerce\ApiClient\Entity\PurchaseUnit;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Shipping;
use WooCommerce\PayPalCommerce\ApiClient\Factory\AddressFactory;
use WooCommerce\PayPalCommerce\ApiClient\Factory\PayerFactory;
use WooCommerce\PayPalCommerce\ApiClient\Factory\ShippingFactory;
use WooCommerce\PayPalCommerce\Button\Session\CartData;
use WooCommerce\PayPalCommerce\Button\Session\CartDataFactory;
use WooCommerce\PayPalCommerce\Session\SessionHandler;
use WooCommerce\PayPalCommerce\TestCase;
use WooCommerce\PayPalCommerce\WcGateway\FundingSource\FundingSourceRenderer;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\PayPalGateway;
use WooCommerce\PayPalCommerce\WcSubscriptions\Helper\SubscriptionHelper;
use function Brain\Monkey\Functions\expect;
use function Brain\Monkey\Functions\when;

/**
 * Test double simulating a WC 10.9+ order item class, which declares set_order()
 * itself (unlike the stubs this test suite otherwise runs against).
 */
class TestableOrderItemProductWithSetOrder extends WC_Order_Item_Product {
	public function set_order( $order ) {}
}

class WooCommerceOrderCreatorTest extends TestCase {
	/**
	 * GIVEN a PayPal order with no purchase units (shipping = null)
	 * AND Brain\Monkey expects apply_filters called once with the filter name, null, $order, $paypal_data
	 * WHEN get_shipping() is invoked via reflection
	 * THEN the return value equals $filter_shipping (from the filter)
	 */
	public function test_filter_can_override_return_value_of_get_shipping(): void {
		$order = Mockery::mock( Order::class );
		$order->shouldReceive( 'purchase_units' )->andReturn( [] );

		$filter_shipping = Mockery::mock( Shipping::class );

		$paypal_data = [ 'key' => 'value' ];

		expect( 'apply_filters' )
			->once()
			->with(
				'woocommerce_paypal_payments_order_creator_get_shipping',
				null,
				$order,
				$paypal_data
			)
			->andReturn( $filter_shipping );

		$sut = $this->create_order_creator();

		// Testing a private method, as we want to confirm the presence and ability of a WP filter.
		$method = new ReflectionMethod( WooCommerceOrderCreator::class, 'get_shipping' );
		$method->setAccessible( true );

		$result = $method->invoke( $sut, $order, $paypal_data );

		$this->assertSame( $filter_shipping, $result );
	}

	/**
	 * GIVEN a cart with one non-subscription line item
	 * WHEN configure_line_items() builds the WC order line items via reflection
	 * THEN the order line item is created through the WooCommerce Core
	 *      "woocommerce_checkout_create_order_line_item_object" filter
	 * AND the resulting item is attached to the order via set_order() when the item's
	 *      class declares it (WC 10.9+), or via set_order_id() as a fallback when it
	 *      does not (WC < 10.9, where set_order() does not exist yet)
	 * AND the "woocommerce_checkout_create_order_line_item" action fires with the
	 *      item, cart item key, cart item data and the order
	 * AND both hooks receive the loaded product in the cart item's "data" entry,
	 *      like in WooCommerce Core
	 * AND the filtered item is the one added to the order
	 *
	 * @dataProvider set_order_support_provider
	 */
	public function test_configure_line_items_uses_core_checkout_filter_and_action_for_each_cart_item( bool $item_declares_set_order ): void {
		$cart_item_key = 'abc123';
		$cart_item     = array(
			'product_id'    => 10,
			'variation_id'  => 0,
			'quantity'      => 2,
			'variation'     => array(),
			'line_subtotal' => '20',
			'line_total'    => '20',
		);

		$cart_data = new CartData( array( $cart_item_key => $cart_item ), array(), false, 0, 'cart-hash' );

		$wc_order = Mockery::mock( WC_Order::class );

		$item = $item_declares_set_order
			? Mockery::mock( TestableOrderItemProductWithSetOrder::class )
			: Mockery::mock( WC_Order_Item_Product::class );

		$item->shouldReceive( 'set_product_id' )->once()->with( 10 );
		$item->shouldReceive( 'set_quantity' )->once()->with( 2 );

		if ( $item_declares_set_order ) {
			$item->shouldReceive( 'set_order' )->once()->with( $wc_order );
			$item->shouldReceive( 'set_order_id' )->never();
		} else {
			$wc_order->shouldReceive( 'get_id' )->once()->andReturn( 123 );
			$item->shouldReceive( 'set_order_id' )->once()->with( 123 );
			$item->shouldReceive( 'set_order' )->never();
		}

		$item->shouldReceive( 'set_name' )->once()->with( 'Test product' );
		$item->shouldReceive( 'set_subtotal' )->once()->with( '20' );
		$item->shouldReceive( 'set_total' )->once()->with( '20' );
		$item->shouldReceive( 'get_total' )->once()->andReturn( '20' );
		$item->shouldReceive( 'set_tax_class' )->once()->with( '' );
		$item->shouldReceive( 'set_total_tax' )->once()->with( '0' );

		$product = Mockery::mock( WC_Product::class );
		$product->shouldReceive( 'get_name' )->andReturn( 'Test product' );
		$product->shouldReceive( 'get_id' )->andReturn( 10 );
		$product->shouldReceive( 'get_tax_class' )->andReturn( '' );

		expect( 'wc_get_product' )->once()->with( 10 )->andReturn( $product );

		$wc_tax = Mockery::mock( 'alias:WC_Tax' );
		$wc_tax->shouldReceive( 'get_rates' )->once()->with( '' )->andReturn( array() );
		$wc_tax->shouldReceive( 'calc_tax' )->once()->with( '20', array(), true )->andReturn( array() );

		$hook_cart_item = $cart_item + array( 'data' => $product );

		expect( 'apply_filters' )
			->once()
			->with(
				'woocommerce_checkout_create_order_line_item_object',
				Mockery::type( WC_Order_Item_Product::class ),
				$cart_item_key,
				$hook_cart_item,
				$wc_order
			)
			->andReturn( $item );

		expect( 'apply_filters' )
			->once()
			->with(
				'woocommerce_paypal_payments_shipping_callback_cart_line_item_total',
				$cart_item['line_subtotal'],
				$hook_cart_item
			)
			->andReturn( $cart_item['line_subtotal'] );

		expect( 'do_action' )
			->once()
			->with(
				'woocommerce_checkout_create_order_line_item',
				$item,
				$cart_item_key,
				$hook_cart_item,
				$wc_order
			);

		$wc_order->shouldReceive( 'add_item' )->once()->with( $item );

		$subscription_helper = Mockery::mock( SubscriptionHelper::class );
		$subscription_helper->shouldReceive( 'plugin_is_active' )->once()->andReturn( false );

		$sut = $this->create_order_creator( $subscription_helper );

		$method = new ReflectionMethod( WooCommerceOrderCreator::class, 'configure_line_items' );
		$method->setAccessible( true );

		$method->invoke( $sut, $wc_order, $cart_data, null, null );

		$this->addToAssertionCount( 1 );
	}

	public function set_order_support_provider(): array {
		return array(
			'WC < 10.9 item has no set_order() falls back to set_order_id()' => array( false ),
			'WC 10.9+ item declares set_order() and it is used'              => array( true ),
		);
	}

	/**
	 * GIVEN a cart whose first item points to a product that no longer exists
	 * AND a second item that points to a valid product
	 * WHEN configure_line_items() builds the WC order line items via reflection
	 * THEN no line item is added for the missing product
	 * AND the line item for the valid product is still added to the order
	 */
	public function test_configure_line_items_skips_missing_product_and_keeps_following_items(): void {
		$missing_item = array(
			'product_id'    => 10,
			'variation_id'  => 0,
			'quantity'      => 1,
			'variation'     => array(),
			'line_subtotal' => '5',
			'line_total'    => '5',
		);
		$valid_item   = array(
			'product_id'    => 20,
			'variation_id'  => 0,
			'quantity'      => 2,
			'variation'     => array(),
			'line_subtotal' => '20',
			'line_total'    => '20',
		);

		$cart_data = new CartData( array( 'missing' => $missing_item, 'valid' => $valid_item ), array(), false, 0, 'cart-hash' );

		$product = Mockery::mock( WC_Product::class );
		$product->shouldReceive( 'get_name' )->andReturn( 'Valid product' );
		$product->shouldReceive( 'get_id' )->andReturn( 20 );
		$product->shouldReceive( 'get_tax_class' )->andReturn( '' );

		expect( 'wc_get_product' )
			->twice()
			->andReturnUsing(
				static fn( $id ) => 20 === $id ? $product : false
			);

		$item = Mockery::mock( TestableOrderItemProductWithSetOrder::class )->shouldIgnoreMissing();
		$item->shouldReceive( 'get_total' )->andReturn( '20' );

		expect( 'apply_filters' )
			->andReturnUsing(
				static fn( $filter, $value ) => 'woocommerce_checkout_create_order_line_item_object' === $filter ? $item : $value
			);

		$wc_tax = Mockery::mock( 'alias:WC_Tax' );
		$wc_tax->shouldReceive( 'get_rates' )->andReturn( array() );
		$wc_tax->shouldReceive( 'calc_tax' )->andReturn( array() );

		$wc_order = Mockery::mock( WC_Order::class );
		$wc_order->shouldReceive( 'add_item' )->once()->with( $item );

		$subscription_helper = Mockery::mock( SubscriptionHelper::class );
		$subscription_helper->shouldReceive( 'plugin_is_active' )->andReturn( false );

		$sut = $this->create_order_creator( $subscription_helper );

		$method = new ReflectionMethod( WooCommerceOrderCreator::class, 'configure_line_items' );
		$method->setAccessible( true );

		$method->invoke( $sut, $wc_order, $cart_data, null, null );

		$this->addToAssertionCount( 1 );
	}

	/**
	 * GIVEN a cart with a single fee, e.g. a negative "discount" fee some plugins add
	 *       via WC()->cart->add_fee()
	 * WHEN configure_fees() copies the cart fees onto the WC order via reflection
	 * THEN a WC_Order_Item_Fee carrying the fee's name, amount and total is added to the order
	 * AND the "woocommerce_checkout_create_order_fee_item" action fires with the item,
	 *      the fee key, the fee as an object (not the array), and the order
	 *
	 * This is the regression case for the reported bug: before the fix, cart fees were
	 * dropped entirely and the order total silently diverged from what the buyer approved
	 * in the wallet sheet.
	 */
	public function test_configure_fees_adds_order_item_for_a_cart_fee(): void {
		$fee_key = 'negative12Fee';
		$fee     = array(
			'id'        => $fee_key,
			'name'      => 'Loyalty discount',
			'taxable'   => false,
			'tax_class' => '',
			'amount'    => '-12',
			'total'     => '-12',
			'tax'       => 0,
			'tax_data'  => array(),
		);

		$cart_data = new CartData( array(), array(), false, 0, 'cart-hash', array( $fee_key => $fee ) );

		$wc_order = Mockery::mock( WC_Order::class );

		$added_item = null;
		$wc_order->shouldReceive( 'add_item' )
			->once()
			->with( Mockery::type( WC_Order_Item_Fee::class ) )
			->andReturnUsing(
				function ( $item ) use ( &$added_item ): void {
					$added_item = $item;
				}
			);

		expect( 'do_action' )
			->once()
			->with(
				'woocommerce_checkout_create_order_fee_item',
				Mockery::type( WC_Order_Item_Fee::class ),
				$fee_key,
				Mockery::on(
					function ( $actual ) use ( $fee ) {
						return is_object( $actual )
							&& $actual->name === $fee['name']
							&& $actual->amount === $fee['amount'];
					}
				),
				$wc_order
			);

		$this->invoke_configure_fees( $this->create_order_creator(), $wc_order, $cart_data );

		$this->assertNotNull( $added_item );
		$this->assertSame( 'Loyalty discount', $added_item->get_name() );
		$this->assertSame( '-12', $added_item->get_amount() );
		$this->assertSame( '-12', $added_item->get_total() );
	}

	/**
	 * GIVEN a cart fee that is or is not taxable
	 * WHEN configure_fees() builds the order fee item via reflection
	 * THEN the item's tax status and tax class mirror the cart fee
	 *
	 * Untaxed fees must say so explicitly: totals are recalculated once the order is
	 * assembled, so a fee item would otherwise default to taxable and pick up tax the
	 * cart never charged.
	 *
	 * @dataProvider fee_taxability_provider
	 */
	public function test_configure_fees_sets_tax_status_and_class_from_cart_fee(
		bool $taxable,
		string $tax_class,
		string $expected_tax_status,
		string $expected_tax_class
	): void {
		$fee_key = 'surchargeFee';
		$fee     = array(
			'id'        => $fee_key,
			'name'      => 'Card surcharge',
			'taxable'   => $taxable,
			'tax_class' => $tax_class,
			'amount'    => '5',
			'total'     => '5',
			'tax'       => 0,
			'tax_data'  => array(),
		);

		$cart_data = new CartData( array(), array(), false, 0, 'cart-hash', array( $fee_key => $fee ) );

		$wc_order = Mockery::mock( WC_Order::class );

		$added_item = null;
		$wc_order->shouldReceive( 'add_item' )
			->once()
			->andReturnUsing(
				function ( $item ) use ( &$added_item ): void {
					$added_item = $item;
				}
			);

		expect( 'do_action' )->once();

		$this->invoke_configure_fees( $this->create_order_creator(), $wc_order, $cart_data );

		$this->assertSame( $expected_tax_status, $added_item->get_tax_status() );
		$this->assertSame( $expected_tax_class, $added_item->get_tax_class() );
	}

	public function fee_taxability_provider(): array {
		return array(
			'non-taxable fee is marked tax-exempt and loses its tax class' => array( false, 'reduced-rate', 'none', '' ),
			'taxable fee keeps its taxable status and tax class'           => array( true, 'reduced-rate', 'taxable', 'reduced-rate' ),
		);
	}

	/**
	 * GIVEN a cart with no fees
	 * WHEN configure_fees() runs via reflection
	 * THEN no order item is added
	 */
	public function test_configure_fees_adds_no_items_when_cart_has_no_fees(): void {
		$cart_data = new CartData( array(), array(), false, 0, 'cart-hash', array() );

		$wc_order = Mockery::mock( WC_Order::class );
		$wc_order->shouldReceive( 'add_item' )->never();

		$this->invoke_configure_fees( $this->create_order_creator(), $wc_order, $cart_data );

		$this->addToAssertionCount( 1 );
	}

	/**
	 * GIVEN a cart with several fees, a surcharge and a discount
	 * WHEN configure_fees() runs via reflection
	 * THEN one order item is added per fee, each carrying its own total
	 */
	public function test_configure_fees_adds_an_item_for_every_cart_fee(): void {
		$fees = array(
			'cardSurcharge'   => array(
				'id'        => 'cardSurcharge',
				'name'      => 'Card surcharge',
				'taxable'   => false,
				'tax_class' => '',
				'amount'    => '3',
				'total'     => '3',
				'tax'       => 0,
				'tax_data'  => array(),
			),
			'loyaltyDiscount' => array(
				'id'        => 'loyaltyDiscount',
				'name'      => 'Loyalty discount',
				'taxable'   => false,
				'tax_class' => '',
				'amount'    => '-12',
				'total'     => '-12',
				'tax'       => 0,
				'tax_data'  => array(),
			),
		);

		$cart_data = new CartData( array(), array(), false, 0, 'cart-hash', $fees );

		$wc_order = Mockery::mock( WC_Order::class );

		$added_totals = array();
		$wc_order->shouldReceive( 'add_item' )
			->twice()
			->with( Mockery::type( WC_Order_Item_Fee::class ) )
			->andReturnUsing(
				function ( $item ) use ( &$added_totals ): void {
					$added_totals[] = $item->get_total();
				}
			);

		expect( 'do_action' )->twice();

		$this->invoke_configure_fees( $this->create_order_creator(), $wc_order, $cart_data );

		$this->assertSame( array( '3', '-12' ), $added_totals );
	}

	/**
	 * GIVEN a PayPal order with no payer or shipping information
	 * AND an empty cart carrying a known cart hash
	 * WHEN create_from_paypal_order() builds the WC order
	 * THEN the resulting WC order's cart hash is set to the cart's hash
	 *      so the PayPal subscription replay guard can compare it later
	 */
	public function test_create_from_paypal_order_sets_cart_hash_from_cart_data(): void {
		$cart_data = new CartData( array(), array(), false, 0, 'expected-cart-hash' );

		$order = Mockery::mock( Order::class );
		$order->shouldReceive( 'payer' )->andReturn( null );
		$order->shouldReceive( 'purchase_units' )->andReturn( array() );

		$wc_order = Mockery::mock( WC_Order::class );
		$wc_order->shouldReceive( 'set_payment_method' )->once()->with( PayPalGateway::ID );
		$wc_order->shouldReceive( 'calculate_totals' )->twice();
		$wc_order->shouldReceive( 'set_cart_hash' )->once()->with( 'expected-cart-hash' );
		$wc_order->shouldReceive( 'save' )->once();

		expect( 'wc_create_order' )->once()->andReturn( $wc_order );

		$current_user     = new \stdClass();
		$current_user->ID = 0;
		expect( 'wp_get_current_user' )->once()->andReturn( $current_user );

		$wc_customer_holder           = new \stdClass();
		$wc_customer_holder->customer = null;
		expect( 'WC' )->once()->andReturn( $wc_customer_holder );

		expect( 'apply_filters' )
			->once()
			->with(
				'woocommerce_paypal_payments_order_creator_get_shipping',
				null,
				$order,
				null
			)
			->andReturn( null );

		expect( 'do_action' )
			->once()
			->with(
				'woocommerce_paypal_payments_woocommerce_order_created_from_cart',
				$wc_order,
				$cart_data
			);

		$session_handler = Mockery::mock( SessionHandler::class );
		$session_handler->shouldReceive( 'funding_source' )->once()->andReturn( null );

		$sut = new WooCommerceOrderCreator(
			Mockery::mock( FundingSourceRenderer::class ),
			$session_handler,
			Mockery::mock( SubscriptionHelper::class ),
			Mockery::mock( CartDataFactory::class ),
			Mockery::mock( ShippingFactory::class ),
			Mockery::mock( PayerFactory::class ),
			new ShippingNameSplitter()
		);

		$result = $sut->create_from_paypal_order( $order, $cart_data );

		$this->assertSame( $wc_order, $result );
	}

	/**
	 * GIVEN a build step raises a PHP Error rather than an Exception (e.g. calling a
	 *      method that does not exist on the running WooCommerce version)
	 * WHEN create_from_paypal_order() builds the WC order
	 * THEN the half-built order is deleted
	 * AND the exact same Error instance propagates unchanged, not wrapped in a
	 *      RuntimeException, since callers surface exception messages to the buyer
	 * AND the order is never saved
	 * AND the "woocommerce_paypal_payments_woocommerce_order_created_from_cart" action
	 *      never fires
	 */
	public function test_create_from_paypal_order_rethrows_error_unchanged_and_deletes_order(): void {
		$cart_data = new CartData( array(), array(), false, 0, 'cart-hash' );

		$order = Mockery::mock( Order::class );
		$order->shouldReceive( 'payer' )->andReturn( null );
		$order->shouldReceive( 'purchase_units' )->andReturn( array() );

		$boom = new Error( 'boom' );

		$wc_order = Mockery::mock( WC_Order::class );
		$wc_order->shouldReceive( 'set_payment_method' )->once()->with( PayPalGateway::ID )->andThrow( $boom );
		$wc_order->shouldReceive( 'delete' )->once()->with( true );
		$wc_order->shouldReceive( 'save' )->never();
		$wc_order->shouldReceive( 'set_cart_hash' )->never();

		expect( 'wc_create_order' )->once()->andReturn( $wc_order );
		expect( 'do_action' )->never();

		$session_handler = Mockery::mock( SessionHandler::class );
		$session_handler->shouldReceive( 'funding_source' )->once()->andReturn( null );

		$sut = new WooCommerceOrderCreator(
			Mockery::mock( FundingSourceRenderer::class ),
			$session_handler,
			Mockery::mock( SubscriptionHelper::class ),
			Mockery::mock( CartDataFactory::class ),
			Mockery::mock( ShippingFactory::class ),
			Mockery::mock( PayerFactory::class ),
			new ShippingNameSplitter()
		);

		try {
			$sut->create_from_paypal_order( $order, $cart_data );
			$this->fail( 'Expected the Error to propagate.' );
		} catch ( Error $caught ) {
			$this->assertSame( $boom, $caught );
		}
	}

	/**
	 * GIVEN shipping is not required and PayPal returned no purchase-unit shipping
	 * AND the PayPal payer carries only an email address (no billing address)
	 * AND the logged-in WooCommerce customer has a saved billing address
	 * WHEN configure_addresses() is invoked via reflection
	 * THEN the order's billing address is set from the customer's saved billing
	 *      fields instead of being left empty
	 * AND no shipping address is set
	 */
	public function test_configure_addresses_falls_back_to_customer_billing_when_payer_has_no_address(): void {
		$payer = Mockery::mock( Payer::class );
		$payer->shouldReceive( 'address' )->andReturn( null );
		$payer->shouldReceive( 'name' )->andReturn( null );
		$payer->shouldReceive( 'phone' )->andReturn( null );
		$payer->shouldReceive( 'email_address' )->andReturn( 'payer@example.com' );

		$wc_customer = Mockery::mock( WC_Customer::class );
		$wc_customer->shouldReceive( 'get_email' )->andReturn( 'john@example.com' );
		$wc_customer->shouldReceive( 'get_billing_address_1' )->andReturn( '123 Main St' );
		$wc_customer->shouldReceive( 'get_billing_address_2' )->andReturn( '' );
		$wc_customer->shouldReceive( 'get_billing_first_name' )->andReturn( 'John' );
		$wc_customer->shouldReceive( 'get_billing_last_name' )->andReturn( 'Doe' );
		$wc_customer->shouldReceive( 'get_billing_city' )->andReturn( 'NYC' );
		$wc_customer->shouldReceive( 'get_billing_state' )->andReturn( 'NY' );
		$wc_customer->shouldReceive( 'get_billing_postcode' )->andReturn( '10001' );
		$wc_customer->shouldReceive( 'get_billing_country' )->andReturn( 'US' );
		$wc_customer->shouldReceive( 'get_billing_email' )->andReturn( 'john@example.com' );
		$wc_customer->shouldReceive( 'get_billing_phone' )->andReturn( '5551234' );

		$wc_customer_holder           = new \stdClass();
		$wc_customer_holder->customer = $wc_customer;
		expect( 'WC' )->andReturn( $wc_customer_holder );

		$wc_order = Mockery::mock( WC_Order::class );
		$wc_order->shouldReceive( 'set_billing_address' )
			->once()
			->with(
				array(
					'email'      => 'john@example.com',
					'first_name' => 'John',
					'last_name'  => 'Doe',
					'address_1'  => '123 Main St',
					'address_2'  => '',
					'city'       => 'NYC',
					'state'      => 'NY',
					'postcode'   => '10001',
					'country'    => 'US',
					'phone'      => '5551234',
				)
			);
		$wc_order->shouldReceive( 'set_shipping_address' )->never();
		$wc_order->shouldReceive( 'calculate_totals' )->once();

		$sut = new WooCommerceOrderCreator(
			Mockery::mock( FundingSourceRenderer::class ),
			Mockery::mock( SessionHandler::class ),
			Mockery::mock( SubscriptionHelper::class ),
			Mockery::mock( CartDataFactory::class ),
			Mockery::mock( ShippingFactory::class ),
			Mockery::mock( PayerFactory::class ),
			new ShippingNameSplitter()
		);

		$method = new ReflectionMethod( WooCommerceOrderCreator::class, 'configure_addresses' );
		$method->setAccessible( true );

		$method->invoke( $sut, $wc_order, $payer, null, false );

		$this->addToAssertionCount( 1 );
	}

	/**
	 * GIVEN shipping is not required
	 * AND the PayPal payer already carries a valid billing address
	 * AND the logged-in WooCommerce customer also has a saved billing address
	 * WHEN configure_addresses() is invoked via reflection
	 * THEN the order's billing address is set from the PayPal payer's address
	 * AND the customer's saved billing address is not used to overwrite it
	 */
	public function test_configure_addresses_keeps_payer_billing_address_when_present(): void {
		$address = Mockery::mock( \WooCommerce\PayPalCommerce\ApiClient\Entity\Address::class );
		$address->shouldReceive( 'address_line_1' )->andReturn( '456 Payer Ave' );
		$address->shouldReceive( 'address_line_2' )->andReturn( '' );
		$address->shouldReceive( 'admin_area_2' )->andReturn( 'LA' );
		$address->shouldReceive( 'admin_area_1' )->andReturn( 'CA' );
		$address->shouldReceive( 'postal_code' )->andReturn( '90001' );
		$address->shouldReceive( 'country_code' )->andReturn( 'US' );

		$payer = Mockery::mock( Payer::class );
		$payer->shouldReceive( 'address' )->andReturn( $address );
		$payer->shouldReceive( 'name' )->andReturn( null );
		$payer->shouldReceive( 'phone' )->andReturn( null );
		$payer->shouldReceive( 'email_address' )->andReturn( 'payer@example.com' );

		$wc_customer = Mockery::mock( WC_Customer::class );
		$wc_customer->shouldReceive( 'get_email' )->andReturn( '' );
		$wc_customer->shouldReceive( 'get_billing_address_1' )->never();

		$wc_customer_holder           = new \stdClass();
		$wc_customer_holder->customer = $wc_customer;
		expect( 'WC' )->andReturn( $wc_customer_holder );

		$wc_order = Mockery::mock( WC_Order::class );
		$wc_order->shouldReceive( 'set_billing_address' )
			->once()
			->with(
				array(
					'email'      => 'payer@example.com',
					'first_name' => '',
					'last_name'  => '',
					'address_1'  => '456 Payer Ave',
					'address_2'  => '',
					'city'       => 'LA',
					'state'      => 'CA',
					'postcode'   => '90001',
					'country'    => 'US',
					'phone'      => '',
				)
			);
		$wc_order->shouldReceive( 'set_shipping_address' )->never();
		$wc_order->shouldReceive( 'calculate_totals' )->once();

		$sut = new WooCommerceOrderCreator(
			Mockery::mock( FundingSourceRenderer::class ),
			Mockery::mock( SessionHandler::class ),
			Mockery::mock( SubscriptionHelper::class ),
			Mockery::mock( CartDataFactory::class ),
			Mockery::mock( ShippingFactory::class ),
			Mockery::mock( PayerFactory::class ),
			new ShippingNameSplitter()
		);

		$method = new ReflectionMethod( WooCommerceOrderCreator::class, 'configure_addresses' );
		$method->setAccessible( true );

		$method->invoke( $sut, $wc_order, $payer, null, false );

		$this->addToAssertionCount( 1 );
	}

	/**
	 * GIVEN a wallet order (Apple Pay or Google Pay) with a PayPal payer that has no phone
	 * AND a browser payer with its own name, email and phone
	 * WHEN the WC order is created
	 * THEN the billing name and email stay those of the PayPal payer
	 * AND the billing phone is the browser phone, reduced to digits and at most 14 of them
	 *
	 * @dataProvider wallet_billing_provider
	 */
	public function test_billing_takes_missing_paypal_payer_phone_from_browser_for_wallet_orders(
		string $payment_source,
		string $browser_phone,
		string $expected_phone
	): void {
		$addresses = $this->create_wc_order_addresses(
			$this->create_payer( null ),
			null,
			$this->create_browser_payer_data( $browser_phone ),
			$payment_source
		);

		$this->assertSame(
			array( 'Jane', 'Doe', 'jane@example.com', $expected_phone ),
			$this->billing_contact( $addresses )
		);
	}

	public function wallet_billing_provider(): array {
		return array(
			'apple pay uses the normalized browser phone'  => array( 'apple_pay', '+1 (555) 123-4567', '15551234567' ),
			'google pay uses the normalized browser phone' => array( 'google_pay', '+1 (555) 123-4567', '15551234567' ),
			'browser phone is cut to 14 digits'            => array( 'apple_pay', '123456789012345678', '12345678901234' ),
		);
	}

	/**
	 * GIVEN a wallet order with a PayPal payer that already has a phone
	 * AND a browser payer with a different phone
	 * WHEN the WC order is created
	 * THEN the billing contact is the PayPal payer unchanged, including its phone
	 * AND the browser payer is ignored
	 */
	public function test_billing_keeps_paypal_payer_phone_for_wallet_orders(): void {
		$addresses = $this->create_wc_order_addresses(
			$this->create_payer( '5551234' ),
			null,
			$this->create_browser_payer_data( '9998887' ),
			'apple_pay'
		);

		$this->assertSame(
			array( 'Jane', 'Doe', 'jane@example.com', '5551234' ),
			$this->billing_contact( $addresses )
		);
	}

	/**
	 * GIVEN a wallet order with a PayPal payer that has no phone
	 * AND no browser payer data
	 * WHEN the WC order is created
	 * THEN the billing phone is empty
	 */
	public function test_billing_phone_is_empty_for_wallet_orders_without_any_phone(): void {
		$addresses = $this->create_wc_order_addresses(
			$this->create_payer( null ),
			null,
			null,
			'apple_pay'
		);

		$this->assertSame(
			array( 'Jane', 'Doe', 'jane@example.com', '' ),
			$this->billing_contact( $addresses )
		);
	}

	/**
	 * GIVEN an order without a PayPal payer
	 * AND browser payer data in which one field has an unexpected type
	 * WHEN the WC order is created
	 * THEN the order is created without error
	 * AND the malformed field is left empty
	 * AND the valid sibling fields are kept
	 *
	 * @dataProvider malformed_browser_payer_provider
	 *
	 * @param array $payer_overrides Replaces fields of an otherwise valid browser payer.
	 * @param array $expected        First name, last name, email, phone, country and city.
	 */
	public function test_malformed_browser_payer_fields_are_dropped_without_error(
		array $payer_overrides,
		array $expected
	): void {
		$paypal_data          = $this->create_browser_payer_data( '+1 (555) 123-4567' );
		$paypal_data['payer'] = array_replace( $paypal_data['payer'], $payer_overrides );

		$addresses = $this->create_wc_order_addresses( null, null, $paypal_data );

		$this->assertSame(
			$expected,
			array_merge( $this->billing_contact( $addresses ), array( $addresses['billing']['country'], $addresses['billing']['city'] ) )
		);
	}

	public function malformed_browser_payer_provider(): array {
		$phone = array(
			'phone_type'   => 'MOBILE',
			'phone_number' => array( 'national_number' => '+1 (555) 123-4567' ),
		);

		return array(
			'email as an integer'                    => array(
				array( 'email_address' => 123 ),
				array( 'Wallet', 'Buyer', '', '15551234567', '', '' ),
			),
			'name as a string'                       => array(
				array( 'name' => 'Wallet Buyer' ),
				array( '', '', 'wallet@example.com', '15551234567', '', '' ),
			),
			'given name as an array'                 => array(
				array(
					'name' => array(
						'given_name' => array( 'Wallet' ),
						'surname'    => 'Buyer',
					),
				),
				array( '', 'Buyer', 'wallet@example.com', '15551234567', '', '' ),
			),
			'address as a string'                    => array(
				array( 'address' => 'NYC' ),
				array( 'Wallet', 'Buyer', 'wallet@example.com', '15551234567', '', '' ),
			),
			'country code as an integer'             => array(
				array(
					'address' => array(
						'country_code' => 1,
						'admin_area_2' => 'NYC',
					),
				),
				array( 'Wallet', 'Buyer', 'wallet@example.com', '15551234567', '', 'NYC' ),
			),
			'phone as a string'                      => array(
				array( 'phone' => '5551234' ),
				array( 'Wallet', 'Buyer', 'wallet@example.com', '', '', '' ),
			),
			'national number as an integer'          => array(
				array( 'phone' => array( 'phone_number' => array( 'national_number' => 5551234 ) ) ),
				array( 'Wallet', 'Buyer', 'wallet@example.com', '', '', '' ),
			),
			'phone type as an array keeps the phone' => array(
				array( 'phone' => array( 'phone_type' => array( 'MOBILE' ) ) + $phone ),
				array( 'Wallet', 'Buyer', 'wallet@example.com', '15551234567', '', '' ),
			),
		);
	}

	/**
	 * GIVEN a non-wallet order (PayPal) with a PayPal payer that has a phone
	 * AND a browser payer with different contact data
	 * WHEN the WC order is created
	 * THEN the billing contact is the PayPal payer unchanged, including its phone
	 * AND the browser payer is ignored
	 */
	public function test_billing_uses_paypal_payer_unchanged_for_non_wallet_orders(): void {
		$addresses = $this->create_wc_order_addresses(
			$this->create_payer( '+1 (555) 123-4567' ),
			null,
			$this->create_browser_payer_data( '9998887' ),
			'paypal'
		);

		$this->assertSame(
			array( 'Jane', 'Doe', 'jane@example.com', '+1 (555) 123-4567' ),
			$this->billing_contact( $addresses )
		);
	}

	/**
	 * GIVEN an order without a PayPal payer
	 * AND a browser payer with its own name, email and phone
	 * WHEN the WC order is created
	 * THEN the billing contact is the browser payer
	 * AND the billing phone is reduced to digits
	 */
	public function test_billing_uses_normalized_browser_payer_when_paypal_sent_no_payer(): void {
		$addresses = $this->create_wc_order_addresses(
			null,
			null,
			$this->create_browser_payer_data( '+1 (555) 123-4567' )
		);

		$this->assertSame(
			array( 'Wallet', 'Buyer', 'wallet@example.com', '15551234567' ),
			$this->billing_contact( $addresses )
		);
	}

	/**
	 * GIVEN a PayPal shipping address that may or may not carry a phone
	 * AND a browser shipping address (wallet data) that may or may not carry a phone
	 * AND a PayPal payer with a billing phone
	 * WHEN the WC order is created
	 * THEN the shipping phone is the PayPal shipping phone when PayPal sent one
	 * AND otherwise the browser shipping phone, reduced to digits
	 * AND empty when neither has one, never falling back to the billing phone
	 *
	 * @dataProvider shipping_phone_provider
	 */
	public function test_shipping_phone_comes_from_paypal_shipping_or_normalized_browser_data(
		?string $paypal_shipping_phone,
		?string $browser_phone,
		string $expected
	): void {
		$shipping = new Shipping(
			'Jane Doe',
			new Address( 'US', '1 Main St', '', 'NY', 'NYC', '10001' ),
			null,
			null === $paypal_shipping_phone ? null : new Phone( $paypal_shipping_phone )
		);

		$paypal_data = null === $browser_phone
			? null
			: array( 'shipping_address' => array( 'phone_number' => array( 'national_number' => $browser_phone ) ) );

		$addresses = $this->create_wc_order_addresses( $this->create_payer( '5550000' ), $shipping, $paypal_data );

		$this->assertSame( $expected, $addresses['shipping']['phone'] );
	}

	public function shipping_phone_provider(): array {
		return array(
			'PayPal shipping phone wins over the browser phone' => array( '5551234', '9998887', '5551234' ),
			'browser phone fills in when PayPal has none'       => array( null, '+1 555 987-6543', '15559876543' ),
			'no phone anywhere leaves the phone empty'          => array( null, null, '' ),
		);
	}

	/**
	 * GIVEN PayPal returns the shipping recipient as one name string
	 * AND a payer who may or may not be that recipient
	 * WHEN the WC order is created
	 * THEN the shipping first and last name are the payer's own parts when the recipient is the payer
	 * AND otherwise the recipient name split at its last word
	 *
	 * @dataProvider shipping_name_provider
	 */
	public function test_shipping_name_is_split_into_first_and_last_name(
		string $recipient,
		array $expected
	): void {
		$payer     = $this->create_named_payer( 'Mary Ann', 'van der Berg' );
		$addresses = $this->create_wc_order_addresses( $payer, $this->create_shipping( $recipient ), null );

		$this->assertSame(
			$expected,
			array( $addresses['shipping']['first_name'], $addresses['shipping']['last_name'] )
		);
	}

	public function shipping_name_provider(): array {
		return array(
			'recipient is the payer keeps the payer name parts' => array( 'Mary Ann van der Berg', array( 'Mary Ann', 'van der Berg' ) ),
			'recipient differs from the payer'                  => array( 'John Fitzgerald Kennedy', array( 'John Fitzgerald', 'Kennedy' ) ),
			'single word recipient has no last name'            => array( 'Cher', array( 'Cher', '' ) ),
		);
	}

	/**
	 * GIVEN PayPal returned a shipping recipient
	 * WHEN the WC order is created
	 * THEN the shipping name filter receives exactly the split name and the full name
	 */
	public function test_shipping_name_filter_receives_split_name_and_full_name(): void {
		Filters\expectApplied( 'woocommerce_paypal_payments_shipping_name' )
			->once()
			->with(
				array(
					'first_name' => 'John Fitzgerald',
					'last_name'  => 'Kennedy',
				),
				'John Fitzgerald Kennedy'
			);

		$addresses = $this->create_wc_order_addresses( null, $this->create_shipping( 'John Fitzgerald Kennedy' ), null );

		$this->assertSame( 'Kennedy', $addresses['shipping']['last_name'] );
	}

	/**
	 * GIVEN a callback on the shipping name filter that corrects a multi-word surname
	 * WHEN the WC order is created
	 * THEN the shipping first and last name are the filtered values
	 */
	public function test_shipping_name_filter_can_override_the_split(): void {
		Filters\expectApplied( 'woocommerce_paypal_payments_shipping_name' )
			->andReturn(
				array(
					'first_name' => 'Jan',
					'last_name'  => 'van der Berg',
				)
			);

		$addresses = $this->create_wc_order_addresses( null, $this->create_shipping( 'Jan van der Berg' ), null );

		$this->assertSame(
			array( 'Jan', 'van der Berg' ),
			array( $addresses['shipping']['first_name'], $addresses['shipping']['last_name'] )
		);
	}

	/**
	 * GIVEN a callback on the shipping name filter that returns an unusable value
	 * WHEN the WC order is created
	 * THEN the filtered value is ignored
	 * AND the shipping name is the plain split
	 *
	 * @dataProvider invalid_shipping_name_filter_provider
	 *
	 * @param mixed $filtered The value the filter returns.
	 */
	public function test_invalid_shipping_name_filter_result_is_ignored( $filtered ): void {
		Filters\expectApplied( 'woocommerce_paypal_payments_shipping_name' )->andReturn( $filtered );

		$addresses = $this->create_wc_order_addresses( null, $this->create_shipping( 'John Doe' ), null );

		$this->assertSame(
			array( 'John', 'Doe' ),
			array( $addresses['shipping']['first_name'], $addresses['shipping']['last_name'] )
		);
	}

	public function invalid_shipping_name_filter_provider(): array {
		return array(
			'a string'                          => array( 'Jane Smith' ),
			'null'                              => array( null ),
			'an array without last name'        => array( array( 'first_name' => 'Jane' ) ),
			'an array without first name'       => array( array( 'last_name' => 'Smith' ) ),
			'an array with non-string names'    => array( array( 'first_name' => 1, 'last_name' => array( 'Smith' ) ) ),
		);
	}

	/**
	 * GIVEN an order without a payer
	 * AND PayPal returned a shipping recipient
	 * WHEN the WC order is created
	 * THEN the billing name is the split shipping name
	 */
	public function test_billing_inherits_split_shipping_name_when_there_is_no_payer(): void {
		$addresses = $this->create_wc_order_addresses( null, $this->create_shipping( 'John Fitzgerald Kennedy' ), null );

		$this->assertSame(
			array( 'John Fitzgerald', 'Kennedy' ),
			array( $addresses['billing']['first_name'], $addresses['billing']['last_name'] )
		);
	}

	/**
	 * GIVEN shipping is required and PayPal returned no shipping
	 * AND the WC customer has a stored shipping first and last name
	 * WHEN configure_addresses() is invoked via reflection
	 * THEN the order's shipping first and last name are the customer's stored ones
	 * AND they are not split again from the joined name
	 */
	public function test_shipping_built_from_wc_customer_keeps_stored_first_and_last_name(): void {
		$wc_customer = Mockery::mock( WC_Customer::class );
		$wc_customer->shouldReceive( 'get_shipping_first_name' )->andReturn( 'Max' );
		$wc_customer->shouldReceive( 'get_shipping_last_name' )->andReturn( 'van der Berg' );
		$wc_customer->shouldReceive( 'get_billing_address_1' )->andReturn( '' );

		$wc_holder           = new \stdClass();
		$wc_holder->customer = $wc_customer;
		when( 'WC' )->justReturn( $wc_holder );

		$shipping = new Shipping(
			'Max van der Berg',
			new Address( 'DE', '1 Main St', '', 'BE', 'Berlin', '10115' ),
			null,
			null,
			array( new ShippingOption( 'flat', 'Flat rate', true, new Money( 5.0, 'EUR' ), 'SHIPPING' ) )
		);

		$shipping_factory = Mockery::mock( ShippingFactory::class );
		$shipping_factory->shouldReceive( 'from_wc_customer' )->with( $wc_customer, true )->andReturn( $shipping );

		$written  = array();
		$wc_order = Mockery::mock( WC_Order::class )->shouldIgnoreMissing();
		$wc_order->shouldReceive( 'get_items' )->andReturn( array() );
		$wc_order->shouldReceive( 'set_shipping_address' )->andReturnUsing(
			static function ( array $address ) use ( &$written ): void {
				$written = $address;
			}
		);

		$sut = new WooCommerceOrderCreator(
			Mockery::mock( FundingSourceRenderer::class ),
			Mockery::mock( SessionHandler::class ),
			Mockery::mock( SubscriptionHelper::class ),
			Mockery::mock( CartDataFactory::class ),
			$shipping_factory,
			Mockery::mock( PayerFactory::class ),
			new ShippingNameSplitter()
		);

		$method = new ReflectionMethod( WooCommerceOrderCreator::class, 'configure_addresses' );
		$method->setAccessible( true );
		$method->invoke( $sut, $wc_order, null, null, true );

		$this->assertSame( array( 'Max', 'van der Berg' ), array( $written['first_name'], $written['last_name'] ) );
	}

	private function create_shipping( string $name ): Shipping {
		return new Shipping( $name, new Address( 'US', '1 Main St', '', 'NY', 'NYC', '10001' ) );
	}

	private function create_named_payer( string $given_name, string $surname ): Payer {
		return new Payer( new PayerName( $given_name, $surname ), 'jane@example.com', 'PAYER1' );
	}

	private function create_payer( ?string $phone ): Payer {
		return new Payer(
			new PayerName( 'Jane', 'Doe' ),
			'jane@example.com',
			'PAYER1',
			null,
			null,
			null === $phone ? null : new PhoneWithType( 'HOME', new Phone( $phone ) )
		);
	}

	private function create_browser_payer_data( string $phone ): array {
		return array(
			'payer' => array(
				'name'          => array(
					'given_name' => 'Wallet',
					'surname'    => 'Buyer',
				),
				'email_address' => 'wallet@example.com',
				'phone'         => array(
					'phone_type'   => 'MOBILE',
					'phone_number' => array( 'national_number' => $phone ),
				),
			),
		);
	}

	/**
	 * @return array{string, string, string, string} First name, last name, email and phone.
	 */
	private function billing_contact( array $addresses ): array {
		$billing = $addresses['billing'];

		return array( $billing['first_name'], $billing['last_name'], $billing['email'], $billing['phone'] );
	}

	/**
	 * Returns the billing and shipping addresses written to the created WC order.
	 *
	 * @return array{billing: array, shipping: array}
	 */
	private function create_wc_order_addresses(
		?Payer $payer,
		?Shipping $shipping,
		?array $paypal_data,
		?string $payment_source_name = null
	): array {
		$written = array(
			'billing'  => array(),
			'shipping' => array(),
		);

		$wc_order = Mockery::mock( WC_Order::class )->shouldIgnoreMissing();
		$wc_order->shouldReceive( 'set_billing_address' )->andReturnUsing(
			static function ( array $address ) use ( &$written ): void {
				$written['billing'] = $address;
			}
		);
		$wc_order->shouldReceive( 'set_shipping_address' )->andReturnUsing(
			static function ( array $address ) use ( &$written ): void {
				$written['shipping'] = $address;
			}
		);

		$purchase_unit = Mockery::mock( PurchaseUnit::class );
		$purchase_unit->shouldReceive( 'shipping' )->andReturn( $shipping );

		$order = Mockery::mock( Order::class );
		$order->shouldReceive( 'payer' )->andReturn( $payer );
		$order->shouldReceive( 'payment_source' )->andReturn(
			null === $payment_source_name ? null : new PaymentSource( $payment_source_name, new \stdClass() )
		);
		$order->shouldReceive( 'purchase_units' )->andReturn( $shipping ? array( $purchase_unit ) : array() );

		$session_handler = Mockery::mock( SessionHandler::class );
		$session_handler->shouldReceive( 'funding_source' )->andReturn( null );

		$current_user     = new \stdClass();
		$current_user->ID = 0;

		$wc_holder           = new \stdClass();
		$wc_holder->customer = null;

		when( 'wc_create_order' )->justReturn( $wc_order );
		when( 'wp_get_current_user' )->justReturn( $current_user );
		when( 'WC' )->justReturn( $wc_holder );
		when( 'wp_json_encode' )->alias( 'json_encode' );

		$sut = new WooCommerceOrderCreator(
			Mockery::mock( FundingSourceRenderer::class ),
			$session_handler,
			Mockery::mock( SubscriptionHelper::class ),
			Mockery::mock( CartDataFactory::class ),
			Mockery::mock( ShippingFactory::class ),
			new PayerFactory( new AddressFactory() ),
			new ShippingNameSplitter()
		);

		$sut->create_from_paypal_order(
			$order,
			new CartData( array(), array(), false, 0, 'cart-hash' ),
			$paypal_data
		);

		return $written;
	}

	/**
	 * Builds a WooCommerceOrderCreator with all collaborators stubbed, so tests only
	 * need to override the one dependency that matters for the case at hand.
	 */
	private function create_order_creator( ?SubscriptionHelper $subscription_helper = null ): WooCommerceOrderCreator {
		return new WooCommerceOrderCreator(
			Mockery::mock( FundingSourceRenderer::class ),
			Mockery::mock( SessionHandler::class ),
			$subscription_helper ?? Mockery::mock( SubscriptionHelper::class ),
			Mockery::mock( CartDataFactory::class ),
			Mockery::mock( ShippingFactory::class ),
			Mockery::mock( PayerFactory::class ),
			new ShippingNameSplitter()
		);
	}

	/**
	 * Invokes the protected configure_fees() method via reflection.
	 */
	private function invoke_configure_fees( WooCommerceOrderCreator $sut, WC_Order $wc_order, CartData $cart_data ): void {
		$method = new ReflectionMethod( WooCommerceOrderCreator::class, 'configure_fees' );
		$method->setAccessible( true );

		$method->invoke( $sut, $wc_order, $cart_data );
	}
}
