<?php

/**
 * A PayPal order pays at most one WC order, so every path that can process the same
 * PayPal order uses this one lock.
 */
declare (strict_types=1);
namespace WooCommerce\PayPalCommerce\ApiClient\Helper;

class PayPalOrderLock
{
    /**
     * Must outlast the locked section, which can make several PayPal calls of up to 30 seconds each.
     */
    private const MAX_AGE = 3 * MINUTE_IN_SECONDS;
    private \WooCommerce\PayPalCommerce\ApiClient\Helper\LockHelper $lock_helper;
    public function __construct(\WooCommerce\PayPalCommerce\ApiClient\Helper\LockHelper $lock_helper)
    {
        $this->lock_helper = $lock_helper;
    }
    /**
     * Non-blocking: returns false when another request holds the lock for this PayPal order.
     */
    public function acquire(string $paypal_order_id): bool
    {
        return $this->lock_helper->acquire($this->lock_name($paypal_order_id), self::MAX_AGE);
    }
    public function release(string $paypal_order_id): void
    {
        $this->lock_helper->release($this->lock_name($paypal_order_id));
    }
    private function lock_name(string $paypal_order_id): string
    {
        return 'paypal_order_' . $paypal_order_id;
    }
}
