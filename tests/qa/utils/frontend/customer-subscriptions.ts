/**
 * External dependencies
 */
import {
	CustomerSubscriptions as CustomerSubscriptionsBase,
	expect,
} from '@inpsyde/playwright-utils/build';

export class CustomerSubscriptions extends CustomerSubscriptionsBase {
	// Locators
	// TODO: move to playwright-utils CustomerSubscriptions (generic WooCommerce Subscriptions UI)
	relatedOrderPayButton = ( id: number ) =>
		this.relatedOrderRowById( id ).getByRole( 'link', { name: 'Pay' } );

	// Actions

	// TODO: move to playwright-utils CustomerSubscriptions (generic WooCommerce Subscriptions UI)
	/**
	 * Clicks "Pay" on a related order. A manual renewal opens the checkout page with the renewal in the cart
	 *
	 * @param id
	 */
	payRelatedOrder = async ( id: number ) => {
		await expect(
			this.relatedOrderPayButton( id ),
			`Assert Pay button is visible for order ${ id }`
		).toBeVisible();
		await this.relatedOrderPayButton( id ).click();
		await this.page.waitForURL( /checkout|order-pay/ );
	};

	// Assertions
}
