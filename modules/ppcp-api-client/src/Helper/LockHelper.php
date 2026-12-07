<?php

/**
 * A named lock shared by all requests of a site.
 */
declare (strict_types=1);
namespace WooCommerce\PayPalCommerce\ApiClient\Helper;

class LockHelper
{
    private const OPTION_PREFIX = 'ppcp_lock_';
    /**
     * After this many seconds a lock counts as abandoned, so a request that died
     * while holding it cannot block the name forever.
     */
    private const EXPIRATION = MINUTE_IN_SECONDS;
    /**
     * Timestamp this instance wrote for each lock name it holds. A takeover writes a later
     * timestamp, so release() cannot delete a lock that another request took over.
     *
     * @var array<string, string>
     */
    private array $held_timestamps = array();
    /**
     * Takes the lock without waiting.
     *
     * @param string $name    The lock name.
     * @param int    $max_age Seconds after which a held lock can be taken over. Use one value per
     *                        name, longer than the guarded work runs.
     * @return bool False if another request holds the lock.
     */
    public function acquire(string $name, int $max_age = self::EXPIRATION): bool
    {
        global $wpdb;
        $option_name = $this->option_name($name);
        $now = time();
        // INSERT IGNORE is atomic: of several concurrent requests, only one creates the row.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $inserted = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $option_name, (string) $now));
        if ($inserted) {
            $this->held_timestamps[$name] = (string) $now;
            return \true;
        }
        // Read the row directly: the object cache knows nothing of the raw INSERT.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $locked_at = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option_name));
        if (null === $locked_at || (int) $locked_at > $now - $max_age) {
            return \false;
        }
        // Only one request can replace the expired timestamp it read.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $updated = $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) $now, $option_name, $locked_at));
        if (1 !== $updated) {
            return \false;
        }
        $this->held_timestamps[$name] = (string) $now;
        return \true;
    }
    public function release(string $name): void
    {
        global $wpdb;
        if (!isset($this->held_timestamps[$name])) {
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->delete($wpdb->options, array('option_name' => $this->option_name($name), 'option_value' => $this->held_timestamps[$name]));
        unset($this->held_timestamps[$name]);
    }
    /**
     * Hashes the name so any name fits the option_name column.
     */
    private function option_name(string $name): string
    {
        return self::OPTION_PREFIX . md5($name);
    }
}
