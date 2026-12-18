<?php
declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\WcPaymentTokens;

use Mockery;
use Psr\Log\LoggerInterface;
use RuntimeException;
use WC_Order;
use WooCommerce\PayPalCommerce\TestCase;
use function Brain\Monkey\Functions\when;

class VaultCustomerOwnershipTest extends TestCase
{
	private const TARGET_META = '_ppcp_target_customer_id';
	private const LEGACY_META = 'ppcp_customer_id';

	private VaultCustomerOwnership $sut;

	private array $userMetaWrites = [];

	public function setUp(): void
	{
		parent::setUp();

		$this->userMetaWrites = [];
		$this->sut = new VaultCustomerOwnership(
			Mockery::mock(LoggerInterface::class)->shouldIgnoreMissing()
		);
	}

	/**
	 * @param array<string, string>          $storedMeta Meta values of the user, keyed by meta key.
	 * @param array<string, array<int, int>> $holders    Ids of other users holding a vault customer, keyed by meta key.
	 */
	private function stubWordPress(?int $currentUserId, array $storedMeta = [], array $holders = []): void
	{
		when('is_user_logged_in')->justReturn($currentUserId !== null);
		when('get_current_user_id')->justReturn($currentUserId ?? 0);
		when('get_user_meta')->alias(
			static fn (int $user_id, string $key, bool $single = false) => $storedMeta[$key] ?? ''
		);
		when('get_users')->alias(
			static fn (array $args) => $holders[$args['meta_key']] ?? []
		);
	}

	private function recordUserMetaWrites(): void
	{
		when('update_user_meta')->alias(
			function (int $user_id, string $key, $value): bool {
				$this->userMetaWrites[] = [$user_id, $key, $value];
				return true;
			}
		);
	}

	private function orderOfCustomer(int $customer_id): WC_Order
	{
		$order = Mockery::mock(WC_Order::class);
		$order->allows('get_customer_id')->andReturn($customer_id);
		$order->allows('get_id')->andReturn(42);

		return $order;
	}

	/**
	 * GIVEN an order and the user currently browsing
	 * WHEN checking who pays the order
	 * THEN only the order's own registered customer counts as its payer
	 *
	 * @dataProvider payer_provider
	 */
	public function test_is_paid_by_order_customer_only_for_the_order_customer(int $orderCustomer, int $currentUser, bool $expected): void
	{
		$this->stubWordPress($currentUser === 0 ? null : $currentUser);

		$result = $this->sut->is_paid_by_order_customer($this->orderOfCustomer($orderCustomer));

		$this->assertSame($expected, $result);
	}

	public function payer_provider(): array
	{
		return [
			'customer pays their own order'              => [5, 5, true],
			'another user pays the order'                => [5, 9, false],
			'guest pays a registered customer\'s order'  => [5, 0, false],
			'logged-in user pays a guest order'          => [0, 9, false],
			'guest pays a guest order'                   => [0, 0, true],
		];
	}

	/**
	 * GIVEN a user and a vault customer id returned by PayPal that cannot be bound to that user
	 * WHEN the id is assigned
	 * THEN the assignment is refused
	 * AND nothing is stored
	 *
	 * @dataProvider refused_assignment_provider
	 */
	public function test_assign_refuses_a_vault_customer_that_does_not_belong_to_the_user(string $returnedId, array $storedMeta, array $holders): void
	{
		$this->stubWordPress(5, $storedMeta, $holders);

		$this->expectException(RuntimeException::class);

		$this->sut->assign(5, $returnedId);
	}

	public function refused_assignment_provider(): array
	{
		$target = self::TARGET_META;
		$legacy = self::LEGACY_META;

		return [
			'empty id'                                              => ['', [], []],
			'stored customer differs from the returned one'         => ['CUST-1', [$target => 'CUST-OLD'], []],
			'stored customer wins over a matching legacy customer'  => ['CUST-1', [$target => 'CUST-OLD', $legacy => 'CUST-1'], []],
			'another user holds the id as target customer'          => ['CUST-1', [], [$target => [8]]],
			'another user holds the id as legacy customer'          => ['CUST-1', [], [$legacy => [8]]],
		];
	}

