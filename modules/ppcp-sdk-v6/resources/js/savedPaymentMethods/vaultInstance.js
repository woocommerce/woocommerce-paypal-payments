/**
 * The SDK instance that renders the buyer's saved PayPal payment method.
 *
 * The saved-payment-methods component requires a client token scoped to the
 * buyer's vault id. The page's shared instance runs on the domain-scoped token
 * that every other component needs, so this surface gets an instance of its
 * own, created from the already loaded SDK script with its own token refresh.
 *
 * @package
 */

import { postJson } from '../utils/api';
import { createSdkInstance } from '../utils/createSdkInstance';
import { loadScript } from '../utils/scriptLoaders';
import { clientMetadataId } from '../sdkLoader';
import { TokenRefreshHandler } from '../tokenRefresh';

const INSTANCE_KEY = '__ppcpV6SavedPaymentMethodsInstance';

export const SAVED_PAYMENT_METHODS_COMPONENT = 'paypal-saved-payment-methods';

/**
 * @param {Object} config - The wc_ppcp_sdk_v6 config object.
 * @return {Promise<Object>} The SDK instance.
 */
async function createInstance( config ) {
	const fetchTokenData = () =>
		postJson( config.saved_payment_methods.ajax.client_token );

	const [ , tokenData ] = await Promise.all( [
		loadScript( config.sdk_url ),
		fetchTokenData(),
	] );

	if ( ! window.paypal?.createInstance ) {
		throw new Error( 'PayPal SDK v6 global not found after script load.' );
	}

	const instanceOptions = {
		clientToken: tokenData.client_token,
		components: [ SAVED_PAYMENT_METHODS_COMPONENT ],
		pageType: 'checkout',
		locale: config.locale,
		clientMetadataId: clientMetadataId(),
	};
	if ( config.bn_code ) {
		instanceOptions.partnerAttributionId = config.bn_code;
	}

	const sdkInstance = await createSdkInstance(
		window.paypal,
		instanceOptions
	);

	new TokenRefreshHandler().start( sdkInstance, fetchTokenData, tokenData );

	return sdkInstance;
}

/**
 * One instance per page view; a failed attempt is forgotten so the next
 * render tries again.
 *
 * @param {Object} config - The wc_ppcp_sdk_v6 config object.
 * @return {Promise<Object>} The SDK instance.
 */
export function loadSavedPaymentMethodsInstance( config ) {
	if ( ! window[ INSTANCE_KEY ] ) {
		window[ INSTANCE_KEY ] = createInstance( config ).catch( ( error ) => {
			delete window[ INSTANCE_KEY ];
			throw error;
		} );
	}

	return window[ INSTANCE_KEY ];
}
