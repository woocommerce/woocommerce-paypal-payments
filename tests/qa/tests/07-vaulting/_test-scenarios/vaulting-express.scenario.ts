/**
 * External dependencies
 */
import { WooCommerceApi } from '@inpsyde/playwright-utils/build';
/**
 * Internal dependencies
 */
import {
	PaymentLocation,
	PayPalPaymentDetails,
	ShopOrder,
} from '../../../resources';
import {
	annotateTest,
	assertMethodSavedOnce,
	Checkout,
	ClassicCheckout,
	CustomerAccount,
	expect,
	getTestTitle,
	PayPalApi,
	test,
	waitForTransactionId,
} from '../../../utils';
import { sdkVersion } from '../../../utils/helpers/sdk-version.helper';

// Pays on the given page and checks the order and the vault
export const testVaultingExpress = (
	testOrder: ShopOrder,
	location: PaymentLocation
) => {
	const { customer } = testOrder;

	// Vaulting needs a logged-in buyer (except vaulting subscriptions, not tested here)
	const isGuest = ! customer.username;

	test.describe( () => {
		// SDK v5 is soon deprecated and gets only the existing regression tests
		test.skip(
			sdkVersion() === 'v5',
			'New vaulting tests run on SDK v6 only'
		);

		// Restore customer to remove vaulted payment methods
		test.beforeAll( async ( { utils } ) => {
			if ( ! isGuest ) {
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
				customerPaymentMethods,
				customerAccount,
				wooCommerceApi,
				orderReceived,
				payPalApi,
				wooCommerceOrderEdit,
			} ) => {
				const {
					products,
					payment,
					merchant,
					isPayNowEnabled = true,
				} = testOrder;
				const { title: gatewayTitle, shortcut: gatewayShortcut } =
					payment.gateway;
				const isGuestCard = isGuest && gatewayShortcut === 'acdc';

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
						await test.step( `Complete payment with ${ gatewayTitle } from product page`, async () => {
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
					// payWithGateway clicks the express button for PayPal and fills the card fields for ACDC
					case 'checkoutExpress':
					case 'checkoutGateway':
						await test.step( `Complete payment with ${ gatewayTitle } from checkout`, async () => {
							await checkout.visit();
							await checkout.completeCheckoutDetails( testOrder );
							if ( isGuestCard ) {
								await checkout.payPalUi.assertAcdcSaveCheckboxNotAvailable();
							}
							await checkout.payWithGateway( testOrder );
						} );
						break;
					case 'classicCheckoutGateway':
						await test.step( `Complete payment with ${ gatewayTitle } from classic checkout`, async () => {
							await classicCheckout.visit();
							await classicCheckout.completeCheckoutDetails(
								testOrder
							);
							if ( isGuestCard ) {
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
				let payPalPaymentDetails: PayPalPaymentDetails;

				await test.step( 'Assert order received', async () => {
					await orderReceived.assertOrderDetails( testOrder );
					await orderReceived.assertNoErrors();

					orderId = await orderReceived.getOrderNumber();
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

				await test.step( 'Assert details on order edit page', async () => {
					await wooCommerceOrderEdit.visit( orderId );
					await wooCommerceOrderEdit.assertOrderDetails(
						testOrder,
						payPalPaymentDetails
					);
				} );

				if ( isGuest ) {
					await assertGuestNotVaulted(
						wooCommerceApi,
						payPalApi,
						customerAccount,
						orderId,
						testOrder
					);
				} else {
					await assertMethodSavedOnce(
						wooCommerceApi,
						payPalApi,
						customerPaymentMethods,
						orderId,
						testOrder
					);
				}
			}
		);
	} );
};

// Guest: no account is linked, and optionally nothing is vaulted at PayPal
const assertGuestNotVaulted = async (
	wooCommerceApi: WooCommerceApi,
	payPalApi: PayPalApi,
	customerAccount: CustomerAccount,
	orderId: number,
	testOrder: ShopOrder
) => {
	const order = await wooCommerceApi.getOrder( orderId );

	await test.step( 'Assert guest stays logged out and no account is created', async () => {
		expect(
			order.customer_id,
			'Assert no customer account is linked to the order'
		).toBe( 0 );
		expect(
			await wooCommerceApi.getCustomerByEmail( order.billing.email ),
			'Assert no customer account exists with the guest email'
		).toHaveLength( 0 );

		await customerAccount.visit();
		await expect(
			customerAccount.loginForm(),
			'Assert My Account shows the login form for the guest'
		).toBeVisible();
	} );

	// Same create-order filter on every page, so only a few tests ask PayPal
	if ( testOrder.isVaultTokenChecked ) {
		await test.step( 'Assert nothing is vaulted at PayPal', async () => {
			expect(
				await payPalApi.waitForVaultToken( order, testOrder.merchant ),
				'Assert PayPal order has no vault token'
			).toBe( false );
		} );
	}
};
