/**
 * Internal dependencies
 */
import { test } from '../../utils';
import {
	vaultingClassicCheckout,
	vaultingExpress,
	vaultingGateway,
} from './_test-data';
import {
	testVaultingClassicCheckout,
	testVaultingExpress,
} from './_test-scenarios';

const {
	savePaymentMethodData,
	acdcAdditionalCardData,
	vaultedPaymentMethodData,
} = vaultingClassicCheckout;

const {
	testSavePaymentMethod,
	testAcdcAdditionalCard,
	testVaultedPaymentMethod,
} = testVaultingClassicCheckout;

test.beforeAll( async ( { utils } ) => {
	await utils.configureStore( { enableClassicPages: true } );
} );

for ( const testOrder of vaultingGateway.classicCheckoutGatewayData ) {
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

for ( const testOrder of vaultingExpress.classicCheckoutGatewayData ) {
	testVaultingExpress( testOrder, 'classicCheckoutGateway' );
}
