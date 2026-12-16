/**
 * Internal dependencies
 */
import { test } from '../../utils';
import { products } from '../../resources';
import { subscriptionManualRenewal } from './_test-data';
import {
	testManualRenewalFirstOrder,
	testRenewNow,
	configureManualRenewalShop,
} from './_test-scenarios';

const {
	classicCartPayNowOnData,
	classicCartPayNowOffData,
	classicCheckoutGatewayData,
	classicRenewNowData,
} = subscriptionManualRenewal;

// Block page rows are in subscription-manual-renewal.spec.ts (same shard, so one Xray import per key)
configureManualRenewalShop();

test.beforeAll( async ( { utils } ) => {
	await utils.configureStore( {
		enableClassicPages: true,
		enableSubscriptionsPlugin: true,
		products: [ products.subscription100 ],
	} );
} );

for ( const testOrder of classicCartPayNowOnData ) {
	testManualRenewalFirstOrder( testOrder, 'classicCart' );
}

for ( const testOrder of classicCheckoutGatewayData ) {
	testManualRenewalFirstOrder( testOrder, 'classicCheckoutGateway' );
}

for ( const testOrder of classicRenewNowData ) {
	testRenewNow( testOrder, {
		isClassicCheckout: true,
		isManualRenewal: true,
	} );
}

test.describe( 'Pay Now off', () => {
	test.beforeAll( async ( { pcpApi } ) => {
		await pcpApi.updatePcpSettings( { enablePayNow: false } );
	} );

	for ( const testOrder of classicCartPayNowOffData ) {
		testManualRenewalFirstOrder( testOrder, 'classicCart' );
	}

	test.afterAll( async ( { pcpApi } ) => {
		await pcpApi.updatePcpSettings( { enablePayNow: true } );
	} );
} );
