<?php

/**
 * Lock that lets only one request at a time capture or complete a WooCommerce order.
 *
 * @package WooCommerce\PayPalCommerce\WcGateway\Processor
 */
declare (strict_types=1);
namespace WooCommerce\PayPalCommerce\WcGateway\Processor;

use Automattic\WooCommerce\Utilities\OrderUtil;
class OrderProcessingLock
{
    private const META_KEY = '_ppcp_processing';
    /**
     * Direct SQL keeps the acquisition atomic. The stored value is an expiry time,
     * so a lock left behind by a crashed request expires.
     */
    public function acquire(int $order_id): bool
    {
        global $wpdb;
        list($table, $id_column) = $this->meta_table();
        $current_time = time();
        $expiration = $current_time + 5 * MINUTE_IN_SECONDS;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows_updated = $wpdb->query($wpdb->prepare("UPDATE {$table}\n\t\t\t\tSET meta_value = %d\n\t\t\t\tWHERE {$id_column} = %d\n\t\t\t\tAND meta_key = %s\n\t\t\t\tAND meta_value < %d", $expiration, $order_id, self::META_KEY, $current_time));
        if ($rows_updated > 0) {
            return \true;
        }
        $rows_inserted = $wpdb->query($wpdb->prepare("INSERT INTO {$table} ({$id_column}, meta_key, meta_value)\n\t\t\t\tSELECT %d, %s, %d\n\t\t\t\tFROM (SELECT 1) AS dummy\n\t\t\t\tWHERE NOT EXISTS (\n\t\t\t\t\tSELECT 1 FROM {$table} AS t WHERE t.{$id_column} = %d AND t.meta_key = %s\n\t\t\t\t)", $order_id, self::META_KEY, $expiration, $order_id, self::META_KEY));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return $rows_inserted > 0;
    }
    public function release(int $order_id): void
    {
        global $wpdb;
        list($table, $id_column) = $this->meta_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->delete($table, array($id_column => $order_id, 'meta_key' => self::META_KEY), array('%d', '%s'));
    }
    /**
     * @return array{0: string, 1: string} The order meta table and its order ID column.
     */
    private function meta_table(): array
    {
        global $wpdb;
        if (class_exists(OrderUtil::class) && OrderUtil::custom_orders_table_usage_is_enabled()) {
            return array($wpdb->prefix . 'wc_orders_meta', 'order_id');
        }
        return array($wpdb->postmeta, 'post_id');
    }
}
