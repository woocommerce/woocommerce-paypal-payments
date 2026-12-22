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
	// TODO: move to playwright-utils CustomerSubscriptions (generic WooCommerce Subscriptions UI)
	renewNowButton = () =>
		this.page.getByRole( 'link', { name: 'Renew now', exact: true } );
	changePaymentButton = () =>
		this.page.getByRole( 'link', { name: 'Change payment', exact: true } );

	// Actions

	// TODO: move to playwright-utils CustomerSubscriptions (generic WooCommerce Subscriptions UI)
	/**
	 * Clicks "Renew now" (early renewal). WooCommerce Subscriptions opens the checkout page with the subscription in the cart
	 */
	renewNow = async () => {
		await expect(
			this.renewNowButton(),
			'Assert Renew now button is visible'
		).toBeVisible();
		await this.renewNowButton().click();
		await this.page.waitForURL( /checkout/ );
	};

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