	/**
	 * GIVEN a user whose stored vault customer is the one PayPal returned
	 * WHEN the id is assigned
	 * THEN nothing is written again
	 */
	public function test_assign_does_not_write_when_the_stored_customer_matches(): void
	{
		$this->stubWordPress(5, [self::TARGET_META => 'CUST-1']);
		$this->recordUserMetaWrites();

		$this->sut->assign(5, 'CUST-1');

		$this->assertSame([], $this->userMetaWrites);
	}

	/**
	 * GIVEN a user without a stored vault customer that nobody else holds
	 * WHEN the id is assigned
	 * THEN the vault customer is stored for the user
	 */
	public function test_assign_stores_the_vault_customer_when_nothing_is_stored_and_nobody_holds_it(): void
	{
		$this->stubWordPress(5);
		$this->recordUserMetaWrites();

		$this->sut->assign(5, 'CUST-1');

		$this->assertSame([[5, self::TARGET_META, 'CUST-1']], $this->userMetaWrites);
	}

	/**
	 * GIVEN a user who only has the legacy customer id (a locally generated one)
	 * WHEN PayPal returns a different vault customer id
	 * THEN the returned id is stored as the user's vault customer
	 */
	public function test_assign_stores_the_returned_customer_when_only_a_legacy_id_exists(): void
	{
		$this->stubWordPress(5, [self::LEGACY_META => 'prefix5']);
		$this->recordUserMetaWrites();

		$this->sut->assign(5, 'CUST-1');

		$this->assertSame([[5, self::TARGET_META, 'CUST-1']], $this->userMetaWrites);
	}

	/**
	 * GIVEN a guest order
	 * WHEN a vault customer is assigned for it, whoever is browsing
	 * THEN nothing is stored and no refusal is raised
	 *
	 * @dataProvider guest_order_payer_provider
	 */
	public function test_assign_for_order_ignores_guest_orders(?int $currentUser): void
	{
		$this->stubWordPress($currentUser);
		$this->recordUserMetaWrites();

		$this->sut->assign_for_order($this->orderOfCustomer(0), 'CUST-1');

		$this->assertSame([], $this->userMetaWrites);
	}

	public function guest_order_payer_provider(): array
	{
		return [
			'guest pays'            => [null],
			'logged-in user pays'   => [9],
		];
	}

	/**
	 * GIVEN an order of a registered customer
	 * WHEN another logged-in user pays it and a vault customer is assigned for it
	 * THEN the assignment is refused
	 * AND nothing is stored
	 */
	public function test_assign_for_order_refuses_another_logged_in_user(): void
	{
		$this->stubWordPress(9);

		$this->expectException(RuntimeException::class);

		$this->sut->assign_for_order($this->orderOfCustomer(5), 'CUST-1');
	}

	/**
	 * GIVEN an order of a registered customer whose payer has no session (returned from PayPal without cookies)
	 * WHEN a vault customer held by another user is assigned for it
	 * THEN the assignment is refused
	 */
	public function test_assign_for_order_refuses_a_customer_held_by_another_user_without_a_session(): void
	{
		$this->stubWordPress(null, [], [self::TARGET_META => [8]]);

		$this->expectException(RuntimeException::class);

		$this->sut->assign_for_order($this->orderOfCustomer(5), 'CUST-1');
	}

	/**
	 * GIVEN an order of a registered customer
	 * WHEN the customer, or a payer without a session, has a vault customer assigned for it
	 * THEN the vault customer is stored for the order's customer
	 *
	 * @dataProvider order_customer_payer_provider
	 */
	public function test_assign_for_order_stores_the_vault_customer_for_the_order_customer(?int $currentUser): void
	{
		$this->stubWordPress($currentUser);
		$this->recordUserMetaWrites();

		$this->sut->assign_for_order($this->orderOfCustomer(5), 'CUST-1');

		$this->assertSame([[5, self::TARGET_META, 'CUST-1']], $this->userMetaWrites);
	}

	public function order_customer_payer_provider(): array
	{
		return [
			'the customer pays'          => [5],
			'the payer has no session'   => [null],
		];
	}
}
