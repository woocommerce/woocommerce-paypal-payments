/**
 * External dependencies
 */
import { WooCommerceApi } from '@inpsyde/playwright-utils/build';
/**
 * Internal dependencies
 */
import { PaymentLocation, payments, ShopOrder } from '../../../resources';
import {
	annotateTest,
	assertGuestAccountCreated,
	Checkout,
	ClassicCheckout,
	CustomerPaymentMethods,
	CustomerSubscriptions,
	expect,
	getTestTitle,
	PcpApi,
	test,
	waitForTransactionId,
} from '../../../utils';
import { sdkVersion } from '../../../utils/helpers/sdk-version.helper';

/**
 * Shop settings for every manual renewal spec: manual renewals on, vaulting off, Pay Now on.
 * Restores the defaults afterwards, because other specs expect automatic renewals and vaulting on.
 */
export const configureManualRenewalShop = () => {
	test.beforeAll( async ( { wooCommerceApi, pcpApi } ) => {
		await wooCommerceApi.updateSubscriptionsSettings( {
			woocommerce_subscriptions_accept_manual_renewals: 'yes',
		} );
		await pcpApi.updatePcpSettings( {
			savePaypalAndVenmo: false,
			saveCardDetails: false,
			enablePayNow: true,
		} );
	} );

	test.afterAll( async ( { wooCommerceApi, pcpApi } ) => {
		await wooCommerceApi.updateSubscriptionsSettings( {
			woocommerce_subscriptions_accept_manual_renewals: 'no',
		} );
		await pcpApi.updatePcpSettings( {
			savePaypalAndVenmo: true,
			saveCardDetails: true,
		} );
	} );
};

