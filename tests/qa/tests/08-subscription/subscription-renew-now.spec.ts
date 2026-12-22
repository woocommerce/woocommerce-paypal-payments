/**
 * Internal dependencies
 */
import { test } from '../../utils';
import { products } from '../../resources';
import { subscriptionRenewal } from './_test-data';
import { testRenewNow } from './_test-scenarios';

const { vaultingRenewNow, vaultingRenewNowClassic } = subscriptionRenewal;

// Manual renewal (vaulting off) Renew now rows are in the subscription-manual-renewal specs
test.beforeAll( async ( { pcpApi } ) => {
	await pcpApi.updatePcpSettings( {
		savePaypalAndVenmo: true,
		saveCardDetails: true,
	} );
} );

test.describe( 'Block checkout', () => {
	test.beforeAll( async ( { utils } ) => {
		await utils.configureStore( {
			enableClassicPages: false,
			enableSubscriptionsPlugin: true,
			products: [ products.subscription100 ],
		} );
	} );

	for ( const testOrder of vaultingRenewNow ) {
		testRenewNow( testOrder, {
			isClassicCheckout: false,
			isManualRenewal: false,
		} );
	}
} );

test.describe( 'Classic checkout', () => {
	test.beforeAll( async ( { utils } ) => {
		await utils.configureStore( {
			enableClassicPages: true,
			enableSubscriptionsPlugin: true,
			products: [ products.subscription100 ],
		} );
	} );

	for ( const testOrder of vaultingRenewNowClassic ) {
		testRenewNow( testOrder, {
			isClassicCheckout: true,
			isManualRenewal: false,
		} );
	}
} );
