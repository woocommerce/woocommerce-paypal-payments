<?php
declare( strict_types=1 );

namespace WooCommerce\PayPalCommerce\Tests\Integration\OrderEndpoints;

use WC_Cache_Helper;
use WC_Order;
use WC_Product_Simple;
use WC_Shipping_Zone;
use WC_Shipping_Zones;
use WC_Tax;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Order;
use WooCommerce\PayPalCommerce\OrderEndpoints\Helper\WooCommerceOrderCreator;
use WooCommerce\PayPalCommerce\Tests\Integration\Fixtures\PayPalOrderPresets;
use WooCommerce\PayPalCommerce\Tests\Integration\IntegrationMockedTestCase;
use WooCommerce\PayPalCommerce\Tests\Integration\Traits\HandlesWcAjaxEndpoints;

/**
 * Pay Now builds the WC order from the approved PayPal order. A local pickup order is taxed
 * at the store address, whatever the PayPal (buyer) shipping address is.
 *
 * @covers \WooCommerce\PayPalCommerce\OrderEndpoints\Helper\WooCommerceOrderCreator
 */
class WooCommerceOrderCreatorPickupTaxTest extends IntegrationMockedTestCase {

	use HandlesWcAjaxEndpoints;

	private const PAYPAL_ORDER_ID = 'TEST-PAYPAL-ORDER-PICKUP-TAX';

	/** @var array<string, mixed> Option name => original value, or the sentinel when it did not exist. */
	private $original_options = array();

	/** @var object */
	private $missing_option;

	/** @var array<string, string> */
	private $original_customer_address = array();

	/** @var int[] */
	private $product_ids = array();

	/** @var int[] */
	private $wc_order_ids = array();

	/** @var int[] */
	private $tax_rate_ids = array();

	/** @var int|null */
	private $zone_id;

	/** @var int */
	private $pickup_instance_id = 0;

	/** @var int */
	private $flat_rate_instance_id = 0;

	/** @var callable|null */
	private $zone_criteria_filter;

	public function setUp(): void {
		parent::setUp();

		$this->missing_option = new \stdClass();
		$this->resetWcFrontendState();
		$this->remember_customer_address();

		$this->set_option( 'woocommerce_calc_taxes', 'yes' );
		$this->set_option( 'woocommerce_prices_include_tax', 'no' );
		$this->set_option( 'woocommerce_tax_based_on', 'shipping' );
		$this->set_option( 'woocommerce_shipping_tax_class', 'inherit' );
		$this->set_option( 'woocommerce_default_country', 'US:CA' );

		$this->create_tax_rate( 'US', 'CA', '10.0000' );
		$this->create_shipping_zone_with_pickup_and_flat_rate();
		$this->set_customer_address( 'OR', 'Portland', '97201' );
	}

	public function tearDown(): void {
		foreach ( $this->wc_order_ids as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( $order ) {
				$order->delete( true );
			}
		}
		$this->wc_order_ids = array();

		$this->cart()->empty_cart();
		$this->clear_shipping_session();

		foreach ( $this->product_ids as $product_id ) {
			wp_delete_post( $product_id, true );
		}
		$this->product_ids = array();

		$this->remove_shipping_zone();

		foreach ( $this->tax_rate_ids as $tax_rate_id ) {
			WC_Tax::_delete_tax_rate( $tax_rate_id );
		}
		$this->tax_rate_ids = array();
		WC_Cache_Helper::get_transient_version( 'taxes', true );

		foreach ( $this->original_options as $name => $value ) {
			if ( $value === $this->missing_option ) {
				delete_option( $name );
			} else {
				update_option( $name, $value );
			}
		}
		$this->original_options = array();

		$this->restore_customer_address();
		wc_clear_notices();

		parent::tearDown();
	}

	/**
	 * GIVEN a store in a taxed region with a 10% rate and a local pickup method
	 * AND a buyer whose PayPal shipping address is in a region without a tax rate
	 * AND a cart with a 10.00 product where the buyer chose the pickup rate
	 * WHEN the WC order is created from the approved PayPal order and the live cart
	 * THEN the order is taxed at the store address: tax 1.00, total 11.00
	 * AND the shipping item is the local_pickup method with the pickup instance
	 */
	public function test_pickup_order_from_live_cart_is_taxed_at_the_store_address(): void {
		$rate_id = $this->pickup_rate_id();
		$this->fill_cart_with_chosen_rate( $rate_id );

		$wc_order = $this->create_order( $this->paypal_order( $rate_id, 'Local pickup', '0.00', '11.00' ), $this->cart() );

		$this->assertSame( '1.00', wc_format_decimal( $wc_order->get_total_tax(), 2 ) );
		$this->assertSame( '11.00', wc_format_decimal( $wc_order->get_total(), 2 ) );
		$this->assert_shipping_item( $wc_order, 'local_pickup', $this->pickup_instance_id );
	}

