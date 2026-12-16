<?php
declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\Compat;

use Mockery;
use Psr\Log\LoggerInterface;
use WC_Order;
use WC_Order_Item_Product;
use WooCommerce\PayPalCommerce\Button\Session\CartData;
use WooCommerce\PayPalCommerce\TestCase;
use WooCommerce\PayPalCommerce\Vendor\Psr\Container\ContainerInterface;
use function Brain\Monkey\Actions\expectAdded;
use function Brain\Monkey\Functions\when;

class TestableCompatModuleForBookings extends CompatModule {
	public function register_bookings_compat( ContainerInterface $container ): void {
		$this->initialize_wc_bookings_compat_layer( $container );
	}
}

/**
 * @covers \WooCommerce\PayPalCommerce\Compat\CompatModule::initialize_wc_bookings_compat_layer
 */
class CompatModuleWcBookingsTest extends TestCase {

	/**
	 * @var array<int, array{product_id: mixed, data: array, status: mixed, exact: mixed}>
	 */
	private array $created_bookings = array();

	/**
	 * Per product id: 'created' (default), 'unavailable' (returns false) or 'throws'.
	 *
	 * @var array<int, string>
	 */
	private array $booking_outcomes = array();

	private ?\Closure $callback = null;

	public function setUp(): void {
		parent::setUp();

		$this->created_bookings = array();
		$this->booking_outcomes = array();
		$this->callback         = null;

		when( 'wc_get_product' )->justReturn( Mockery::mock( 'WC_Product' ) );
		when( 'is_wc_booking_product' )->justReturn( true );
		when( 'create_wc_booking' )->alias(
			function ( $product_id, $data, $status, $exact = false ) {
				$this->created_bookings[] = array(
					'product_id' => $product_id,
					'data'       => $data,
					'status'     => $status,
					'exact'      => $exact,
				);
				$outcome = $this->booking_outcomes[ $product_id ] ?? 'created';
				if ( 'throws' === $outcome ) {
					throw new \Exception( 'Booking failed' );
				}

				return 'created' === $outcome ? new \stdClass() : false;
			}
		);

		$logger    = Mockery::mock( LoggerInterface::class )->shouldIgnoreMissing();
		$container = Mockery::mock( ContainerInterface::class );
		$container->allows( 'get' )->andReturn( $logger );

		expectAdded( 'woocommerce_paypal_payments_woocommerce_order_created_from_cart' )
			->once()
			->whenHappen(
				function ( $callback ): void {
					$this->callback = $callback;
				}
			);

		( new TestableCompatModuleForBookings() )->register_bookings_compat( $container );
	}

	/**
	 * GIVEN booking cart items that already carry a booking id, because WooCommerce Bookings
	 *   created and linked their bookings itself
	 * AND an order with a bookable line item for each of them
	 * WHEN the order is created from the cart
	 * THEN no additional booking is created
	 */
	public function test_no_booking_created_for_cart_items_with_existing_booking(): void {
		$cart_data = $this->cart_data(
			array(
				'key-a' => $this->booking_cart_item( 'key-a', 11, 501 ),
				'key-b' => $this->booking_cart_item( 'key-b', 12, 502 ),
			)
		);
		$order     = $this->order_with_items(
			array(
				$this->order_item( 901, 'key-a' ),
				$this->order_item( 902, 'key-b' ),
			)
		);

		( $this->callback )( $order, $cart_data );

		$this->assertSame( array(), $this->created_bookings );
	}

	/**
	 * GIVEN one booking cart item without a booking id and one with a booking id
	 * AND an order with a bookable line item for each of them
	 * WHEN the order is created from the cart
	 * THEN exactly one booking is created
	 * AND it is linked to the line item of the cart item without a booking id
	 * AND it keeps the exact time the buyer picked
	 */
	public function test_one_exact_booking_created_for_the_cart_item_without_booking(): void {
		$cart_data = $this->cart_data(
			array(
				'key-a' => $this->booking_cart_item( 'key-a', 11, null ),
				'key-b' => $this->booking_cart_item( 'key-b', 12, 502 ),
			)
		);
		$order     = $this->order_with_items(
			array(
				$this->order_item( 901, 'key-a' ),
				$this->order_item( 902, 'key-b' ),
			)
		);

		( $this->callback )( $order, $cart_data );

		$this->assertCount( 1, $this->created_bookings );
		$this->assertSame( 901, $this->created_bookings[0]['data']['order_item_id'] );
		$this->assertTrue( $this->created_bookings[0]['exact'] );
	}

	/**
	 * GIVEN a booking cart item without a booking id
	 * WHEN the order is created from the cart
	 * THEN one booking is created as unpaid
	 * AND it carries the cart item's cost, start date and end date
	 */
	public function test_booking_is_created_unpaid_with_the_cart_item_booking_data(): void {
		$cart_data = $this->cart_data( array( 'key-a' => $this->booking_cart_item( 'key-a', 11, null ) ) );
		$order     = $this->order_with_items( array( $this->order_item( 901, 'key-a' ) ) );

		( $this->callback )( $order, $cart_data );

		$this->assertCount( 1, $this->created_bookings );
		$this->assertSame( 11, $this->created_bookings[0]['product_id'] );
		$this->assertSame( 'unpaid', $this->created_bookings[0]['status'] );
		$this->assertSame( 10, $this->created_bookings[0]['data']['cost'] );
		$this->assertSame( 1800000000, $this->created_bookings[0]['data']['start_date'] );
		$this->assertSame( 1800003600, $this->created_bookings[0]['data']['end_date'] );
	}

