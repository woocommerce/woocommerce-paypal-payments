/**
 * Internal dependencies
 */
import { test } from '../../utils';
import { gateways, products } from '../../resources';
import { subscriptionExpress } from './_test-data';
import { testSubscriptionExpress } from './_test-scenarios';

const {
	productPayNowOnData,
	cartPayNowOnData,
	miniCartPayNowOnData,
	productPayNowOffData,
	cartPayNowOffData,
	miniCartPayNowOffData,
} = subscriptionExpress;

// Classic cart rows are in subscription-express-classic.spec.ts (same shard, so one Xray import per key)
test.beforeAll( async ( { utils, pcpApi } ) => {
	await pcpApi.updatePcpSettings( {
		savePaypalAndVenmo: true,
		saveCardDetails: true,
		enablePayNow: true,
	} );
	await utils.configureStore( {
		enableClassicPages: false,
		enableSubscriptionsPlugin: true,
		products: [ products.subscription100 ],
	} );
} );

/**
 * Pay Now on
 */

for ( const testOrder of productPayNowOnData ) {
	testSubscriptionExpress( testOrder, 'product' );
}

for ( const testOrder of cartPayNowOnData ) {
	testSubscriptionExpress( testOrder, 'cart' );
}

// Mini cart (off by default)
test.describe( () => {
	test.beforeAll( async ( { pcpApi } ) => {
		await pcpApi.updatePcpStyling( {
			miniCart: { enabled: true, methods: [ gateways.payPal.id ] },
		} );
	} );

	for ( const testOrder of miniCartPayNowOnData ) {
		testSubscriptionExpress( testOrder, 'miniCart' );
	}

	test.afterAll( async ( { pcpApi } ) => {
		await pcpApi.updatePcpStyling( { miniCart: { enabled: false } } );
	} );
} );

/**
 * Pay Now off: the buyer reviews and places the order on checkout
 */

test.describe( 'Pay Now off', () => {
	test.beforeAll( async ( { pcpApi } ) => {
		await pcpApi.updatePcpSettings( { enablePayNow: false } );
	} );

	for ( const testOrder of productPayNowOffData ) {
		testSubscriptionExpress( testOrder, 'product' );
	}

	for ( const testOrder of cartPayNowOffData ) {
		testSubscriptionExpress( testOrder, 'cart' );
	}

	test.describe( () => {
		test.beforeAll( async ( { pcpApi } ) => {
			await pcpApi.updatePcpStyling( {
				miniCart: { enabled: true, methods: [ gateways.payPal.id ] },
			} );
		} );

		for ( const testOrder of miniCartPayNowOffData ) {
			testSubscriptionExpress( testOrder, 'miniCart' );
		}

		test.afterAll( async ( { pcpApi } ) => {
			await pcpApi.updatePcpStyling( { miniCart: { enabled: false } } );
		} );
	} );

	test.afterAll( async ( { pcpApi } ) => {
		await pcpApi.updatePcpSettings( { enablePayNow: true } );
	} );
} );
