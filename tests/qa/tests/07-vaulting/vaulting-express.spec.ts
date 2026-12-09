/**
 * Internal dependencies
 */
import { test } from '../../utils';
import { gateways } from '../../resources';
import { vaultingExpress } from './_test-data';
import { testVaultingExpress } from './_test-scenarios';

const {
	productPayNowOnData,
	cartPayNowOnData,
	miniCartPayNowOnData,
	productPayNowOffData,
	cartPayNowOffData,
	miniCartPayNowOffData,
} = vaultingExpress;

test.beforeAll( async ( { utils } ) => {
	await utils.configureStore( { enableClassicPages: false } );
} );

/**
 * Pay Now on
 */

for ( const testOrder of productPayNowOnData ) {
	testVaultingExpress( testOrder, 'product' );
}

for ( const testOrder of cartPayNowOnData ) {
	testVaultingExpress( testOrder, 'cart' );
}

// Mini cart (off by default)
test.describe( () => {
	test.beforeAll( async ( { pcpApi } ) => {
		await pcpApi.updatePcpStyling( {
			miniCart: { enabled: true, methods: [ gateways.payPal.id ] },
		} );
	} );

	for ( const testOrder of miniCartPayNowOnData ) {
		testVaultingExpress( testOrder, 'miniCart' );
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
		testVaultingExpress( testOrder, 'product' );
	}

	for ( const testOrder of cartPayNowOffData ) {
		testVaultingExpress( testOrder, 'cart' );
	}

	test.describe( () => {
		test.beforeAll( async ( { pcpApi } ) => {
			await pcpApi.updatePcpStyling( {
				miniCart: { enabled: true, methods: [ gateways.payPal.id ] },
			} );
		} );

		for ( const testOrder of miniCartPayNowOffData ) {
			testVaultingExpress( testOrder, 'miniCart' );
		}

		test.afterAll( async ( { pcpApi } ) => {
			await pcpApi.updatePcpStyling( { miniCart: { enabled: false } } );
		} );
	} );

	test.afterAll( async ( { pcpApi } ) => {
		await pcpApi.updatePcpSettings( { enablePayNow: true } );
	} );
} );
