/**
 * Internal dependencies
 */
import { test } from '../../utils';
import { products } from '../../resources';
import { subscriptionExpress } from './_test-data';
import { testSubscriptionExpress } from './_test-scenarios';

const { classicCartPayNowOnData, classicCartPayNowOffData } =
	subscriptionExpress;

// Block page rows are in subscription-express.spec.ts (same shard, so one Xray import per key)
test.beforeAll( async ( { utils, pcpApi } ) => {
	await pcpApi.updatePcpSettings( {
		savePaypalAndVenmo: true,
		saveCardDetails: true,
		enablePayNow: true,
	} );
	await utils.configureStore( {
		enableClassicPages: true,
		enableSubscriptionsPlugin: true,
		products: [ products.subscription100 ],
	} );
} );

for ( const testOrder of classicCartPayNowOnData ) {
	testSubscriptionExpress( testOrder, 'classicCart' );
}

test.describe( 'Pay Now off', () => {
	test.beforeAll( async ( { pcpApi } ) => {
		await pcpApi.updatePcpSettings( { enablePayNow: false } );
	} );

	for ( const testOrder of classicCartPayNowOffData ) {
		testSubscriptionExpress( testOrder, 'classicCart' );
	}

	test.afterAll( async ( { pcpApi } ) => {
		await pcpApi.updatePcpSettings( { enablePayNow: true } );
	} );
} );
