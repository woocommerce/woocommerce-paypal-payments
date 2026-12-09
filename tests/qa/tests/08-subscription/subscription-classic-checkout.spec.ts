/**
 * Internal dependencies
 */
import { test } from '../../utils';
import { products } from '../../resources';
import { subscriptionClassicCheckout, subscriptionExpress } from './_test-data';
import {
	testSubscriptionClassicCheckout,
	testSubscriptionExpress,
} from './_test-scenarios';

const { vaultingGuest, vaultingCustomer, payPalGuest, payPalCustomer } =
	subscriptionClassicCheckout;
const { classicCartPayNowOnData, classicCartPayNowOffData } =
	subscriptionExpress;

const { testSubscriptionOrderGuest, testSubscriptionOrderCustomer } =
	testSubscriptionClassicCheckout;

test.beforeAll( async ( { utils, pcpApi } ) => {
	await pcpApi.updatePcpSettings( {
		savePaypalAndVenmo: true,
		saveCardDetails: true,
	} );
	await utils.configureStore( {
		enableClassicPages: true,
		enableSubscriptionsPlugin: true,
		products: [ products.subscription100, products.subscriptionFreeTrial ],
	} );
} );

for ( const testOrder of vaultingGuest ) {
	testSubscriptionOrderGuest( testOrder );
}

for ( const testOrder of vaultingCustomer ) {
	testSubscriptionOrderCustomer( testOrder );
}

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

test.describe( 'PayPal Subscription', () => {
	test.beforeAll( async ( { utils, pcpApi } ) => {
		await pcpApi.updatePcpSettings( {
			savePaypalAndVenmo: false,
			saveCardDetails: false,
		} );
		await utils.configureStore( {
			products: [
				products.subscriptionPayPal,
				products.subscriptionPayPalFreeTrial,
			],
		} );
	} );

	test.afterAll( async ( { pcpApi } ) => {
		await pcpApi.updatePcpSettings( {
			savePaypalAndVenmo: true,
			saveCardDetails: true,
		} );
	} );

	for ( const testOrder of payPalGuest ) {
		testSubscriptionOrderGuest( testOrder );
	}

	for ( const testOrder of payPalCustomer ) {
		testSubscriptionOrderCustomer( testOrder );
	}
} );
