/**
 * Internal dependencies
 */
import { test } from '../../utils';
import {
	vaultingCheckout,
	vaultingExpress,
	vaultingGateway,
} from './_test-data';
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

for ( const testOrder of vaultingGateway.checkoutGatewayData ) {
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

const {
	checkoutExpressPayNowOnData,
	checkoutGatewayData,
	checkoutExpressPayNowOffData,
} = vaultingExpress;

for ( const testOrder of checkoutExpressPayNowOnData ) {
	testVaultingExpress( testOrder, 'checkoutExpress' );
}

for ( const testOrder of checkoutGatewayData ) {
	testVaultingExpress( testOrder, 'checkoutGateway' );
}

test.describe( 'Pay Now off', () => {
	test.beforeAll( async ( { pcpApi } ) => {
		await pcpApi.updatePcpSettings( { enablePayNow: false } );
	} );

	for ( const testOrder of checkoutExpressPayNowOffData ) {
		testVaultingExpress( testOrder, 'checkoutExpress' );
	}

	test.afterAll( async ( { pcpApi } ) => {
		await pcpApi.updatePcpSettings( { enablePayNow: true } );
	} );
} );
