<?php
/**
 * Processes orders for the gateways.
 *
 * @package WooCommerce\PayPalCommerce\WcGateway\Processor
 */

declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\WcGateway\Processor;

use Exception;
use Psr\Log\LoggerInterface;
use WC_Order;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\OrderEndpoint;
use WooCommerce\PayPalCommerce\ApiClient\Entity\ExperienceContext;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Order;
use WooCommerce\PayPalCommerce\ApiClient\Entity\OrderStatus;
use WooCommerce\PayPalCommerce\ApiClient\Entity\PaymentSource;
use WooCommerce\PayPalCommerce\ApiClient\Entity\PurchaseUnit;
use WooCommerce\PayPalCommerce\ApiClient\Exception\PayPalApiException;
use WooCommerce\PayPalCommerce\ApiClient\Exception\RuntimeException;
use WooCommerce\PayPalCommerce\ApiClient\Factory\ExperienceContextBuilder;
use WooCommerce\PayPalCommerce\ApiClient\Factory\OrderFactory;
use WooCommerce\PayPalCommerce\ApiClient\Factory\PayerFactory;
use WooCommerce\PayPalCommerce\ApiClient\Factory\PurchaseUnitFactory;
use WooCommerce\PayPalCommerce\ApiClient\Factory\ShippingPreferenceFactory;
use WooCommerce\PayPalCommerce\ApiClient\Helper\OrderHelper;
use WooCommerce\PayPalCommerce\ApiClient\Helper\PayPalOrderLock;
use WooCommerce\PayPalCommerce\Button\Helper\ThreeDSecure;
use WooCommerce\PayPalCommerce\WcGateway\Helper\Environment;
use WooCommerce\PayPalCommerce\Session\SessionHandler;
use WooCommerce\PayPalCommerce\Webhooks\CustomIds;
use WooCommerce\PayPalCommerce\WcSubscriptions\Helper\SubscriptionHelper;
use WooCommerce\PayPalCommerce\Settings\Data\SettingsProvider;
use WooCommerce\PayPalCommerce\WcGateway\Exception\PayPalOrderMissingException;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\CardButtonGateway;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\PayPalGateway;

class OrderProcessor {

	use OrderMetaTrait;
	use PaymentsStatusHandlingTrait;
	use TransactionIdHandlingTrait;

	protected Environment $environment;
	private SessionHandler $session_handler;
	private OrderEndpoint $order_endpoint;
	private OrderFactory $order_factory;
	private ThreeDSecure $three_d_secure;
	private AuthorizedPaymentsProcessor $authorized_payments_processor;
	private SettingsProvider $settings_provider;
	private LoggerInterface $logger;
	private SubscriptionHelper $subscription_helper;
	private OrderHelper $order_helper;
	private PurchaseUnitFactory $purchase_unit_factory;
	private PayerFactory $payer_factory;
	private ShippingPreferenceFactory $shipping_preference_factory;
	private OrderProcessingLock $processing_lock;

	/**
	 * Temporary order data changes to restore after processing.
	 *
	 * @var array
	 */
	private array $restore_order_data = array();
	private ExperienceContextBuilder $experience_context_builder;
	private PayPalOrderLock $paypal_order_lock;

	public function __construct(
		SessionHandler $session_handler,
		OrderEndpoint $order_endpoint,
		OrderFactory $order_factory,
		ThreeDSecure $three_d_secure,
		AuthorizedPaymentsProcessor $authorized_payments_processor,
		SettingsProvider $settings_provider,
		LoggerInterface $logger,
		Environment $environment,
		SubscriptionHelper $subscription_helper,
		OrderHelper $order_helper,
		PurchaseUnitFactory $purchase_unit_factory,
		PayerFactory $payer_factory,
		ShippingPreferenceFactory $shipping_preference_factory,
		ExperienceContextBuilder $experience_context_builder,
		OrderProcessingLock $processing_lock,
		PayPalOrderLock $paypal_order_lock
	) {

		$this->session_handler               = $session_handler;
		$this->order_endpoint                = $order_endpoint;
		$this->order_factory                 = $order_factory;
		$this->three_d_secure                = $three_d_secure;
		$this->authorized_payments_processor = $authorized_payments_processor;
		$this->settings_provider             = $settings_provider;
		$this->environment                   = $environment;
		$this->logger                        = $logger;
		$this->subscription_helper           = $subscription_helper;
		$this->order_helper                  = $order_helper;
		$this->purchase_unit_factory         = $purchase_unit_factory;
		$this->payer_factory                 = $payer_factory;
		$this->shipping_preference_factory   = $shipping_preference_factory;
		$this->experience_context_builder    = $experience_context_builder;
		$this->processing_lock               = $processing_lock;
		$this->paypal_order_lock             = $paypal_order_lock;
	}

