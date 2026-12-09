<?php
declare( strict_types=1 );

namespace WooCommerce\PayPalCommerce\Tests\Integration\ApiClient;

use WooCommerce\PayPalCommerce\ApiClient\Helper\PayPalOrderLock;
use WooCommerce\PayPalCommerce\Tests\Integration\TestCase;

/**
 * @group api-client
 */
class PayPalOrderLockTest extends TestCase {

	private PayPalOrderLock $lock;

	public function setUp(): void {
		parent::setUp();

		$this->delete_lock_rows();
		$this->lock = $this->getContainer()->get( 'api.helper.paypal-order-lock' );
	}

	public function tearDown(): void {
		$this->delete_lock_rows();

		parent::tearDown();
	}

	/**
	 * GIVEN nobody works on a PayPal order
	 * WHEN a request locks it
	 * THEN the request gets the lock
	 */
	public function test_free_paypal_order_can_be_locked(): void {
		$this->assertTrue( $this->lock->acquire( 'PP-ORDER-1' ) );
	}

	/**
	 * GIVEN a request holds the lock of a PayPal order
	 * WHEN another request locks the same PayPal order
	 * THEN it is refused
	 */
	public function test_paypal_order_cannot_be_locked_twice(): void {
		$this->lock->acquire( 'PP-ORDER-1' );

		$this->assertFalse( $this->lock->acquire( 'PP-ORDER-1' ) );
	}

	/**
	 * GIVEN a request holds the lock of one PayPal order
	 * WHEN another request locks a different PayPal order
	 * THEN it gets the lock
	 */
	public function test_different_paypal_orders_are_locked_independently(): void {
		$this->lock->acquire( 'PP-ORDER-1' );

		$this->assertTrue( $this->lock->acquire( 'PP-ORDER-2' ) );
	}

	/**
	 * GIVEN a request locked a PayPal order and released it
	 * WHEN another request locks the same PayPal order
	 * THEN it gets the lock
	 */
	public function test_released_paypal_order_can_be_locked_again(): void {
		$this->lock->acquire( 'PP-ORDER-1' );
		$this->lock->release( 'PP-ORDER-1' );

		$this->assertTrue( $this->lock->acquire( 'PP-ORDER-1' ) );
	}

	/**
	 * GIVEN a request locked a PayPal order some time ago and never released it
	 * WHEN another request locks the same PayPal order
	 * THEN it takes the lock over only after 3 minutes
	 *
	 * @dataProvider lock_age_provider
	 */
	public function test_held_lock_is_taken_over_only_after_three_minutes( int $age_in_seconds, bool $expected ): void {
		$this->lock->acquire( 'PP-ORDER-1' );
		$this->age_locks( $age_in_seconds );

		$this->assertSame( $expected, $this->lock->acquire( 'PP-ORDER-1' ) );
	}

	public function lock_age_provider(): array {
		return array(
			'held for 2 minutes is still respected'     => array( 2 * MINUTE_IN_SECONDS, false ),
			'held for more than 3 minutes is abandoned' => array( 4 * MINUTE_IN_SECONDS, true ),
		);
	}

	private function age_locks( int $seconds ): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = option_value - %d WHERE option_name LIKE %s",
				$seconds,
				$wpdb->esc_like( 'ppcp_lock_' ) . '%'
			)
		);
	}

	private function delete_lock_rows(): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( 'ppcp_lock_' ) . '%'
			)
		);
	}
}
