/**
 * Internal dependencies
 */
import {
	customers,
	merchants,
	orders,
	payments,
	products,
	ShopOrder,
} from '../../../resources';

const customer = customers.usa;
const merchant = merchants.usa;
const currency = process.env.WC_DEFAULT_CURRENCY;

const vaultingRenewal: ShopOrder[] = [
	{
		title: 'PCP-2505 | Vaulting subscription - PayPal - Order renewal @Critical @Smoke',
		...orders.default,
		payment: payments.payPalSubscription,
		merchant,
		customer,
		products: [ products.subscription100 ],
		currency,
	},
	{
		title: 'PCP-2514 | Vaulting subscription - ACDC - Order renewal @Critical @Smoke',
		...orders.default,
		payment: payments.acdc,
		merchant,
		customer,
		products: [ products.subscription100 ],
		currency,
	},
];

const vaultingFreeTrialRenewal: ShopOrder[] = [
	{
		title: 'PCP-4913 | Vaulting subscription - PayPal - Free trial order renewal',
		...orders.default,
		payment: { ...payments.payPalSubscription, isFreeTrialSubscription: true },
		merchant,
		customer,
		products: [ products.subscriptionFreeTrial ],
		currency,
	},
	{
		title: 'PCP-4914 | Vaulting subscription - ACDC - Free trial order renewal',
		...orders.default,
		payment: payments.acdc,
		merchant,
		customer,
		products: [ products.subscriptionFreeTrial ],
		currency,
	},
];

const payPalRenewal: ShopOrder[] = [
	{
		title: 'PCP-2048 | PayPal subscription - Order renewal @Critical',
		...orders.default,
		payment: {
			...payments.payPalSubscription,
			saveToAccount: false, // with vaulting OFF - should not be saved as customers PM
			isPayPalSubscription: true,
		},
		merchant,
		customer,
		products: [ products.subscriptionPayPal ],
		currency,
	},
];

const payPalFreeTrialRenewal: ShopOrder[] = [
	{
		title: 'PCP-4915 | PayPal subscription - Free trial order renewal',
		...orders.default,
		payment: {
			...payments.payPalSubscription,
			saveToAccount: false, // with vaulting OFF - should not be saved as customers PM
			isPayPalSubscription: true,
		},
		merchant,
		customer,
		products: [ products.subscriptionPayPalFreeTrial ],
		currency,
	},
];

// Dataset columns: paymentMethod, page. "Renew now" pays with the saved method of the parent order
const titlePcp6987 =
	'PCP-6987 | Vaulting subscription - Transaction - Customer - Renew now from My Account';

// TODO: cover "Use another payment method" on the Renew now checkout (vaulting on)
const vaultingRenewNow: ShopOrder[] = [
	{
		title: titlePcp6987,
		testParameters: { paymentMethod: 'PayPal', page: 'Checkout' },
		...orders.default,
		payment: payments.payPalSubscription,
		merchant,
		customer,
		products: [ products.subscription100 ],
		currency,
	},
	{
		title: titlePcp6987,
		testParameters: { paymentMethod: 'ACDC', page: 'Checkout' },
		...orders.default,
		payment: payments.acdc,
		merchant,
		customer,
		products: [ products.subscription100 ],
		currency,
	},
];

const vaultingRenewNowClassic: ShopOrder[] = [
	{
		title: titlePcp6987,
		testParameters: { paymentMethod: 'PayPal', page: 'Classic checkout' },
		...orders.default,
		payment: payments.payPalSubscription,
		merchant,
		customer,
		products: [ products.subscription100 ],
		currency,
	},
	{
		title: titlePcp6987,
		testParameters: { paymentMethod: 'ACDC', page: 'Classic checkout' },
		...orders.default,
		payment: payments.acdc,
		merchant,
		customer,
		products: [ products.subscription100 ],
		currency,
	},
];

// TODO: create Xray test case
const payPalDuplicateWebhook: ShopOrder[] = [
	{
		title: 'PCP-0000 | PayPal subscription - Renewal webhook delivered twice creates one renewal order',
		...orders.default,
		payment: {
			...payments.payPalSubscription,
			saveToAccount: false,
			isPayPalSubscription: true,
		},
		merchant,
		customer,
		products: [ products.subscriptionPayPal ],
		currency,
	},
];

export const subscriptionRenewal = {
	vaultingRenewal,
	vaultingFreeTrialRenewal,
	payPalRenewal,
	payPalFreeTrialRenewal,
	payPalDuplicateWebhook,
	vaultingRenewNow,
	vaultingRenewNowClassic,
};