	/**
	 * Processes a given WooCommerce order and captured/authorizes the connected PayPal orders.
	 *
	 * @param WC_Order $wc_order The WooCommerce order.
	 *
	 * @throws PayPalOrderMissingException If no PayPal order.
	 * @throws RuntimeException If another request is processing the PayPal order.
	 * @throws Exception If processing fails.
	 */
	public function process( WC_Order $wc_order ): void {
		if ( ! $this->verify_order_can_be_processed( $wc_order ) ) {
			return;
		}

		if ( ! $this->processing_lock->acquire( $wc_order->get_id() ) ) {
			$this->logger->warning(
				sprintf(
					'Order #%d is already being processed (lock active), skipping payment processing.',
					$wc_order->get_id()
				)
			);
			return;
		}

		$locked_paypal_order_id = '';

		try {
			$order = $this->session_handler->order();
			if ( ! $order ) {
				// The order that the buyer has just approved goes before the one of an earlier try.
				$saved_order_id = $wc_order->get_meta( PayPalGateway::ORDER_ID_META_KEY );
				$order_id       = $this->posted_session_order_id();
				if ( ! $order_id ) {
					$order_id = $saved_order_id;
				}
				$is_replaceable = $order_id && $order_id === $saved_order_id;
				if ( is_string( $order_id ) && $order_id ) {
					try {
						$order = $this->order_endpoint->order( $order_id );
					} catch ( RuntimeException $exception ) {
						// PayPal deletes an order that nobody approved after a few hours.
						if ( ! $is_replaceable || 404 !== $exception->getCode() ) {
							throw new Exception( __( 'Could not retrieve PayPal order.', 'woocommerce-paypal-payments' ) );
						}
					}

					// WooCommerce Subscriptions copies the saved ID into the subscription, and from there into every renewal.
					if ( $order && $is_replaceable && $this->is_bound_to_other_wc_order( $order, array( $this->purchase_unit_factory->from_wc_order( $wc_order ) ) ) ) {
						$order = null;
					}
				}
				if ( ! $order ) {
					$is_paypal_return = isset( $_GET['wc-ajax'] ) && wc_clean( wp_unslash( $_GET['wc-ajax'] ) ) === 'ppc-return-url'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

					if ( $is_paypal_return ) {
						$this->logger->warning(
							sprintf(
								'No PayPal order ID found for WooCommerce order #%d.',
								$wc_order->get_id()
							)
						);
					}

					throw new PayPalOrderMissingException(
						esc_attr__(
							'There was an error processing your order. Please check for any charges in your payment method and review your order history before placing the order again.',
							'woocommerce-paypal-payments'
						)
					);
				}
			}

			if ( ! $this->paypal_order_lock->acquire( $order->id() ) ) {
				throw new RuntimeException(
					__( 'This payment is already being processed. Check your orders before you try again.', 'woocommerce-paypal-payments' )
				);
			}
			$locked_paypal_order_id = $order->id();

			// Do not continue if PayPal order status is completed.
			$order = $this->order_endpoint->order( $order->id() );
			if ( $order->status()->is( OrderStatus::COMPLETED ) ) {
				$this->logger->warning( 'Could not process PayPal completed order #' . $order->id() . ', Status: ' . $order->status()->name() );
				return;
			}

			if ( $this->waits_for_buyer_approval( $wc_order, $order ) ) {
				$this->logger->info( sprintf( 'Nobody approved PayPal order %s, a new one is needed for WooCommerce order #%d.', $order->id(), $wc_order->get_id() ) );
				$this->session_handler->forget_order();

				throw new PayPalOrderMissingException(
					esc_attr__(
						'The payment is not ready for processing yet.',
						'woocommerce-paypal-payments'
					)
				);
			}

			$this->add_paypal_meta( $wc_order, $order, $this->environment );

			if ( $this->order_helper->contains_physical_goods( $order ) && ! $this->order_is_ready_for_process( $order ) ) {
				throw new Exception(
					__(
						'The payment is not ready for processing yet.',
						'woocommerce-paypal-payments'
					)
				);
			}

			$order = $this->patch_order( $wc_order, $order );

			if ( $order->intent() === 'CAPTURE' ) {
				$order = $this->order_endpoint->capture( $order );
			}

			if ( $order->intent() === 'AUTHORIZE' ) {
				$order = $this->order_endpoint->authorize( $order );

				$wc_order->update_meta_data( AuthorizedPaymentsProcessor::CAPTURED_META_KEY, 'false' );

				if ( $this->subscription_helper->has_subscription( $wc_order->get_id() ) ) {
					$wc_order->update_meta_data( '_ppcp_captured_vault_webhook', 'false' );
				}
			}

			$transaction_id = $this->get_paypal_order_transaction_id( $order );

			if ( $transaction_id ) {
				$this->update_transaction_id( $transaction_id, $wc_order );
			}

			$this->handle_new_order_status( $order, $wc_order );

			if ( $this->capture_authorized_downloads( $order ) ) {
				$this->authorized_payments_processor->capture_authorized_payment( $wc_order );
			}

			do_action( 'woocommerce_paypal_payments_after_order_processor', $wc_order, $order );
		} finally {
			if ( $locked_paypal_order_id ) {
				$this->paypal_order_lock->release( $locked_paypal_order_id );
			}
			$this->processing_lock->release( $wc_order->get_id() );
		}
	}

