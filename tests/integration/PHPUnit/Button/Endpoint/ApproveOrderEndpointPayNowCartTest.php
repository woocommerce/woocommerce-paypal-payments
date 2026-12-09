<?php
declare( strict_types=1 );

namespace WooCommerce\PayPalCommerce\Tests\Integration\Button\Endpoint;

use Mockery;
use WC_Cache_Helper;
use WC_Order;
use WC_Product_Simple;
use WC_Shipping_Zone;
use WC_Shipping_Zones;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\OrderEndpoint;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Order;
use WooCommerce\PayPalCommerce\ApiClient\Exception\PayPalApiException;
use WooCommerce\PayPalCommerce\Tests\Integration\Fixtures\PayPalOrderPresets;

/**
 * Cart handling of the express "Pay Now" approval in ppc-approve-order:
 * Pay Now enabled, not on the checkout page, should_create_wc_order set.
 *
 * @covers \WooCommerce\PayPalCommerce\OrderEndpoints\Endpoint\ApproveOrderEndpoint
 */
class ApproveOrderEndpointPayNowCartTest extends WcAjaxEndpointTestCase {

	private const PAYPAL_ORDER_ID = 'TEST-PAYPAL-ORDER-PAY-NOW';

	private const DESTINATION_META_KEY = 'pcp_test_rate_destination';

	/** @var array<string, mixed> */
	private $original_options = array();

	/** @var object|null */
	private $missing_option;

	/** @var array<string, string> */
	private $original_customer_address = array();

	/** @var int[] */
	private $zone_ids = array();

	/** @var array<string, int> Option name => instance id of created shipping methods. */
	private $method_option_names = array();

	/** @var callable|null */
	private $zone_criteria_filter;

	/** @var callable|null */
	private $rate_meta_filter;

	public function setUp(): void {
		parent::setUp();

		$this->missing_option = new \stdClass();
		$this->remember_customer_address();
	}

	public function tearDown(): void {
		if ( $this->rate_meta_filter ) {
			remove_filter( 'woocommerce_package_rates', $this->rate_meta_filter, 10 );
			$this->rate_meta_filter = null;
		}
		if ( $this->zone_criteria_filter ) {
			remove_filter( 'woocommerce_get_zone_criteria', $this->zone_criteria_filter );
			$this->zone_criteria_filter = null;
		}

		WC()->cart->empty_cart();
		WC()->session->set( 'chosen_shipping_methods', array() );
		foreach ( array_keys( WC()->session->get_session_data() ) as $key ) {
			if ( 0 === strpos( (string) $key, 'shipping_for_package_' ) ) {
				WC()->session->set( $key, null );
			}
		}

		foreach ( $this->method_option_names as $option_name ) {
			delete_option( $option_name );
		}
		$this->method_option_names = array();
		foreach ( $this->zone_ids as $zone_id ) {
			WC_Shipping_Zones::delete_zone( $zone_id );
		}
		$this->zone_ids = array();
		WC_Cache_Helper::invalidate_cache_group( 'shipping_zones' );
		WC_Cache_Helper::get_transient_version( 'shipping', true );

		foreach ( $this->original_options as $name => $value ) {
			if ( $value === $this->missing_option ) {
				delete_option( $name );
			} else {
				update_option( $name, $value );
			}
		}
		$this->original_options = array();

		$this->restore_customer_address();

		parent::tearDown();
	}

	/**
	 * @return object The ppc-approve-order endpoint, where PayPal captures the order.
	 */
	private function endpointWhereCaptureSucceeds() {
		$setup = $this->bootstrapWithApprovedOrder();

		$setup['order_endpoint']->shouldReceive( 'capture' )->andReturn(
			$this->paypalOrder( $setup['container'], PayPalOrderPresets::completedWithCapture( self::PAYPAL_ORDER_ID, $this->sessionCustomId() ) )
		);

		return $setup['container']->get( 'button.endpoint.approve-order' );
	}

	/**
	 * @return object The ppc-approve-order endpoint, where PayPal rejects the capture with PAYER_ACTION_REQUIRED.
	 */
	private function endpointWherePayerActionIsRequired() {
		$setup = $this->bootstrapWithApprovedOrder();

		$setup['order_endpoint']->shouldReceive( 'capture' )->andThrow( $this->payerActionRequiredException() );

		return $setup['container']->get( 'button.endpoint.approve-order' );
	}

