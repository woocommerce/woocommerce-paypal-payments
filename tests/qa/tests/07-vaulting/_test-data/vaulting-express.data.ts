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

// One array per spec block (same shop setup), so specs loop without filtering.
// In each array: guest (no precondition), then no saved method, then saved method.
// testParameters are the Xray dataset values, in the dataset column order.

const customer = customers.usa;
const guest = guests.usa;

const variableProduct = {
	...products.variationNotSelected100,
	variationToSelect: { color: 'Gray', size: 'M' },
};

const savePayPal = { ...payments.payPalVaulting, saveToAccount: true };
const vaultedPayPal = { ...payments.payPalVaulting, isVaulted: true };

// Dataset columns: page, product, payNow, paymentMethod
const titlePcp7258 =
	'PCP-7258 | Vaulting - Transaction - Guest - Vaulting not available';

// Dataset columns: page, payNow
// Save with Pay Now on: Classic cart is PCP-5397, Checkout is PCP-5382
const titlePcp7259 =
	'PCP-7259 | Vaulting - Transaction - Express - Customer - No saved method';

// Dataset columns: page, payNow
// Saved method with Pay Now on: Classic cart is PCP-5398
// TODO: customer with a saved card but no saved PayPal account pays with PayPal express
// TODO: Venmo vaulting is not covered (no Venmo on desktop sandbox, manual only)
const titlePcp7260 =
	'PCP-7260 | Vaulting - Transaction - Express - Customer - Transaction with saved method';

/**
 * vaulting-express.spec.ts: block pages
 */

const productData: ShopOrder[] = [
	{
		title: titlePcp7258,
		testParameters: {
			page: 'Product',
			product: 'Simple product',
			payNow: 'Pay Now Enabled',
			paymentMethod: 'PayPal',
		},
		...orders.default,
		payment: payments.payPalVaulting,
		customer: guest,
		isVaultTokenChecked: true,
	},
	{
		title: titlePcp7258,
		testParameters: {
			page: 'Product',
			product: 'Variable product',
			payNow: 'Pay Now Enabled',
			paymentMethod: 'PayPal',
		},
		...orders.default,
		payment: payments.payPalVaulting,
		customer: guest,
		products: [ variableProduct ],
	},
	{
		title: 'PCP-6679 | Vaulting - Product - Customer - Simple product - Pay Now Enabled - No Saved Method',
		...orders.default,
		payment: savePayPal,
		customer,
	},
	{
		title: 'PCP-6685 | Vaulting - Product - Customer - Variable Product - Pay Now Enabled - No Saved Method',
		...orders.default,
		payment: savePayPal,
		customer,
		products: [ variableProduct ],
	},
	{
		title: 'PCP-6682 | Vaulting - Product - Customer - Simple product - Pay Now Enabled - Transaction with saved method',
		...orders.default,
		payment: vaultedPayPal,
		customer,
	},
	{
		title: 'PCP-6686 | Vaulting - Product - Customer - Variable Product - Pay Now Enabled - Transaction with saved method',
		...orders.default,
		payment: vaultedPayPal,
		customer,
		products: [ variableProduct ],
	},
];

// TODO: variable product in block cart and mini cart (only the product page has it)
const cartData: ShopOrder[] = [
	{
		title: titlePcp7258,
		testParameters: {
			page: 'Cart',
			product: 'Simple product',
			payNow: 'Pay Now Enabled',
			paymentMethod: 'PayPal',
		},
		...orders.default,
		payment: payments.payPalVaulting,
		customer: guest,
	},
	{
		title: titlePcp7259,
		testParameters: { page: 'Cart', payNow: 'Pay Now Enabled' },
		...orders.default,
		payment: savePayPal,
		customer,
	},
	{
		title: titlePcp7260,
		testParameters: { page: 'Cart', payNow: 'Pay Now Enabled' },
		...orders.default,
		payment: vaultedPayPal,
		customer,
	},
];

