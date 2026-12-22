/**
 * Internal dependencies
 */
import { test } from '../../utils';
import { gateways, products } from '../../resources';
import { subscriptionManualRenewal } from './_test-data';
import {
	testManualRenewal,
	testManualRenewalFirstOrder,
	testRenewNow,
	configureManualRenewalShop,
} from './_test-scenarios';

const {
	productPayNowOnData,
	cartPayNowOnData,
	miniCartPayNowOnData,
	checkoutExpressPayNowOnData,
	productPayNowOffData,
	cartPayNowOffData,
	miniCartPayNowOffData,
	checkoutExpressPayNowOffData,
	checkoutGatewayData,
	renewalData,
	renewNowData,
} = subscriptionManualRenewal;

// Classic page rows are in subscription-manual-renewal-classic.spec.ts (same shard, so one Xray import per key)
configureManualRenewalShop();

test.beforeAll( async ( { utils } ) => {
	await utils.configureStore( {
		enableClassicPages: false,
		enableSubscriptionsPlugin: true,
		products: [ products.subscription100 ],
	} );
} );

for ( const testOrder of productPayNowOnData ) {
	testManualRenewalFirstOrder( testOrder, 'product' );
}

for ( const testOrder of cartPayNowOnData ) {
	testManualRenewalFirstOrder( testOrder, 'cart' );
}

// Mini cart (off by default)
test.describe( () => {
	test.beforeAll( async ( { pcpApi } ) => {
		await pcpApi.updatePcpStyling( {
			miniCart: { enabled: true, methods: [ gateways.payPal.id ] },
		} );
	} );

	for ( const testOrder of miniCartPayNowOnData ) {
		testManualRenewalFirstOrder( testOrder, 'miniCart' );
	}

	test.afterAll( async ( { pcpApi } ) => {
		await pcpApi.updatePcpStyling( { miniCart: { enabled: false } } );
	} );
} );

for ( const testOrder of checkoutExpressPayNowOnData ) {
	testManualRenewalFirstOrder( testOrder, 'checkoutExpress' );
}

for ( const testOrder of checkoutGatewayData ) {
	testManualRenewalFirstOrder( testOrder, 'checkoutGateway' );
}

for ( const testOrder of renewalData ) {
	testManualRenewal( testOrder );
}

for ( const testOrder of renewNowData ) {
	testRenewNow( testOrder, {
		isClassicCheckout: false,
		isManualRenewal: true,
	} );
}

// Pay Now off: the buyer reviews and places the order on checkout
test.describe( 'Pay Now off', () => {
	test.beforeAll( async ( { pcpApi } ) => {
		await pcpApi.updatePcpSettings( { enablePayNow: false } );
	} );

	for ( const testOrder of productPayNowOffData ) {
		testManualRenewalFirstOrder( testOrder, 'product' );
	}

	for ( const testOrder of cartPayNowOffData ) {
		testManualRenewalFirstOrder( testOrder, 'cart' );
	}

	test.describe( () => {
		test.beforeAll( async ( { pcpApi } ) => {
			await pcpApi.updatePcpStyling( {
				miniCart: { enabled: true, methods: [ gateways.payPal.id ] },
			} );
		} );

		for ( const testOrder of miniCartPayNowOffData ) {
			testManualRenewalFirstOrder( testOrder, 'miniCart' );
		}

		test.afterAll( async ( { pcpApi } ) => {
			await pcpApi.updatePcpStyling( { miniCart: { enabled: false } } );
		} );
	} );

	for ( const testOrder of checkoutExpressPayNowOffData ) {
		testManualRenewalFirstOrder( testOrder, 'checkoutExpress' );
	}

	test.afterAll( async ( { pcpApi } ) => {
		await pcpApi.updatePcpSettings( { enablePayNow: true } );
	} );
} );
