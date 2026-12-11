<?php

/**
 * Handles subscription renewals.
 *
 * @package WooCommerce\PayPalCommerce\WcSubscriptions
 */
declare (strict_types=1);
namespace WooCommerce\PayPalCommerce\WcSubscriptions;

use WooCommerce\PayPalCommerce\Vendor\Psr\Log\LoggerInterface;
use WC_Order;
use WC_Payment_Tokens;
use WC_Subscription;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\OrderEndpoint;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\PaymentTokensEndpoint;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Order;
use WooCommerce\PayPalCommerce\ApiClient\Entity\PaymentSource;
use WooCommerce\PayPalCommerce\ApiClient\Exception\PayPalApiException;
use WooCommerce\PayPalCommerce\ApiClient\Exception\RuntimeException;
use WooCommerce\PayPalCommerce\ApiClient\Factory\ExperienceContextBuilder;
use WooCommerce\PayPalCommerce\ApiClient\Factory\PayerFactory;
use WooCommerce\PayPalCommerce\ApiClient\Factory\PurchaseUnitFactory;
use WooCommerce\PayPalCommerce\ApiClient\Factory\ShippingPreferenceFactory;
use WooCommerce\PayPalCommerce\WcGateway\Helper\Environment;
use WooCommerce\PayPalCommerce\WcPaymentTokens\WooCommercePaymentTokens;
use WooCommerce\PayPalCommerce\WcGateway\Exception\NotFoundException;
use WooCommerce\PayPalCommerce\WcGateway\FundingSource\FundingSourceRenderer;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\CreditCardGateway;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\PayPalGateway;
use WooCommerce\PayPalCommerce\WcGateway\Processor\AuthorizedPaymentsProcessor;
use WooCommerce\PayPalCommerce\WcGateway\Processor\OrderMetaTrait;
use WooCommerce\PayPalCommerce\WcGateway\Processor\PaymentsStatusHandlingTrait;
use WooCommerce\PayPalCommerce\WcGateway\Processor\TransactionIdHandlingTrait;
use WooCommerce\PayPalCommerce\Settings\Data\SettingsProvider;
use WooCommerce\PayPalCommerce\WcSubscriptions\Helper\RealTimeAccountUpdaterHelper;
use WooCommerce\PayPalCommerce\WcSubscriptions\Helper\SubscriptionHelper;
/**
 * Class RenewalHandler
 */
