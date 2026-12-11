<?php

/**
 * The process_payment functionality for the both gateways.
 *
 * @package WooCommerce\PayPalCommerce\WcGateway\Gateway
 */
declare (strict_types=1);
namespace WooCommerce\PayPalCommerce\WcGateway\Gateway;

use Exception;
use Throwable;
use WC_Order;
use WooCommerce\PayPalCommerce\WcGateway\Exception\GatewayGenericException;
use WooCommerce\PayPalCommerce\ApiClient\Exception\PayPalApiException;
/**
 * Trait ProcessPaymentTrait
 */
trait ProcessPaymentTrait
{
    /**
     * Sets a draft order to pending, so its items and totals cannot change while the PayPal order waits for capture.
     */
    protected function freeze_draft_order(WC_Order $wc_order): void
    {
        if ($wc_order->has_status('checkout-draft')) {
            $wc_order->update_status('pending');
        }
    }
    /**
     * Handles the payment failure.
     *
     * @param WC_Order|null $wc_order The order.
     * @param Exception     $error The error causing the failure.
     * @return array The data that can be returned by the gateway process_payment method.
     */
    protected function handle_payment_failure(?WC_Order $wc_order, Exception $error): array
    {
        $this->logger->error('Payment failed: ' . $this->format_exception($error));
        if ($wc_order) {
            $wc_order->update_status('failed', $this->format_exception($error));
            // Whether the failed-capture handler flagged this order for cleanup.
            $is_flagged_for_deletion = WC()->session->get('ppcp_delete_wc_order_on_payment_failure') ?? \false;
            // Pre-existing orders paid via the "Pay for Order" page must never be deleted.
            $is_disposable_checkout_order = !is_checkout_pay_page();
            if ($is_flagged_for_deletion && $is_disposable_checkout_order) {
                $wc_order->delete(\true);
            }
        }
        $this->session_handler->destroy_session_data();
        WC()->session->set('ppcp_subscription_id', '');
        WC()->session->set('ppcp_vault_component_order', '');
        WC()->session->set('ppcp_delete_wc_order_on_payment_failure', \false);
        wc_add_notice($error->getMessage(), 'error');
        return array('result' => 'failure', 'redirect' => wc_get_checkout_url(), 'errorMessage' => $error->getMessage());
    }
    /**
     * A payer action at capture comes after the wallet sheet closed, so the wallet cannot run it.
     */
    protected function handle_wallet_payer_action(WC_Order $wc_order, PayPalApiException $error): ?array
    {
        if (!$error->has_detail('PAYER_ACTION_REQUIRED')) {
            return null;
        }
        $payment_source = $wc_order->get_meta(\WooCommerce\PayPalCommerce\WcGateway\Gateway\PayPalGateway::ORDER_PAYMENT_SOURCE_META_KEY);
        if (!in_array($payment_source, array('apple_pay', 'google_pay'), \true)) {
            return null;
        }
        return $this->handle_payment_failure($wc_order, new Exception(__('We could not complete the payment. Try again or choose a different payment method.', 'woocommerce-paypal-payments'), $error->getCode(), $error));
    }
    /**
     * Handles the payment completion.
     *
     * @param WC_Order|null $wc_order The order.
     * @param string|null   $url The redirect URL.
     * @return array The data that can be returned by the gateway process_payment method.
     */
    protected function handle_payment_success(?WC_Order $wc_order, ?string $url = null): array
    {
        if (!$url) {
            $url = $this->get_return_url($wc_order);
        }
        $this->session_handler->destroy_session_data();
        WC()->session->set('ppcp_subscription_id', '');
        WC()->session->set('ppcp_vault_component_order', '');
        return array('result' => 'success', 'redirect' => $url);
    }
    /**
     * Outputs the exception, including the inner exception.
     *
     * @param Throwable $exception The exception to format.
     * @return string
     */
    protected function format_exception(Throwable $exception): string
    {
        $message = $exception->getMessage();
        if ($exception instanceof PayPalApiException) {
            $message = $exception->get_details($message);
        }
        $output = $message . ' ' . basename($exception->getFile()) . ':' . $exception->getLine();
        $prev = $exception->getPrevious();
        if (!$prev) {
            return $output;
        }
        if ($exception instanceof GatewayGenericException) {
            $output = '';
        }
        return $output . ' ' . $this->format_exception($prev);
    }
}