	/**
	 * Boots the plugin with Pay Now enabled and PayPal reporting the order as APPROVED.
	 *
	 * @return array{order_endpoint: \Mockery\MockInterface, container: \Psr\Container\ContainerInterface}
	 */
	private function bootstrapWithApprovedOrder(): array {
		$order_endpoint = Mockery::mock( OrderEndpoint::class );

		$this->enablePayNow();
		$container = $this->bootstrapWithOrderApi( $order_endpoint );

		$approved = $this->paypalOrder(
			$container,
			PayPalOrderPresets::order( self::PAYPAL_ORDER_ID, 'APPROVED', $this->sessionCustomId() )
		);

		$order_endpoint->shouldReceive( 'order' )->with( self::PAYPAL_ORDER_ID )->andReturn( $approved );
		$order_endpoint->shouldReceive( 'patch_order_with' )->andReturnUsing(
			static function ( Order $order_to_update ): Order {
				return $order_to_update;
			}
		);

		return array(
			'order_endpoint' => $order_endpoint,
			'container'      => $container,
		);
	}

	/**
	 * Builds a PayPal order entity from a PayPal API response payload.
	 *
	 * @param object $container The plugin container.
	 * @param mixed  $payload   The PayPal API response data.
	 */
	private function paypalOrder( $container, $payload ): Order {
		return $container->get( 'api.factory.order' )->from_paypal_response(
			json_decode( (string) wp_json_encode( $payload ) )
		);
	}

	private function payerActionRequiredException(): PayPalApiException {
		return new PayPalApiException(
			(object) array(
				'name'    => 'UNPROCESSABLE_ENTITY',
				'message' => 'The requested action could not be performed.',
				'details' => array(
					(object) array(
						'issue'       => 'PAYER_ACTION_REQUIRED',
						'description' => 'Payer must complete an action.',
					),
				),
			),
			422
		);
	}

	/**
	 * Approves the PayPal order the way the express button does and returns the created WC order.
	 *
	 * @param object $endpoint The ppc-approve-order endpoint.
	 * @return array{response: array, wc_order: WC_Order}
	 */
	private function approveWithPayNow( $endpoint ): array {
		$order_ids_before = $this->currentWcOrderIds();

		$response = $this->dispatchAjaxRequest(
			$endpoint,
			array(
				'order_id'               => self::PAYPAL_ORDER_ID,
				'funding_source'         => 'paypal',
				'should_create_wc_order' => true,
			)
		);

		$this->assertTrue( $response['success'], 'ppc-approve-order must succeed: ' . $response['raw'] );

		$new_order_ids = array_values( array_diff( $this->currentWcOrderIds(), $order_ids_before ) );
		$this->assertCount( 1, $new_order_ids, 'Exactly one WC order must be created' );
		$this->trackWcOrder( $new_order_ids[0] );

		return array(
			'response' => $response,
			'wc_order' => wc_get_order( $new_order_ids[0] ),
		);
	}

	/**
	 * Simulates the next front-end page load, where WooCommerce empties the cart
	 * of a paid order that is awaiting payment in the session.
	 * For an unpaid order it must leave the cart as it is.
	 */
	private function loadNextFrontendPage(): void {
		// Cancels the canonical redirect, which would exit. The other template_redirect callbacks still run.
		$cancel_canonical_redirect = '__return_false';
		add_filter( 'redirect_canonical', $cancel_canonical_redirect );

		try {
			do_action( 'template_redirect' );
		} finally {
			remove_filter( 'redirect_canonical', $cancel_canonical_redirect );
		}
	}

	/**
	 * GIVEN a cart with one product and an approved PayPal order
	 * AND the capture succeeds
	 * WHEN the buyer approves the order with Pay Now
	 * THEN the WC order is paid
	 * AND the cart is empty right after the approval request, without a further page load
	 */
	public function test_successful_capture_empties_cart_in_the_approval_request(): void {
		$this->addVirtualProductToCart( 10.0 );
		$endpoint = $this->endpointWhereCaptureSucceeds();

		$result = $this->approveWithPayNow( $endpoint );

		$this->assertContains( $result['wc_order']->get_status(), array( 'processing', 'completed' ) );
		$this->assertTrue( WC()->cart->is_empty() );
	}

