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

// Dataset columns: page, product, paymentMethod
const titlePcp7258 =
	'PCP-7258 | Vaulting - Transaction - Pay Now Enabled - Guest - Vaulting not available';

// Dataset columns: page, product, paymentMethod
const titlePcp7274 =
	'PCP-7274 | Vaulting - Transaction - Pay Now Disabled - Guest - Vaulting not available';

// Dataset columns: page
// Save with Pay Now on: Classic cart is PCP-5397
const titlePcp7259 =
	'PCP-7259 | Vaulting - Transaction - Express - Pay Now Enabled - Customer - No saved method';

// Dataset columns: page
const titlePcp6683 =
	'PCP-6683 | Vaulting - Transaction - Express - Pay Now Disabled - Customer - No saved method';

// Dataset columns: page
// Saved method with Pay Now on: Classic cart is PCP-5398
// TODO: customer with a saved card but no saved PayPal account pays with PayPal express
// TODO: Venmo vaulting is not covered (no Venmo on desktop sandbox, manual only)
const titlePcp7260 =
	'PCP-7260 | Vaulting - Transaction - Express - Pay Now Enabled - Customer - Payment with saved method';

// Dataset columns: page
const titlePcp6684 =
	'PCP-6684 | Vaulting - Transaction - Express - Pay Now Disabled - Customer - Payment with saved method';

/**
 * vaulting-express.spec.ts: block pages
 */

const productPayNowOnData: ShopOrder[] = [
	{
		title: titlePcp7258,
		testParameters: {
			page: 'Product',
			product: 'Simple product',
			paymentMethod: 'PayPal',
		},
		...orders.default,
		payment: payments.payPalVaulting,
		customer: guest,
		isVaultTokenChecked: true,
		knownBug: 'PCP-7179',
	},
	{
		title: titlePcp7258,
		testParameters: {
			page: 'Product',
			product: 'Variable product',
			paymentMethod: 'PayPal',
		},
		...orders.default,
		payment: payments.payPalVaulting,
		customer: guest,
		products: [ variableProduct ],
	},
	{
		title: titlePcp7259,
		testParameters: { page: 'Product' },
		...orders.default,
		payment: savePayPal,
		customer,
	},
	{
		title: 'PCP-6685 | Vaulting - Transaction - Product - Customer - Variable Product - Pay Now Enabled - No saved method',
		...orders.default,
		payment: savePayPal,
		customer,
		products: [ variableProduct ],
	},
	{
		title: titlePcp7260,
		testParameters: { page: 'Product' },
		...orders.default,
		payment: vaultedPayPal,
		customer,
	},
	{
		title: 'PCP-6686 | Vaulting - Transaction - Product - Customer - Variable Product - Pay Now Enabled - Payment with saved method',
		...orders.default,
		payment: vaultedPayPal,
		customer,
		products: [ variableProduct ],
	},
];

// TODO: variable product in block cart and mini cart (only the product page has it)
const cartPayNowOnData: ShopOrder[] = [
	{
		title: titlePcp7258,
		testParameters: {
			page: 'Cart',
			product: 'Simple product',
			paymentMethod: 'PayPal',
		},
		...orders.default,
		payment: payments.payPalVaulting,
		customer: guest,
	},
	{
		title: titlePcp7259,
		testParameters: { page: 'Cart' },
		...orders.default,
		payment: savePayPal,
		customer,
	},
	{
		title: titlePcp7260,
		testParameters: { page: 'Cart' },
		...orders.default,
		payment: vaultedPayPal,
		customer,
	},
];

const miniCartPayNowOnData: ShopOrder[] = [
	{
		title: titlePcp7258,
		testParameters: {
			page: 'Mini cart',
			product: 'Simple product',
			paymentMethod: 'PayPal',
		},
		...orders.default,
		payment: payments.payPalVaulting,
		customer: guest,
	},
	{
		title: titlePcp7259,
		testParameters: { page: 'Mini cart' },
		...orders.default,
		payment: savePayPal,
		customer,
	},
	{
		title: titlePcp7260,
		testParameters: { page: 'Mini cart' },
		...orders.default,
		payment: vaultedPayPal,
		customer,
	},
];

const productPayNowOffData: ShopOrder[] = [
	{
		title: titlePcp7274,
		testParameters: {
			page: 'Product',
			product: 'Simple product',
			paymentMethod: 'PayPal',
		},
		...orders.default,
		payment: payments.payPalVaulting,
		customer: guest,
		isPayNowEnabled: false,
	},
	{
		title: titlePcp7274,
		testParameters: {
			page: 'Product',
			product: 'Variable product',
			paymentMethod: 'PayPal',
		},
		...orders.default,
		payment: payments.payPalVaulting,
		customer: guest,
		products: [ variableProduct ],
		isPayNowEnabled: false,
	},
	{
		title: titlePcp6683,
		testParameters: { page: 'Product' },
		...orders.default,
		payment: savePayPal,
		customer,
		isPayNowEnabled: false,
	},
	{
		title: 'PCP-6687 | Vaulting - Transaction - Product - Customer - Variable Product - Pay Now Disabled - No saved method',
		...orders.default,
		payment: savePayPal,
		customer,
		products: [ variableProduct ],
		isPayNowEnabled: false,
	},
	{
		title: titlePcp6684,
		testParameters: { page: 'Product' },
		...orders.default,
		payment: vaultedPayPal,
		customer,
		isPayNowEnabled: false,
	},
	{
		title: 'PCP-6688 | Vaulting - Transaction - Product - Customer - Variable Product - Pay Now Disabled - Payment with saved method',
		...orders.default,
		payment: vaultedPayPal,
		customer,
		products: [ variableProduct ],
		isPayNowEnabled: false,
	},
];

