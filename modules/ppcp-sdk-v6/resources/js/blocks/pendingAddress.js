/**
 * Keeps an express button click working while an address edit is pending.
 *
 * Pressing a button moves focus off the checkout field being edited, and
 * Blocks updates the cart on that blur. While it calculates, Blocks swaps the
 * express buttons for skeletons, so the release lands on a skeleton and the
 * click never fires. The two parts below work only together:
 * - keepAddressFieldFocused() stops the press from moving focus, so the
 *   click reaches the button.
 * - savePendingAddress() then sends the edit, so the PayPal order is not
 *   created from the address the server had before it.
 *
 * Remove this file and its callers once Blocks keeps rendered express buttons
 * during a recalculation: https://github.com/woocommerce/woocommerce/issues/72173
 *
 * @package
 */

import { select, subscribe } from '@wordpress/data';

const CART_STORE_KEY = 'wc/store/cart';

/**
 * Stops presses on the button from moving focus.
 *
 * @param {HTMLElement} button - The express button.
 * @return {() => void} Removes the listener.
 */
export function keepAddressFieldFocused( button ) {
	const keepFocus = ( event ) => event.preventDefault();
	button.addEventListener( 'mousedown', keepFocus );

	return () => button.removeEventListener( 'mousedown', keepFocus );
}

/**
 * Resolves once no customer data update is running.
 *
 * @return {Promise<void>} Resolves when the cart holds the saved address.
 */
function customerDataSaved() {
	if ( ! select( CART_STORE_KEY )?.isCustomerDataUpdating() ) {
		return Promise.resolve();
	}

	return new Promise( ( resolve ) => {
		const unsubscribe = subscribe( () => {
			if ( ! select( CART_STORE_KEY ).isCustomerDataUpdating() ) {
				unsubscribe();
				resolve();
			}
		}, CART_STORE_KEY );
	} );
}

/**
 * Sends the checkout field still being edited, then waits until the server
 * has it.
 *
 * Blocks sends address edits on a debounce and flushes it when an input
 * loses focus. Call this only once the express flow has started: before
 * that, the recalculation replaces the express buttons.
 *
 * @return {Promise<void>} Resolves when the cart holds the latest address.
 */
export function savePendingAddress() {
	const checkout = document.querySelector( '.wc-block-checkout' );
	const field = checkout?.ownerDocument.activeElement;

	if (
		field instanceof window.HTMLInputElement &&
		checkout.contains( field )
	) {
		field.blur();
	}

	return customerDataSaved();
}
