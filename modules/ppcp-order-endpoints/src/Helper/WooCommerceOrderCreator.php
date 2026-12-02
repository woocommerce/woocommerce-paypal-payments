<?php

/**
 * Can create WC orders.
 *
 * @package WooCommerce\PayPalCommerce\OrderEndpoints\Helper
 */
declare (strict_types=1);
namespace WooCommerce\PayPalCommerce\OrderEndpoints\Helper;

use Exception;
use RuntimeException;
use Throwable;
use WC_Cart;
use WC_Customer;
use WC_Data_Exception;
use WC_Order;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;
use WC_Product;
use WC_Subscription;
use WC_Subscriptions_Product;
use WC_Tax;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Order;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Payer;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Phone;
use WooCommerce\PayPalCommerce\ApiClient\Entity\PhoneWithType;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Shipping;
use WooCommerce\PayPalCommerce\ApiClient\Factory\PayerFactory;
use WooCommerce\PayPalCommerce\ApiClient\Factory\ShippingFactory;
use WooCommerce\PayPalCommerce\Button\Session\CartData;
use WooCommerce\PayPalCommerce\Button\Session\CartDataFactory;
use WooCommerce\PayPalCommerce\Session\SessionHandler;
use WooCommerce\PayPalCommerce\WcGateway\FundingSource\FundingSourceRenderer;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\PayPalGateway;
use WooCommerce\PayPalCommerce\WcSubscriptions\Helper\SubscriptionHelper;
use WP_Error;
/**
 * Class WooCommerceOrderCreator
 */
