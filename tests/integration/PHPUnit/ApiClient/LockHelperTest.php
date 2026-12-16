<?php
declare( strict_types=1 );

namespace WooCommerce\PayPalCommerce\Tests\Integration\ApiClient;

use WooCommerce\PayPalCommerce\ApiClient\Helper\LockHelper;
use WooCommerce\PayPalCommerce\Tests\Integration\TestCase;

/**
 * @group api-client
 */
class LockHelperTest extends TestCase {

	private const LOCK_NAME       = 'lock-helper-test-first';
	private const OTHER_LOCK_NAME = 'lock-helper-test-second';

	private LockHelper $lock;

	public function setUp(): void {
		parent::setUp();

		$this->lock = $this->getContainer()->get( 'api.helper.lock' );
	}

	public function tearDown(): void {
		$this->delete_lock_row( self::LOCK_NAME );
		$this->delete_lock_row( self::OTHER_LOCK_NAME );

		parent::tearDown();
	}

	/**
	 * GIVEN nobody holds the lock
	 * WHEN it is acquired
	 * THEN the caller gets the lock
	 */
	public function test_free_lock_is_acquired(): void {
		$this->assertTrue( $this->lock->acquire( self::LOCK_NAME ) );
	}

	/**
	 * GIVEN a request holds the lock
	 * WHEN another request tries to acquire the same lock
	 * THEN it is refused
	 */
	public function test_held_lock_cannot_be_acquired_again(): void {
		$this->lock->acquire( self::LOCK_NAME );

		$this->assertFalse( $this->lock->acquire( self::LOCK_NAME ) );
	}

	/**
	 * GIVEN a request holds one lock
	 * WHEN another lock with a different name is acquired
	 * THEN it is granted
	 */
	public function test_locks_with_different_names_are_independent(): void {
		$this->lock->acquire( self::LOCK_NAME );

		$this->assertTrue( $this->lock->acquire( self::OTHER_LOCK_NAME ) );
	}

	/**
	 * GIVEN a lock was held and then released
	 * WHEN it is acquired again
	 * THEN the caller gets the lock
	 */
	public function test_released_lock_can_be_acquired_again(): void {
		$this->lock->acquire( self::LOCK_NAME );
		$this->lock->release( self::LOCK_NAME );

		$this->assertTrue( $this->lock->acquire( self::LOCK_NAME ) );
	}

	/**
	 * GIVEN a request died while holding the lock more than a minute ago
	 * WHEN another request acquires the lock
	 * THEN it takes the abandoned lock over
	 * AND the lock is held again afterwards
	 */
	public function test_expired_lock_is_taken_over(): void {
		$this->insert_lock_row( self::LOCK_NAME, time() - 2 * MINUTE_IN_SECONDS );

		$acquired = $this->lock->acquire( self::LOCK_NAME );

		$this->assertTrue( $acquired );
		$this->assertFalse( $this->lock->acquire( self::LOCK_NAME ) );
	}

	/**
	 * GIVEN a request took the lock a few seconds ago
	 * WHEN another request tries to acquire it
	 * THEN it is refused
	 */
	public function test_recently_taken_lock_is_not_taken_over(): void {
		$this->insert_lock_row( self::LOCK_NAME, time() - 10 );

		$this->assertFalse( $this->lock->acquire( self::LOCK_NAME ) );
	}

	/**
	 * GIVEN a lock that was taken some seconds ago
	 * WHEN another request tries to acquire it, with or without an explicit max age
	 * THEN it takes the lock over only when the lock is older than that max age
	 * AND the default max age is one minute
	 *
	 * @dataProvider max_age_provider
	 */
	public function test_lock_is_taken_over_only_after_its_max_age( int $age_in_seconds, ?int $max_age, bool $expected ): void {
		$this->insert_lock_row( self::LOCK_NAME, time() - $age_in_seconds );

		$acquired = null === $max_age
			? $this->lock->acquire( self::LOCK_NAME )
			: $this->lock->acquire( self::LOCK_NAME, $max_age );

		$this->assertSame( $expected, $acquired );
	}

