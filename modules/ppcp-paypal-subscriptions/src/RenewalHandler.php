<?php

/**
 * Subscriptions renewal handler.
 *
 * @package WooCommerce\PayPalCommerce\WcSubscriptions
 */
declare (strict_types=1);
namespace WooCommerce\PayPalCommerce\PayPalSubscriptions;

use Exception;
use WooCommerce\PayPalCommerce\Vendor\Psr\Log\LoggerInterface;
use WC_Data_Exception;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;
use WC_Subscription;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\BillingSubscriptions;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Money;
use WooCommerce\PayPalCommerce\WcGateway\Processor\TransactionIdHandlingTrait;
/**
 * Class RenewalHandler
 */
class RenewalHandler
{
    use TransactionIdHandlingTrait;
    /**
     * The logger.
     *
     * @var LoggerInterface
     */
    private $logger;
    private BillingSubscriptions $billing_subscriptions;
    /**
     * RenewalHandler constructor.
     *
     * @param LoggerInterface      $logger The logger.
     * @param BillingSubscriptions $billing_subscriptions The PayPal subscriptions endpoint.
     */
    public function __construct(LoggerInterface $logger, BillingSubscriptions $billing_subscriptions)
    {
        $this->logger = $logger;
        $this->billing_subscriptions = $billing_subscriptions;
    }
    /**
     * Process subscription renewal.
     *
     * @param WC_Subscription[] $subscriptions WC Subscriptions.
     * @param string            $transaction_id PayPal transaction ID.
     * @param Money             $sale_amount The amount PayPal collected with this transaction.
     * @return void
     * @throws WC_Data_Exception If something goes wrong while setting payment method.
     */
    public function process(array $subscriptions, string $transaction_id, Money $sale_amount): void
    {
        foreach ($subscriptions as $subscription) {
            if ($this->is_for_renewal_order($subscription)) {
                $subscription->update_status('on-hold');
                $renewal_order = wcs_create_renewal_order($subscription);
                if ($renewal_order instanceof WC_Order) {
                    $this->logger->info(sprintf('Processing renewal order #%s for subscription #%s', $renewal_order->get_id(), $subscription->get_id()));
                    $renewal_order->set_payment_method($subscription->get_payment_method());
                    $hold_reason = $this->hold_reason_for_sale($subscription, $sale_amount);
                    if ('' === $hold_reason) {
                        $renewal_order->payment_complete();
                    } else {
                        $this->logger->warning(sprintf('Renewal order #%1$s for subscription #%2$s is on hold: %3$s', $renewal_order->get_id(), $subscription->get_id(), $hold_reason));
                        $renewal_order->update_status('on-hold', sprintf(
                            // translators: %s is the reason the renewal was not marked as paid.
                            __('PayPal collected this renewal, but it was not marked as paid: %s Check the PayPal subscription before completing the order.', 'woocommerce-paypal-payments'),
                            $hold_reason
                        ));
                    }
                    $this->update_transaction_id($transaction_id, $renewal_order, $this->logger);
                    break;
                }
            }
            $parent_order = wc_get_order($subscription->get_parent());
            if ($parent_order instanceof WC_Order) {
                $this->logger->info(sprintf('Processing parent order #%s for subscription #%s', $parent_order->get_id(), $subscription->get_id()));
                $subscription->update_meta_data('_ppcp_is_subscription_renewal', 'true');
                $subscription->save_meta_data();
                $this->update_transaction_id($transaction_id, $parent_order, $this->logger);
            }
        }
    }
    /**
     * Returns why a sale must not pay for the renewal, or an empty string if it may.
     *
     * The subscriber can revise the price or the plan of the PayPal subscription from the browser,
     * so the sale alone is no proof that the plan the merchant set up was billed. Its amount is not
     * compared with the order: the plan bills the product price without tax or shipping, and a price
     * change reaches the PayPal plan but not the subscription's line items.
     *
     * @param WC_Subscription $subscription The WC subscription.
     * @param Money           $sale_amount The amount PayPal collected.
     * @return string
     */
    private function hold_reason_for_sale(WC_Subscription $subscription, Money $sale_amount): string
    {
        if ($sale_amount->currency_code() !== $subscription->get_currency()) {
            return sprintf(
                // translators: %1$s is the amount, %2$s and %3$s are currency codes.
                __('PayPal collected %1$s %2$s, but the subscription is in %3$s.', 'woocommerce-paypal-payments'),
                $sale_amount->value_str(),
                $sale_amount->currency_code(),
                $subscription->get_currency()
            );
        }
        $paypal_subscription_id = (string) $subscription->get_meta('ppcp_subscription');
        try {
            $paypal_subscription = $this->billing_subscriptions->subscription($paypal_subscription_id);
        } catch (Exception $exception) {
            return sprintf(
                // translators: %1$s is the PayPal subscription ID, %2$s is the error message.
                __('Could not fetch PayPal subscription %1$s to verify the sale (%2$s).', 'woocommerce-paypal-payments'),
                $paypal_subscription_id,
                rtrim($exception->getMessage(), '.')
            );
        }
        if (!empty($paypal_subscription->plan_overridden)) {
            return sprintf(
                // translators: %s is the PayPal subscription ID.
                __('PayPal subscription %s overrides the plan, so its price may differ.', 'woocommerce-paypal-payments'),
                $paypal_subscription_id
            );
        }
        $plan_id = (string) ($paypal_subscription->plan_id ?? '');
        $linked_plan_id = $this->linked_plan_id($subscription);
        if ('' !== $linked_plan_id && $plan_id !== $linked_plan_id) {
            return sprintf(
                // translators: %1$s is the PayPal subscription ID, %2$s and %3$s are PayPal plan IDs.
                __('PayPal subscription %1$s bills plan %2$s, but the product is linked to plan %3$s.', 'woocommerce-paypal-payments'),
                $paypal_subscription_id,
                $plan_id,
                $linked_plan_id
            );
        }
        return '';
    }
    /**
     * Returns the plan ID of the first subscription item whose product is linked to a PayPal plan.
     *
     * @param WC_Subscription $subscription The WC subscription.
     * @return string Empty if the product was deleted or unlinked from its plan.
     */
    private function linked_plan_id(WC_Subscription $subscription): string
    {
        foreach ($subscription->get_items() as $item) {
            $product = $item instanceof WC_Order_Item_Product ? $item->get_product() : null;
            $plan_meta = $product instanceof WC_Product ? $product->get_meta('ppcp_subscription_plan') : null;
            if (is_array($plan_meta) && !empty($plan_meta['id'])) {
                return (string) $plan_meta['id'];
            }
        }
        return '';
    }
    /**
     * Checks whether subscription order is for renewal or not.
     *
     * @param WC_Subscription $subscription WC Subscription.
     * @return bool
     */
    private function is_for_renewal_order(WC_Subscription $subscription): bool
    {
        $subscription_renewal_meta = $subscription->get_meta('_ppcp_is_subscription_renewal') ?? '';
        if ($subscription_renewal_meta === 'true') {
            return \true;
        }
        if (time() >= $subscription->get_time('start') && time() - $subscription->get_time('start') <= 8 * HOUR_IN_SECONDS) {
            return \false;
        }
        return \true;
    }
}
