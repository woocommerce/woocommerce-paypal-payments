/**
 * Internal dependencies
 */
import { test } from '../../utils';
import { vaultingClassicCart, vaultingExpress } from './_test-data';
import {
	testVaultingClassicCart,
	testVaultingExpress,
} from './_test-scenarios';

const { savePaymentMethodData, vaultedPaymentMethodData } = vaultingClassicCart;
const { classicCartPayNowOnData, classicCartPayNowOffData } = vaultingExpress;

const { testSavePaymentMethod, testVaultedPaymentMethod } =
	testVaultingClassicCart;

test.beforeAll( async ( { utils } ) => {
	await utils.configureStore( { enableClassicPages: true } );
} );

for ( const testOrder of savePaymentMethodData ) {
	testSavePaymentMethod( testOrder );
}

for ( const testOrder of vaultedPaymentMethodData ) {
	testVaultedPaymentMethod( testOrder );
}

for ( const testOrder of classicCartPayNowOnData ) {
	testVaultingExpress( testOrder, 'classicCart' );
}

test.describe( 'Pay Now off', () => {
	test.beforeAll( async ( { pcpApi } ) => {
		await pcpApi.updatePcpSettings( { enablePayNow: false } );
	} );

	for ( const testOrder of classicCartPayNowOffData ) {
		testVaultingExpress( testOrder, 'classicCart' );
	}

	test.afterAll( async ( { pcpApi } ) => {
		await pcpApi.updatePcpSettings( { enablePayNow: true } );
	} );
} );