class WooCommerceOrderCreator
{
    /**
     * The funding source renderer.
     *
     * @var FundingSourceRenderer
     */
    protected $funding_source_renderer;
    /**
     * The Session handler.
     *
     * @var SessionHandler
     */
    protected $session_handler;
    /**
     * The subscription helper
     *
     * @var SubscriptionHelper
     */
    protected $subscription_helper;
    protected CartDataFactory $cart_data_factory;
    protected ShippingFactory $shipping_factory;
    protected PayerFactory $payer_factory;
    protected \WooCommerce\PayPalCommerce\OrderEndpoints\Helper\ShippingNameSplitter $shipping_name_splitter;
    public function __construct(FundingSourceRenderer $funding_source_renderer, SessionHandler $session_handler, SubscriptionHelper $subscription_helper, CartDataFactory $cart_data_factory, ShippingFactory $shipping_factory, PayerFactory $payer_factory, \WooCommerce\PayPalCommerce\OrderEndpoints\Helper\ShippingNameSplitter $shipping_name_splitter)
    {
        $this->funding_source_renderer = $funding_source_renderer;
        $this->session_handler = $session_handler;
        $this->subscription_helper = $subscription_helper;
        $this->cart_data_factory = $cart_data_factory;
        $this->shipping_factory = $shipping_factory;
        $this->payer_factory = $payer_factory;
        $this->shipping_name_splitter = $shipping_name_splitter;
    }
    /**
     * Creates WC order based on given PayPal order.
     *
     * @param Order            $order The PayPal order.
     * @param WC_Cart|CartData $cart The WC cart (converted into CartData).
     * @param array|null       $paypal_data The PayPal Response Data.
     *
     * @throws RuntimeException If problem creating.
     * @throws Throwable On PHP errors, after deleting the partial order.
     */
    public function create_from_paypal_order(Order $order, $cart, ?array $paypal_data = null): WC_Order
    {
        $cart_data = $cart;
        if ($cart_data instanceof WC_Cart) {
            $cart_data = $this->cart_data_factory->from_current_cart($cart_data);
        }
        $wc_order = wc_create_order();
        if (!$wc_order instanceof WC_Order) {
            throw new RuntimeException('Problem creating WC order.');
        }
        try {
            $payer = $this->get_payer($order, $paypal_data);
            $shipping = $this->get_shipping($order, $paypal_data);
            $this->configure_payment_source($wc_order);
            $this->configure_customer($wc_order, $cart_data);
            $this->configure_line_items($wc_order, $cart_data, $payer, $shipping);
            $this->configure_fees($wc_order, $cart_data);
            $this->configure_addresses($wc_order, $payer, $shipping, $cart_data->needs_shipping());
            $this->configure_coupons($wc_order, $cart_data->coupons());
            // Mirror WC_Checkout::create_order() so the order carries the cart hash. Downstream
            // gates (e.g. the PayPal subscription replay guard) compare this against the hash
            // captured at approval time; an unset hash makes a legitimate express purchase fail.
            $wc_order->set_cart_hash($cart_data->cart_hash());
            $wc_order->calculate_totals();
            $wc_order->save();
        } catch (Exception $exception) {
            $wc_order->delete(\true);
            throw new RuntimeException('Failed to create WooCommerce order: ' . $exception->getMessage());
        } catch (Throwable $error) {
            // Keep PHP errors fatal so their internal message never reaches the buyer.
            $wc_order->delete(\true);
            throw $error;
        }
        do_action('woocommerce_paypal_payments_woocommerce_order_created_from_cart', $wc_order, $cart_data);
        return $wc_order;
    }
    /**
     * Configures the line items.
     *
     * @psalm-suppress InvalidScalarArgument
     */
    protected function configure_line_items(WC_Order $wc_order, CartData $cart_data, ?Payer $payer, ?Shipping $shipping): void
    {
        foreach ($cart_data->items() as $cart_item_key => $cart_item) {
            $product_id = $cart_item['product_id'] ?? 0;
            $variation_id = $cart_item['variation_id'] ?? 0;
            $quantity = $cart_item['quantity'] ?? 0;
            $variation_attributes = $cart_item['variation'];
            $product = wc_get_product($variation_id ?: $product_id);
            if (!$product) {
                continue;
            }
            // Session cart items have no product object, but the core hooks below expect it.
            $cart_item['data'] = $product;
            /**
             * Filters the order line item object, mirroring WooCommerce Core so plugins
             * can swap the item class before it is populated.
             *
             * @param WC_Order_Item_Product $item          The order line item.
             * @param string                $cart_item_key The cart item hash key.
             * @param array                 $cart_item     The cart item data.
             * @param WC_Order              $wc_order      The order being built.
             */
            $item = apply_filters('woocommerce_checkout_create_order_line_item_object', new WC_Order_Item_Product(), $cart_item_key, $cart_item, $wc_order);
            $item->set_product_id($product_id);
            $item->set_quantity($quantity);
            // set_order() only exists since WC 10.9.
            if (is_object($item) && method_exists($item, 'set_order')) {
                $item->set_order($wc_order);
            } else {
                $item->set_order_id($wc_order->get_id());
            }
            if (isset($cart_item['bundled_by'])) {
                $item->add_meta_data('_bundled_by', $cart_item['bundled_by'], \true);
            }
            if (isset($cart_item['bundled_item_id'])) {
                $item->add_meta_data('_bundled_item_id', $cart_item['bundled_item_id'], \true);
            }
            if (isset($cart_item['key'])) {
                $item->add_meta_data('_bundle_cart_key', $cart_item['key'], \true);
            }
            if ($variation_id) {
                $item->set_variation_id($variation_id);
                $item->set_variation($variation_attributes);
            }
            $subtotal = apply_filters('woocommerce_paypal_payments_shipping_callback_cart_line_item_total', $cart_item['line_subtotal'], $cart_item);
            $item->set_name($product->get_name());
            $item->set_subtotal($subtotal);
            $item->set_total($cart_item['line_total']);
            $this->configure_taxes($product, $item, $item->get_total());
            $product_id = $product->get_id();
            if ($this->is_subscription($product_id)) {
                $subscription = $this->create_subscription($wc_order, $product_id);
                $sign_up_fee = WC_Subscriptions_Product::get_sign_up_fee($product);
                $subscription_total = (float) $subtotal + (float) $sign_up_fee;
                $item->set_subtotal((string) $subscription_total);
                $item->set_total((string) $subscription_total);
                $subscription->add_product($product);
                $this->configure_addresses($subscription, $payer, $shipping, $cart_data->needs_shipping());
                $this->configure_payment_source($subscription);
                $this->configure_coupons($subscription, $cart_data->coupons());
                $dates = array('trial_end' => WC_Subscriptions_Product::get_trial_expiration_date($product_id), 'next_payment' => WC_Subscriptions_Product::get_first_renewal_payment_date($product_id), 'end' => WC_Subscriptions_Product::get_expiration_date($product_id));
                $subscription->update_dates($dates);
                $subscription->calculate_totals();
                $subscription->payment_complete_for_order($wc_order);
            }
            /**
             * Fires the standard WooCommerce line item action so third-party plugins
             * (e.g. Subscriptions, Gift Cards, Product Add-ons) can augment the order
             * item with data they stored on the cart item.
             *
             * @param WC_Order_Item_Product $item          The order line item.
             * @param string                $cart_item_key The cart item hash key.
             * @param array                 $cart_item     The cart item data.
             * @param WC_Order              $wc_order      The order being built.
             */
            do_action('woocommerce_checkout_create_order_line_item', $item, $cart_item_key, $cart_item, $wc_order);
            $wc_order->add_item($item);
        }
    }
    /**
     * Copies the cart fees onto the order, mirroring WC_Checkout::create_order_fee_lines().
     *
     * Without this the order is built from line items, shipping and coupons alone, so a
     * cart fee is dropped and the order total no longer matches the amount the buyer
     * approved: it is charged short by a surcharge, or over by a negative fee.
     */
    protected function configure_fees(WC_Order $wc_order, CartData $cart_data): void
    {
        foreach ($cart_data->fees() as $fee_key => $fee) {
            $taxable = (bool) ($fee['taxable'] ?? \false);
            $item = new WC_Order_Item_Fee();
            $item->set_name((string) ($fee['name'] ?? ''));
            $item->set_amount((string) ($fee['amount'] ?? 0));
            $item->set_total((string) ($fee['total'] ?? 0));
            /**
             * The totals are recalculated once the order is assembled, so a fee the cart
             * left untaxed has to say so here; the item defaults to taxable otherwise.
             */
            $item->set_tax_status($taxable ? 'taxable' : 'none');
            $item->set_tax_class($taxable ? (string) ($fee['tax_class'] ?? '') : '');
            /**
             * Fires the standard WooCommerce fee item action so third-party plugins can
             * augment the item. The fee is passed as an object, as WooCommerce passes it.
             *
             * @param WC_Order_Item_Fee $item     The order fee item.
             * @param string|int        $fee_key  The fee key.
             * @param object            $fee      The cart fee.
             * @param WC_Order          $wc_order The order being built.
             */
            do_action('woocommerce_checkout_create_order_fee_item', $item, $fee_key, (object) $fee, $wc_order);
            $wc_order->add_item($item);
        }
    }
    /**
     * @return array{first_name: string, last_name: string}
     */
    private function split_shipping_name(string $full_name, ?Payer $payer): array
    {
        list($first_name, $last_name) = $this->shipping_name_splitter->split_for_payer($full_name, $payer ? $payer->name() : null);
        $default_name_parts = array('first_name' => $first_name, 'last_name' => $last_name);
        /**
         * Filters the first and last name split from the shipping name PayPal returned, for server-created orders only.
         *
         * @param array{first_name: string, last_name: string} $name_parts The split name; callbacks may change either key.
         * @param string                                       $full_name  The shipping name as PayPal returned it.
         */
        $filtered_name_parts = apply_filters('woocommerce_paypal_payments_shipping_name', $default_name_parts, $full_name);
        if (!is_array($filtered_name_parts) || !is_string($filtered_name_parts['first_name'] ?? null) || !is_string($filtered_name_parts['last_name'] ?? null)) {
            return $default_name_parts;
        }
        return array('first_name' => $filtered_name_parts['first_name'], 'last_name' => $filtered_name_parts['last_name']);
    }
    /**
     * Configures the shipping & billing addresses for WC order from given payer.
     *
     * @throws WC_Data_Exception|RuntimeException When failing to configure shipping.
     * @psalm-suppress RedundantConditionGivenDocblockType
     */
    protected function configure_addresses(WC_Order $wc_order, ?Payer $payer, ?Shipping $shipping, bool $needs_shipping): void
    {
        $shipping_address = null;
        $billing_address = null;
        $shipping_options = null;
        $shipping_name_parts = null;
        $wc_customer = WC()->customer;
        if (!$shipping && $needs_shipping) {
            if ($wc_customer instanceof WC_Customer) {
                $shipping = $this->shipping_factory->from_wc_customer($wc_customer, \true);
                // WC_Customer already stores first and last name; re-splitting the joined shipping name could move words between them.
                $shipping_name_parts = array('first_name' => $wc_customer->get_shipping_first_name(), 'last_name' => $wc_customer->get_shipping_last_name());
            }
        }
        if ($payer) {
            $address = $payer->address();
            $payer_name = $payer->name();
            $payer_phone = $payer->phone();
            $wc_email = null;
            if ($wc_customer instanceof WC_Customer) {
                $wc_email = $wc_customer->get_email();
            }
            $email = $wc_email ?: $payer->email_address();
            $billing_address = array('email' => $email ?: '', 'first_name' => $payer_name ? $payer_name->given_name() : '', 'last_name' => $payer_name ? $payer_name->surname() : '', 'address_1' => $address ? $address->address_line_1() : '', 'address_2' => $address ? $address->address_line_2() : '', 'city' => $address ? $address->admin_area_2() : '', 'state' => $address ? $address->admin_area_1() : '', 'postcode' => $address ? $address->postal_code() : '', 'country' => $address ? $address->country_code() : '', 'phone' => $payer_phone ? $payer_phone->phone()->national_number() : '');
        }
        // Fall back to the logged-in customer's saved billing address when PayPal returned no
        // payer address (common with shipping disabled / NO_SHIPPING, where the payer carries
        // only an email). Without this the order and any subscription are left with an empty
        // billing address even though the customer has one saved. Only fires when the payer
        // billing address block is empty, so a valid PayPal address is never overwritten.
        $has_billing_address = $billing_address && (!empty($billing_address['address_1']) || !empty($billing_address['country']));
        if (!$has_billing_address && $wc_customer instanceof WC_Customer && $wc_customer->get_billing_address_1()) {
            $billing_address = array('email' => $billing_address['email'] ?? '' ?: ($wc_customer->get_billing_email() ?: ''), 'first_name' => $wc_customer->get_billing_first_name(), 'last_name' => $wc_customer->get_billing_last_name(), 'address_1' => $wc_customer->get_billing_address_1(), 'address_2' => $wc_customer->get_billing_address_2(), 'city' => $wc_customer->get_billing_city(), 'state' => $wc_customer->get_billing_state(), 'postcode' => $wc_customer->get_billing_postcode(), 'country' => $wc_customer->get_billing_country(), 'phone' => $wc_customer->get_billing_phone());
        }
        if ($shipping) {
            $address = $shipping->address();
            if ($address) {
                if (null === $shipping_name_parts) {
                    $shipping_name_parts = $this->split_shipping_name((string) $shipping->name(), $payer);
                }
                $shipping_phone = $shipping->phone_number();
                $shipping_address = array('first_name' => $shipping_name_parts['first_name'], 'last_name' => $shipping_name_parts['last_name'], 'address_1' => $address->address_line_1(), 'address_2' => $address->address_line_2(), 'city' => $address->admin_area_2(), 'state' => $address->admin_area_1(), 'postcode' => $address->postal_code(), 'country' => $address->country_code(), 'phone' => $shipping_phone ? $shipping_phone->national_number() : '');
            }
            $shipping_options = $shipping->options()[0] ?? '';
        }
        if ($needs_shipping && empty($shipping_options)) {
            throw new RuntimeException('No shipping method has been selected.');
        }
        if ($shipping_address) {
            $wc_order->set_shipping_address($shipping_address);
        }
        if ($billing_address || $shipping_address) {
            $wc_order->set_billing_address($billing_address ?: $shipping_address);
        }
        if ($shipping_options) {
            $shipping = new WC_Order_Item_Shipping();
            $shipping->set_method_title($shipping_options->label());
            $shipping->set_method_id($shipping_options->id());
            $shipping->set_total($shipping_options->amount()->value_str());
            $items = $wc_order->get_items();
            $items_in_package = array();
            foreach ($items as $item) {
                $items_in_package[] = $item->get_name() . ' &times; ' . (string) $item->get_quantity();
            }
            $shipping->add_meta_data(__('Items', 'woocommerce-paypal-payments'), implode(', ', $items_in_package));
            $wc_order->add_item($shipping);
        }
        $wc_order->calculate_totals();
    }
    /**
     * Configures the payment source.
     *
     * @param WC_Order $wc_order The WC order.
     *
     * @return void
     */
    protected function configure_payment_source(WC_Order $wc_order): void
    {
        $funding_source = $this->session_handler->funding_source();
        $wc_order->set_payment_method(PayPalGateway::ID);
        if ($funding_source) {
            $wc_order->set_payment_method_title($this->funding_source_renderer->render_name($funding_source));
        }
    }
    /**
     * Configures the customer ID.
     */
    protected function configure_customer(WC_Order $wc_order, CartData $cart_data): void
    {
        $current_user = wp_get_current_user();
        if ($current_user->ID !== 0) {
            $wc_order->set_customer_id($current_user->ID);
            return;
        }
        $saved_user_id = $cart_data->user_id();
        if ($saved_user_id !== 0) {
            $wc_order->set_customer_id($saved_user_id);
        }
    }
    /**
     * Configures the applied coupons.
     *
     * @param WC_Order $wc_order The WC order.
     * @param string[] $coupons The list of applied coupons.
     *
     * @return void
     */
    protected function configure_coupons(WC_Order $wc_order, array $coupons): void
    {
        foreach ($coupons as $coupon_code) {
            $wc_order->apply_coupon($coupon_code);
        }
    }
    /**
     * Configures the taxes.
     *
     * @param WC_Product            $product The Product.
     * @param WC_Order_Item_Product $item The line item.
     * @param float|string          $subtotal The subtotal.
     *
     * @return void
     * @psalm-suppress InvalidScalarArgument
     */
    protected function configure_taxes(WC_Product $product, WC_Order_Item_Product $item, $subtotal): void
    {
        $tax_rates = WC_Tax::get_rates($product->get_tax_class());
        $taxes = WC_Tax::calc_tax($subtotal, $tax_rates, \true);
        $item->set_tax_class($product->get_tax_class());
        $item->set_total_tax((string) array_sum($taxes));
    }
    /**
     * Checks if the product with given ID is WC subscription.
     *
     * @param int $product_id The product ID.
     *
     * @return bool true if the product is subscription, otherwise false.
     */
    protected function is_subscription(int $product_id): bool
    {
        if (!$this->subscription_helper->plugin_is_active()) {
            return \false;
        }
        return WC_Subscriptions_Product::is_subscription($product_id);
    }
    /**
     * Creates WC subscription from given order and product ID.
     *
     * @param WC_Order $wc_order The WC order.
     * @param int      $product_id The product ID.
     *
     * @return WC_Subscription The subscription order
     * @throws RuntimeException If problem creating.
     */
    protected function create_subscription(WC_Order $wc_order, int $product_id): WC_Subscription
    {
        $subscription = wcs_create_subscription(array('order_id' => $wc_order->get_id(), 'status' => 'pending', 'billing_period' => WC_Subscriptions_Product::get_period($product_id), 'billing_interval' => WC_Subscriptions_Product::get_interval($product_id), 'customer_id' => $wc_order->get_customer_id()));
        if ($subscription instanceof WP_Error) {
            throw new RuntimeException($subscription->get_error_message());
        }
        return $subscription;
    }
    /**
     * Get the Payer from the PayPal order with fallback to the PayPal response data.
     *
     * Wallet orders take a missing phone from the browser payer: the PayPal order
     * holds only what the browser passed on confirmation, and that has no phone.
     *
     * @param Order      $order The PayPal Order.
     * @param array|null $paypal_data The PayPal Response data.
     *
     * @return Payer|null The Payer object or null if no payer information is available.
     */
    private function get_payer(Order $order, ?array $paypal_data = null): ?Payer
    {
        $payer = $order->payer();
        $browser_payer = $this->browser_payer($paypal_data);
        if (!$payer) {
            return $browser_payer;
        }
        if ($browser_payer && !$payer->phone() && $this->is_wallet_order($order)) {
            $payer->set_phone($browser_payer->phone());
        }
        return $payer;
    }
    /**
     * Builds the payer the browser posted from the fields it sends.
     *
     * Values that are not strings are dropped: this is request data, and the
     * entities it feeds are strictly typed.
     *
     * @param array|null $paypal_data The PayPal Response data.
     */
    private function browser_payer(?array $paypal_data): ?Payer
    {
        $payer_data = $paypal_data['payer'] ?? null;
        if (!is_array($payer_data)) {
            return null;
        }
        $data = (object) $this->string_fields($payer_data, array('email_address'));
        $data->name = (object) $this->string_fields($payer_data['name'] ?? null, array('given_name', 'surname'));
        if (is_array($payer_data['address'] ?? null)) {
            $data->address = (object) $this->string_fields($payer_data['address'], array('country_code', 'address_line_1', 'address_line_2', 'admin_area_1', 'admin_area_2', 'postal_code'));
        }
        $phone = $payer_data['phone'] ?? null;
        $national_number = $phone['phone_number']['national_number'] ?? null;
        if (is_string($national_number)) {
            $data->phone = (object) (array('phone_number' => (object) array('national_number' => $national_number)) + $this->string_fields($phone, array('phone_type')));
        }
        $browser_payer = $this->payer_factory->from_paypal_response($data);
        $browser_payer->set_phone($this->normalized_payer_phone($browser_payer->phone()));
        return $browser_payer;
    }
    /**
     * Picks the given keys whose values are strings.
     *
     * @param mixed    $data The request data.
     * @param string[] $keys The keys to keep.
     */
    private function string_fields($data, array $keys): array
    {
        if (!is_array($data)) {
            return array();
        }
        return array_filter(array_intersect_key($data, array_flip($keys)), 'is_string');
    }
    private function is_wallet_order(Order $order): bool
    {
        $payment_source = $order->payment_source();
        if (!$payment_source) {
            return \false;
        }
        return in_array($payment_source->name(), array('apple_pay', 'google_pay'), \true);
    }
    private function normalized_payer_phone(?PhoneWithType $phone): ?PhoneWithType
    {
        if (!$phone) {
            return null;
        }
        $national_phone = $this->normalized_phone($phone->phone());
        if (!$national_phone) {
            return null;
        }
        return new PhoneWithType($phone->type(), $national_phone);
    }
    /**
     * PayPal accepts digits only, at most 14.
     */
    private function normalized_phone(?Phone $phone): ?Phone
    {
        if (!$phone) {
            return null;
        }
        $clean_number = (string) preg_replace('/\D/', '', $phone->national_number());
        $national_number = substr($clean_number, 0, 14);
        if ('' === $national_number) {
            return null;
        }
        return new Phone($national_number);
    }
    /**
     * Get the Shipping information from the PayPal order with fallback to the PayPal response data.
     *
     * @param Order      $order The PayPal Order.
     * @param array|null $paypal_data The PayPal Response data.
     *
     * @return Shipping|null The shipping object or null if no shipping information is available.
     */
    private function get_shipping(Order $order, ?array $paypal_data = null): ?Shipping
    {
        $purchase_units = $order->purchase_units();
        $shipping = !empty($purchase_units) ? $purchase_units[0]->shipping() : null;
        if ($shipping && is_null($shipping->address()) && isset($paypal_data['shipping_address'])) {
            $paypal_data['shipping_address']['options'] = array_map(function ($option) {
                return $option->to_array();
            }, $shipping->options());
            $shipping_address_data = json_decode(wp_json_encode($paypal_data['shipping_address']) ?: '');
            $shipping = $this->shipping_factory->from_paypal_response($shipping_address_data);
        }
        if ($shipping) {
            $phone = $shipping->phone_number();
            $browser_phone = $paypal_data['shipping_address']['phone_number']['national_number'] ?? null;
            if (!$phone && is_string($browser_phone)) {
                $phone = new Phone($browser_phone);
            }
            $shipping->set_phone_number($this->normalized_phone($phone));
        }
        return apply_filters('woocommerce_paypal_payments_order_creator_get_shipping', $shipping, $order, $paypal_data);
    }
}
