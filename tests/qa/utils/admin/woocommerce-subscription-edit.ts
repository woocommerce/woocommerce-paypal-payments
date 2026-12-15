/**
 * External dependencies
 */
import { WooCommerceSubscriptionEdit as WooCommerceSubscriptionEditBase } from '@inpsyde/playwright-utils/build';

export class WooCommerceSubscriptionEdit extends WooCommerceSubscriptionEditBase {
	// Locators

	// Actions

	// TODO: move to playwright-utils WooCommerceSubscriptionEdit (generic WooCommerce Subscriptions action)
	/**
	 * Runs the "Create pending renewal order" subscription action
	 *
	 * @param subscriptionId
	 */
	createPendingRenewalOrder = async ( subscriptionId: number ) => {
		const url = this.url + subscriptionId;
		const response = await this.requestUtils.submitPageForm( url, {
			_wpnonce: await this.requestUtils.getPageNonce( url ),
			post_ID: subscriptionId,
			action: 'edit_order',
			wc_order_action: 'wcs_create_pending_renewal',
		} );
		return response.ok();
	};

	// Assertions
}