class RenewalHandler
{
    use OrderMetaTrait;
    use TransactionIdHandlingTrait;
    use PaymentsStatusHandlingTrait;
    /**
     * The logger.
     *
     * @var LoggerInterface
     */
    private $logger;
    /**
     * The order endpoint.
     *
     * @var OrderEndpoint
     */
    private $order_endpoint;
    /**
     * The purchase unit factory.
     *
     * @var PurchaseUnitFactory
     */
    private $purchase_unit_factory;
    /**
     * The shipping_preference factory.
     *
     * @var ShippingPreferenceFactory
     */
    private $shipping_preference_factory;
    /**
     * The payer factory.
     *
     * @var PayerFactory
     */
    private $payer_factory;
    /**
     * The environment.
     *
     * @var Environment
     */
    protected $environment;
    /**
     * The settings provider
     *
     * @var SettingsProvider
     */
    protected $settings_provider;
    /**
     * The processor for authorized payments.
     *
     * @var AuthorizedPaymentsProcessor
     */
    protected $authorized_payments_processor;
    /**
     * The funding source renderer.
     *
     * @var FundingSourceRenderer
     */
    protected $funding_source_renderer;
    /**
     * Real Time Account Updater helper.
     *
     * @var RealTimeAccountUpdaterHelper
     */
    private $real_time_account_updater_helper;
    /**
     * Subscription helper.
     *
     * @var SubscriptionHelper
     */
    private $subscription_helper;
    /**
     * WooCommerce payments tokens factory.
     *
     * @var WooCommercePaymentTokens
     */
    private $wc_payment_tokens;
    /**
     * The ExperienceContextBuilder.
     */
    private ExperienceContextBuilder $experience_context_builder;
    /**
     * @param LoggerInterface              $logger The logger.
     * @param OrderEndpoint                $order_endpoint The order endpoint.
     * @param PurchaseUnitFactory          $purchase_unit_factory The purchase unit factory.
     * @param ShippingPreferenceFactory    $shipping_preference_factory The shipping_preference factory.
     * @param PayerFactory                 $payer_factory The payer factory.
     * @param Environment                  $environment The environment.
     * @param SettingsProvider             $settings_provider The Settings Provider.
     * @param AuthorizedPaymentsProcessor  $authorized_payments_processor The Authorized Payments Processor.
     * @param FundingSourceRenderer        $funding_source_renderer The funding source renderer.
     * @param RealTimeAccountUpdaterHelper $real_time_account_updater_helper Real Time Account Updater helper.
     * @param SubscriptionHelper           $subscription_helper Subscription helper.
     * @param WooCommercePaymentTokens     $wc_payment_tokens WooCommerce payments tokens factory.
     * @param ExperienceContextBuilder     $experience_context_builder The ExperienceContextBuilder.
     */
    public function __construct(LoggerInterface $logger, OrderEndpoint $order_endpoint, PurchaseUnitFactory $purchase_unit_factory, ShippingPreferenceFactory $shipping_preference_factory, PayerFactory $payer_factory, Environment $environment, SettingsProvider $settings_provider, AuthorizedPaymentsProcessor $authorized_payments_processor, FundingSourceRenderer $funding_source_renderer, RealTimeAccountUpdaterHelper $real_time_account_updater_helper, SubscriptionHelper $subscription_helper, WooCommercePaymentTokens $wc_payment_tokens, ExperienceContextBuilder $experience_context_builder)
    {
        $this->logger = $logger;
        $this->order_endpoint = $order_endpoint;
        $this->purchase_unit_factory = $purchase_unit_factory;
        $this->shipping_preference_factory = $shipping_preference_factory;
        $this->payer_factory = $payer_factory;
        $this->environment = $environment;
        $this->settings_provider = $settings_provider;
        $this->authorized_payments_processor = $authorized_payments_processor;
        $this->funding_source_renderer = $funding_source_renderer;
        $this->real_time_account_updater_helper = $real_time_account_updater_helper;
        $this->subscription_helper = $subscription_helper;
        $this->wc_payment_tokens = $wc_payment_tokens;
        $this->experience_context_builder = $experience_context_builder;
    }
    /**
     * Renew an order.
     *
     * @param \WC_Order $wc_order The WooCommerce order.
     */
    public function renew(\WC_Order $wc_order): void
    {
        try {
            $subscriptions = wcs_get_subscriptions_for_renewal_order($wc_order);
            $subscription = end($subscriptions);
            if ($subscription instanceof WC_Subscription) {
                $subscription_id = $subscription->get_meta('ppcp_subscription') ?? '';
                if ($subscription_id) {
                    return;
                }
            }
            $this->process_order($wc_order, $subscription instanceof WC_Subscription ? $subscription : null);
        } catch (\Exception $exception) {
            $error = $exception->getMessage();
            if ($exception instanceof PayPalApiException) {
                $error = $exception->get_details($error);
            }
            $wc_order->update_status('failed', $error);
            $error_message = sprintf('An error occurred while trying to renew the subscription for order %1$d: %2$s', $wc_order->get_id(), $error);
            $this->logger->error($error_message);
            return;
        }
    }
    /**
     * @throws RuntimeException When no saved payment method is available to process the renewal.
     */
    private function process_order(\WC_Order $wc_order, ?WC_Subscription $subscription): void
    {
        $user_id = (int) $wc_order->get_customer_id();
        $customer = new \WC_Customer($user_id);
        $purchase_unit = $this->purchase_unit_factory->from_wc_order($wc_order);
        $payer = $this->payer_factory->from_customer($customer);
        $shipping_preference = $this->shipping_preference_factory->from_state($purchase_unit, 'renewal');
        // Vault v3.
        $payment_source = null;
        $payment_method = $wc_order->get_payment_method();
        if ($payment_method === PayPalGateway::ID) {
            $customer_tokens = $this->wc_payment_tokens->customer_tokens($user_id);
            $wc_tokens = WC_Payment_Tokens::get_customer_tokens($user_id, PayPalGateway::ID);
            if ($customer_tokens && empty($wc_tokens)) {
                $this->wc_payment_tokens->create_wc_tokens($customer_tokens, $user_id);
            }
            $source_names_by_vault_id = array();
            foreach ($customer_tokens as $customer_token) {
                $source_names_by_vault_id[$customer_token['id']] = $customer_token['payment_source']->name();
            }
            $linked_token_id = $subscription ? $this->linked_token_id($subscription) : 0;
            if ($linked_token_id) {
                $payment_source = $this->linked_payment_source($linked_token_id, $source_names_by_vault_id);
            } else {
                $wc_tokens = WC_Payment_Tokens::get_customer_tokens($user_id, PayPalGateway::ID);
                foreach ($wc_tokens as $token) {
                    $vault_id = $token->get_token();
                    if (!isset($source_names_by_vault_id[$vault_id])) {
                        $token->delete();
                        continue;
                    }
                    $payment_source = $this->chargeable_payment_source($token, $source_names_by_vault_id[$vault_id]);
                    if ($payment_source) {
                        break;
                    }
                }
            }
        }
        if ($payment_method === CreditCardGateway::ID) {
            $customer_tokens = $this->wc_payment_tokens->customer_tokens($user_id);
            $wc_tokens = WC_Payment_Tokens::get_customer_tokens($user_id, CreditCardGateway::ID);
            if ($customer_tokens && empty($wc_tokens)) {
                $this->wc_payment_tokens->create_wc_tokens($customer_tokens, $user_id);
            }
            $customer_token_ids = array();
            foreach ($customer_tokens as $customer_token) {
                $customer_token_ids[] = $customer_token['id'];
            }
            $wc_tokens = WC_Payment_Tokens::get_customer_tokens($user_id, CreditCardGateway::ID);
            foreach ($wc_tokens as $token) {
                if (!in_array($token->get_token(), $customer_token_ids, \true)) {
                    $token->delete();
                }
            }
            $wc_tokens = WC_Payment_Tokens::get_customer_tokens($user_id, CreditCardGateway::ID);
            $last_token = end($wc_tokens);
            if ($last_token) {
                $payment_source = $this->card_payment_source($last_token->get_token(), $wc_order);
                $wc_order->add_payment_token($last_token);
            }
        }
        if ($payment_source) {
            $order = $this->order_endpoint->create(array($purchase_unit), $shipping_preference, $payer, '', array(), $payment_source);
            $this->handle_paypal_order($wc_order, $order);
            if ($payment_method === CreditCardGateway::ID) {
                $card_payment_source = $order->payment_source();
                if ($card_payment_source) {
                    $wc_tokens = WC_Payment_Tokens::get_customer_tokens($user_id, CreditCardGateway::ID);
                    $last_token = end($wc_tokens);
                    $expiry = $card_payment_source->properties()->expiry ?? '';
                    $last_digits = $card_payment_source->properties()->last_digits ?? '';
                    if ($last_token && $expiry && $last_digits) {
                        $this->real_time_account_updater_helper->update_wc_card_token($expiry, $last_digits, $last_token);
                    }
                }
            }
            $this->logger->info(sprintf('Renewal for order %d is completed.', $wc_order->get_id()));
            return;
        }
        // PPEC compat: allow filters to provide a token for legacy billing agreement renewals.
        $token = $this->get_token_for_customer($customer, $wc_order);
        if ($token) {
            if ($payment_method === CreditCardGateway::ID) {
                $card_payment_source = $this->card_payment_source($token->id(), $wc_order);
                $order = $this->order_endpoint->create(array($purchase_unit), $shipping_preference, $payer, '', array(), $card_payment_source);
                $this->handle_paypal_order($wc_order, $order);
                $this->logger->info(sprintf('Renewal for order %d is completed.', $wc_order->get_id()));
                return;
            }
            if ($payment_method === PayPalGateway::ID || $payment_method === 'ppec_paypal') {
                $order = $this->order_endpoint->create(array($purchase_unit), $shipping_preference, $payer, '', array(), $token->to_payment_source());
                $this->handle_paypal_order($wc_order, $order);
                $this->logger->info(sprintf('Renewal for order %d is completed.', $wc_order->get_id()));
                return;
            }
        }
        // Reaching this point means no saved payment method (vaulted token or legacy
        // billing agreement) could be used. This commonly happens when the PayPal
        // access token lacks the vault scope and the token lookup returned nothing.
        // Throw so renew() marks the order failed with an actionable message instead
        // of silently completing without taking a payment.
        throw new RuntimeException('No saved payment method is available to process this renewal. The PayPal account may need to be reconnected with vaulting enabled.');
    }
    private function linked_token_id(WC_Subscription $subscription): int
    {
        $token_id = $this->last_paypal_or_deleted_token_id($subscription->get_payment_tokens());
        if ($token_id) {
            return $token_id;
        }
        $parent_order = $subscription->get_parent();
        if (!$parent_order instanceof WC_Order) {
            return 0;
        }
        return $this->last_paypal_or_deleted_token_id($parent_order->get_payment_tokens());
    }
    /**
     * @param int[] $token_ids
     */
    private function last_paypal_or_deleted_token_id(array $token_ids): int
    {
        foreach (array_reverse($token_ids) as $token_id) {
            $token = WC_Payment_Tokens::get($token_id);
            // A deleted token still counts as linked, so the renewal fails instead of charging another payment method.
            if (!$token || $token->get_gateway_id() === PayPalGateway::ID) {
                return (int) $token_id;
            }
        }
        return 0;
    }
    /**
     * @param int                   $token_id                 WC payment token ID.
     * @param array<string, string> $source_names_by_vault_id PayPal payment source name by vault ID.
     *
     * @throws RuntimeException When the linked token cannot be charged.
     */
    private function linked_payment_source(int $token_id, array $source_names_by_vault_id): PaymentSource
    {
        $token = WC_Payment_Tokens::get($token_id);
        $vault_id = $token ? $token->get_token() : '';
        if (!$token || !isset($source_names_by_vault_id[$vault_id])) {
            throw new RuntimeException(sprintf('The saved payment method (token %d) of this subscription was not found in WooCommerce or at PayPal. The renewal was not charged.', $token_id));
        }
        $payment_source = $this->chargeable_payment_source($token, $source_names_by_vault_id[$vault_id]);
        if (!$payment_source) {
            throw new RuntimeException(sprintf('The saved payment method (token %d) of this subscription cannot be used for renewals. The customer must update the payment method.', $token_id));
        }
        return $payment_source;
    }
    private function chargeable_payment_source(\WC_Payment_Token $token, string $source_name): ?PaymentSource
    {
        if (!in_array($source_name, array('paypal', 'venmo', 'apple_pay'), \true)) {
            $this->logger->warning(sprintf('Saved payment method (token %1$d) skipped for renewal: PayPal lists it as "%2$s", which the PayPal gateway cannot charge.', $token->get_id(), $source_name));
            return null;
        }
        $properties = array('vault_id' => $token->get_token());
        if ('apple_pay' === $source_name) {
            $properties['stored_credential'] = array('payment_initiator' => 'MERCHANT', 'payment_type' => 'RECURRING', 'usage' => 'SUBSEQUENT');
        }
        return new PaymentSource($source_name, (object) $properties);
    }
    /**
     * Returns a payment token for a customer via filter (used by PPEC compat).
     *
     * @param \WC_Customer $customer The customer.
     * @param \WC_Order    $wc_order The current WooCommerce order we want to process.
     *
     * @return \WooCommerce\PayPalCommerce\ApiClient\Entity\PaymentToken|false
     */
    private function get_token_for_customer(\WC_Customer $customer, \WC_Order $wc_order)
    {
        /**
         * Returns a payment token for a customer, or null.
         */
        $token = apply_filters('woocommerce_paypal_payments_subscriptions_get_token_for_customer', null, $customer, $wc_order);
        if (null !== $token) {
            return $token;
        }
        return \false;
    }
    /**
     * Returns if an order should be captured immediately.
     *
     * @param Order $order The PayPal order.
     *
     * @return bool
     */
    protected function capture_authorized_downloads(Order $order): bool
    {
        if (!$this->settings_provider->capture_virtual_orders()) {
            return \false;
        }
        if ($order->intent() === 'CAPTURE') {
            return \false;
        }
        /**
         * We fetch the order again as the authorize endpoint (from which the Order derives)
         * drops the item's category, making it impossible to check, if purchase units contain
         * physical goods.
         */
        $order = $this->order_endpoint->order($order->id());
        foreach ($order->purchase_units() as $unit) {
            if ($unit->contains_physical_goods()) {
                return \false;
            }
        }
        return \true;
    }
    /**
     * Handles PayPal order creation and updates WC order accordingly.
     *
     * @param \WC_Order $wc_order WC order.
     * @param Order     $order PayPal order.
     * @return void
     * @throws NotFoundException When something goes wrong while handling the order.
     */
    private function handle_paypal_order(\WC_Order $wc_order, Order $order): void
    {
        $this->add_paypal_meta($wc_order, $order, $this->environment);
        if ($order->intent() === 'AUTHORIZE') {
            // No authorize call needed - vault tokens auto-authorize during order creation.
            $wc_order->update_meta_data(AuthorizedPaymentsProcessor::CAPTURED_META_KEY, 'false');
        }
        $transaction_id = $this->get_paypal_order_transaction_id($order);
        if ($transaction_id) {
            $this->update_transaction_id($transaction_id, $wc_order);
            $payment_source = $order->payment_source();
            if ($payment_source instanceof PaymentSource) {
                $this->update_payment_source($payment_source, $wc_order);
            }
        }
        $this->handle_new_order_status($order, $wc_order);
        if ($this->capture_authorized_downloads($order)) {
            $this->authorized_payments_processor->capture_authorized_payment($wc_order);
        }
    }
    /**
     * Returns a Card payment source.
     *
     * @param string   $token Vault token id.
     * @param WC_Order $wc_order WC order.
     * @return PaymentSource
     * @throws NotFoundException If setting is not found.
     */
    private function card_payment_source(string $token, WC_Order $wc_order): PaymentSource
    {
        $properties = array('vault_id' => $token, 'stored_credential' => array('payment_initiator' => 'MERCHANT', 'payment_type' => 'RECURRING', 'usage' => 'SUBSEQUENT'), 'experience_context' => $this->experience_context_builder->with_endpoint_return_urls()->build()->to_array());
        $subscriptions = wcs_get_subscriptions_for_renewal_order($wc_order);
        $subscription = end($subscriptions);
        if ($subscription) {
            $transaction = $this->subscription_helper->previous_transaction($subscription, $token);
            if ($transaction) {
                $properties['stored_credential']['previous_transaction_reference'] = $transaction;
            }
        }
        return new PaymentSource('card', (object) $properties);
    }
    /**
     * Updates the payment source name to the one really used for the payment.
     *
     * @param PaymentSource $payment_source The Payment Source.
     * @param \WC_Order     $wc_order WC order.
     * @return void
     */
    private function update_payment_source(PaymentSource $payment_source, \WC_Order $wc_order): void
    {
        if (!$payment_source->name()) {
            return;
        }
        try {
            $wc_order->set_payment_method_title($this->funding_source_renderer->render_name($payment_source->name()));
            $wc_order->save();
        } catch (\Exception $e) {
            $this->logger->error(sprintf('Failed to update payment source to "%1$s" on order %2$d', $payment_source->name(), $wc_order->get_id()));
        }
    }
}
