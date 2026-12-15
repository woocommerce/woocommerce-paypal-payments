/**
 * Internal dependencies
 */
import { test } from '../../utils';
import { vaultingCheckout, vaultingExpress, vaultingGateway } from './_test-data';
import { testVaultingCheckout, testVaultingExpress } from './_test-scenarios';

const {
	savePaymentMethodData,
	acdcAdditionalCardData,
	vaultedPaymentMethodData,
} = vaultingCheckout;

const {
	testSavePaymentMethod,
	testAcdcAdditionalCard,
	testVaultedPaymentMethod,
} = testVaultingCheckout;

test.beforeAll( async ( { utils } ) => {
	await utils.configureStore( { enableClassicPages: false } );
} );

for ( const testOrder of vaultingGateway.checkoutData ) {
	testSavePaymentMethod( testOrder );
}

for ( const testOrder of savePaymentMethodData ) {
	testSavePaymentMethod( testOrder );
}

for ( const testOrder of acdcAdditionalCardData ) {
	testAcdcAdditionalCard( testOrder );
}

for ( const testOrder of vaultedPaymentMethodData ) {
	testVaultedPaymentMethod( testOrder );
}

const { checkoutPayNowOnData, checkoutPayNowOffData } = vaultingExpress;

for ( const testOrder of checkoutPayNowOnData ) {
	testVaultingExpress( testOrder, 'checkout' );
}

test.describe( 'Pay Now off', () => {
	test.beforeAll( async ( { pcpApi } ) => {
		await pcpApi.updatePcpSettings( { enablePayNow: false } );
	} );

	for ( const testOrder of checkoutPayNowOffData ) {
		testVaultingExpress( testOrder, 'checkout' );
	}

	test.afterAll( async ( { pcpApi } ) => {
		await pcpApi.updatePcpSettings( { enablePayNow: true } );
	} );
} );