const miniCartData: ShopOrder[] = [
	{
		title: titlePcp7258,
		testParameters: {
			page: 'Mini cart',
			product: 'Simple product',
			payNow: 'Pay Now Enabled',
			paymentMethod: 'PayPal',
		},
		...orders.default,
		payment: payments.payPalVaulting,
		customer: guest,
	},
	{
		title: titlePcp7259,
		testParameters: { page: 'Mini cart', payNow: 'Pay Now Enabled' },
		...orders.default,
		payment: savePayPal,
		customer,
	},
	{
		title: titlePcp7260,
		testParameters: { page: 'Mini cart', payNow: 'Pay Now Enabled' },
		...orders.default,
		payment: vaultedPayPal,
		customer,
	},
];

const productPayNowOffData: ShopOrder[] = [
	{
		title: titlePcp7258,
		testParameters: {
			page: 'Product',
			product: 'Simple product',
			payNow: 'Pay Now Disabled',
			paymentMethod: 'PayPal',
		},
		...orders.default,
		payment: payments.payPalVaulting,
		customer: guest,
		isPayNowEnabled: false,
	},
	{
		title: titlePcp7258,
		testParameters: {
			page: 'Product',
			product: 'Variable product',
			payNow: 'Pay Now Disabled',
			paymentMethod: 'PayPal',
		},
		...orders.default,
		payment: payments.payPalVaulting,
		customer: guest,
		products: [ variableProduct ],
		isPayNowEnabled: false,
	},
	{
		title: 'PCP-6683 | Vaulting - Product - Customer - Simple product - Pay Now Disabled - No Saved Method',
		...orders.default,
		payment: savePayPal,
		customer,
		isPayNowEnabled: false,
	},
	{
		title: 'PCP-6687 | Vaulting - Product - Customer - Variable Product - Pay Now Disabled - No Saved Method',
		...orders.default,
		payment: savePayPal,
		customer,
		products: [ variableProduct ],
		isPayNowEnabled: false,
	},
	{
		title: 'PCP-6684 | Vaulting - Product - Customer - Simple product - Pay Now Disabled - Transaction with saved method',
		...orders.default,
		payment: vaultedPayPal,
		customer,
		isPayNowEnabled: false,
	},
	{
		title: 'PCP-6688 | Vaulting - Product - Customer - Variable Product - Pay Now Disabled - Transaction with saved method',
		...orders.default,
		payment: vaultedPayPal,
		customer,
		products: [ variableProduct ],
		isPayNowEnabled: false,
	},
];

const cartPayNowOffData: ShopOrder[] = [
	{
		title: titlePcp7258,
		testParameters: {
			page: 'Cart',
			product: 'Simple product',
			payNow: 'Pay Now Disabled',
			paymentMethod: 'PayPal',
		},
		...orders.default,
		payment: payments.payPalVaulting,
		customer: guest,
		isPayNowEnabled: false,
	},
	{
		title: titlePcp7259,
		testParameters: { page: 'Cart', payNow: 'Pay Now Disabled' },
		...orders.default,
		payment: savePayPal,
		customer,
		isPayNowEnabled: false,
	},
	{
		title: titlePcp7260,
		testParameters: { page: 'Cart', payNow: 'Pay Now Disabled' },
		...orders.default,
		payment: vaultedPayPal,
		customer,
		isPayNowEnabled: false,
	},
];

const miniCartPayNowOffData: ShopOrder[] = [
	{
		title: titlePcp7258,
		testParameters: {
			page: 'Mini cart',
			product: 'Simple product',
			payNow: 'Pay Now Disabled',
			paymentMethod: 'PayPal',
		},
		...orders.default,
		payment: payments.payPalVaulting,
		customer: guest,
		isPayNowEnabled: false,
	},
	{
		title: titlePcp7259,
		testParameters: { page: 'Mini cart', payNow: 'Pay Now Disabled' },
		...orders.default,
		payment: savePayPal,
		customer,
		isPayNowEnabled: false,
	},
	{
		title: titlePcp7260,
		testParameters: { page: 'Mini cart', payNow: 'Pay Now Disabled' },
		...orders.default,
		payment: vaultedPayPal,
		customer,
		isPayNowEnabled: false,
	},
];

/**
 * vaulting-checkout.spec.ts: block pages
 */