	/**
	 * Processes a given WooCommerce order and captured/authorizes the connected PayPal orders.
	 *
	 * @param WC_Order $wc_order The WooCommerce order.
	 * @param Order    $order The PayPal order.
	 *
	 * @throws RuntimeException If the PayPal order is not for the amount of the WooCommerce order.
	 * @throws Exception If processing fails.
	 */
	public function process_captured_and_authorized( WC_Order $wc_order, Order $order ): void {
		$this->verify_paid_amount( $wc_order, $order );

		$this->add_paypal_meta( $wc_order, $order, $this->environment );

		if ( $order->intent() === 'AUTHORIZE' ) {
			$wc_order->update_meta_data( AuthorizedPaymentsProcessor::CAPTURED_META_KEY, 'false' );

			if ( $this->subscription_helper->has_subscription( $wc_order->get_id() ) ) {
				$wc_order->update_meta_data( '_ppcp_captured_vault_webhook', 'false' );
			}
		}

		$transaction_id = $this->get_paypal_order_transaction_id( $order );

		if ( $transaction_id ) {
			$this->update_transaction_id( $transaction_id, $wc_order );
		}

		$this->handle_new_order_status( $order, $wc_order );

		if ( $this->capture_authorized_downloads( $order ) ) {
			$this->authorized_payments_processor->capture_authorized_payment( $wc_order );
		}

		do_action( 'woocommerce_paypal_payments_after_order_processor', $wc_order, $order );
	}

	/**
	 * Creates a PayPal order for the given WC order and saves its ID in the WC order.
	 *
	 * The webhook handlers accept a PayPal order only when the WC order has its ID. Without it,
	 * the approval of a buyer who does not come back to the shop would never be captured.
	 *
	 * @param WC_Order    $wc_order The WC order.
	 * @param string      $funding_source The funding source (e.g. 'paypal', 'venmo').
	 * @param string|null $landing_page An ExperienceContext::LANDING_PAGE_* value to
	 *                                  use instead of the merchant's setting.
	 * @return Order
	 * @throws RuntimeException If order creation fails.
	 */
	public function create_order( WC_Order $wc_order, string $funding_source = 'paypal', ?string $landing_page = null ): Order {
		$pu                  = $this->purchase_unit_factory->from_wc_order( $wc_order );
		$shipping_preference = $this->shipping_preference_factory->from_state( $pu, 'checkout' );

		$experience_context = $this->experience_context_builder
			->with_default_paypal_config( $shipping_preference, ExperienceContext::USER_ACTION_PAY_NOW );

		if ( $landing_page ) {
			$experience_context = $experience_context->with_landing_page( $landing_page );
		}

		$order = $this->order_endpoint->create(
			array( $pu ),
			$shipping_preference,
			$this->payer_factory->from_wc_order( $wc_order ),
			$wc_order->get_payment_method(),
			array(
				'funding_source' => $funding_source,
				'order_id'       => $wc_order->get_id(),
			),
			new PaymentSource(
				$funding_source,
				(object) array(
					'experience_context' => $experience_context->build()->to_array(),
				)
			)
		);

		$wc_order->update_meta_data( PayPalGateway::ORDER_ID_META_KEY, $order->id() );
		$wc_order->save();

		return $order;
	}

