<?php
declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\Tests\Integration\WcGateway;

use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;
use Mockery;
use WC_Order;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Capture;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Money;
use WooCommerce\PayPalCommerce\ApiClient\Entity\SellerReceivableBreakdown;
use WooCommerce\PayPalCommerce\PPCP;
use WooCommerce\PayPalCommerce\Tests\Integration\TestCase;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\PayPalGateway;

class FeeMetaHposSyncTest extends TestCase
{
	private const HPOS_ENABLED_OPTION = 'woocommerce_custom_orders_table_enabled';

	private const SYNC_ENABLED_OPTION = 'woocommerce_custom_orders_table_data_sync_enabled';

	private const TABLE_CREATED_OPTION = 'woocommerce_custom_orders_table_created';

	/** @var array<string, mixed> The options as they were before the test; null if the option did not exist. */
	private array $original_options = [];

	/** @var WC_Order[] */
	private array $orders = [];

	public function setUp(): void
	{
		parent::setUp();

		foreach ([self::HPOS_ENABLED_OPTION, self::SYNC_ENABLED_OPTION, self::TABLE_CREATED_OPTION] as $option) {
			$this->original_options[$option] = get_option($option, null);
		}

		$this->ensure_orders_table_exists();
		update_option(self::HPOS_ENABLED_OPTION, 'no');
		update_option(self::SYNC_ENABLED_OPTION, 'yes');
	}

	public function tearDown(): void
	{
		foreach ($this->orders as $order) {
			$order->delete(true);
		}

		foreach ([self::SYNC_ENABLED_OPTION, self::HPOS_ENABLED_OPTION, self::TABLE_CREATED_OPTION] as $option) {
			if ($this->original_options[$option] === null) {
				delete_option($option);
				continue;
			}
			update_option($option, $this->original_options[$option]);
		}
		wp_cache_flush();

		parent::tearDown();
	}

	/**
	 * GIVEN WooCommerce stores orders in the posts tables with the compatibility sync to the HPOS tables on
	 * AND an order whose HPOS copy has no PayPal fee meta
	 * WHEN PayPal reports the capture of that order with a seller receivable breakdown that has a fee
	 * THEN the fee breakdown and the PayPal transaction fee are in the HPOS orders meta table
	 */
	public function test_captured_order_fee_meta_reaches_the_hpos_tables_while_posts_are_authoritative(): void
	{
		$wc_order = $this->create_order();
		$this->assert_preconditions($wc_order);

		do_action('woocommerce_paypal_payments_order_captured', $wc_order, $this->capture_with_fee('3.18'));

		$this->assertEqualsCanonicalizing(
			[PayPalGateway::FEES_META_KEY, 'PayPal Transaction Fee'],
			$this->fee_meta_keys_in_hpos_table($wc_order->get_id())
		);
		$this->assertSame('3.18', $this->hpos_meta_value($wc_order->get_id(), 'PayPal Transaction Fee'));
	}

	private function ensure_orders_table_exists(): void
	{
		$synchronizer = wc_get_container()->get(DataSynchronizer::class);
		if (!$synchronizer->check_orders_table_exists()) {
			$synchronizer->create_database_tables();
		}
	}

	private function assert_preconditions(WC_Order $wc_order): void
	{
		global $wpdb;

		$this->assertSame('no', get_option(self::HPOS_ENABLED_OPTION), 'The posts tables must be authoritative.');
		$this->assertSame('yes', get_option(self::SYNC_ENABLED_OPTION), 'The compatibility sync must be on.');
		$this->assertSame(
			$this->hpos_table('wc_orders_meta'),
			$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($this->hpos_table('wc_orders_meta')))),
			'The HPOS orders meta table must exist.'
		);
		$this->assertNotFalse(
			has_action('woocommerce_paypal_payments_order_captured'),
			'The plugin must listen to captured orders.'
		);
		$this->assertNull(
			PPCP::container()->get('session.handler')->order(),
			'A PayPal order in the session would make the capture hook save the order again.'
		);
		$this->assertSame([], $this->fee_meta_keys_in_hpos_table($wc_order->get_id()));
	}

	private function create_order(): WC_Order
	{
		$order = wc_create_order();
		$order->set_currency('USD');
		$order->set_total('100.00');
		$order->set_payment_method(PayPalGateway::ID);
		$order->set_status('pending');
		$order->save();

		$this->orders[] = $order;

		return $order;
	}

	private function capture_with_fee(string $fee): Capture
	{
		$breakdown = new SellerReceivableBreakdown(
			new Money(100.00, 'USD'),
			new Money((float) $fee, 'USD'),
			null,
			new Money(100.00 - (float) $fee, 'USD'),
			null,
			null,
			[]
		);

		$capture = Mockery::mock(Capture::class);
		$capture->allows('seller_receivable_breakdown')->andReturn($breakdown);
		$capture->allows('fraud_processor_response')->andReturn(null);

		return $capture;
	}

	/**
	 * @return string[]
	 */
	private function fee_meta_keys_in_hpos_table(int $order_id): array
	{
		global $wpdb;

		$table = $this->hpos_table('wc_orders_meta');

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$keys = $wpdb->get_col($wpdb->prepare(
			"SELECT meta_key FROM {$table} WHERE order_id = %d AND meta_key IN (%s, %s)",
			$order_id,
			PayPalGateway::FEES_META_KEY,
			'PayPal Transaction Fee'
		));

		return array_map('strval', $keys);
	}

	private function hpos_meta_value(int $order_id, string $meta_key): ?string
	{
		global $wpdb;

		$table = $this->hpos_table('wc_orders_meta');

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$value = $wpdb->get_var($wpdb->prepare("SELECT meta_value FROM {$table} WHERE order_id = %d AND meta_key = %s", $order_id, $meta_key));

		return $value === null ? null : (string) $value;
	}

	private function hpos_table(string $name): string
	{
		global $wpdb;

		return $wpdb->prefix . $name;
	}
}
