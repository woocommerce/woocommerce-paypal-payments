/**
 * External dependencies
 */
import { ClassicCart as ClassicCartBase } from '@inpsyde/playwright-utils/build';
/**
 * Internal dependencies
 */
import { PayPalUiClassic } from './paypal-ui-classic';
import { ShopOrder } from '../../resources';

export class ClassicCart extends ClassicCartBase {
	payPalUi: PayPalUiClassic;

	constructor( { page, payPalUi } ) {
		super( { page } );
		this.payPalUi = payPalUi;
	}

	// Locators

	// Actions
	// Pays with the express button on the open classic cart; Pay Now off ends on classic checkout, the caller places the order
	payWithExpressButton = async ( order: ShopOrder ) => {
		const { payment, merchant, shipping, isPayNowEnabled = true } = order;

		await this.selectShippingMethod( shipping.settings.title );
		await this.payPalUi.makePayment( {
			merchant,
			payment,
			isPayNowEnabled,
		} );
	};

	// Assertions
}