	/**
	 * GIVEN the same store, cart and pickup choice, but no shipping rates cached in the session
	 * WHEN the WC order is created from the approved PayPal order and a cart data snapshot
	 * THEN the order is still taxed at the store address: tax 1.00, total 11.00
	 * AND the shipping item method id and instance id are split from the PayPal option id
	 */
	public function test_pickup_order_from_cart_data_is_taxed_at_the_store_address(): void {
		$rate_id = $this->pickup_rate_id();
		$this->fill_cart_with_chosen_rate( $rate_id );
		$cart_data = $this->getContainer()->get( 'button.session.factory.card-data' )->from_current_cart( $this->cart() );
		$this->clear_shipping_session();

		$wc_order = $this->create_order( $this->paypal_order( $rate_id, 'Local pickup', '0.00', '11.00' ), $cart_data );

		$this->assertSame( '1.00', wc_format_decimal( $wc_order->get_total_tax(), 2 ) );
		$this->assertSame( '11.00', wc_format_decimal( $wc_order->get_total(), 2 ) );
		$this->assert_shipping_item( $wc_order, 'local_pickup', $this->pickup_instance_id );
	}

	/**
	 * GIVEN the same store and a buyer address without a tax rate
	 * AND a cart where the buyer chose the flat rate instead of pickup
	 * WHEN the WC order is created from the approved PayPal order and the live cart
	 * THEN the order is taxed at the buyer address: tax 0.00, total 15.00
	 * AND the shipping item is the flat_rate method
	 */
	public function test_flat_rate_order_is_taxed_at_the_buyer_address(): void {
		$rate_id = $this->flat_rate_id();
		$this->fill_cart_with_chosen_rate( $rate_id );

		$wc_order = $this->create_order( $this->paypal_order( $rate_id, 'Flat rate', '5.00', '15.00' ), $this->cart() );

		$this->assertSame( '0.00', wc_format_decimal( $wc_order->get_total_tax(), 2 ) );
		$this->assertSame( '15.00', wc_format_decimal( $wc_order->get_total(), 2 ) );
		$this->assert_shipping_item( $wc_order, 'flat_rate', $this->flat_rate_instance_id );
	}

	/**
	 * @param \WC_Cart|\WooCommerce\PayPalCommerce\Button\Session\CartData $cart The cart passed to the creator.
	 */
	private function create_order( Order $paypal_order, $cart ): WC_Order {
		$creator = $this->getContainer()->get( 'order-endpoints.helper.wc-order-creator' );
		$this->assertInstanceOf( WooCommerceOrderCreator::class, $creator );

		$wc_order             = $creator->create_from_paypal_order( $paypal_order, $cart );
		$this->wc_order_ids[] = $wc_order->get_id();

		return wc_get_order( $wc_order->get_id() );
	}

	private function assert_shipping_item( WC_Order $wc_order, string $method_id, int $instance_id ): void {
		$items = array_values( $wc_order->get_shipping_methods() );

		$this->assertCount( 1, $items );
		$this->assertSame( $method_id, $items[0]->get_method_id() );
		$this->assertSame( (string) $instance_id, (string) $items[0]->get_instance_id() );
	}

	private function paypal_order( string $rate_id, string $label, string $shipping_amount, string $total ): Order {
		$payload = PayPalOrderPresets::order(
			self::PAYPAL_ORDER_ID,
			'APPROVED',
			$this->sessionCustomId(),
			$total,
			'USD',
			array(
				'purchase_units' => array(
					array(
						'shipping' => array(
							'name'    => array( 'full_name' => 'Jane Buyer' ),
							'address' => array(
								'address_line_1' => '1 Buyer Street',
								'admin_area_2'   => 'Portland',
								'admin_area_1'   => 'OR',
								'postal_code'    => '97201',
								'country_code'   => 'US',
							),
							'options' => array(
								array(
									'id'       => $rate_id,
									'label'    => $label,
									'selected' => true,
									'type'     => $label === 'Local pickup' ? 'PICKUP' : 'SHIPPING',
									'amount'   => array(
										'currency_code' => 'USD',
										'value'         => $shipping_amount,
									),
								),
							),
						),
					),
				),
			)
		);

		return $this->getContainer()->get( 'api.factory.order' )->from_paypal_response(
			json_decode( (string) wp_json_encode( $payload ) )
		);
	}

	private function pickup_rate_id(): string {
		return 'local_pickup:' . $this->pickup_instance_id;
	}

	private function flat_rate_id(): string {
		return 'flat_rate:' . $this->flat_rate_instance_id;
	}