	/**
	 * GIVEN a cart with one product and an approved PayPal order
	 * AND PayPal rejects the capture with PAYER_ACTION_REQUIRED
	 * WHEN the buyer approves the order with Pay Now
	 * THEN the response sends the buyer to the PayPal approval URL, not to order-received
	 * AND the WC order stays pending
	 * AND the cart is kept right after the request and on the next front-end page load
	 */
	public function test_payer_action_required_redirects_to_paypal_and_keeps_cart(): void {
		$this->addVirtualProductToCart( 10.0 );
		$endpoint = $this->endpointWherePayerActionIsRequired();

		$result = $this->approveWithPayNow( $endpoint );

		$redirect = (string) ( $result['response']['data']['order_received_url'] ?? '' );
		$this->assertStringContainsString( 'checkoutnow?token=' . self::PAYPAL_ORDER_ID, $redirect );
		$this->assertStringNotContainsString( 'order-received', $redirect );
		$this->assertSame( 'pending', $result['wc_order']->get_status() );
		$this->assertCount( 1, WC()->cart->get_cart() );

		$this->loadNextFrontendPage();

		$this->assertCount( 1, WC()->cart->get_cart() );
	}

	/**
	 * GIVEN a product on sale in the cart, with the 8.00 sale totals stored in the session
	 * AND the sale has ended, so the product costs 10.00
	 * AND the cart is restored from the session, still holding the 8.00 totals
	 * AND PayPal reports an approved order of 8.00
	 * WHEN the buyer approves the order with Pay Now and the capture succeeds
	 * THEN the WC order total is the current price of 10.00, not the stale sale price
	 */
	public function test_ended_sale_is_not_charged_from_stale_session_totals(): void {
		$product = $this->createVirtualProduct( 10.0 );
		$product->set_sale_price( '8.00' );
		$product->save();
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		$product->set_sale_price( '' );
		$product->save();
		$this->restoreCartFromSession();
		$this->assertEquals( 8.0, (float) WC()->cart->get_total( 'edit' ), 'The restored cart must hold the stale sale totals' );

		$setup = $this->bootstrapShippableOrder(
			PayPalOrderPresets::order( self::PAYPAL_ORDER_ID, 'APPROVED', $this->sessionCustomId(), '8.00' ),
			false
		);
		$setup['order_endpoint']->shouldReceive( 'capture' )->andReturn(
			$this->paypalOrder( $setup['container'], PayPalOrderPresets::completedWithCapture( self::PAYPAL_ORDER_ID, $this->sessionCustomId(), '10.00' ) )
		);

		$result = $this->approveWithPayNow( $setup['container']->get( 'button.endpoint.approve-order' ) );

		$this->assertEquals( 10.0, (float) $result['wc_order']->get_total() );
	}

	/**
	 * Loads the cart from the session the way a new request does,
	 * with the stored cart items and totals.
	 */
	private function restoreCartFromSession(): void {
		WC()->cart->get_cart_from_session();
	}

	/**
	 * GIVEN an approved PayPal order with a shipping option that WooCommerce does not offer for the cart
	 * WHEN the buyer approves the order with Pay Now
	 * THEN the approval is refused
	 * AND the PayPal order is neither patched nor captured
	 * AND no WC order remains
	 */
	public function test_shipping_option_not_offered_for_the_cart_is_refused(): void {
		$free_shipping_id = $this->create_zone( 'US', 'free_shipping', array( 'requires' => 'min_amount', 'min_amount' => '50' ), 0 );
		$this->use_us_customer( 'NY', 'New York', '10001' );
		$this->add_shippable_product_to_cart( 10.0 );
		$endpoint = $this->endpointRefusingPatchAndCapture(
			$this->shippable_paypal_order( 'free_shipping:' . $free_shipping_id, '0.00', '10.00', $this->us_destination() )
		);

		$this->assert_approval_refused( $endpoint );
	}

	/**
	 * GIVEN a flat rate of the US zone offered for the cart at 5.00
	 * AND an approved PayPal order that selected that rate, but for a destination without that rate
	 * WHEN the buyer approves the order with Pay Now
	 * THEN the approval is refused
	 * AND the PayPal order is neither patched nor captured
	 * AND no WC order remains
	 *
	 * @dataProvider destinations_without_the_rate_provider
	 */
	public function test_shipping_option_not_offered_for_the_destination_is_refused( array $destination, bool $limit_to_us ): void {
		$flat_rate_id = $this->create_zone( 'US', 'flat_rate', array( 'cost' => '5.00' ), 0 );
		$this->create_zone( 'CA', 'flat_rate', array( 'cost' => '9.00' ), 1 );
		if ( $limit_to_us ) {
			$this->set_option( 'woocommerce_ship_to_countries', 'specific' );
			$this->set_option( 'woocommerce_specific_ship_to_countries', array( 'US' ) );
		}
		$this->use_us_customer( 'NY', 'New York', '10001' );
		$this->add_shippable_product_to_cart( 10.0 );
		$endpoint = $this->endpointRefusingPatchAndCapture(
			$this->shippable_paypal_order( 'flat_rate:' . $flat_rate_id, '5.00', '15.00', $destination )
		);

		$this->assert_approval_refused( $endpoint );
	}

