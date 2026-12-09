<?php

/**
 * Controls the endpoint for customers returning from PayPal.
 *
 * @package WooCommerce\PayPalCommerce\WcGateway\Endpoint
 */
declare (strict_types=1);
namespace WooCommerce\PayPalCommerce\WcGateway\Endpoint;

use DomainException;
use WooCommerce\PayPalCommerce\Vendor\Psr\Log\LoggerInterface;
use Exception;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\OrderEndpoint;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Order;
use WooCommerce\PayPalCommerce\ApiClient\Entity\OrderStatus;
use WooCommerce\PayPalCommerce\ApiClient\Helper\ReturnUrlSecret;
use WooCommerce\PayPalCommerce\Session\SessionHandler;
use WooCommerce\PayPalCommerce\ApiClient\Exception\RuntimeException;
use WooCommerce\PayPalCommerce\Webhooks\CustomIds;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\CreditCardGateway;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\PayPalGateway;
use WooCommerce\PayPalCommerce\WcGateway\Processor\OrderProcessor;
/**
 * Class ReturnUrlEndpoint
 */
class ReturnUrlEndpoint
{
    const ENDPOINT = 'ppc-return-url';
    /**
     * The PayPal Gateway.
     *
     * @var PayPalGateway
     */
    private $gateway;
    /**
     * The Order Endpoint.
     *
     * @var OrderEndpoint
     */
    private $order_endpoint;
    /**
     * The session handler
     *
     * @var SessionHandler
     */
    protected $session_handler;
    /**
     * The logger.
     *
     * @var LoggerInterface
     */
    protected $logger;
    private OrderProcessor $order_processor;
    /**
     * Verifies the single-use secret that the return URL carries.
     */
    protected ReturnUrlSecret $return_url_secret;
    private \WooCommerce\PayPalCommerce\WcGateway\Endpoint\CompletedReturnSession $completed_return_session;
    /**
     * Holds the moment at which an update bound return-URL secrets to new orders.
     */
    private const BINDING_SINCE_OPTION = 'ppcp_return_url_binding_since';
    /**
     * How long after that moment a return that carries no secret is still accepted.
     * A PayPal order token lives about as long, so the window covers every order
     * that could have been in transit when the update landed, and no longer.
     */
    private const BINDING_GRACE_PERIOD = 3 * HOUR_IN_SECONDS;
    /**
     * ReturnUrlEndpoint constructor.
     *
     * @param PayPalGateway          $gateway                  The PayPal Gateway.
     * @param OrderEndpoint          $order_endpoint           The Order Endpoint.
     * @param SessionHandler         $session_handler          The session handler.
     * @param LoggerInterface        $logger                   The logger.
     * @param OrderProcessor         $order_processor          The order processor.
     * @param CompletedReturnSession $completed_return_session Remembers a successful return.
     * @param ReturnUrlSecret|null   $return_url_secret        Verifies the return URL secret.
     *                                                         Defaults to a real instance, so
     *                                                         that a caller can never turn the
     *                                                         authorization test off by accident.
     */
    public function __construct(PayPalGateway $gateway, OrderEndpoint $order_endpoint, SessionHandler $session_handler, LoggerInterface $logger, OrderProcessor $order_processor, \WooCommerce\PayPalCommerce\WcGateway\Endpoint\CompletedReturnSession $completed_return_session, ?ReturnUrlSecret $return_url_secret = null)
    {
        $this->gateway = $gateway;
        $this->order_endpoint = $order_endpoint;
        $this->session_handler = $session_handler;
        $this->logger = $logger;
        $this->order_processor = $order_processor;
        $this->completed_return_session = $completed_return_session;
        $this->return_url_secret = $return_url_secret ?? new ReturnUrlSecret();
    }
    /**
     * Handles the incoming request.
     */
    public function handle_request(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        if (!isset($_GET['token'])) {
            $this->maybe_resume_card_3ds();
            wc_add_notice(__('Payment session expired. Please try placing your order again.', 'woocommerce-paypal-payments'), 'error');
            wp_safe_redirect($this->get_checkout_url_with_error());
            exit;
        }
        $token = sanitize_text_field(wp_unslash($_GET['token']));
        // A repeat of a return that this WC session completed goes to the order page, with no processing.
        $completed_order = $this->completed_return_session->remembered_order_for($token);
        if ($completed_order) {
            wp_safe_redirect($this->gateway->get_return_url($completed_order));
            exit;
        }
        // wp_unslash() can return an array, so the value is sanitized on the next line behind an is_string() guard.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $provided_nonce = wp_unslash($_GET['ppcp_return_nonce'] ?? '');
        $provided_nonce = is_string($provided_nonce) ? sanitize_text_field($provided_nonce) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        try {
            $order = $this->order_endpoint->order($token);
        } catch (Exception $exception) {
            $this->logger->warning("Return URL endpoint failed to fetch order {$token}: " . $exception->getMessage());
            wc_add_notice(__('Could not retrieve payment information. Please try again.', 'woocommerce-paypal-payments'), 'error');
            wp_safe_redirect($this->get_checkout_url_with_error());
            exit;
        }
        $custom_id = (string) $order->purchase_units()[0]->custom_id();
        $wc_order_id = (int) $custom_id;
        $wc_order = null;
        if ($wc_order_id) {
            $found = wc_get_order($wc_order_id);
            $wc_order = $found instanceof \WC_Order ? $found : null;
        }
        // The token travels in a public URL, so it is not proof by itself.
        // Check the request before performing any operations with the order.
        if (!$this->is_authorized_return($wc_order, $token, $provided_nonce, $custom_id)) {
            $this->logger->warning("Return URL endpoint {$token}: return refused, no proof of origin.");
            wc_add_notice(__('We could not confirm this payment session. Please try again.', 'woocommerce-paypal-payments'), 'error');
            wp_safe_redirect($this->get_checkout_url_with_error());
            exit;
        }
        // Reported only to a request that has proven its origin. Ahead of the test the
        // distinct message would tell a stranger whether the WC order behind a guessed
        // token still exists.
        if ($wc_order_id && !$wc_order instanceof \WC_Order) {
            $this->logger->warning("Return URL endpoint {$token}: WC order {$wc_order_id} not found.");
            wc_add_notice(__('Order not found. Please try placing your order again.', 'woocommerce-paypal-payments'), 'error');
            wp_safe_redirect($this->get_checkout_url_with_error());
            exit;
        }
        // Handle 3DS completion if needed.
        if ($this->needs_3ds_completion($order)) {
            try {
                // Capture only when the WC order is still for the amount of the PayPal order.
                if ($wc_order instanceof \WC_Order) {
                    $this->order_processor->verify_paid_amount($wc_order, $order);
                }
                $order = $this->complete_3ds_verification($order);
            } catch (Exception $e) {
                $this->logger->warning("3DS completion failed for order {$token}: " . $e->getMessage());
                wc_add_notice($this->get_3ds_error_message($e), 'error');
                wp_safe_redirect($this->get_checkout_url_with_error());
                exit;
            }
        }
        if ($wc_order instanceof \WC_Order && $this->is_zero_total_order_with_staged_free_trial_method($wc_order)) {
            $this->logger->warning("Return URL endpoint {$token}: WC order {$wc_order->get_id()} has a zero total, and the session holds a payment method for a free trial.");
            wc_add_notice(__('We could not confirm this payment session. Please try again.', 'woocommerce-paypal-payments'), 'error');
            wp_safe_redirect($this->get_checkout_url_with_error());
            exit;
        }
        if ($order->status()->is(OrderStatus::APPROVED) || $order->status()->is(OrderStatus::COMPLETED)) {
            $this->session_handler->replace_order($order);
        } elseif ($this->session_holds_other_order($token)) {
            // Passing the origin check does not tie this request to the shopper who started the PayPal
            // order. The gateways pay with the session's PayPal order, not $token.
            $this->logger->warning("Return URL endpoint {$token}: not approved, and the session holds another PayPal order.");
            wc_add_notice(__('We could not confirm this payment session. Please try again.', 'woocommerce-paypal-payments'), 'error');
            wp_safe_redirect($this->get_checkout_url_with_error());
            exit;
        }
        if (!$wc_order instanceof \WC_Order) {
            // We cannot finish processing here without WC order, but at least go into the continuation mode.
            if ($order->status()->is(OrderStatus::APPROVED) || $order->status()->is(OrderStatus::COMPLETED)) {
                wp_safe_redirect(wc_get_checkout_url());
                exit;
            }
            $this->logger->warning("Return URL endpoint {$token}: no WC order ID.");
            wc_add_notice(__('Order information is missing. Please try placing your order again.', 'woocommerce-paypal-payments'), 'error');
            wp_safe_redirect($this->get_checkout_url_with_error());
            exit;
        }
        if ($wc_order->get_payment_method() === 'ppcp-oxxo-gateway') {
            $this->session_handler->destroy_session_data();
            wp_safe_redirect(wc_get_checkout_url());
            exit;
        }
        $payment_gateway = $this->get_payment_gateway($wc_order->get_payment_method());
        if (!$payment_gateway) {
            wc_add_notice(__('Payment gateway is unavailable. Please try again or contact support.', 'woocommerce-paypal-payments'), 'error');
            wp_safe_redirect($this->get_checkout_url_with_error());
            exit;
        }
        $success = $payment_gateway->process_payment($wc_order_id);
        if (isset($success['result']) && 'success' === $success['result']) {
            // The secret works one time only, so a replay from another session is refused.
            $this->return_url_secret->consume($token);
            $this->completed_return_session->remember($token, $wc_order_id);
            add_filter('allowed_redirect_hosts', function ($allowed_hosts): array {
                $allowed_hosts[] = 'www.paypal.com';
                $allowed_hosts[] = 'www.sandbox.paypal.com';
                return (array) $allowed_hosts;
            });
            wp_safe_redirect($success['redirect']);
            exit;
        }
        wc_add_notice(__('Payment processing failed. Please try again or contact support.', 'woocommerce-paypal-payments'), 'error');
        wp_safe_redirect($this->get_checkout_url_with_error());
        exit;
    }
    /**
     * Tells whether the request gives proof that it comes from the checkout flow
     * that made this PayPal order.
     *
     * Several proofs are accepted. The first one that holds ends the test, so a proof
     * that costs more is only used when a cheaper one does not apply.
     *
     * No proof may require the WC session cookie or a login on its own: a buyer can
     * come back in a different browser or through an application switch.
     *
     * @param \WC_Order|null $wc_order       The WC order, when the custom_id gives one.
     * @param string         $token          The PayPal order ID from the request.
     * @param string         $provided_nonce The secret from the request.
     * @param string         $custom_id      The custom_id of the first purchase unit.
     */
    private function is_authorized_return(?\WC_Order $wc_order, string $token, string $provided_nonce, string $custom_id): bool
    {
        // The secret that this shop put in the return URL.
        if ($this->return_url_secret->verify($token, $provided_nonce)) {
            return \true;
        }
        // The session still holds the same PayPal order.
        $session_order = $this->session_handler->order();
        if ($session_order instanceof Order && hash_equals($session_order->id(), $token)) {
            return \true;
        }
        // The custom_id carries the session that made the order. This is the
        // binding that PurchaseUnitFactory writes for a cart-context order.
        if (0 === strpos($custom_id, CustomIds::CUSTOMER_ID_PREFIX)) {
            $expected = substr($custom_id, strlen(CustomIds::CUSTOMER_ID_PREFIX));
            $session = WC()->session ?? null;
            $current = $session ? (string) $session->get_customer_id() : '';
            if ('' !== $expected && '' !== $current && hash_equals($expected, $current)) {
                return \true;
            }
        }
        // The user that sends the request owns the WC order. A guest order holds
        // the customer ID 0, so 0 never counts as ownership.
        if ($wc_order instanceof \WC_Order) {
            $current_user_id = get_current_user_id();
            if ($current_user_id && $current_user_id === $wc_order->get_customer_id()) {
                return \true;
            }
        }
        // The order was made before the update that started binding secrets. The
        // window is short and an update opens it at most once, so the log line below
        // makes a code path that issues no secret visible before it closes.
        if (!$this->return_url_secret->has_secret($token)) {
            $binding_since = (int) get_option(self::BINDING_SINCE_OPTION, 0);
            if ($binding_since && time() < $binding_since + self::BINDING_GRACE_PERIOD) {
                $this->logger->warning("Return URL endpoint {$token}: accepted with no bound secret inside the migration period.");
                return \true;
            }
        }
        return \false;
    }
    /**
     * The gateways complete a free-trial order with the payment method staged in the session,
     * and a return URL can be opened in another shopper's session.
     */
    private function is_zero_total_order_with_staged_free_trial_method(\WC_Order $wc_order): bool
    {
        if ((float) $wc_order->get_total('edit') > 0) {
            return \false;
        }
        $wc_session = WC()->session ?? null;
        if (!$wc_session) {
            return \false;
        }
        return is_object($wc_session->get('ppcp_guest_payment_for_free_trial')) || (bool) $wc_session->get('ppcp_card_payment_token_for_free_trial');
    }
    private function session_holds_other_order(string $token): bool
    {
        $session_order = $this->session_handler->order();
        return $session_order instanceof Order && $session_order->id() !== $token;
    }
    /**
     * Resumes a vaulted-card payment after a 3D Secure challenge.
     *
     * PayPal returns from a vaulted-card 3DS challenge without the order token, so
     * the order is identified by the WC order id that CaptureCardPayment encoded
     * in the return URL. Re-runs the gateway's payment processing, which captures
     * the now-authenticated order and completes it. Exits on a handled success;
     * returns so the caller can fall back to the error redirect otherwise.
     */
    private function maybe_resume_card_3ds(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $wc_order_id = isset($_GET['ppcp_resume_wc_order']) ? absint(wp_unslash($_GET['ppcp_resume_wc_order'])) : 0;
        // wp_unslash() can return an array, so the value is sanitized on the next line behind an is_string() guard.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $provided_nonce = wp_unslash($_GET['ppcp_resume_nonce'] ?? '');
        $provided_nonce = is_string($provided_nonce) ? sanitize_text_field($provided_nonce) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if (!$wc_order_id || !$provided_nonce) {
            return;
        }
        $wc_order = wc_get_order($wc_order_id);
        if (!$wc_order instanceof \WC_Order) {
            return;
        }
        // The order id arrives from a public, guessable query argument; require the
        // one-time nonce stored on the order to match before any payment handling,
        // so a hand-crafted return URL cannot trigger a resume.
        $stored_nonce = (string) $wc_order->get_meta(CreditCardGateway::THREE_DS_RESUME_META);
        if (!$stored_nonce || !hash_equals($stored_nonce, $provided_nonce)) {
            return;
        }
        // Only the card gateway issues this nonce. Another gateway, after the shopper changed the
        // payment method, would pay with the PayPal order in the session of whoever opens the URL.
        if ($wc_order->get_payment_method() !== CreditCardGateway::ID) {
            return;
        }
        $gateway = $this->get_payment_gateway($wc_order->get_payment_method());
        if (!$gateway) {
            return;
        }
        try {
            $result = $gateway->process_payment($wc_order_id);
        } catch (Exception $exception) {
            $this->logger->warning("Card 3DS resume failed for WC order {$wc_order_id}: " . $exception->getMessage());
            return;
        }
        if (isset($result['result']) && 'success' === $result['result']) {
            wp_safe_redirect($result['redirect']);
            exit;
        }
    }
    /**
     * Get checkout URL with additional error parameters.
     *
     * Applies the 'ppcp_return_url_error_args' filter to allow external modules to add error parameters.
     *
     * @return string Checkout URL with error query arguments, if any.
     */
    private function get_checkout_url_with_error(): string
    {
        $url = wc_get_checkout_url();
        $args = apply_filters('ppcp_return_url_error_args', array(), $this);
        if (!empty($args)) {
            $url = add_query_arg($args, $url);
        }
        return $url;
    }
    /**
     * Check if order needs 3DS completion.
     *
     * @param Order $order The PayPal order.
     * @return bool
     */
    private function needs_3ds_completion(Order $order): bool
    {
        // If order is still CREATED after 3DS redirect, it needs to be captured.
        return $order->status()->is(OrderStatus::CREATED);
    }
    /**
     * Complete 3DS verification by capturing the order.
     *
     * @param mixed $order The PayPal order.
     * @return mixed The processed order.
     * @throws Exception When 3DS completion fails.
     * @throws RuntimeException When API errors occur that don't match decline patterns.
     */
    private function complete_3ds_verification($order)
    {
        try {
            $captured_order = $this->order_endpoint->capture($order);
            // Check if capture actually succeeded vs. payment declined.
            if ($captured_order->status()->is(OrderStatus::COMPLETED)) {
                return $captured_order;
            } else {
                // Capture API succeeded but payment was declined.
                throw new Exception(__('Payment was declined by the payment provider. Please try a different payment method.', 'woocommerce-paypal-payments'));
            }
        } catch (DomainException $e) {
            throw new Exception(__('3D Secure authentication was unavailable or failed. Please try a different payment method or contact your bank.', 'woocommerce-paypal-payments'));
        } catch (RuntimeException $e) {
            if (strpos($e->getMessage(), 'declined') !== \false || strpos($e->getMessage(), 'PAYMENT_DENIED') !== \false || strpos($e->getMessage(), 'INSTRUMENT_DECLINED') !== \false || strpos($e->getMessage(), 'Payment provider declined') !== \false) {
                throw new Exception(__('Your payment was declined after 3D Secure verification. Please try a different payment method or contact your bank.', 'woocommerce-paypal-payments'));
            }
            throw $e;
        }
    }
    /**
     * Get user-friendly error message for 3DS failures.
     *
     * @param Exception $exception The exception.
     * @return string
     */
    private function get_3ds_error_message(Exception $exception): string
    {
        $error_message = $exception->getMessage();
        if (strpos($error_message, '3D Secure') !== \false) {
            return $error_message;
        }
        if (strpos($error_message, 'declined') !== \false) {
            return __('Your payment was declined after 3D Secure verification. Please try a different payment method or contact your bank.', 'woocommerce-paypal-payments');
        }
        return __('There was an error processing your payment. Please try again or contact support.', 'woocommerce-paypal-payments');
    }
    /**
     * Gets the appropriate payment gateway for the given payment method.
     *
     * @param string $payment_method The payment method ID.
     * @return \WC_Payment_Gateway|null
     */
    private function get_payment_gateway(string $payment_method)
    {
        // For regular PayPal payments, use the injected gateway.
        if ($payment_method === $this->gateway->id) {
            return $this->gateway;
        }
        // The shopper controls the payment method of a pending order; only
        // this plugin's gateways may finish it.
        if (strpos($payment_method, 'ppcp-') !== 0) {
            return null;
        }
        // For other payment methods (like AXO), get from WooCommerce.
        $available_gateways = WC()->payment_gateways->get_available_payment_gateways();
        if (isset($available_gateways[$payment_method])) {
            return $available_gateways[$payment_method];
        }
        // Returning with an approved order puts the checkout in continuation mode,
        // where DisableGateways offers PayPal alone - so the gateway that sent the
        // buyer to PayPal is missing from the list above on the way back.
        $registered_gateways = WC()->payment_gateways->payment_gateways();
        $gateway = $registered_gateways[$payment_method] ?? null;
        return $gateway && 'yes' === $gateway->enabled ? $gateway : null;
    }
}
