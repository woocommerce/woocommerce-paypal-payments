/**
 * Internal dependencies
 */
import { customers, orders, payments, ShopOrder } from '../../../resources';

// One array per spec block (same shop setup), so specs loop without filtering.
// testParameters are the Xray dataset values, in the dataset column order.

const customer = customers.usa;

const savePayPal = { ...payments.payPalVaulting, saveToAccount: true };
const saveAcdc = { ...payments.acdc, saveToAccount: true };

// Dataset columns: page, paymentMethod
// Replaces PCP-5389, PCP-3234 and PCP-1204
const titlePcp5382 =
	'PCP-5382 | Vaulting - Transaction - Payment via gateway - USA - Customer - No saved method @Critical @Smoke';

/**
 * vaulting-checkout.spec.ts: block pages
 */

const checkoutGatewayData: ShopOrder[] = [
	{
		title: titlePcp5382,
		testParameters: { page: 'Checkout', paymentMethod: 'PayPal' },
		...orders.default,
		payment: savePayPal,
		customer,
	},
	{
		title: titlePcp5382,
		testParameters: { page: 'Checkout', paymentMethod: 'ACDC' },
		...orders.default,
		payment: saveAcdc,
		customer,
	},
];

/**
 * vaulting-classic-checkout.spec.ts: classic pages
 */

const classicCheckoutGatewayData: ShopOrder[] = [
	{
		title: titlePcp5382,
		testParameters: { page: 'Classic checkout', paymentMethod: 'PayPal' },
		...orders.default,
		payment: savePayPal,
		customer,
	},
	{
		title: titlePcp5382,
		testParameters: { page: 'Classic checkout', paymentMethod: 'ACDC' },
		...orders.default,
		payment: saveAcdc,
		customer,
	},
];

export const vaultingGateway = {
	checkoutGatewayData,
	classicCheckoutGatewayData,
};