const cartPayNowOffData: ShopOrder[] = [
	{
		title: titlePcp7274,
		testParameters: {
			page: 'Cart',
			product: 'Simple product',
			paymentMethod: 'PayPal',
		},
		...orders.default,
		payment: payments.payPalVaulting,
		customer: guest,
		isPayNowEnabled: false,
	},
	{
		title: titlePcp6683,
		testParameters: { page: 'Cart' },
		...orders.default,
		payment: savePayPal,
		customer,
		isPayNowEnabled: false,
	},
	{
		title: titlePcp6684,
		testParameters: { page: 'Cart' },
		...orders.default,
		payment: vaultedPayPal,
		customer,
		isPayNowEnabled: false,
	},
];

const miniCartPayNowOffData: ShopOrder[] = [
	{
		title: titlePcp7274,
		testParameters: {
			page: 'Mini cart',
			product: 'Simple product',
			paymentMethod: 'PayPal',
		},
		...orders.default,
		payment: payments.payPalVaulting,
		customer: guest,
		isPayNowEnabled: false,
	},
	{
		title: titlePcp6683,
		testParameters: { page: 'Mini cart' },
		...orders.default,
		payment: savePayPal,
		customer,
		isPayNowEnabled: false,
	},
	{
		title: titlePcp6684,
		testParameters: { page: 'Mini cart' },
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
const checkoutExpressPayNowOnData: ShopOrder[] = [
	{
		title: titlePcp7258,
		testParameters: {
			page: 'Checkout',
			product: 'Simple product',
			paymentMethod: 'PayPal (express button)',
		},
		...orders.default,
		payment: payments.payPalVaulting,
		customer: guest,
		isVaultTokenChecked: true,
		knownBug: 'PCP-7179',
	},
	{
		title: titlePcp7259,
		testParameters: { page: 'Checkout' },
		...orders.default,
		payment: savePayPal,
		customer,
	},
	{
		title: titlePcp7260,
		testParameters: { page: 'Checkout' },
		...orders.default,
		payment: vaultedPayPal,
		customer,
	},
];

// Card fields in the payment list, not an express button
const checkoutGatewayData: ShopOrder[] = [
	{
		title: titlePcp7258,
		testParameters: {
			page: 'Checkout',
			product: 'Simple product',
			paymentMethod: 'ACDC',
		},
		...orders.default,
		payment: payments.acdc,
		customer: guest,
		isVaultTokenChecked: true,
	},
];

const checkoutExpressPayNowOffData: ShopOrder[] = [
	{
		title: titlePcp7274,
		testParameters: {
			page: 'Checkout',
			product: 'Simple product',
			paymentMethod: 'PayPal (express button)',
		},
		...orders.default,
		payment: payments.payPalVaulting,
		customer: guest,
		isPayNowEnabled: false,
	},
	{
		title: titlePcp6683,
		testParameters: { page: 'Checkout' },
		...orders.default,
		payment: savePayPal,
		customer,
		isPayNowEnabled: false,
	},
	{
		title: titlePcp6684,
		testParameters: { page: 'Checkout' },
		...orders.default,
		payment: vaultedPayPal,
		customer,
		isPayNowEnabled: false,
	},
];

/**
 * vaulting-classic-cart.spec.ts: classic pages
 */

const classicCartPayNowOnData: ShopOrder[] = [
	{
		title: titlePcp7258,
		testParameters: {
			page: 'Classic cart',
			product: 'Simple product',
			paymentMethod: 'PayPal',
		},
		...orders.default,
		payment: payments.payPalVaulting,
		customer: guest,
	},
];

const classicCartPayNowOffData: ShopOrder[] = [
	{
		title: titlePcp7274,
		testParameters: {
			page: 'Classic cart',
			product: 'Simple product',
			paymentMethod: 'PayPal',
		},
		...orders.default,
		payment: payments.payPalVaulting,
		customer: guest,
		isPayNowEnabled: false,
	},
	{
		title: titlePcp6683,
		testParameters: { page: 'Classic cart' },
		...orders.default,
		payment: savePayPal,
		customer,
		isPayNowEnabled: false,
	},
	{
		title: titlePcp6684,
		testParameters: { page: 'Classic cart' },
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
const classicCheckoutGatewayData: ShopOrder[] = [
	{
		title: titlePcp7258,
		testParameters: {
			page: 'Classic checkout',
			product: 'Simple product',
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
			paymentMethod: 'ACDC',
		},
		...orders.default,
		payment: payments.acdc,
		customer: guest,
		isVaultTokenChecked: true,
	},
];

export const vaultingExpress = {
	productPayNowOnData,
	cartPayNowOnData,
	miniCartPayNowOnData,
	productPayNowOffData,
	cartPayNowOffData,
	miniCartPayNowOffData,
	checkoutExpressPayNowOnData,
	checkoutGatewayData,
	checkoutExpressPayNowOffData,
	classicCartPayNowOnData,
	classicCartPayNowOffData,
	classicCheckoutGatewayData,
};