	public function destinations_without_the_rate_provider(): array {
		return array(
			'country of another shipping zone'               => array(
				array(
					'country_code'   => 'CA',
					'admin_area_1'   => 'ON',
					'admin_area_2'   => 'Toronto',
					'postal_code'    => 'M5V 2T6',
					'address_line_1' => '1 Buyer Street',
				),
				false,
			),
			'country the store does not ship to'             => array(
				array(
					'country_code'   => 'FR',
					'admin_area_1'   => '',
					'admin_area_2'   => 'Paris',
					'postal_code'    => '75001',
					'address_line_1' => '1 Buyer Street',
				),
				true,
			),
		);
	}

	/**
	 * GIVEN a US zone with a flat rate of 5.00, whose rates carry the destination they were calculated for
	 * AND the buyer's session location is in the US, but differs from the PayPal shipping address
	 * WHEN the buyer approves the order with Pay Now and the capture succeeds
	 * THEN the WC order is created
	 * AND its shipping line carries the rate data calculated for the PayPal shipping address
	 */
	public function test_order_shipping_line_carries_the_rate_calculated_for_the_paypal_address(): void {
		$flat_rate_id = $this->create_zone( 'US', 'flat_rate', array( 'cost' => '5.00' ), 0 );
		$this->record_destination_in_rate_meta();
		$this->use_us_customer( 'NY', 'New York', '10001' );
		$this->add_shippable_product_to_cart( 10.0 );
		$setup = $this->bootstrapShippableOrder(
			$this->shippable_paypal_order( 'flat_rate:' . $flat_rate_id, '5.00', '15.00', $this->us_destination() ),
			false
		);
		$setup['order_endpoint']->shouldReceive( 'capture' )->andReturn(
			$this->paypalOrder( $setup['container'], PayPalOrderPresets::completedWithCapture( self::PAYPAL_ORDER_ID, $this->sessionCustomId(), '15.00' ) )
		);

		$result = $this->approveWithPayNow( $setup['container']->get( 'button.endpoint.approve-order' ) );

		$shipping_items = array_values( $result['wc_order']->get_shipping_methods() );
		$this->assertCount( 1, $shipping_items );
		$this->assertSame( 'US|94105', $shipping_items[0]->get_meta( self::DESTINATION_META_KEY ) );
	}

	/**
	 * Creates a zone for one country with one shipping method.
	 *
	 * @return int The shipping method instance id.
	 */
	private function create_zone( string $country, string $method_id, array $method_settings, int $zone_order ): int {
		$zone = new WC_Shipping_Zone();
		$zone->set_zone_name( 'PCP Test Zone ' . $country . ' ' . uniqid() );
		$zone->set_zone_order( $zone_order );
		$zone->save();
		$zone->set_locations( array( array( 'code' => $country, 'type' => 'country' ) ) );
		$zone->save();

		$instance_id = $zone->add_shipping_method( $method_id );
		$option_name = 'woocommerce_' . $method_id . '_' . $instance_id . '_settings';
		update_option( $option_name, array_merge( array( 'title' => $method_id, 'tax_status' => 'none' ), $method_settings ) );

		$this->zone_ids[]                = $zone->get_id();
		$this->method_option_names[]     = $option_name;

		if ( ! $this->zone_criteria_filter ) {
			// Zones that already exist in the database must not match before the test zones.
			$this->zone_criteria_filter = function ( array $criteria ): array {
				$criteria[] = 'AND zones.zone_id IN (' . implode( ',', array_map( 'intval', $this->zone_ids ) ) . ')';
				return $criteria;
			};
			add_filter( 'woocommerce_get_zone_criteria', $this->zone_criteria_filter );
		}

		WC_Cache_Helper::invalidate_cache_group( 'shipping_zones' );
		WC_Cache_Helper::get_transient_version( 'shipping', true );

		return $instance_id;
	}

	private function set_option( string $name, $value ): void {
		if ( ! array_key_exists( $name, $this->original_options ) ) {
			$this->original_options[ $name ] = get_option( $name, $this->missing_option );
		}
		update_option( $name, $value );
	}

