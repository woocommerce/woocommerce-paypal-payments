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
	Cart,
	Checkout,
	ClassicCart,
	ClassicCheckout,
	CustomerAccount,
	CustomerPaymentMethods,
	expect,
	getTestTitle,
	PayPalApi,
	Product,
	Shop,
	test,
	Utils,
	waitForTransactionId,
} from '../../../utils';
import { sdkVersion } from '../../../utils/helpers/sdk-version.helper';
import {
	assertPaymentBlockedBeforeVariationSelected,
	assertPaymentEnabledAfterVariationSelected,
	getTestedGatewayButton,
} from '../../05-transactions/_test-scenarios/product.scenario';

export type ExpressLocation =
	| 'product'
	| 'cart'
	| 'classicCart'
	| 'miniCart'
	| 'checkout'
	| 'classicCheckout';

// Pays on the given page and checks the order and the vault
export const testVaultingExpress = (
	testOrder: ShopOrder,
	location: ExpressLocation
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
				if ( ! isGuest ) {
					await assertPaymentMethodsBefore(
						customerPaymentMethods,
						testOrder
					);
				}

				switch ( location ) {
					case 'product':
						await payOnProduct( product, checkout, testOrder );
						break;
					case 'cart':
						await payOnCart( utils, cart, checkout, testOrder );
						break;
					case 'miniCart':
						await payOnMiniCart(
							utils,
							shop,
							checkout,
							classicCheckout,
							testOrder
						);
						break;
					case 'classicCart':
						await payOnClassicCart(
							utils,
							classicCart,
							classicCheckout,
							testOrder
						);
						break;
					case 'checkout':
						await payOnCheckout( utils, checkout, testOrder );
						break;
					case 'classicCheckout':
						await payOnClassicCheckout(
							utils,
							classicCheckout,
							testOrder
						);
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

// Precondition: a saved method for "saved method" tests, none otherwise
const assertPaymentMethodsBefore = async (
	customerPaymentMethods: CustomerPaymentMethods,
	testOrder: ShopOrder
) => {
	const { payment } = testOrder;
	await test.step( 'Precondition: payment methods in My Account', async () => {
		await customerPaymentMethods.visit();
		if ( payment.isVaulted ) {
			await customerPaymentMethods.savePaymentMethod( payment );
			return;
		}
		await expect(
			customerPaymentMethods.noSavedMethodsMessage(),
			'Assert no saved payment methods message is visible'
		).toBeVisible();
	} );
};

// Product page. Pay Now off: the order is placed on block checkout
const payOnProduct = async (
	product: Product,
	checkout: Checkout,
	testOrder: ShopOrder
) => {
	const { products, payment, merchant, isPayNowEnabled = true } = testOrder;
	const { type: productType, variationToSelect, slug } = products[ 0 ];
	const { title: gatewayTitle, shortcut: gatewayShortcut } = payment.gateway;

	await test.step( `Visit product page and assert ${ gatewayTitle } button visibility`, async () => {
		await product.visit( slug );
		await expect(
			getTestedGatewayButton( product, gatewayShortcut ),
			`Assert ${ gatewayTitle } button is visible on product page`
		).toBeVisible();
	} );

	if ( productType === 'variable' && variationToSelect ) {
		await assertPaymentBlockedBeforeVariationSelected(
			product,
			gatewayTitle,
			gatewayShortcut
		);
		await assertPaymentEnabledAfterVariationSelected(
			product,
			gatewayTitle,
			gatewayShortcut,
			variationToSelect
		);
	}

	await test.step( `Complete payment with ${ gatewayTitle }`, async () => {
		await product.payPalUi.makePayment( {
			merchant,
			payment,
			isPayNowEnabled,
		} );
		if ( ! isPayNowEnabled ) {
			await checkout.completeOrderFromProduct( testOrder );
		}
	} );
};

// Block cart. Pay Now off: the order is placed on block checkout
const payOnCart = async (
	utils: Utils,
	cart: Cart,
	checkout: Checkout,
	testOrder: ShopOrder
) => {
	const {
		products,
		payment,
		merchant,
		shipping,
		isPayNowEnabled = true,
	} = testOrder;

	await test.step( 'Add product(s) to the cart', async () => {
		await utils.fillVisitorsCart( products );
	} );

	await test.step( `Complete payment with ${ payment.gateway.title } from cart`, async () => {
		await cart.visit();
		// A single shipping rate has no radio on the block cart
		for ( const radio of await cart
			.shippingMethodRadio( shipping.settings.title )
			.all() ) {
			await radio.click();
		}
		await cart.payPalUi.makePayment( {
			merchant,
			payment,
			isPayNowEnabled,
		} );
		if ( ! isPayNowEnabled ) {
			await checkout.completeOrderFromProduct( testOrder );
		}
	} );
};

// Mini cart. Pay Now off: the order is placed on the checkout page set in WooCommerce
const payOnMiniCart = async (
	utils: Utils,
	shop: Shop,
	checkout: Checkout,
	classicCheckout: ClassicCheckout,
	testOrder: ShopOrder
) => {
	const { products, payment, isPayNowEnabled = true } = testOrder;

	await test.step( 'Add product(s) to the cart', async () => {
		await utils.fillVisitorsCart( products );
	} );

	await test.step( `Complete payment with ${ payment.gateway.title } from mini cart`, async () => {
		// Shop page has no other PayPal buttons
		await shop.visit();
		// Storefront opens the mini cart on hover
		await shop.minicartContainer().hover();
		await shop.payPalUi.makeMiniCartPayment( { payment, isPayNowEnabled } );
		if ( ! isPayNowEnabled ) {
			const reviewCheckout = shop.payPalUi.isClassicCheckoutPage()
				? classicCheckout
				: checkout;
			await reviewCheckout.completeOrderFromProduct( testOrder );
		}
	} );
};

// Classic cart. Pay Now off: the order is placed on classic checkout
const payOnClassicCart = async (
	utils: Utils,
	classicCart: ClassicCart,
	classicCheckout: ClassicCheckout,
	testOrder: ShopOrder
) => {
	const {
		products,
		payment,
		merchant,
		shipping,
		isPayNowEnabled = true,
	} = testOrder;

	await test.step( 'Add product(s) to the cart', async () => {
		await utils.fillVisitorsCart( products );
	} );

	await test.step( `Complete payment with ${ payment.gateway.title } from classic cart`, async () => {
		await classicCart.visit();
		await classicCart.selectShippingMethod( shipping.settings.title );
		await classicCart.payPalUi.makePayment( {
			merchant,
			payment,
			isPayNowEnabled,
		} );
		if ( ! isPayNowEnabled ) {
			await classicCheckout.completeOrderFromProduct( testOrder );
		}
	} );
};

// Block checkout: express PayPal button, or card fields for ACDC
const payOnCheckout = async (
	utils: Utils,
	checkout: Checkout,
	testOrder: ShopOrder
) => {
	const {
		products,
		payment,
		merchant,
		customer,
		isPayNowEnabled = true,
	} = testOrder;
	const { title: gatewayTitle, shortcut: gatewayShortcut } = payment.gateway;
	const isGuestCard = ! customer.username && gatewayShortcut === 'acdc';

	await test.step( 'Add product(s) to the cart', async () => {
		await utils.fillVisitorsCart( products );
	} );

	await test.step( `Complete payment with ${ gatewayTitle } from checkout`, async () => {
		await checkout.visit();
		await checkout.completeCheckoutDetails( testOrder );
		if ( payment.isVaulted ) {
			// Express button; the gateway list is covered by PCP-2051
			await checkout.payPalUi.completePayPalVaultedPopupPayment();
			if ( ! isPayNowEnabled ) {
				await checkout.payPalUi.assertReturnedToReview( gatewayTitle );
			}
		} else {
			if ( isGuestCard ) {
				await checkout.payPalUi.assertAcdcSaveCheckboxNotAvailable();
			}
			await checkout.payPalUi.makePayment( {
				merchant,
				payment,
				isPayNowEnabled,
			} );
		}
		if ( ! isPayNowEnabled ) {
			await checkout.placeOrder();
		}
	} );
};

// Classic checkout: payment method list
const payOnClassicCheckout = async (
	utils: Utils,
	classicCheckout: ClassicCheckout,
	testOrder: ShopOrder
) => {
	const { products, payment, merchant, customer } = testOrder;
	const isGuestCard =
		! customer.username && payment.gateway.shortcut === 'acdc';

	await test.step( 'Add product(s) to the cart', async () => {
		await utils.fillVisitorsCart( products );
	} );

	await test.step( `Complete payment with ${ payment.gateway.title } from classic checkout`, async () => {
		await classicCheckout.visit();
		await classicCheckout.completeCheckoutDetails( testOrder );
		if ( isGuestCard ) {
			await classicCheckout.payPalUi.assertAcdcSaveCheckboxNotAvailable();
		}
		await classicCheckout.payPalUi.makePayment( { merchant, payment } );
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

// Customer: a new method gets a vault token, and the method is saved once in My Account
const assertMethodSavedOnce = async (
	wooCommerceApi: WooCommerceApi,
	payPalApi: PayPalApi,
	customerPaymentMethods: CustomerPaymentMethods,
	orderId: number,
	testOrder: ShopOrder
) => {
	const { payment, merchant } = testOrder;

	if ( ! payment.isVaulted ) {
		await test.step( 'Assert vault token is created at PayPal', async () => {
			const order = await wooCommerceApi.getOrder( orderId );
			expect(
				await payPalApi.waitForVaultToken( order, merchant ),
				'Assert PayPal order has a vault token'
			).toBe( true );
		} );
	}

	await test.step( 'Assert payment method is saved once in My Account', async () => {
		await customerPaymentMethods.visit();
		await customerPaymentMethods.assertIsSavedPaymentMethod( payment );
		await expect(
			customerPaymentMethods.savedPaymentMethodRow(
				await customerPaymentMethods.getSavedPaymentMethodText(
					payment
				)
			),
			'Assert payment method is saved only once'
		).toHaveCount( 1 );
	} );
};