	/**
	 * Patches a given PayPal order with a WooCommerce order.
	 *
	 * @param WC_Order $wc_order The WooCommerce order.
	 * @param Order    $order The PayPal order.
	 *
	 * @return Order
	 * @throws PayPalApiException When PayPal rejects the patch and it cannot be safely skipped.
	 */
	public function patch_order( WC_Order $wc_order, Order $order ): Order {
		$this->apply_outbound_order_filters( $wc_order );
		$updated_order = $this->order_factory->from_wc_order( $wc_order, $order );
		$this->restore_order_from_filters( $wc_order );

		$amount_unchanged = $this->order_amount_unchanged( $order, $updated_order );
		if ( ! $amount_unchanged ) {
			$this->log_amount_change( $wc_order, $order, $updated_order );
		}

		try {
			$order = $this->order_endpoint->patch_order_with( $order, $updated_order );
		} catch ( PayPalApiException $exception ) {
			/*
			 * An order that vaults a card against an existing PayPal customer becomes
			 * immutable once its payment source is confirmed. On block checkout that
			 * confirmation happens before the WooCommerce order exists, so this patch
			 * runs afterwards and PayPal rejects it with 422 VALIDATION_ERROR. The patch
			 * here only syncs metadata (custom_id/invoice_id); the amount was already
			 * final when the order was created from the cart. When the amount is
			 * unchanged it is therefore safe to skip the patch and capture the order
			 * as-is. Any other failure (including an actual amount change) is re-thrown.
			 *
			 * This does not hold for an order that was created for another WooCommerce
			 * order (pay for order): the webhooks complete the order named by custom_id,
			 * so capturing it as-is would mark both orders as paid. The PayPal order ID
			 * is removed again so that a retry, void, or tracking does not act on the
			 * other order's PayPal order.
			 */
			if ( $exception->status_code() !== 422 || ! $amount_unchanged ) {
				throw $exception;
			}

			if ( $this->is_bound_to_other_wc_order( $order, $updated_order->purchase_units() ) ) {
				$this->logger->warning(
					sprintf(
						'Not skipping the rejected order patch for order #%1$d: PayPal order %2$s belongs to another WooCommerce order.',
						$wc_order->get_id(),
						$order->id()
					)
				);
				$wc_order->delete_meta_data( PayPalGateway::ORDER_ID_META_KEY );
				$wc_order->save();
				throw $exception;
			}

			$this->logger->warning(
				sprintf(
					'Skipping order patch for order #%1$d: PayPal rejected it because the order is locked after confirming a vaulted payment, and the amount is unchanged so capture can proceed. %2$s',
					$wc_order->get_id(),
					$exception->getMessage()
				)
			);
		}

		return $order;
	}

	/**
	 * Makes sure the PayPal order is for the amount of the WooCommerce order.
	 *
	 * The expected amount is rebuilt with the same factory that built the PayPal order,
	 * so an unchanged order always matches.
	 *
	 * @throws RuntimeException When the amounts differ.
	 */
	public function verify_paid_amount( WC_Order $wc_order, Order $order ): void {
		$expected_order = $this->order_factory->from_wc_order( $wc_order, $order );
		if ( $this->order_amount_unchanged( $order, $expected_order ) ) {
			return;
		}

		$this->logger->warning(
			sprintf(
				'PayPal order %1$s is for %2$s, but WC order #%3$d is for %4$s; refusing to complete the payment.',
				$order->id(),
				$this->purchase_unit_amount( $order ),
				$wc_order->get_id(),
				$this->purchase_unit_amount( $expected_order )
			)
		);

		throw new RuntimeException(
			__( 'The paid amount does not match the order total.', 'woocommerce-paypal-payments' )
		);
	}

