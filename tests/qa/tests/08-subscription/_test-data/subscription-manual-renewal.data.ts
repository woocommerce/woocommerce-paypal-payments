/**
 * Internal dependencies
 */
import {
	customers,
	guests,
	merchants,
	orders,
	payments,
	products,
	ShopOrder,
} from '../../../resources';

// Accept Manual Renewals on, vaulting off: a subscription is paid as a one-time order.
// One array per spec block (same shop setup), so specs loop without filtering.

const customer = customers.usa;
const guest = guests.usa;

const subscriptionOrder = {
	...orders.default,
	merchant: merchants.usa,
	products: [ products.subscription100 ],
	currency: process.env.WC_DEFAULT_CURRENCY,
};

// Dataset columns: page
const titlePcp7287 =
	'PCP-7287 | WC subscription - Transaction - Express - Pay Now Enabled - Manual renewals enabled - Customer';

// Dataset columns: page. A guest has no account before payment, so the order is placed on Checkout
const titlePcp6848 =
	'PCP-6848 | WC subscription - Transaction - Express - Pay Now Enabled - Manual renewals enabled - Guest';

// Dataset columns: page, customerType
const titlePcp7288 =
	'PCP-7288 | WC subscription - Transaction - Express - Pay Now Disabled - Manual renewals enabled';

// Dataset columns: page, paymentMethod, customerType
const titlePcp7289 =
	'PCP-7289 | WC subscription - Transaction - Payment via gateway - Manual renewals enabled';

// Dataset columns: paymentMethod (pays the renewal order; the parent order is paid with PayPal on Checkout)
const titlePcp6843 =
	'PCP-6843 | WC subscription - Transaction - Customer - Manual renewal from My Account';

// Dataset columns: paymentMethod, page (pays the early renewal; the parent order is paid with PayPal)
// TODO: PayPal Subscriptions mode shows no "Renew now" button (negative test, after the PayPal Subscriptions mode rework)
const titlePcp2586 =
	'PCP-2586 | WC subscription - Transaction - Customer - Renew now from My Account';

/**
 * Block pages
 */

const productPayNowOnData: ShopOrder[] = [
	{
		title: titlePcp6848,
		testParameters: { page: 'Product' },
		...subscriptionOrder,
		payment: payments.payPalSubscription,
		customer: guest,
	},
	{
		title: titlePcp7287,
		testParameters: { page: 'Product' },
		...subscriptionOrder,
		payment: payments.payPalSubscription,
		customer,
	},
];

const cartPayNowOnData: ShopOrder[] = [
	{
		title: titlePcp6848,
		testParameters: { page: 'Cart' },
		...subscriptionOrder,
		payment: payments.payPalSubscription,
		customer: guest,
	},
	{
		title: titlePcp7287,
		testParameters: { page: 'Cart' },
		...subscriptionOrder,
		payment: payments.payPalSubscription,
		customer,
	},
];

const miniCartPayNowOnData: ShopOrder[] = [
	{
		title: titlePcp6848,
		testParameters: { page: 'Mini cart' },
		...subscriptionOrder,
		payment: payments.payPalSubscription,
		customer: guest,
	},
	{
		title: titlePcp7287,
		testParameters: { page: 'Mini cart' },
		...subscriptionOrder,
		payment: payments.payPalSubscription,
		customer,
	},
];

const checkoutExpressPayNowOnData: ShopOrder[] = [
	{
		title: titlePcp6848,
		testParameters: { page: 'Checkout' },
		...subscriptionOrder,
		payment: payments.payPalSubscription,
		customer: guest,
	},
	{
		title: titlePcp7287,
		testParameters: { page: 'Checkout' },
		...subscriptionOrder,
		payment: payments.payPalSubscription,
		customer,
	},
];

const productPayNowOffData: ShopOrder[] = [
	{
		title: titlePcp7288,
		testParameters: { page: 'Product', customerType: 'Guest' },
		...subscriptionOrder,
		payment: payments.payPalSubscription,
		customer: guest,
		isPayNowEnabled: false,
	},
	{
		title: titlePcp7288,
		testParameters: { page: 'Product', customerType: 'Customer' },
		...subscriptionOrder,
		payment: payments.payPalSubscription,
		customer,
		isPayNowEnabled: false,
	},
];

const cartPayNowOffData: ShopOrder[] = [
	{
		title: titlePcp7288,
		testParameters: { page: 'Cart', customerType: 'Guest' },
		...subscriptionOrder,
		payment: payments.payPalSubscription,
		customer: guest,
		isPayNowEnabled: false,
	},
	{
		title: titlePcp7288,
		testParameters: { page: 'Cart', customerType: 'Customer' },
		...subscriptionOrder,
		payment: payments.payPalSubscription,
		customer,
		isPayNowEnabled: false,
	},
];

const miniCartPayNowOffData: ShopOrder[] = [
	{
		title: titlePcp7288,
		testParameters: { page: 'Mini cart', customerType: 'Guest' },
		...subscriptionOrder,
		payment: payments.payPalSubscription,
		customer: guest,
		isPayNowEnabled: false,
	},
	{
		title: titlePcp7288,
		testParameters: { page: 'Mini cart', customerType: 'Customer' },
		...subscriptionOrder,
		payment: payments.payPalSubscription,
		customer,
		isPayNowEnabled: false,
	},
];

