<?php

/**
 * Binds PayPal vault customers to WordPress users.
 *
 * @package WooCommerce\PayPalCommerce\WcPaymentTokens
 */
declare (strict_types=1);
namespace WooCommerce\PayPalCommerce\WcPaymentTokens;

use WooCommerce\PayPalCommerce\Vendor\Psr\Log\LoggerInterface;
use RuntimeException;
use WC_Order;
class VaultCustomerOwnership
{
    private LoggerInterface $logger;
    public function __construct(LoggerInterface $logger)
    {
        $this->logger = $logger;
    }
    /**
     * Only the order's customer can vault a payment method while paying an order.
     */
    public function is_paid_by_order_customer(WC_Order $wc_order): bool
    {
        return $wc_order->get_customer_id() === get_current_user_id();
    }
    /**
     * Stores the vault customer ID on the user.
     *
     * A stored ID must match, and no other user can hold the ID.
     *
     * @throws RuntimeException When the ID cannot be stored for the user.
     */
    public function assign(int $user_id, string $paypal_customer_id): void
    {
        if ($paypal_customer_id === '') {
            $this->refuse("No vault customer was returned for user {$user_id}.");
        }
        $stored_customer_id = (string) get_user_meta($user_id, '_ppcp_target_customer_id', \true);
        if ($stored_customer_id !== '') {
            if ($stored_customer_id !== $paypal_customer_id) {
                $this->refuse("The vault customer does not match the one stored for user {$user_id}.");
            }
            return;
        }
        if ($this->is_held_by_another_user($paypal_customer_id, $user_id)) {
            $this->refuse("The vault customer for user {$user_id} is stored for another user.");
        }
        update_user_meta($user_id, '_ppcp_target_customer_id', $paypal_customer_id);
    }
    /**
     * Stores the vault customer ID on the order's customer.
     *
     * The current user must be the order's customer. A missing session is allowed,
     * since the buyer can return from PayPal without cookies; assign() still applies.
     *
     * @throws RuntimeException When the ID cannot be stored for the order's customer.
     */
    public function assign_for_order(WC_Order $wc_order, string $paypal_customer_id): void
    {
        $order_customer_id = $wc_order->get_customer_id();
        if (!$order_customer_id) {
            return;
        }
        if (is_user_logged_in() && get_current_user_id() !== $order_customer_id) {
            $this->refuse("The current user is not the customer of WC order {$wc_order->get_id()}.");
        }
        $this->assign($order_customer_id, $paypal_customer_id);
    }
    private function is_held_by_another_user(string $paypal_customer_id, int $user_id): bool
    {
        foreach (array('_ppcp_target_customer_id', 'ppcp_customer_id') as $meta_key) {
            $holders = get_users(array(
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
                'meta_key' => $meta_key,
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
                'meta_value' => $paypal_customer_id,
                'exclude' => array($user_id),
                'number' => 1,
                'fields' => 'ID',
            ));
            if (!empty($holders)) {
                return \true;
            }
        }
        return \false;
    }
    /**
     * @throws RuntimeException Always.
     */
    private function refuse(string $reason): void
    {
        $this->logger->warning("Did not store the PayPal vault customer: {$reason}");
        throw new RuntimeException($reason);
    }
}