	/**
	 * GIVEN a booking cart item with a resource and persons
	 * WHEN the order is created from the cart
	 * THEN the booking carries the resource and the persons
	 */
	public function test_booking_carries_resource_and_persons_when_set(): void {
		$cart_data = $this->cart_data(
			array(
				'key-a' => $this->booking_cart_item( 'key-a', 11, null, array( '_resource_id' => 7, '_persons' => array( 3 => 2 ) ) ),
			)
		);
		$order     = $this->order_with_items( array( $this->order_item( 901, 'key-a' ) ) );

		( $this->callback )( $order, $cart_data );

		$this->assertSame( 7, $this->created_bookings[0]['data']['resource_id'] );
		$this->assertSame( array( 3 => 2 ), $this->created_bookings[0]['data']['persons'] );
	}

	/**
	 * GIVEN a booking cart item without a resource and without persons
	 * WHEN the order is created from the cart
	 * THEN the booking has no resource and no persons
	 */
	public function test_booking_has_no_resource_or_persons_when_not_set(): void {
		$cart_data = $this->cart_data( array( 'key-a' => $this->booking_cart_item( 'key-a', 11, null ) ) );
		$order     = $this->order_with_items( array( $this->order_item( 901, 'key-a' ) ) );

		( $this->callback )( $order, $cart_data );

		$this->assertArrayNotHasKey( 'resource_id', $this->created_bookings[0]['data'] );
		$this->assertArrayNotHasKey( 'persons', $this->created_bookings[0]['data'] );
	}

	/**
	 * GIVEN two booking cart items without a booking id
	 * AND the first booking cannot be created
	 * WHEN the order is created from the cart
	 * THEN the failed item gets no second attempt
	 * AND the other item still gets its booking
	 *
	 * @dataProvider failing_booking_provider
	 */
	public function test_failed_booking_is_not_retried_and_other_items_are_processed( string $outcome ): void {
		$this->booking_outcomes = array( 11 => $outcome );

		$cart_data = $this->cart_data(
			array(
				'key-a' => $this->booking_cart_item( 'key-a', 11, null ),
				'key-b' => $this->booking_cart_item( 'key-b', 12, null ),
			)
		);
		$order     = $this->order_with_items(
			array(
				$this->order_item( 901, 'key-a' ),
				$this->order_item( 902, 'key-b' ),
			)
		);

		( $this->callback )( $order, $cart_data );

		$this->assertSame(
			array( 11, 12 ),
			array_column( $this->created_bookings, 'product_id' )
		);
		$this->assertSame( 902, $this->created_bookings[1]['data']['order_item_id'] );
	}

	public function failing_booking_provider(): array {
		return array(
			'exact slot is taken'      => array( 'unavailable' ),
			'booking creation throws'  => array( 'throws' ),
		);
	}

	/**
	 * GIVEN a cart item of a non-booking product
	 * AND a booking cart item without a booking id
	 * WHEN the order is created from the cart
	 * THEN only the booking cart item gets a booking
	 */
	public function test_no_booking_created_for_cart_items_without_booking_data(): void {
		$plain_item = array(
			'key'          => 'key-a',
			'product_id'   => 11,
			'variation_id' => 0,
			'quantity'     => 1,
		);
		$cart_data  = $this->cart_data(
			array(
				'key-a' => $plain_item,
				'key-b' => $this->booking_cart_item( 'key-b', 12, null ),
			)
		);
		$order      = $this->order_with_items(
			array(
				$this->order_item( 901, 'key-a' ),
				$this->order_item( 902, 'key-b' ),
			)
		);

		( $this->callback )( $order, $cart_data );

		$this->assertSame( array( 12 ), array_column( $this->created_bookings, 'product_id' ) );
	}

	private function booking_cart_item( string $key, int $product_id, ?int $booking_id, array $extra = array() ): array {
		$booking = array_merge(
			array(
				'_cost'       => 10,
				'_start_date' => 1800000000,
				'_end_date'   => 1800003600,
			),
			$extra
		);
		if ( null !== $booking_id ) {
			$booking['_booking_id'] = $booking_id;
		}

		return array(
			'key'          => $key,
			'product_id'   => $product_id,
			'variation_id' => 0,
			'quantity'     => 1,
			'booking'      => $booking,
		);
	}

	private function cart_data( array $items ): CartData {
		return new CartData( $items, array(), false, 1, 'hash' );
	}

	private function order_item( int $item_id, string $cart_item_key ): WC_Order_Item_Product {
		$item = Mockery::mock( WC_Order_Item_Product::class );
		$item->allows( 'get_id' )->andReturn( $item_id );
		$item->allows( 'get_variation_id' )->andReturn( 0 );
		$item->allows( 'get_product_id' )->andReturn( 10 );
		$item->allows( 'get_meta' )->andReturn( $cart_item_key );
		$item->legacy_cart_item_key = $cart_item_key;

		return $item;
	}

	private function order_with_items( array $items ): WC_Order {
		$order = Mockery::mock( WC_Order::class );
		$order->allows( 'get_items' )->andReturn( $items );
		$order->allows( 'get_id' )->andReturn( 77 );

		return $order;
	}
}