	/**
	 * Determines whether the custom_id of the PayPal order (as it exists at PayPal)
	 * differs from the one built for the WooCommerce order being paid, which already
	 * includes any filtered custom_id. An empty custom_id (product and cart buttons)
	 * or a session ID (checkout) names no WooCommerce order.
	 *
	 * @param Order          $order The PayPal order.
	 * @param PurchaseUnit[] $own_purchase_units The purchase units built from the WooCommerce order.
	 */
	private function is_bound_to_other_wc_order( Order $order, array $own_purchase_units ): bool {
		$own_custom_ids = array_map(
			static fn( PurchaseUnit $purchase_unit ): string => $purchase_unit->custom_id(),
			$own_purchase_units
		);

		foreach ( $order->purchase_units() as $purchase_unit ) {
			$custom_id = $purchase_unit->custom_id();

			if ( ! $custom_id || strpos( $custom_id, CustomIds::CUSTOMER_ID_PREFIX ) === 0 ) {
				continue;
			}

			if ( ! in_array( $custom_id, $own_custom_ids, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Determines whether the purchase unit amounts of two orders are identical,
	 * meaning a rejected patch would only have changed metadata (not the charge).
	 *
	 * @param Order $current The order as it currently exists at PayPal.
	 * @param Order $updated The order built from the WooCommerce order.
	 * @return bool
	 */
	private function order_amount_unchanged( Order $current, Order $updated ): bool {
		$current_units = $current->purchase_units();
		$updated_units = $updated->purchase_units();

		if ( count( $current_units ) !== count( $updated_units ) ) {
			return false;
		}

		foreach ( $updated_units as $index => $updated_unit ) {
			$current_unit = $current_units[ $index ] ?? null;
			if ( ! $current_unit instanceof PurchaseUnit ) {
				return false;
			}

			$current_amount = $current_unit->amount();
			$updated_amount = $updated_unit->amount();

			if (
				$current_amount->currency_code() !== $updated_amount->currency_code()
				|| $current_amount->value_str() !== $updated_amount->value_str()
			) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Returns the posted PayPal order ID only if this session created it, so a request
	 * cannot attach a foreign PayPal order.
	 */
	private function posted_session_order_id(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$order_id = wc_clean( wp_unslash( $_POST['paypal_order_id'] ?? '' ) );

		if ( ! is_string( $order_id ) || $order_id === '' || ! $this->session_handler->is_created_order( $order_id ) ) {
			return '';
		}

		return $order_id;
	}

	/**
	 * A higher amount after approval can fail the capture with PAYER_ACTION_REQUIRED.
	 */
	private function log_amount_change( WC_Order $wc_order, Order $approved_order, Order $updated_order ): void {
		$this->logger->warning(
			sprintf(
				'PayPal order %1$s: amount changed after approval from %2$s to %3$s (WC order #%4$d).',
				$approved_order->id(),
				$this->purchase_unit_amount( $approved_order ),
				$this->purchase_unit_amount( $updated_order ),
				$wc_order->get_id()
			)
		);
	}

	private function purchase_unit_amount( Order $order ): string {
		$unit = $order->purchase_units()[0] ?? null;
		if ( ! $unit instanceof PurchaseUnit ) {
			return '-';
		}

		return $unit->amount()->value_str() . ' ' . $unit->amount()->currency_code();
	}

	/**
	 * Verifies whether the order can be processed.
	 *
	 * A transaction ID alone does not mean the order was paid: another gateway
	 * may have stored one for a payment that was later cancelled. Only a paid or
	 * on-hold order is skipped.
	 *
	 * @param WC_Order $wc_order The WooCommerce order.
	 * @return bool
	 */
	private function verify_order_can_be_processed( WC_Order $wc_order ): bool {
		$settled_statuses = array_merge( (array) wc_get_is_paid_statuses(), array( 'on-hold' ) );

		if ( $wc_order->get_transaction_id() && $wc_order->has_status( $settled_statuses ) ) {
			$this->logger->info(
				sprintf(
					'Order #%d already has transaction ID "%s" and status "%s", skipping payment processing.',
					$wc_order->get_id(),
					$wc_order->get_transaction_id(),
					$wc_order->get_status()
				)
			);

			return false;
		}
		return true;
	}

	/**
	 * Whether the buyer left PayPal without approving the PayPal order.
	 *
	 * Such an order cannot be captured, so the buyer has to be sent to PayPal with a new one.
	 * This is only true for the PayPal page: a card or a wallet needs no approval there, and
	 * a local payment method may still be approved at the bank.
	 *
	 * @param WC_Order $wc_order The WC order.
	 * @param Order    $order The PayPal order from the session or from the WC order.
	 */
	private function waits_for_buyer_approval( WC_Order $wc_order, Order $order ): bool {
		if ( ! in_array( $wc_order->get_payment_method(), array( PayPalGateway::ID, CardButtonGateway::ID ), true ) ) {
			return false;
		}

		$payment_source = $order->payment_source();
		if ( $payment_source && ! in_array( $payment_source->name(), array( 'paypal', 'venmo' ), true ) ) {
			return false;
		}

		return $order->status()->is( OrderStatus::CREATED ) || $order->status()->is( OrderStatus::PAYER_ACTION_REQUIRED );
	}

	/**
	 * Returns if an order should be captured immediately.
	 *
	 * @param Order $order The PayPal order.
	 *
	 * @return bool
	 */
	private function capture_authorized_downloads( Order $order ): bool {
		if ( ! $this->settings_provider->capture_virtual_orders() ) {
			return false;
		}

		if ( $order->intent() === 'CAPTURE' ) {
			return false;
		}

		/**
		 * We fetch the order again as the authorize endpoint (from which the Order derives)
		 * drops the item's category, making it impossible to check, if purchase units contain
		 * physical goods.
		 */
		$order = $this->order_endpoint->order( $order->id() );

		foreach ( $order->purchase_units() as $unit ) {
			if ( $unit->contains_physical_goods() ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a given order is ready for processing.
	 *
	 * @param Order $order The order.
	 *
	 * @return bool
	 */
	private function order_is_ready_for_process( Order $order ): bool {
		if ( $order->status()->is( OrderStatus::APPROVED ) || $order->status()->is( OrderStatus::CREATED ) ) {
			return true;
		}

		$payment_source = $order->payment_source();
		if ( ! $payment_source ) {
			return false;
		}

		if ( $payment_source->name() !== 'card' ) {
			return false;
		}

		return in_array(
			$this->three_d_secure->proceed_with_order( $order ),
			array(
				ThreeDSecure::NO_DECISION,
				ThreeDSecure::PROCEED,
			),
			true
		);
	}

	/**
	 * Applies filters to the WC_Order, so they are reflected only on PayPal Order.
	 *
	 * @param WC_Order $wc_order The WoocOmmerce Order.
	 * @return void
	 */
	private function apply_outbound_order_filters( WC_Order $wc_order ): void {
		$items = $wc_order->get_items();

		$this->restore_order_data['names'] = array();

		foreach ( $items as $item ) {
			if ( ! $item instanceof \WC_Order_Item ) {
				continue;
			}

			$original_name = $item->get_name();
			$new_name      = apply_filters( 'woocommerce_paypal_payments_order_line_item_name', $original_name, $item->get_id(), $wc_order->get_id() );

			if ( $new_name !== $original_name ) {
				$this->restore_order_data['names'][ $item->get_id() ] = $original_name;
				$item->set_name( $new_name );
			}
		}
	}

	/**
	 * Restores the WC_Order to it's state before filters.
	 *
	 * @param WC_Order $wc_order The WooCommerce Order.
	 * @return void
	 */
	private function restore_order_from_filters( WC_Order $wc_order ): void {
		if ( is_array( $this->restore_order_data['names'] ?? null ) ) {
			foreach ( $this->restore_order_data['names'] as $wc_item_id => $original_name ) {
				$wc_item = $wc_order->get_item( $wc_item_id, false );

				if ( $wc_item ) {
					$wc_item->set_name( $original_name );
				}
			}
		}
	}
}