	private function fill_cart_with_chosen_rate( string $rate_id ): void {
		$product = new WC_Product_Simple();
		$product->set_name( 'Pickup tax test product ' . uniqid() );
		$product->set_status( 'publish' );
		$product->set_regular_price( '10.00' );
		$product->save();
		$this->product_ids[] = $product->get_id();

		$this->cart()->add_to_cart( $product->get_id(), 1 );
		$this->cart()->calculate_totals();

		$this->session()->set( 'chosen_shipping_methods', array( $rate_id ) );
		$this->cart()->calculate_totals();
	}

	private function set_option( string $name, $value ): void {
		if ( ! array_key_exists( $name, $this->original_options ) ) {
			$this->original_options[ $name ] = get_option( $name, $this->missing_option );
		}
		update_option( $name, $value );
	}

	private function create_tax_rate( string $country, string $state, string $rate ): void {
		$this->tax_rate_ids[] = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => $country,
				'tax_rate_state'    => $state,
				'tax_rate'          => $rate,
				'tax_rate_name'     => 'PCP Test Pickup Tax',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => '1',
				'tax_rate_class'    => '',
			)
		);
		WC_Cache_Helper::get_transient_version( 'taxes', true );
	}

	private function create_shipping_zone_with_pickup_and_flat_rate(): void {
		$zone = new WC_Shipping_Zone();
		$zone->set_zone_name( 'PCP Test Pickup Zone ' . uniqid() );
		$zone->set_zone_order( 0 );
		$zone->save();
		$zone->set_locations( array( array( 'code' => 'US', 'type' => 'country' ) ) );
		$zone->save();

		$this->pickup_instance_id    = $zone->add_shipping_method( 'local_pickup' );
		$this->flat_rate_instance_id = $zone->add_shipping_method( 'flat_rate' );

		update_option(
			'woocommerce_local_pickup_' . $this->pickup_instance_id . '_settings',
			array(
				'title'      => 'Local pickup',
				'tax_status' => 'taxable',
				'cost'       => '0',
			)
		);
		update_option(
			'woocommerce_flat_rate_' . $this->flat_rate_instance_id . '_settings',
			array(
				'title'      => 'Flat rate',
				'tax_status' => 'none',
				'cost'       => '5.00',
			)
		);

		$this->zone_id = $zone->get_id();

		// Zones that already exist in the database must not match before this zone.
		$zone_id                     = $this->zone_id;
		$this->zone_criteria_filter = static function ( array $criteria ) use ( $zone_id ): array {
			$criteria[] = 'AND zones.zone_id = ' . $zone_id;
			return $criteria;
		};
		add_filter( 'woocommerce_get_zone_criteria', $this->zone_criteria_filter );

		WC_Cache_Helper::invalidate_cache_group( 'shipping_zones' );
		WC_Cache_Helper::get_transient_version( 'shipping', true );
	}

	private function remove_shipping_zone(): void {
		if ( $this->zone_criteria_filter ) {
			remove_filter( 'woocommerce_get_zone_criteria', $this->zone_criteria_filter );
			$this->zone_criteria_filter = null;
		}

		if ( null !== $this->zone_id ) {
			delete_option( 'woocommerce_local_pickup_' . $this->pickup_instance_id . '_settings' );
			delete_option( 'woocommerce_flat_rate_' . $this->flat_rate_instance_id . '_settings' );
			WC_Shipping_Zones::delete_zone( $this->zone_id );
			$this->zone_id = null;
		}

		WC_Cache_Helper::invalidate_cache_group( 'shipping_zones' );
		WC_Cache_Helper::get_transient_version( 'shipping', true );
	}

	private function clear_shipping_session(): void {
		$this->session()->set( 'chosen_shipping_methods', array() );

		foreach ( array_keys( $this->session()->get_session_data() ) as $key ) {
			if ( 0 === strpos( (string) $key, 'shipping_for_package_' ) ) {
				$this->session()->set( $key, null );
			}
		}
	}

	private function set_customer_address( string $state, string $city, string $postcode ): void {
		$customer = $this->customer();
		foreach ( array( 'shipping', 'billing' ) as $type ) {
			$customer->{"set_{$type}_country"}( 'US' );
			$customer->{"set_{$type}_state"}( $state );
			$customer->{"set_{$type}_city"}( $city );
			$customer->{"set_{$type}_postcode"}( $postcode );
		}
		$customer->save();
	}

	private function remember_customer_address(): void {
		$customer = $this->customer();
		foreach ( array( 'shipping', 'billing' ) as $type ) {
			foreach ( array( 'country', 'state', 'city', 'postcode' ) as $field ) {
				$this->original_customer_address[ "{$type}_{$field}" ] = (string) $customer->{"get_{$type}_{$field}"}();
			}
		}
	}

	private function restore_customer_address(): void {
		$customer = $this->customer();
		foreach ( $this->original_customer_address as $key => $value ) {
			$customer->{"set_{$key}"}( $value );
		}
		$customer->save();
		$this->original_customer_address = array();
	}
}
