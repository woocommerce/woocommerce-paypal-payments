/**
 * External dependencies
 */
import { countTotals } from '@inpsyde/playwright-utils/build';
/**
 * Internal dependencies
 */
import { PayPalPaymentDetails, ShopOrder } from '../../../resources';
import { annotateVisitor, expect, test } from '../../../utils';

export const testSubscriptionRenewal = ( testOrder: ShopOrder ) => {
	const { title, payment, products, customer, merchant, currency } =
		testOrder;

	test.describe( () => {
		// Restore customer and his storage state to remove vaulted payment methods.
		// Placed in beforeAll for each test to be able to use storate state in a test.
		test.beforeAll( async ( { utils } ) => {
			await utils.restoreCustomer( customer );
		} );

		test(
			title,
			annotateVisitor( customer ),
			async ( {
				utils,
				classicCheckout,
				orderReceived,
				customerSubscriptions,
				wooCommerceApi,
				payPalApi,
				pcpApi,
				wooCommerceOrderEdit,
				wooCommerceSubscriptionEdit,
			} ) => {
				test.fixme(
					products[ 0 ].name.includes( 'Free trial'),
					'For free trial subscriptions the vaulting component is not displayed',
				)
				test.setTimeout( 2.5 * 60_000 );
				const { title: gatewayTitle } = payment.gateway;
				
				await test.step( `Add product(s) to the cart`, async () => {
					await utils.fillVisitorsCart( products );
				} );

				await test.step( `Visit Checkout, make payment with ${ gatewayTitle }`, async () => {
					await classicCheckout.visit();
					await classicCheckout.completeCheckoutDetails( testOrder );
					await classicCheckout.payPalUi.makePayment( {
						merchant,
						payment,
						isPayPalSubscription: payment.isPayPalSubscription,
					} );
				} );
					
				let orderId: number;
				let subscriptionId: number;
				let subscriptionJson: WooCommerce.Subscription;
				let payPalPaymentDetails: PayPalPaymentDetails = {};

				await test.step( `Assert order received`, async () => {
					await orderReceived.assertOrderDetails( testOrder );
					await orderReceived.assertNoErrors();

					orderId = await orderReceived.getOrderNumber();				
					const transactionId =
						( await wooCommerceApi.getOrder( orderId ) ).transaction_id;
					subscriptionId =
						await orderReceived.getSubscriptionNumber();
					subscriptionJson =
						await wooCommerceApi.getSubscription( subscriptionId );

					if (
						! ( await pcpApi.isPayPalSubscription( subscriptionJson ) )
					) {
						payPalPaymentDetails = await payPalApi.getPayPalPaymentDetails(
							transactionId,
							testOrder,
						);

						if( payPalPaymentDetails.amount !== '0' ) { // can be 0 for free trial or free orders
							await orderReceived.assertTotalEqualsPayPalTotal(
								payPalPaymentDetails.amount,
								testOrder.currency
							);
						}
					}
				} );

				let relatedParentOrder;
				let relatedSubscription;
				let relatedRenewalOrders = [];
				const total = await countTotals( testOrder );

				await test.step( `Assert details on order edit page`, async () => {
					relatedParentOrder = {
						id: orderId,
						relationship: 'Parent Order',
						status: 'Processing',
						total: total.order,
					};

					relatedSubscription = {
						id: subscriptionId,
						relationship: 'Subscription',
						status: 'Active',
						total: total.order,
					};

					await wooCommerceOrderEdit.visit( orderId );
					await wooCommerceOrderEdit.assertOrderDetails(
						testOrder,
						payPalPaymentDetails,
					);
					await wooCommerceOrderEdit.assertRelatedOrders(
						[ relatedSubscription ],
						currency
					);
				} );

				await test.step( `Assert details on subscription edit page`, async () => {
					await wooCommerceSubscriptionEdit.visit( subscriptionId );
					await wooCommerceSubscriptionEdit.assertSubscriptionDetails(
						testOrder
					);
					await wooCommerceSubscriptionEdit.assertRelatedOrders(
						[ relatedParentOrder ],
						currency
					);
				} );

				await test.step( `Subscription renewal`, async () => {
					if ( await pcpApi.isPayPalSubscription( subscriptionJson ) ) {
						await pcpApi.triggerPayPalSubscriptionRenewal(
							subscriptionId
						);
					} else {
						// TODO(PCP-6991): PayPal lists a new vault token only seconds after checkout; revisit after PayPal feedback.
						if (
							! ( await payPalApi.waitForVaultToken(
								await wooCommerceApi.getOrder( orderId ),
								merchant
							) )
						) {
							// No vault data (a free trial vaults without a PayPal order): give PayPal time to list the token.
							await new Promise( ( resolve ) =>
								setTimeout( resolve, 30_000 )
							);
						}
						await wooCommerceSubscriptionEdit.triggerSubscriptionRenewal(
							subscriptionId
						);
					}
					const renewalOrderIds =
						await wooCommerceApi.getSubscriptionRenewalOrderIds(
							subscriptionId
						);
					await expect(
						renewalOrderIds,
						'Assert one renewal order is created'
					).toHaveLength( 1 );

					// The renewal order notes carry the payment result which the order edit assertions don't show.
					for ( const id of renewalOrderIds ) {
						const notes = await wooCommerceApi.getOrderNotes( id );
						await test.info().attach( `renewal-notes-${ id }`, {
							body: JSON.stringify( notes, null, 2 ),
							contentType: 'application/json',
						} );
					}

					for ( const renewalOrderId of renewalOrderIds ) {
						relatedRenewalOrders.push( {
							id: renewalOrderId,
							relationship: 'Renewal Order',
							status: 'Processing',
							total: total.order,
						} );
					}
				} );

				await test.step( `Assert related orders on order edit page`, async () => {
					await wooCommerceOrderEdit.visit( orderId );
					await wooCommerceOrderEdit.assertRelatedOrders(
						[ relatedSubscription, ...relatedRenewalOrders ],
						currency
					);
				} );

				await test.step( `Assert related orders on subscription edit page`, async () => {
					await wooCommerceSubscriptionEdit.visit( subscriptionId );
					await wooCommerceSubscriptionEdit.assertRelatedOrders(
						[ relatedParentOrder, ...relatedRenewalOrders ],
						currency
					);
				} );

				await test.step( `Assert related orders on customer subscription page`, async () => {
					await customerSubscriptions.visit( subscriptionId );
					await customerSubscriptions.assertRelatedOrders(
						[ relatedParentOrder, ...relatedRenewalOrders ],
						currency
					);
				} );
			}
		);
	} );
};

