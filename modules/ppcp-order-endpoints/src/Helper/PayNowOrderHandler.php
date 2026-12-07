<?php

/**
 * Creates and pays the WC order of an express "Pay Now" approval.
 *
 * @package WooCommerce\PayPalCommerce\OrderEndpoints\Helper
 */
declare (strict_types=1);
namespace WooCommerce\PayPalCommerce\OrderEndpoints\Helper;

use WooCommerce\PayPalCommerce\Vendor\Psr\Log\LoggerInterface;
use RuntimeException;
use WC_Order;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Order;
use WooCommerce\PayPalCommerce\ApiClient\Factory\AmountFactory;
use WooCommerce\PayPalCommerce\Button\Helper\Context;
use WooCommerce\PayPalCommerce\Settings\Data\SettingsProvider;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\PayPalGateway;
class PayNowOrderHandler
{
    private \WooCommerce\PayPalCommerce\OrderEndpoints\Helper\WooCommerceOrderCreator $wc_order_creator;
    private PayPalGateway $gateway;
    private SettingsProvider $settings_provider;
    private Context $context;
    private AmountFactory $amount_factory;
    private LoggerInterface $logger;
    public function __construct(\WooCommerce\PayPalCommerce\OrderEndpoints\Helper\WooCommerceOrderCreator $wc_order_creator, PayPalGateway $gateway, SettingsProvider $settings_provider, Context $context, AmountFactory $amount_factory, LoggerInterface $logger)
    {
        $this->wc_order_creator = $wc_order_creator;
        $this->gateway = $gateway;
        $this->settings_provider = $settings_provider;
        $this->context = $context;
        $this->amount_factory = $amount_factory;
        $this->logger = $logger;
    }
    /**
     * Whether the approval completes the purchase here, without the checkout form.
     *
     * @param array $request_data The approval request; the client asks with `should_create_wc_order`.
     */
    public function applies(array $request_data): bool
    {
        return ($request_data['should_create_wc_order'] ?? \false) && $this->settings_provider->enable_pay_now() && !$this->context->is_checkout();
    }
    /**
     * Creates the WC order from the cart and pays it.
     *
     * @param Order      $order       The approved PayPal order.
     * @param array|null $paypal_data Payer and shipping data from the buyer's request.
     * @return string Where to send the buyer: order-received, or the gateway's
     *                                redirect after a retry or a failure.
     */
    public function pay(Order $order, ?array $paypal_data = null): string
    {
        $cart = WC()->cart;
        $wc_order = $this->wc_order_creator->create_from_paypal_order($order, $cart, $paypal_data);
        $this->refuse_amount_below_approval($wc_order, $order);
        $payment_result = $this->gateway->process_payment($wc_order->get_id());
        // Re-fetch order, because process_payment() does not update our initial copy.
        $paid_order = wc_get_order($wc_order->get_id());
        if ($paid_order instanceof WC_Order) {
            // Not the payment result: a retry also returns success, for an unpaid order.
            // Not is_paid(): an authorized order is on-hold. Same rule as wc_clear_cart_after_payment().
            $was_processed = !$paid_order->has_status(array('pending', 'failed', 'cancelled'));
            // The order-received page empties the cart, but the buyer may never reach it.
            if ($was_processed) {
                $cart->empty_cart();
            }
        }
        return $payment_result['redirect'];
    }
    /**
     * The capture patches the PayPal order to the WC order's amount. If the session changed
     * after approval, that amount can fall below the approved one.
     *
     * @throws RuntimeException When the WC order's amount is below the approved one; the order is deleted.
     */
    private function refuse_amount_below_approval(WC_Order $wc_order, Order $order): void
    {
        $approved_unit = $order->purchase_units()[0] ?? null;
        if (!$approved_unit) {
            return;
        }
        $approved = $approved_unit->amount();
        // Not the order total: a free trial card order captures 1.00.
        $capture_amount = $this->amount_factory->from_wc_order($wc_order);
        $same_currency = $capture_amount->currency_code() === $approved->currency_code();
        if ($same_currency && (float) $capture_amount->value_str() >= (float) $approved->value_str()) {
            return;
        }
        $this->logger->warning(sprintf('Pay Now order refused: WC order #%1$d comes to %2$s %3$s, below the approved %4$s %5$s of PayPal order %6$s.', $wc_order->get_id(), $capture_amount->value_str(), $capture_amount->currency_code(), $approved->value_str(), $approved->currency_code(), $order->id()));
        $wc_order->delete(\true);
        throw new RuntimeException(__('Your cart changed after you approved the payment. Check your cart and try again.', 'woocommerce-paypal-payments'));
    }
}