const checkoutExpressPayNowOffData: ShopOrder[] = [
	{
		title: titlePcp7288,
		testParameters: { page: 'Checkout', customerType: 'Guest' },
		...subscriptionOrder,
		payment: payments.payPalSubscription,
		customer: guest,
		isPayNowEnabled: false,
	},
	{
		title: titlePcp7288,
		testParameters: { page: 'Checkout', customerType: 'Customer' },
		...subscriptionOrder,
		payment: payments.payPalSubscription,
		customer,
		isPayNowEnabled: false,
	},
];

const checkoutGatewayData: ShopOrder[] = [
	{
		title: titlePcp7289,
		testParameters: {
			page: 'Checkout',
			paymentMethod: 'PayPal',
			customerType: 'Guest',
		},
		...subscriptionOrder,
		payment: payments.payPalSubscription,
		customer: guest,
	},
	{
		title: titlePcp7289,
		testParameters: {
			page: 'Checkout',
			paymentMethod: 'PayPal',
			customerType: 'Customer',
		},
		...subscriptionOrder,
		payment: payments.payPalSubscription,
		customer,
	},
	{
		title: titlePcp7289,
		testParameters: {
			page: 'Checkout',
			paymentMethod: 'ACDC',
			customerType: 'Guest',
		},
		...subscriptionOrder,
		payment: payments.acdc,
		customer: guest,
	},
	{
		title: titlePcp7289,
		testParameters: {
			page: 'Checkout',
			paymentMethod: 'ACDC',
			customerType: 'Customer',
		},
		...subscriptionOrder,
		payment: payments.acdc,
		customer,
	},
];

const renewalData: ShopOrder[] = [
	{
		title: titlePcp6843,
		testParameters: { paymentMethod: 'PayPal' },
		...subscriptionOrder,
		payment: payments.payPalSubscription,
		customer,
	},
	{
		title: titlePcp6843,
		testParameters: { paymentMethod: 'ACDC' },
		...subscriptionOrder,
		payment: payments.acdc,
		customer,
	},
];

const renewNowData: ShopOrder[] = [
	{
		title: titlePcp2586,
		testParameters: { paymentMethod: 'PayPal', page: 'Checkout' },
		...subscriptionOrder,
		payment: payments.payPalSubscription,
		customer,
	},
	{
		title: titlePcp2586,
		testParameters: { paymentMethod: 'ACDC', page: 'Checkout' },
		...subscriptionOrder,
		payment: payments.acdc,
		customer,
	},
];

/**
 * Classic pages
 */

const classicRenewNowData: ShopOrder[] = [
	{
		title: titlePcp2586,
		testParameters: { paymentMethod: 'PayPal', page: 'Classic checkout' },
		...subscriptionOrder,
		payment: payments.payPalSubscription,
		customer,
	},
	{
		title: titlePcp2586,
		testParameters: { paymentMethod: 'ACDC', page: 'Classic checkout' },
		...subscriptionOrder,
		payment: payments.acdc,
		customer,
	},
];

const classicCartPayNowOnData: ShopOrder[] = [
	{
		title: titlePcp6848,
		testParameters: { page: 'Classic cart' },
		...subscriptionOrder,
		payment: payments.payPalSubscription,
		customer: guest,
	},
	{
		title: titlePcp7287,
		testParameters: { page: 'Classic cart' },
		...subscriptionOrder,
		payment: payments.payPalSubscription,
		customer,
	},
];

const classicCartPayNowOffData: ShopOrder[] = [
	{
		title: titlePcp7288,
		testParameters: { page: 'Classic cart', customerType: 'Guest' },
		...subscriptionOrder,
		payment: payments.payPalSubscription,
		customer: guest,
		isPayNowEnabled: false,
	},
	{
		title: titlePcp7288,
		testParameters: { page: 'Classic cart', customerType: 'Customer' },
		...subscriptionOrder,
		payment: payments.payPalSubscription,
		customer,
		isPayNowEnabled: false,
	},
];

const classicCheckoutGatewayData: ShopOrder[] = [
	{
		title: titlePcp7289,
		testParameters: {
			page: 'Classic checkout',
			paymentMethod: 'PayPal',
			customerType: 'Guest',
		},
		...subscriptionOrder,
		payment: payments.payPalSubscription,
		customer: guest,
	},
	{
		title: titlePcp7289,
		testParameters: {
			page: 'Classic checkout',
			paymentMethod: 'PayPal',
			customerType: 'Customer',
		},
		...subscriptionOrder,
		payment: payments.payPalSubscription,
		customer,
	},
	{
		title: titlePcp7289,
		testParameters: {
			page: 'Classic checkout',
			paymentMethod: 'ACDC',
			customerType: 'Guest',
		},
		...subscriptionOrder,
		payment: payments.acdc,
		customer: guest,
	},
	{
		title: titlePcp7289,
		testParameters: {
			page: 'Classic checkout',
			paymentMethod: 'ACDC',
			customerType: 'Customer',
		},
		...subscriptionOrder,
		payment: payments.acdc,
		customer,
	},
];

export const subscriptionManualRenewal = {
	productPayNowOnData,
	cartPayNowOnData,
	miniCartPayNowOnData,
	checkoutExpressPayNowOnData,
	productPayNowOffData,
	cartPayNowOffData,
	miniCartPayNowOffData,
	checkoutExpressPayNowOffData,
	checkoutGatewayData,
	renewalData,
	renewNowData,
	classicCartPayNowOnData,
	classicCartPayNowOffData,
	classicCheckoutGatewayData,
	classicRenewNowData,
};