export const testFreeTrialSubscriptionRenewal = ( testOrder: ShopOrder ) => {
	const { title, payment, products, customer, currency, merchant } =
		testOrder;

	test.describe( () => {
		// Restore customer and his storage state to remove vaulted payment methods.
		// Placed in beforeAll for each test to be able to use storate state in a test.
		test.beforeAll( async ( { utils } ) => {
			await utils.restoreCustomer( customer );
		} );

		test(
			title,
			annotateVisitor( customer ),
			async ( {
				utils,
				classicCheckout,
				orderReceived,
				customerSubscriptions,
				wooCommerceApi,
				payPalApi,
				pcpApi,
				wooCommerceOrderEdit,
				wooCommerceSubscriptionEdit,
			} ) => {
				test.setTimeout( 2 * 60_000 );
				// Precondition: purchase test subscription
				await utils.fillVisitorsCart( products );
				await classicCheckout.visit();
				await classicCheckout.completeCheckoutDetails( testOrder );
				await classicCheckout.payPalUi.makePayment( {
					merchant,
					payment,
					isPayPalSubscription: payment.isPayPalSubscription,
				} );
				await orderReceived.assertOrderDetails( testOrder );

				const orderId = await orderReceived.getOrderNumber();
				const subscriptionId =
					await orderReceived.getSubscriptionNumber();
				const subscriptionJson =
					await wooCommerceApi.getSubscription( subscriptionId );

				const freeTrialTotal = await countTotals( testOrder );
				// Assert free-trial test order with 0 price and shipping
				await wooCommerceOrderEdit.visit( orderId );
				await wooCommerceOrderEdit.assertOrderDetails( testOrder );

				// For free-trial subscription product set trial length = 0 so for renewal order it's not counted as 0 price
				testOrder.products[ 0 ] = await setSubscriptionTrialLength(
					products[ 0 ],
					'0'
				);
				// Count order totals for subscription and upcoming renewal orders
				const total = await countTotals( testOrder );

				const relatedParentOrder = {
					id: orderId,
					relationship: 'Parent Order',
					status: 'Processing',
					total: freeTrialTotal.order,
				};

				const relatedSubscription = {
					id: subscriptionId,
					relationship: 'Subscription',
					status: 'Active',
					total: total.order,
				};
				await wooCommerceOrderEdit.assertRelatedOrders(
					[ relatedSubscription ],
					currency
				);

				await wooCommerceSubscriptionEdit.visit( subscriptionId );
				await wooCommerceSubscriptionEdit.assertSubscriptionDetails(
					testOrder
				);
				await wooCommerceSubscriptionEdit.assertRelatedOrders(
					[ relatedParentOrder ],
					currency
				);

				// Subscription renewal
				if ( await pcpApi.isPayPalSubscription( subscriptionJson ) ) {
					await pcpApi.triggerPayPalSubscriptionRenewal(
						subscriptionId
					);
				} else {
					// TODO(PCP-6991): PayPal lists a new vault token only seconds after checkout; revisit after PayPal feedback.
					if (
						! ( await payPalApi.waitForVaultToken(
							await wooCommerceApi.getOrder( orderId ),
							merchant
						) )
					) {
						// No vault data (a free trial vaults without a PayPal order): give PayPal time to list the token.
						await new Promise( ( resolve ) =>
							setTimeout( resolve, 30_000 )
						);
					}
					await wooCommerceSubscriptionEdit.triggerSubscriptionRenewal(
						subscriptionId
					);
				}
				const renewalOrderIds =
					await wooCommerceApi.getSubscriptionRenewalOrderIds(
						subscriptionId
					);
				await expect(
					renewalOrderIds,
					'Assert one renewal order is created'
				).toHaveLength( 1 );

				const relatedRenewalOrders = [];

				for ( const renewalOrderId of renewalOrderIds ) {
					relatedRenewalOrders.push( {
						id: renewalOrderId,
						relationship: 'Renewal Order',
						status: 'Processing',
						total: total.order,
					} );
				}

				await wooCommerceOrderEdit.visit( orderId );
				await wooCommerceOrderEdit.assertRelatedOrders(
					[ relatedSubscription, ...relatedRenewalOrders ],
					currency
				);

				await wooCommerceSubscriptionEdit.visit( subscriptionId );
				await wooCommerceSubscriptionEdit.assertRelatedOrders(
					[ relatedParentOrder, ...relatedRenewalOrders ],
					currency
				);

				await customerSubscriptions.visit( subscriptionId );
				await customerSubscriptions.assertRelatedOrders(
					[ relatedParentOrder, ...relatedRenewalOrders ],
					currency
				);
			}
		);
	} );
};