	private function record_destination_in_rate_meta(): void {
		$this->rate_meta_filter = static function ( $rates, $package ) {
			foreach ( (array) $rates as $rate ) {
				$destination = (array) ( $package['destination'] ?? array() );
				$rate->add_meta_data(
					self::DESTINATION_META_KEY,
					( $destination['country'] ?? '' ) . '|' . ( $destination['postcode'] ?? '' )
				);
			}
			return $rates;
		};
		add_filter( 'woocommerce_package_rates', $this->rate_meta_filter, 10, 2 );
	}

	private function use_us_customer( string $state, string $city, string $postcode ): void {
		$customer = WC()->customer;
		foreach ( array( 'shipping', 'billing' ) as $type ) {
			$customer->{"set_{$type}_country"}( 'US' );
			$customer->{"set_{$type}_state"}( $state );
			$customer->{"set_{$type}_city"}( $city );
			$customer->{"set_{$type}_postcode"}( $postcode );
		}
		$customer->save();
	}

	private function remember_customer_address(): void {
		foreach ( array( 'shipping', 'billing' ) as $type ) {
			foreach ( array( 'country', 'state', 'city', 'postcode' ) as $field ) {
				$this->original_customer_address[ "{$type}_{$field}" ] = (string) WC()->customer->{"get_{$type}_{$field}"}();
			}
		}
	}

	private function restore_customer_address(): void {
		foreach ( $this->original_customer_address as $key => $value ) {
			WC()->customer->{"set_{$key}"}( $value );
		}
		WC()->customer->save();
		$this->original_customer_address = array();
	}

	private function add_shippable_product_to_cart( float $price ): void {
		$product = new WC_Product_Simple();
		$product->set_name( 'Test shippable product ' . uniqid() );
		$product->set_status( 'publish' );
		$product->set_regular_price( (string) $price );
		$product->set_virtual( false );
		$product->save();
		$this->postIds[] = $product->get_id();

		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();
	}

	private function us_destination(): array {
		return array(
			'country_code'   => 'US',
			'admin_area_1'   => 'CA',
			'admin_area_2'   => 'San Francisco',
			'postal_code'    => '94105',
			'address_line_1' => '1 Buyer Street',
		);
	}

	private function shippable_paypal_order( string $rate_id, string $shipping_amount, string $total, array $address ): array {
		return PayPalOrderPresets::order(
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
							'address' => $address,
							'options' => array(
								array(
									'id'       => $rate_id,
									'label'    => 'Shipping',
									'selected' => true,
									'type'     => 'SHIPPING',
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
	}

	/**
	 * Boots the plugin with Pay Now enabled and PayPal reporting the given payload as the order.
	 *
	 * @param bool $refuse_updates Whether a patch of the PayPal order fails the test.
	 * @return array{order_endpoint: \Mockery\MockInterface, container: \Psr\Container\ContainerInterface}
	 */
	private function bootstrapShippableOrder( array $payload, bool $refuse_updates ): array {
		$order_endpoint = Mockery::mock( OrderEndpoint::class );

		$this->enablePayNow();
		$container = $this->bootstrapWithOrderApi( $order_endpoint );

		$order_endpoint->shouldReceive( 'order' )->with( self::PAYPAL_ORDER_ID )->andReturn( $this->paypalOrder( $container, $payload ) );

		if ( $refuse_updates ) {
			$order_endpoint->shouldNotReceive( 'patch_order_with' );
		} else {
			$order_endpoint->shouldReceive( 'patch_order_with' )->andReturnUsing(
				static function ( Order $order_to_update ): Order {
					return $order_to_update;
				}
			);
		}

		return array(
			'order_endpoint' => $order_endpoint,
			'container'      => $container,
		);
	}

	/**
	 * @return object The ppc-approve-order endpoint, where PayPal must neither patch nor capture the order.
	 */
	private function endpointRefusingPatchAndCapture( array $payload ) {
		$setup = $this->bootstrapShippableOrder( $payload, true );
		$setup['order_endpoint']->shouldNotReceive( 'capture' );

		return $setup['container']->get( 'button.endpoint.approve-order' );
	}

	/**
	 * @param object $endpoint The ppc-approve-order endpoint.
	 */
	private function assert_approval_refused( $endpoint ): void {
		$order_ids_before = $this->currentWcOrderIds();

		$response = $this->dispatchAjaxRequest(
			$endpoint,
			array(
				'order_id'               => self::PAYPAL_ORDER_ID,
				'funding_source'         => 'paypal',
				'should_create_wc_order' => true,
			)
		);

		$this->assertFalse( $response['success'], 'ppc-approve-order must be refused: ' . $response['raw'] );
		$this->assertEqualsCanonicalizing( $order_ids_before, $this->currentWcOrderIds() );
	}
}
