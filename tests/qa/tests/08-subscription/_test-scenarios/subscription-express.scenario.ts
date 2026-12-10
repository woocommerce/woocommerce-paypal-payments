/**
 * External dependencies
 */
import { WooCommerceApi } from '@inpsyde/playwright-utils/build';
/**
 * Internal dependencies
 */
import { PayPalPaymentDetails, ShopOrder } from '../../../resources';
import {
	annotateTest,
	assertMethodSavedOnce,
	Checkout,
	ClassicCheckout,
	CustomerAccount,
	CustomerSubscriptions,
	expect,
	getTestTitle,
	test,
	waitForTransactionId,
} from '../../../utils';
import { sdkVersion } from '../../../utils/helpers/sdk-version.helper';

export type SubscriptionExpressLocation =
	'product' | 'cart' | 'miniCart' | 'classicCart';

// Vaulting mode: buys a subscription with the express button and checks the subscription and the vault
export const testSubscriptionExpress = (
	testOrder: ShopOrder,
	location: SubscriptionExpressLocation
) => {
	const { customer, payment } = testOrder;
	const isGuest = ! customer.username;

	test.describe( () => {
		// SDK v5 is soon deprecated and gets only the existing regression tests
		test.skip(
			sdkVersion() === 'v5',
			'New subscription tests run on SDK v6 only'
		);

		// Known product issue for guests with Pay Now on, no bug ticket yet. Skipped as agreed with the developers on Slack
		test.fixme(
			isGuest && ( testOrder.isPayNowEnabled ?? true ),
			'Guest, Pay Now on: approve order fails with "Invalid subscription customer_id"'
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
				// Removes saved payment methods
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
				wooCommerceOrderEdit,
			} ) => {
				const { products, isPayNowEnabled = true } = testOrder;
				const gatewayTitle = payment.gateway.title;

				// Pay Now off: the express flow ends on checkout, where the order is placed
				const placeOrderIfPayNowOff = async (
					reviewCheckout: Checkout | ClassicCheckout
				) => {
					if ( ! isPayNowEnabled ) {
						await reviewCheckout.completeOrderFromProduct(
							testOrder
						);
					}
				};

				if ( ! isGuest ) {
					await test.step( 'Precondition: payment methods in My Account', async () => {
						await customerPaymentMethods.prepareSavedMethods(
							payment
						);
					} );
				}

				if ( location !== 'product' ) {
					await test.step( 'Add product(s) to the cart', async () => {
						await utils.fillVisitorsCart( products );
					} );
				}

				switch ( location ) {
					case 'product':
						await test.step( `Complete payment with ${ gatewayTitle }`, async () => {
							await product.visit( products[ 0 ].slug );
							await product.payWithExpressButton( testOrder );
							await placeOrderIfPayNowOff( checkout );
						} );
						break;
					case 'cart':
						await test.step( `Complete payment with ${ gatewayTitle } from cart`, async () => {
							await cart.visit();
							await cart.payWithExpressButton( testOrder );
							await placeOrderIfPayNowOff( checkout );
						} );
						break;
					case 'miniCart':
						await test.step( `Complete payment with ${ gatewayTitle } from mini cart`, async () => {
							// Shop page has no other PayPal buttons
							await shop.visit();
							await shop.payWithMiniCart( testOrder );
							// Mini cart returns to the checkout page set in WooCommerce
							await placeOrderIfPayNowOff(
								shop.payPalUi.isClassicCheckoutPage()
									? classicCheckout
									: checkout
							);
						} );
						break;
					case 'classicCart':
						await test.step( `Complete payment with ${ gatewayTitle } from classic cart`, async () => {
							await classicCart.visit();
							await classicCart.payWithExpressButton( testOrder );
							await placeOrderIfPayNowOff( classicCheckout );
						} );
						break;
				}

				let orderId: number;
				let subscriptionId: number;
				let payPalPaymentDetails: PayPalPaymentDetails;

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
					payPalPaymentDetails =
						await payPalApi.getPayPalPaymentDetails(
							transactionId,
							testOrder
						);
					await orderReceived.assertTotalEqualsPayPalTotal(
						payPalPaymentDetails.amount,
						testOrder.currency
					);
				} );

				// Guest: the order belongs to the account created by the payment
				const orderCustomer = isGuest
					? await assertGuestAccountCreated(
							wooCommerceApi,
							customerAccount,
							orderId,
							testOrder
						)
					: customer;

				await test.step( 'Assert details on order edit page', async () => {
					await wooCommerceOrderEdit.visit( orderId );
					await wooCommerceOrderEdit.assertOrderDetails(
						{ ...testOrder, customer: orderCustomer },
						payPalPaymentDetails
					);
				} );

				await assertSubscriptionActive(
					wooCommerceApi,
					customerSubscriptions,
					subscriptionId,
					testOrder
				);

				await assertMethodSavedOnce(
					wooCommerceApi,
					payPalApi,
					customerPaymentMethods,
					orderId,
					testOrder
				);
			}
		);
	} );
};

// Guest: the payment creates an account and logs the buyer in. Returns the account as order customer.
const assertGuestAccountCreated = async (
	wooCommerceApi: WooCommerceApi,
	customerAccount: CustomerAccount,
	orderId: number,
	testOrder: ShopOrder
): Promise< ShopOrder[ 'customer' ] > => {
	const { customer, payment } = testOrder;

	return await test.step( 'Assert customer account is created and buyer is logged in', async () => {
		const order = await wooCommerceApi.getOrder( orderId );
		expect(
			order.customer_id,
			'Assert a customer account is linked to the order'
		).toBeGreaterThan( 0 );

		// The account email is the checkout email or the PayPal email, depending on the page
		const emails = [
			customer.email,
			payment.payPalAccount?.email,
			order.billing?.email,
		].filter( Boolean );
		const found = await Promise.all(
			emails.map( ( email ) =>
				wooCommerceApi.getCustomerByEmail( email )
			)
		);
		const account = found
			.flat()
			.find( ( { id } ) => id === order.customer_id );
		expect(
			account,
			'Assert the linked account is found by the checkout or PayPal email'
		).toBeDefined();

		await customerAccount.visit();
		await expect(
			customerAccount.logoutButton(),
			'Assert buyer is logged in to My Account'
		).toBeVisible();

		return {
			...customer,
			username: account.username,
			email: account.email,
		};
	} );
};

// Subscription is active and paid with the tested gateway
const assertSubscriptionActive = async (
	wooCommerceApi: WooCommerceApi,
	customerSubscriptions: CustomerSubscriptions,
	subscriptionId: number,
	testOrder: ShopOrder
) => {
	const { title: gatewayTitle } = testOrder.payment.gateway;

	await test.step( 'Assert subscription is active', async () => {
		const subscription =
			await wooCommerceApi.getSubscription( subscriptionId );
		expect(
			subscription.status,
			'Assert subscription status is active'
		).toBe( 'active' );

		await customerSubscriptions.visit( subscriptionId );
		await customerSubscriptions.assertUrl( subscriptionId );
		await expect(
			customerSubscriptions.paymentMethod(),
			`Assert subscription payment method is ${ gatewayTitle }`
		).toHaveText( new RegExp( gatewayTitle ) );
	} );
};
