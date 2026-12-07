/**
 * Internal dependencies
 */
import { customers, orders, payments, ShopOrder } from '../../../resources';

const customer = customers.usa;

// TODO: guest pays an order without customer (PCP-7258 row): no save checkbox, nothing vaulted

const savePaymentMethodData: ShopOrder[] = [
	{
		title: 'PCP-5390 | Vaulting - Transaction - Pay by link - PayPal - Save payment method @Critical',
		...orders.default,
		payment: {
			...payments.payPalVaulting,
			saveToAccount: true,
		},
		customer,
	},
	{
		title: 'PCP-5391 | Vaulting - Transaction - Pay by link - ACDC - Save payment method @Critical',
		...orders.default,
		payment: {
			...payments.acdc,
			saveToAccount: true,
		},
		customer,
	},
	{
		title: 'PCP-5392 | Vaulting - Transaction - Pay by link - ACDC - Do not save payment method',
		...orders.default,
		payment: {
			...payments.acdc,
			saveToAccount: false,
		},
		customer,
	},
];

const acdcAdditionalCardData: ShopOrder[] = [
	{
		title: 'PCP-5393 | Vaulting - Transaction - Pay by link - ACDC - Pay with card other then saved and do not save it',
		...orders.default,
		payment: {
			...payments.acdc,
			saveToAccount: false,
		},
		customer,
	},
	{
		title: 'PCP-5394 | Vaulting - Transaction - Pay by link - ACDC - Pay with card other then saved and save it',
		...orders.default,
		payment: {
			...payments.acdc,
			saveToAccount: true,
		},
		customer,
	},
];

const vaultedPaymentMethodData: ShopOrder[] = [
	{
		title: 'PCP-5395 | Vaulting - Transaction - Pay by link - PayPal - Pay with vaulted account @Critical',
		...orders.default,
		payment: {
			...payments.payPalVaulting,
			isVaulted: true,
		},
		customer,
	},
	{
		title: 'PCP-5396 | Vaulting - Transaction - Pay by link - ACDC - Pay with saved card @Critical',
		...orders.default,
		payment: {
			...payments.acdc,
			isVaulted: true,
		},
		customer,
	},
];

export const vaultingPayByLink = {
	savePaymentMethodData,
	acdcAdditionalCardData,
	vaultedPaymentMethodData,
};