	public function max_age_provider(): array {
		return array(
			'older than the given max age is taken over'         => array( 30, 10, true ),
			'younger than the given max age is refused'          => array( 30, 120, false ),
			'older than the default of one minute is taken over' => array( 90, null, true ),
			'younger than the default of one minute is refused'  => array( 30, null, false ),
		);
	}

	/**
	 * GIVEN a request acquired and released a lock
	 * WHEN the next request acquires the same lock
	 * THEN it gets the lock
	 */
	public function test_lock_released_by_its_holder_is_free_for_the_next_request(): void {
		$first_request  = new LockHelper();
		$second_request = new LockHelper();

		$first_request->acquire( self::LOCK_NAME );
		$first_request->release( self::LOCK_NAME );

		$this->assertTrue( $second_request->acquire( self::LOCK_NAME ) );
	}

	/**
	 * GIVEN a request never acquired a lock that another request holds
	 * WHEN the first request releases that lock name
	 * THEN the other request still holds the lock
	 * AND a third request cannot acquire it
	 */
	public function test_release_by_a_request_that_does_not_hold_the_lock_keeps_it_held(): void {
		$holder    = new LockHelper();
		$stranger  = new LockHelper();
		$next_user = new LockHelper();

		$holder->acquire( self::LOCK_NAME );
		$stranger->release( self::LOCK_NAME );

		$this->assertFalse( $next_user->acquire( self::LOCK_NAME ) );
	}

	/**
	 * GIVEN a request's lock outlived its max age and a second request took it over
	 * WHEN the first request releases the lock
	 * THEN the second request still holds the lock
	 * AND a third request cannot acquire it
	 */
	public function test_release_after_losing_the_lock_to_another_request_keeps_it_held(): void {
		$first_request  = new LockHelper();
		$second_request = new LockHelper();
		$third_request  = new LockHelper();

		$first_request->acquire( self::LOCK_NAME );
		$this->age_lock_row( self::LOCK_NAME, 2 * MINUTE_IN_SECONDS );
		// A real takeover always writes a later timestamp than the one it replaces.
		sleep( 1 );
		$second_request->acquire( self::LOCK_NAME );

		$first_request->release( self::LOCK_NAME );

		$this->assertFalse( $third_request->acquire( self::LOCK_NAME ) );
	}

	/**
	 * GIVEN a request's lock outlived its max age and a second request took it over
	 * WHEN the second request releases the lock
	 * THEN a third request can acquire it
	 */
	public function test_lock_taken_over_after_its_max_age_is_free_after_the_new_owner_releases_it(): void {
		$first_request  = new LockHelper();
		$second_request = new LockHelper();
		$third_request  = new LockHelper();

		$first_request->acquire( self::LOCK_NAME );
		$this->age_lock_row( self::LOCK_NAME, 2 * MINUTE_IN_SECONDS );
		$second_request->acquire( self::LOCK_NAME );

		$second_request->release( self::LOCK_NAME );

		$this->assertTrue( $third_request->acquire( self::LOCK_NAME ) );
	}

	private function age_lock_row(string $name, int $age_in_seconds ): void {
		$this->delete_lock_row( $name );
		$this->insert_lock_row( $name, time() - $age_in_seconds );
	}

	private function insert_lock_row( string $name, int $locked_at ): void {
		global $wpdb;

		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => $this->option_name( $name ),
				'option_value' => (string) $locked_at,
				'autoload'     => 'no',
			)
		);
	}

	private function delete_lock_row( string $name ): void {
		global $wpdb;

		$wpdb->delete( $wpdb->options, array( 'option_name' => $this->option_name( $name ) ) );
	}

	private function option_name( string $name ): string {
		return 'ppcp_lock_' . md5( $name );
	}
}