// TODO: guest creates an account at checkout (needs "Allow account creation" setting): is saving offered?
const checkoutData: ShopOrder[] = [
	{
		title: titlePcp7258,
		testParameters: {
			page: 'Checkout',
			product: 'Simple product',
			payNow: 'Pay Now Enabled',
			paymentMethod: 'PayPal (express button)',
		},
		...orders.default,
		payment: payments.payPalVaulting,
		customer: guest,
		isVaultTokenChecked: true,
	},
	{
		title: titlePcp7258,
		testParameters: {
			page: 'Checkout',
			product: 'Simple product',
			payNow: 'Pay Now Enabled',
			paymentMethod: 'ACDC',
		},
		...orders.default,
		payment: payments.acdc,
		customer: guest,
		isVaultTokenChecked: true,
	},
	{
		title: titlePcp7260,
		testParameters: { page: 'Checkout', payNow: 'Pay Now Enabled' },
		...orders.default,
		payment: vaultedPayPal,
		customer,
	},
];

const checkoutPayNowOffData: ShopOrder[] = [
	{
		title: titlePcp7258,
		testParameters: {
			page: 'Checkout',
			product: 'Simple product',
			payNow: 'Pay Now Disabled',
			paymentMethod: 'PayPal (express button)',
		},
		...orders.default,
		payment: payments.payPalVaulting,
		customer: guest,
		isPayNowEnabled: false,
	},
	{
		title: titlePcp7259,
		testParameters: { page: 'Checkout', payNow: 'Pay Now Disabled' },
		...orders.default,
		payment: savePayPal,
		customer,
		isPayNowEnabled: false,
	},
	{
		title: titlePcp7260,
		testParameters: { page: 'Checkout', payNow: 'Pay Now Disabled' },
		...orders.default,
		payment: vaultedPayPal,
		customer,
		isPayNowEnabled: false,
	},
];

/**
 * vaulting-classic-cart.spec.ts: classic pages
 */

const classicCartData: ShopOrder[] = [
	{
		title: titlePcp7258,
		testParameters: {
			page: 'Classic cart',
			product: 'Simple product',
			payNow: 'Pay Now Enabled',
			paymentMethod: 'PayPal',
		},
		...orders.default,
		payment: payments.payPalVaulting,
		customer: guest,
	},
];

const classicCartPayNowOffData: ShopOrder[] = [
	{
		title: titlePcp7258,
		testParameters: {
			page: 'Classic cart',
			product: 'Simple product',
			payNow: 'Pay Now Disabled',
			paymentMethod: 'PayPal',
		},
		...orders.default,
		payment: payments.payPalVaulting,
		customer: guest,
		isPayNowEnabled: false,
	},
	{
		title: titlePcp7259,
		testParameters: { page: 'Classic cart', payNow: 'Pay Now Disabled' },
		...orders.default,
		payment: savePayPal,
		customer,
		isPayNowEnabled: false,
	},
	{
		title: titlePcp7260,
		testParameters: { page: 'Classic cart', payNow: 'Pay Now Disabled' },
		...orders.default,
		payment: vaultedPayPal,
		customer,
		isPayNowEnabled: false,
	},
];

/**
 * vaulting-classic-checkout.spec.ts: classic pages
 */

// TODO: guest creates an account at classic checkout: is saving offered?
const classicCheckoutData: ShopOrder[] = [
	{
		title: titlePcp7258,
		testParameters: {
			page: 'Classic checkout',
			product: 'Simple product',
			payNow: 'Pay Now Enabled',
			paymentMethod: 'PayPal',
		},
		...orders.default,
		payment: payments.payPalVaulting,
		customer: guest,
	},
	{
		title: titlePcp7258,
		testParameters: {
			page: 'Classic checkout',
			product: 'Simple product',
			payNow: 'Pay Now Enabled',
			paymentMethod: 'ACDC',
		},
		...orders.default,
		payment: payments.acdc,
		customer: guest,
		isVaultTokenChecked: true,
	},
];

export const vaultingExpress = {
	productData,
	cartData,
	miniCartData,
	productPayNowOffData,
	cartPayNowOffData,
	miniCartPayNowOffData,
	checkoutData,
	checkoutPayNowOffData,
	classicCartData,
	classicCartPayNowOffData,
	classicCheckoutData,
};
