/**
 * External dependencies
 */
import { Cart as CartBase } from '@inpsyde/playwright-utils/build';
/**
 * Internal dependencies
 */
import { PayPalUi } from './paypal-ui';
import { ShopOrder } from '../../resources';

export class Cart extends CartBase {
	payPalUi: PayPalUi;

	constructor( { page, payPalUi } ) {
		super( { page } );
		this.payPalUi = payPalUi;
	}

	// Locators

	// Actions
	// Pays with the express button on the open cart; Pay Now off ends on checkout, the caller places the order
	payWithExpressButton = async ( order: ShopOrder ) => {
		const { payment, merchant, shipping, isPayNowEnabled = true } = order;

		// A single shipping rate has no radio on the block cart
		for ( const radio of await this.shippingMethodRadio(
			shipping.settings.title
		).all() ) {
			await radio.click();
		}
		await this.payPalUi.makePayment( {
			merchant,
			payment,
			isPayNowEnabled,
		} );
	};

	// Assertions
}