const setSubscriptionTrialLength = (
	product: WooCommerce.CreateProduct,
	value = '0'
) => {
	if ( ! product.meta_data ) {
		return product;
	}

	return {
		...product,
		meta_data: product.meta_data.map( ( item ) =>
			item.key === '_subscription_trial_length'
				? { ...item, value }
				: item
		),
	};
};

/**
 * PayPal re-delivers a webhook when the store answers too slowly.
 * A second delivery of the same renewal event must not create a second renewal order.
 *
 * @param testOrder
 */
export const testDuplicateRenewalWebhook = ( testOrder: ShopOrder ) => {
	const { title, payment, products, customer, merchant } = testOrder;

	test.describe( () => {
		test.beforeAll( async ( { utils } ) => {
			await utils.restoreCustomer( customer );
		} );

		test(
			title,
			annotateVisitor( customer ),
			async ( { utils, classicCheckout, orderReceived, pcpApi } ) => {
				test.setTimeout( 3 * 60_000 );
				let subscriptionId: number;

				await test.step( `Buy PayPal subscription`, async () => {
					await utils.fillVisitorsCart( products );
					await classicCheckout.visit();
					await classicCheckout.completeCheckoutDetails( testOrder );
					await classicCheckout.payPalUi.makePayment( {
						merchant,
						payment,
						isPayPalSubscription: payment.isPayPalSubscription,
					} );
					await orderReceived.assertNoErrors();
					subscriptionId = await orderReceived.getSubscriptionNumber();
				} );

				let renewalCount: number;
				// One sale, delivered twice
				const saleId = `SALE-${ subscriptionId }-${ Date.now() }`;

				await test.step( `Trigger one renewal`, async () => {
					await pcpApi.triggerPayPalSubscriptionRenewal(
						subscriptionId,
						saleId
					);
					renewalCount =
						await pcpApi.getSubscriptionRenewalCount( subscriptionId );
					expect( renewalCount, 'Assert one renewal order' ).toBe( 1 );
				} );

				await test.step( `Send the same webhook again`, async () => {
					const response =
						await pcpApi.sendPayPalSubscriptionRenewalWebhook(
							subscriptionId,
							saleId
						);
					expect(
						response.ok(),
						'Assert repeated webhook is accepted'
					).toBeTruthy();

					// Give the store time to (wrongly) create a second renewal order
					await expect
						.poll(
							() =>
								pcpApi.getSubscriptionRenewalCount(
									subscriptionId
								),
							{
								message:
									'Assert repeated webhook creates no second renewal order',
								timeout: 30_000,
								intervals: [ 30_000 ],
							}
						)
						.toBe( renewalCount );
				} );
			}
		);
	} );
};
