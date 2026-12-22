/**
 * Internal dependencies
 */
import {
	customers,
	guests,
	orders,
	payments,
	products,
	ShopOrder,
} from '../../../resources';

// Vaulting mode, normal subscription bought with the PayPal express button.
// One array per spec block (same shop setup), so specs loop without filtering.
// testParameters are the Xray dataset values, in the dataset column order.

const customer = customers.usa;
const guest = guests.usa;

const subscriptionOrder = {
	...orders.default,
	payment: payments.payPalSubscription,
	products: [ products.subscription100 ],
};

// Dataset columns: page, customerType
// TODO: subscription paid with a saved PayPal account (needs a new Xray test)
// TODO: free trial and PayPal subscription mode on these pages: on hold until the
// subscription button rework (Niklas, 2026-12-08), Xray PCP-4909, PCP-4912
// TODO: variable subscription (no product in the test resources yet)
const titlePcp1495 =
	'PCP-1495 | Vaulting subscription - Transaction - Express - Pay Now Enabled';

// Dataset columns: page, customerType
const titlePcp5473 =
	'PCP-5473 | Vaulting subscription - Transaction - Express - Pay Now Disabled';

/**
 * subscription-express.spec.ts: block pages
 */

const productPayNowOnData: ShopOrder[] = [
	{
		title: titlePcp1495,
		testParameters: { page: 'Product', customerType: 'Guest' },
		...subscriptionOrder,
		customer: guest,
	},
	{
		title: titlePcp1495,
		testParameters: { page: 'Product', customerType: 'Customer' },
		...subscriptionOrder,
		customer,
	},
];

const cartPayNowOnData: ShopOrder[] = [
	{
		title: titlePcp1495,
		testParameters: { page: 'Cart', customerType: 'Guest' },
		...subscriptionOrder,
		customer: guest,
	},
	{
		title: titlePcp1495,
		testParameters: { page: 'Cart', customerType: 'Customer' },
		...subscriptionOrder,
		customer,
	},
];

const miniCartPayNowOnData: ShopOrder[] = [
	{
		title: titlePcp1495,
		testParameters: { page: 'Mini cart', customerType: 'Guest' },
		...subscriptionOrder,
		customer: guest,
	},
	{
		title: titlePcp1495,
		testParameters: { page: 'Mini cart', customerType: 'Customer' },
		...subscriptionOrder,
		customer,
	},
];

const productPayNowOffData: ShopOrder[] = [
	{
		title: titlePcp5473,
		knownBug: 'PCP-7294',
		testParameters: { page: 'Product', customerType: 'Guest' },
		...subscriptionOrder,
		customer: guest,
		isPayNowEnabled: false,
	},
	{
		title: titlePcp5473,
		knownBug: 'PCP-7294',
		testParameters: { page: 'Product', customerType: 'Customer' },
		...subscriptionOrder,
		customer,
		isPayNowEnabled: false,
	},
];

const cartPayNowOffData: ShopOrder[] = [
	{
		title: titlePcp5473,
		knownBug: 'PCP-7294',
		testParameters: { page: 'Cart', customerType: 'Guest' },
		...subscriptionOrder,
		customer: guest,
		isPayNowEnabled: false,
	},
	{
		title: titlePcp5473,
		knownBug: 'PCP-7294',
		testParameters: { page: 'Cart', customerType: 'Customer' },
		...subscriptionOrder,
		customer,
		isPayNowEnabled: false,
	},
];

const miniCartPayNowOffData: ShopOrder[] = [
	{
		title: titlePcp5473,
		knownBug: 'PCP-7294',
		testParameters: { page: 'Mini cart', customerType: 'Guest' },
		...subscriptionOrder,
		customer: guest,
		isPayNowEnabled: false,
	},
	{
		title: titlePcp5473,
		knownBug: 'PCP-7294',
		testParameters: { page: 'Mini cart', customerType: 'Customer' },
		...subscriptionOrder,
		customer,
		isPayNowEnabled: false,
	},
];

/**
 * subscription-classic-checkout.spec.ts: classic pages
 */

const classicCartPayNowOnData: ShopOrder[] = [
	{
		title: titlePcp1495,
		testParameters: { page: 'Classic cart', customerType: 'Guest' },
		...subscriptionOrder,
		customer: guest,
	},
	{
		title: titlePcp1495,
		testParameters: { page: 'Classic cart', customerType: 'Customer' },
		...subscriptionOrder,
		customer,
	},
];

const classicCartPayNowOffData: ShopOrder[] = [
	{
		title: titlePcp5473,
		knownBug: 'PCP-7294',
		testParameters: { page: 'Classic cart', customerType: 'Guest' },
		...subscriptionOrder,
		customer: guest,
		isPayNowEnabled: false,
	},
	{
		title: titlePcp5473,
		knownBug: 'PCP-7294',
		testParameters: { page: 'Classic cart', customerType: 'Customer' },
		...subscriptionOrder,
		customer,
		isPayNowEnabled: false,
	},
];

export const subscriptionExpress = {
	productPayNowOnData,
	cartPayNowOnData,
	miniCartPayNowOnData,
	productPayNowOffData,
	cartPayNowOffData,
	miniCartPayNowOffData,
	classicCartPayNowOnData,
	classicCartPayNowOffData,
};