// Accept Manual Renewals on, vaulting off: buys a subscription and checks it renews manually and nothing is saved
export const testManualRenewalFirstOrder = (
	testOrder: ShopOrder,
	location: PaymentLocation
) => {
	const { customer, payment } = testOrder;
	const isGuest = ! customer.username;

	test.describe( () => {
		// SDK v5 is soon deprecated and gets only the existing regression tests
		test.skip(
			sdkVersion() === 'v5',
			'New subscription tests run on SDK v6 only'
		);

		test.beforeAll( async ( { utils, wooCommerceUtils } ) => {
			if ( isGuest ) {
				// The payment creates an account: remove the one from the last run
				for ( const email of [
					customer.email,
					payment.payPalAccount?.email,
				] ) {
					await wooCommerceUtils.deleteCustomer( { email } );
				}
			} else {
				await utils.restoreCustomer( customer );
			}
		} );

		test(
			getTestTitle( testOrder ),
			annotateTest( testOrder ),
			async ( {
				utils,
				product,
				cart,
				classicCart,
				shop,
				checkout,
				classicCheckout,
				customerAccount,
				customerPaymentMethods,
				customerSubscriptions,
				wooCommerceApi,
				orderReceived,
				payPalApi,
				pcpApi,
			} ) => {
				test.setTimeout( 3 * 60_000 );
				const {
					products,
					merchant,
					isPayNowEnabled = true,
				} = testOrder;
				const gatewayTitle = payment.gateway.title;
				const isAcdc = payment.gateway.shortcut === 'acdc';

				// Pay Now off, or a guest (WC Subscriptions needs an account first): express buttons outside Checkout return to checkout, where the order is placed
				const returnsToCheckout = ! isPayNowEnabled || isGuest;
				// isPayNowEnabled tells the express helpers where PayPal returns the buyer
				const expressOrder = {
					...testOrder,
					isPayNowEnabled: ! returnsToCheckout,
				};
				const placeOrderOnCheckoutIfNeeded = async (
					reviewCheckout: Checkout | ClassicCheckout
				) => {
					if ( returnsToCheckout ) {
						await reviewCheckout.completeOrderFromProduct(
							testOrder
						);
					}
				};

				if ( location !== 'product' ) {
					await test.step( 'Add product(s) to the cart', async () => {
						await utils.fillVisitorsCart( products );
					} );
				}

				switch ( location ) {
					case 'product':
						await test.step( `Complete payment with ${ gatewayTitle } from product page`, async () => {
							await product.visit( products[ 0 ].slug );
							await product.payWithExpressButton( expressOrder );
							await placeOrderOnCheckoutIfNeeded( checkout );
						} );
						break;
					case 'cart':
						await test.step( `Complete payment with ${ gatewayTitle } from cart`, async () => {
							await cart.visit();
							await cart.payWithExpressButton( expressOrder );
							await placeOrderOnCheckoutIfNeeded( checkout );
						} );
						break;
					case 'miniCart':
						await test.step( `Complete payment with ${ gatewayTitle } from mini cart`, async () => {
							// Shop page has no other PayPal buttons
							await shop.visit();
							await shop.payWithMiniCart( expressOrder );
							// Mini cart returns to the checkout page set in WooCommerce
							await placeOrderOnCheckoutIfNeeded(
								shop.payPalUi.isClassicCheckoutPage()
									? classicCheckout
									: checkout
							);
						} );
						break;
					case 'classicCart':
						await test.step( `Complete payment with ${ gatewayTitle } from classic cart`, async () => {
							await classicCart.visit();
							await classicCart.payWithExpressButton(
								expressOrder
							);
							await placeOrderOnCheckoutIfNeeded(
								classicCheckout
							);
						} );
						break;
					case 'checkoutExpress':
						await test.step( `Complete payment with ${ gatewayTitle } button on checkout`, async () => {
							await checkout.visit();
							await checkout.completeCheckoutDetails( testOrder );
							await checkout.payWithGateway( testOrder );
						} );
						break;
					case 'checkoutGateway':
						await test.step( `Complete payment with ${ gatewayTitle } from the payment list on checkout`, async () => {
							await checkout.visit();
							await checkout.completeCheckoutDetails( testOrder );
							if ( isAcdc ) {
								// Vaulting is off, so no "Save card" checkbox
								await checkout.payPalUi.assertAcdcSaveCheckboxNotAvailable();
								await checkout.payWithGateway( testOrder );
							} else {
								await checkout.payPalUi.completePayPalGatewayPayment(
									payment
								);
							}
						} );
						break;
					case 'classicCheckoutGateway':
						await test.step( `Complete payment with ${ gatewayTitle } from the payment list on classic checkout`, async () => {
							await classicCheckout.visit();
							await classicCheckout.completeCheckoutDetails(
								testOrder
							);
							if ( isAcdc ) {
								// Vaulting is off, so no "Save card" checkbox
								await classicCheckout.payPalUi.assertAcdcSaveCheckboxNotAvailable();
							}
							await classicCheckout.payPalUi.makePayment( {
								merchant,
								payment,
							} );
						} );
						break;
				}

				let orderId: number;
				let subscriptionId: number;

				await test.step( 'Assert order received', async () => {
					await orderReceived.assertOrderDetails( testOrder );
					await orderReceived.assertNoErrors();

					orderId = await orderReceived.getOrderNumber();
					subscriptionId =
						await orderReceived.getSubscriptionNumber();
					const transactionId = await waitForTransactionId(
						wooCommerceApi,
						orderId
					);
					const payPalPaymentDetails =
						await payPalApi.getPayPalPaymentDetails(
							transactionId,
							testOrder
						);
					await orderReceived.assertTotalEqualsPayPalTotal(
						payPalPaymentDetails.amount,
						testOrder.currency
					);
				} );

				if ( isGuest ) {
					await assertGuestAccountCreated(
						wooCommerceApi,
						customerAccount,
						orderId,
						testOrder
					);
				}

				await assertSubscriptionRenewsManually(
					wooCommerceApi,
					pcpApi,
					customerSubscriptions,
					subscriptionId
				);

				await assertNoSavedMethods( customerPaymentMethods );
			}
		);
	} );
};

/**
 * Manual renewals on, vaulting off: the customer pays the renewal order by hand.
 * "Pay" in My Account opens Checkout with the renewal in the cart. testOrder.payment is the renewal payment.
 *
 * @param testOrder
 */
