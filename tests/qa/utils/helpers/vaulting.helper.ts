/**
 * External dependencies
 */
import { WooCommerceApi } from '@inpsyde/playwright-utils/build';
/**
 * Internal dependencies
 */
import { test, expect } from '..';
import { ShopOrder } from '../../resources';
import { PayPalApi } from '../paypal-api';
import { CustomerPaymentMethods } from '../frontend';

// Customer: a new method gets a vault token at PayPal, and the method is saved once in My Account
export const assertMethodSavedOnce = async (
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
		await customerPaymentMethods.assertSavedOnce( payment );
	} );
};
