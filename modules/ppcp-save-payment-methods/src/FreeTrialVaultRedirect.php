<?php

/**
 * Creates the PayPal vault-without-purchase approval redirect for a $0 free-trial
 * subscription placed through the native "Place order" button.
 *
 * Builds a Vault v3 setup token whose approval returns to the vault-return
 * endpoint, stashes the token id and a one-time nonce on the order, and hands back
 * the PayPal approval URL for the gateway to redirect to.
 *
 * @package WooCommerce\PayPalCommerce\SavePaymentMethods
 */
declare (strict_types=1);
namespace WooCommerce\PayPalCommerce\SavePaymentMethods;

use Exception;
use WooCommerce\PayPalCommerce\Vendor\Psr\Log\LoggerInterface;
use WC_AJAX;
use WP_Http;
use WC_Order;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\PaymentMethodTokensEndpoint;
use WooCommerce\PayPalCommerce\ApiClient\Entity\PaymentSource;
use WooCommerce\PayPalCommerce\SavePaymentMethods\Endpoint\FreeTrialVaultReturnEndpoint;
use WooCommerce\PayPalCommerce\WcPaymentTokens\VaultCustomerOwnership;
class FreeTrialVaultRedirect
{
    private PaymentMethodTokensEndpoint $payment_method_tokens_endpoint;
    private VaultCustomerOwnership $ownership;
    private LoggerInterface $logger;
    public function __construct(PaymentMethodTokensEndpoint $payment_method_tokens_endpoint, VaultCustomerOwnership $ownership, LoggerInterface $logger)
    {
        $this->payment_method_tokens_endpoint = $payment_method_tokens_endpoint;
        $this->ownership = $ownership;
        $this->logger = $logger;
    }
    /**
     * Creates a setup token and returns the PayPal approval URL to redirect to.
     *
     * Returns an empty string on any failure (no approval link, API error), so the
     * caller can fall back to its existing "no saved PayPal account" handling.
     *
     * @param WC_Order $wc_order The pending WC order.
     * @return string The approval URL, or '' when one could not be obtained.
     */
    public function create_redirect_url(WC_Order $wc_order): string
    {
        if (!$this->ownership->is_paid_by_order_customer($wc_order)) {
            $this->logger->warning("Free-trial vault redirect: the current user is not the customer of WC order {$wc_order->get_id()}.");
            return '';
        }
        $order_customer_id = $wc_order->get_customer_id();
        $nonce = wp_generate_password(32, \false);
        $return_url = add_query_arg(array('ppcp_vault_wc_order' => $wc_order->get_id(), 'ppcp_vault_nonce' => $nonce), WP_Http::make_absolute_url(WC_AJAX::get_endpoint(FreeTrialVaultReturnEndpoint::ENDPOINT), home_url()));
        $customer_id = $order_customer_id ? (string) get_user_meta($order_customer_id, '_ppcp_target_customer_id', \true) : '';
        /**
         * Suppress ArgumentTypeCoercion
         *
         * @psalm-suppress ArgumentTypeCoercion
         */
        $payment_source = new PaymentSource('paypal', (object) array('usage_type' => 'MERCHANT', 'experience_context' => (object) array('return_url' => esc_url_raw($return_url), 'cancel_url' => esc_url_raw(wc_get_checkout_url()), 'user_action' => 'CONTINUE')));
        try {
            $result = $this->payment_method_tokens_endpoint->setup_tokens($payment_source, $customer_id);
        } catch (Exception $exception) {
            $this->logger->error("Free-trial vault redirect: could not create setup token for WC order {$wc_order->get_id()}: " . $exception->getMessage());
            return '';
        }
        $setup_token_id = isset($result->id) ? (string) $result->id : '';
        $approve_url = $this->approve_url($result);
        if (!$setup_token_id || !$approve_url) {
            $this->logger->error("Free-trial vault redirect: setup token response for WC order {$wc_order->get_id()} has no id or approval link.");
            return '';
        }
        $wc_order->update_meta_data(FreeTrialVaultReturnEndpoint::SETUP_TOKEN_META, $setup_token_id);
        $wc_order->update_meta_data(FreeTrialVaultReturnEndpoint::RETURN_NONCE_META, $nonce);
        $wc_order->save();
        return $approve_url;
    }
    /**
     * Extracts the buyer-approval URL from a setup token response.
     *
     * @param object $result The decoded setup token response.
     * @return string The approval URL, or '' when absent.
     */
    private function approve_url(object $result): string
    {
        foreach ((array) ($result->links ?? array()) as $link) {
            $rel = $link->rel ?? '';
            if (('approve' === $rel || 'payer-action' === $rel) && isset($link->href)) {
                return (string) $link->href;
            }
        }
        return '';
    }
}
