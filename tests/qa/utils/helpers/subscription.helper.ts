/**
 * External dependencies
 */
import { WooCommerceApi } from '@inpsyde/playwright-utils/build';
/**
 * Internal dependencies
 */
import { test, expect } from '..';
import { ShopOrder } from '../../resources';
import { CustomerAccount } from '../frontend';

// Guest: the payment creates an account and logs the buyer in. Returns the account as order customer.
export const assertGuestAccountCreated = async (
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
