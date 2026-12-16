/**
 * External dependencies
 */
import { countTotals } from '@inpsyde/playwright-utils/build';
/**
 * Internal dependencies
 */
import { payments, ShopOrder } from '../../../resources';
import { annotateTest, expect, getTestTitle, test } from '../../../utils';
import { sdkVersion } from '../../../utils/helpers/sdk-version.helper';

/**
 * "Renew now" in My Account: the customer renews early and pays on the checkout page.
 * Vaulting on: the saved method of the parent order pays the renewal.
 * Manual renewals on (vaulting off): the customer pays with testOrder.payment, nothing is saved.
 *
 * @param testOrder
 * @param options
 * @param options.isClassicCheckout The shop uses the classic checkout page
 * @param options.isManualRenewal   Accept Manual Renewals on, vaulting off
 */
export const testRenewNow = (
	testOrder: ShopOrder,
	options: { isClassicCheckout: boolean; isManualRenewal: boolean }
) => {
	const { isClassicCheckout, isManualRenewal } = options;
	const { payment, products, customer, merchant, currency } = testOrder;
	// Manual renewals: the parent order is always paid with PayPal, the renewal with testOrder.payment
	const parentPayment = isManualRenewal
		? payments.payPalSubscription
		: payment;
	const isAcdc = payment.gateway.shortcut === 'acdc';

	test.describe( () => {
		test.skip(
			sdkVersion() === 'v5',
			'New subscription tests run on SDK v6 only'
		);

		// Removes saved methods; must run before the visitor page is created
		test.beforeAll( async ( { utils } ) => {
			await utils.restoreCustomer( customer );
		} );

		test(
			getTestTitle( testOrder ),
			annotateTest( testOrder ),
			async ( {
				utils,
				checkout,
				classicCheckout,
				orderReceived,
				customerPaymentMethods,
				customerSubscriptions,
				wooCommerceApi,
				payPalApi,
			} ) => {
				test.setTimeout( 3 * 60_000 );
				const renewalCheckout = isClassicCheckout
					? classicCheckout
					: checkout;
				let parentOrderId: number;
				let subscriptionId: number;

				await test.step( `Precondition: buy subscription with ${ parentPayment.gateway.title }`, async () => {
					await utils.fillVisitorsCart( products );
					await classicCheckout.visit();
					await classicCheckout.completeCheckoutDetails( {
						...testOrder,
						payment: parentPayment,
					} );
					await classicCheckout.payPalUi.makePayment( {
						merchant,
						payment: parentPayment,
					} );
					await orderReceived.assertNoErrors();
					parentOrderId = await orderReceived.getOrderNumber();
					subscriptionId =
						await orderReceived.getSubscriptionNumber();
				} );

				if ( ! isManualRenewal ) {
					// TODO(PCP-6991): PayPal lists a new vault token only seconds after checkout; revisit after PayPal feedback.
					await payPalApi.waitForVaultToken(
						await wooCommerceApi.getOrder( parentOrderId ),
						merchant
					);
				}

				await test.step( 'Assert Renew now button in My Account', async () => {
					await customerSubscriptions.visit( subscriptionId );
					await expect(
						customerSubscriptions.renewNowButton(),
						'Assert Renew now button is visible'
					).toBeVisible();
					if ( isManualRenewal ) {
						// Nothing is saved, so there is no payment method to change
						await expect(
							customerSubscriptions.changePaymentButton(),
							'Assert Change payment button is not visible'
						).toBeHidden();
					}
				} );

				const nextPaymentBefore = (
					await wooCommerceApi.getSubscription( subscriptionId )
				).next_payment_date_gmt;

				await test.step( `Renew now and pay with ${ payment.gateway.title }`, async () => {
					await customerSubscriptions.renewNow();
					const { payPalUi } = renewalCheckout;
					if ( isManualRenewal && isClassicCheckout ) {
						// Classic checkout shows the PayPal button in place of the order button while PayPal is selected
						await payPalUi.acdcGateway().click();
					}
					await expect(
						payPalUi.placeOrderButton(),
						'Assert checkout shows Renew subscription'
					).toHaveText( 'Renew subscription' );

					if ( ! isManualRenewal ) {
						// TODO: also assert the saved method is preselected; the saved PayPal row shows an empty label (block checkout)
						await payPalUi.makePayment( {
							merchant,
							payment: { ...payment, isVaulted: true },
						} );
					} else {
						await expect(
							payPalUi.payPalGateway(),
							'Assert PayPal is offered'
						).toBeVisible();
						await expect(
							payPalUi.acdcGateway(),
							'Assert Debit & Credit Cards is offered'
						).toBeVisible();
						if ( isAcdc ) {
							// Vaulting is off, so no "Save card" checkbox
							await payPalUi.assertAcdcSaveCheckboxNotAvailable();
						} else {
							// The PayPal login from the parent order is still active: log in again as in a new session
							await renewalCheckout.page
								.context()
								.clearCookies( { domain: /paypal\.com/ } );
						}
						if ( ! isAcdc && ! isClassicCheckout ) {
							await checkout.payPalUi.completePayPalGatewayPayment(
								payment
							);
						} else {
							await payPalUi.makePayment( { merchant, payment } );
						}
					}

					await expect(
						renewalCheckout.page,
						'Assert redirected to order received page'
					).toHaveURL( /order-received/, { timeout: 30_000 } );
					await orderReceived.assertNoErrors();
				} );

				await test.step( 'Assert renewal order and subscription', async () => {
					const renewalOrderIds =
						await wooCommerceApi.getSubscriptionRenewalOrderIds(
							subscriptionId
						);
					expect(
						renewalOrderIds,
						'Assert one renewal order is created'
					).toHaveLength( 1 );
					const renewalOrder = await wooCommerceApi.getOrder(
						renewalOrderIds[ 0 ]
					);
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
					expect(
						renewalOrder.line_items.map( ( item ) => item.name ),
						'Assert renewal order has only the subscription product'
					).toEqual( [ products[ 0 ].name ] );

					const subscription =
						await wooCommerceApi.getSubscription( subscriptionId );
					expect(
						subscription.status,
						'Assert subscription stays active'
					).toBe( 'active' );
					expect(
						Date.parse( subscription.next_payment_date_gmt ),
						'Assert next payment date is later than before'
					).toBeGreaterThan( Date.parse( nextPaymentBefore ) );

					const total = await countTotals( testOrder );
					await customerSubscriptions.visit( subscriptionId );
					await customerSubscriptions.assertRelatedOrders(
						[
							{
								id: parentOrderId,
								status: 'Processing',
								total: total.order,
							},
							{
								id: renewalOrderIds[ 0 ],
								status: 'Processing',
								total: total.order,
							},
						],
						currency
					);
				} );

				if ( isManualRenewal ) {
					await customerPaymentMethods.assertNoSavedMethods();
				}
			}
		);
	} );
};