export const testManualRenewal = ( testOrder: ShopOrder ) => {
	const { payment, products, customer, merchant } = testOrder;
	// Precondition: the parent order is always paid with PayPal on Checkout
	const parentPayment = payments.payPalSubscription;

	test.describe( () => {
		test.skip(
			sdkVersion() === 'v5',
			'New subscription tests run on SDK v6 only'
		);

		test.beforeAll( async ( { utils } ) => {
			await utils.restoreCustomer( customer );
		} );

		test(
			getTestTitle( testOrder ),
			annotateTest( testOrder ),
			async ( {
				utils,
				checkout,
				orderReceived,
				customerPaymentMethods,
				customerSubscriptions,
				wooCommerceApi,
				pcpApi,
				wooCommerceSubscriptionEdit,
			} ) => {
				test.setTimeout( 3 * 60_000 );
				let subscriptionId: number;

				await test.step( 'Precondition: buy subscription with PayPal on Checkout', async () => {
					await utils.fillVisitorsCart( products );
					await checkout.visit();
					await checkout.completeCheckoutDetails( {
						...testOrder,
						payment: parentPayment,
					} );
					await checkout.payPalUi.completePayPalGatewayPayment(
						parentPayment
					);
					await orderReceived.assertNoErrors();
					subscriptionId =
						await orderReceived.getSubscriptionNumber();
				} );

				await assertNoSavedMethods( customerPaymentMethods );

				await assertSubscriptionRenewsManually(
					wooCommerceApi,
					pcpApi,
					customerSubscriptions,
					subscriptionId
				);

				let renewalOrderId: number;

				await test.step( 'Create pending renewal order', async () => {
					await wooCommerceSubscriptionEdit.createPendingRenewalOrder(
						subscriptionId
					);
					const renewalOrderIds =
						await wooCommerceApi.getSubscriptionRenewalOrderIds(
							subscriptionId
						);
					expect(
						renewalOrderIds,
						'Assert one renewal order is created'
					).toHaveLength( 1 );
					renewalOrderId = renewalOrderIds[ 0 ];

					const renewalOrder =
						await wooCommerceApi.getOrder( renewalOrderId );
					expect(
						renewalOrder.status,
						'Assert renewal order is pending payment'
					).toBe( 'pending' );
					const subscription =
						await wooCommerceApi.getSubscription( subscriptionId );
					expect(
						subscription.status,
						'Assert subscription is on hold'
					).toBe( 'on-hold' );
				} );

				await test.step( `Pay renewal order with ${ payment.gateway.title }`, async () => {
					await customerSubscriptions.visit( subscriptionId );
					await customerSubscriptions.payRelatedOrder(
						renewalOrderId
					);
					await expect(
						checkout.payPalUi.placeOrderButton(),
						'Assert checkout shows Renew subscription'
					).toHaveText( 'Renew subscription' );
					if ( payment.gateway.shortcut === 'acdc' ) {
						// Vaulting is off, so no "Save card" checkbox
						await checkout.payPalUi.assertAcdcSaveCheckboxNotAvailable();
						await checkout.payPalUi.makePayment( {
							merchant,
							payment,
						} );
					} else {
						// The PayPal login from the parent order is still active: log in again as in a new session
						await checkout.page
							.context()
							.clearCookies( { domain: /paypal\.com/ } );
						await checkout.payPalUi.completePayPalGatewayPayment(
							payment
						);
					}
					await expect(
						checkout.page,
						'Assert redirected to order received page'
					).toHaveURL( /order-received/, { timeout: 30_000 } );
					await orderReceived.assertNoErrors();
				} );

				await test.step( 'Assert renewal order and subscription', async () => {
					const renewalOrder =
						await wooCommerceApi.getOrder( renewalOrderId );
					expect(
						renewalOrder.status,
						'Assert renewal order is processing'
					).toBe( 'processing' );
					expect(
						renewalOrder.payment_method,
						'Assert renewal order payment method'
					).toBe( payment.gateway.id );
					expect(
						renewalOrder.transaction_id,
						'Assert renewal order has a PayPal transaction ID'
					).toBeTruthy();
					const subscription =
						await wooCommerceApi.getSubscription( subscriptionId );
					expect(
						subscription.status,
						'Assert subscription is active again'
					).toBe( 'active' );
				} );

				await assertNoSavedMethods( customerPaymentMethods );
			}
		);
	} );
};

// Subscription is active, renews manually and is not a PayPal subscription
const assertSubscriptionRenewsManually = async (
	wooCommerceApi: WooCommerceApi,
	pcpApi: PcpApi,
	customerSubscriptions: CustomerSubscriptions,
	subscriptionId: number
) => {
	await test.step( 'Assert subscription is active and renews manually', async () => {
		const subscription =
			await wooCommerceApi.getSubscription( subscriptionId );
		expect(
			subscription.status,
			'Assert subscription status is active'
		).toBe( 'active' );
		expect(
			await pcpApi.isPayPalSubscription( subscription ),
			'Assert subscription has no PayPal subscription ID'
		).toBe( false );

		// The text differs by method ("Via PayPal", "Manual Renewal"); WooCommerce marks manual renewal with data-is_manual
		await customerSubscriptions.visit( subscriptionId );
		await expect(
			customerSubscriptions.paymentMethod(),
			'Assert subscription renews manually'
		).toHaveAttribute( 'data-is_manual', 'yes' );
	} );
};

const assertNoSavedMethods = async (
	customerPaymentMethods: CustomerPaymentMethods
) => {
	await test.step( 'Assert no payment method is saved', async () => {
		await customerPaymentMethods.visit();
		await expect(
			customerPaymentMethods.noSavedMethodsMessage(),
			'Assert no saved payment methods'
		).toBeVisible();
	} );
};
