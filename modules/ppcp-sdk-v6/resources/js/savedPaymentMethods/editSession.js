/**
 * Renders the buyer's saved PayPal payment method and lets them switch the
 * funding instrument behind it in the PayPal paysheet.
 *
 * Approval only yields an order id (`commit: false`); the WC order captures it
 * when the buyer places it. A buyer who never opens the paysheet places the WC
 * order without one, and the server charges the saved payment method directly.
 *
 * @package
 */

import { createVaultOrder } from '../endpointsAdapter';
import {
	loadSavedPaymentMethodsInstance,
	SAVED_PAYMENT_METHODS_COMPONENT,
} from './vaultInstance';

/**
 * @typedef {Object} SavedMethodHandlers
 * @property {(orderId: string) => void} onApprove - The buyer approved the order.
 * @property {() => void}                onCancel  - The buyer closed the paysheet.
 * @property {(error: Error) => void}    onError   - The session failed.
 */

/**
 * @typedef {Object} MountedSavedMethod
 * @property {() => void} destroy - Ends the session and removes the markup.
 */

/**
 * The acceptance mark and brand label PayPal requires next to the component.
 *
 * @param {Document} doc - The document to build in.
 * @return {HTMLElement[]} The branding elements.
 */
function brandingElements( doc ) {
	const mark = doc.createElement( 'paypal-monogram' );
	// Without a color class the SDK draws the monogram in black.
	mark.className = 'paypal-white';

	const label = doc.createElement( 'strong' );
	label.className = 'ppcp-saved-payment-method__label';
	label.textContent = 'PayPal';

	return [ mark, label ];
}

/**
 * @param {HTMLElement}         container - Where the saved method renders.
 * @param {Object}              config    - The wc_ppcp_sdk_v6 config object.
 * @param {SavedMethodHandlers} handlers  - The session callbacks.
 * @return {Promise<MountedSavedMethod|null>} The mounted method, or null when
 *                                            the container left the DOM while
 *                                            the SDK instance was loading.
 */
export async function mountSavedMethod( container, config, handlers ) {
	const sdkInstance = await loadSavedPaymentMethodsInstance( config );

	if ( ! container.isConnected ) {
		return null;
	}

	const doc = container.ownerDocument;
	const row = doc.createElement( 'div' );
	row.className = 'ppcp-saved-payment-method';

	const element = doc.createElement( SAVED_PAYMENT_METHODS_COMPONENT );
	row.append( ...brandingElements( doc ), element );
	container.replaceChildren( row );

	// The SDK looks the element up when the session is created, so it must be in
	// the DOM first.
	const session = sdkInstance.createPayPalEditSavedPaymentSession( {
		commit: false,
		onApprove: ( data ) => handlers.onApprove( data.orderId ),
		onCancel: () => handlers.onCancel(),
		onError: ( error ) => handlers.onError( error ),
	} );

	// The order promise goes to start() unawaited: awaiting it first would
	// leave the click's user activation behind and the paysheet would be blocked.
	const start = () => {
		new Promise( ( resolve ) =>
			resolve(
				session.start(
					{ presentationMode: 'auto' },
					createVaultOrder( config )
				)
			)
		).catch( ( error ) => handlers.onError( error ) );
	};
	element.addEventListener( 'click', start );

	return {
		destroy() {
			element.removeEventListener( 'click', start );
			session.destroy();
			row.remove();
		},
	};
}
