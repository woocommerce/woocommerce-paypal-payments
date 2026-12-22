/**
 * External dependencies
 */
import { Shop as ShopBase } from '@inpsyde/playwright-utils/build';
/**
 * Internal dependencies
 */
import { PayPalUiClassic } from './paypal-ui-classic';
import { ShopOrder } from '../../resources';

export class Shop extends ShopBase {
	payPalUi: PayPalUiClassic;

	constructor( { page, payPalUi } ) {
		super( { page } );
		this.payPalUi = payPalUi;
	}

	// Locators

	// Actions
	// Pays from the mini cart on the open page; Pay Now off ends on the checkout page set in WooCommerce, the caller places the order
	payWithMiniCart = async ( order: ShopOrder ) => {
		const { payment, isPayNowEnabled = true } = order;

		// Storefront opens the mini cart on hover
		await this.minicartContainer().hover();
		await this.payPalUi.makeMiniCartPayment( { payment, isPayNowEnabled } );
	};

	// Assertions
}
