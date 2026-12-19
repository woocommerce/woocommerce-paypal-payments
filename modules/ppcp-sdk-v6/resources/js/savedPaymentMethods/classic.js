/**
 * The saved PayPal payment method on the classic checkout.
 *
 * The server prints the container into the saved-token row of the buyer's
 * primary PayPal token, and leaves it out for carts that are not paid now
 * (free trials). It renders while the PayPal gateway is selected, also when the
 * buyer picks a new payment method, so the row never shows up empty. An
 * approved order id travels with the checkout form as `paypal_order_id`, and
 * only while the saved token is selected.
 *
 * @package
 */

import { hasJQuery } from '../utils/api';
import { handleError } from '../utils/errorHandler';
import { mountSavedMethod } from './editSession';

const PAYPAL_GATEWAY_ID = 'ppcp-gateway';
const CONTAINER_SELECTOR = '#ppcp-vault-component';
const TOKEN_INPUT_SELECTOR = 'input[name="wc-ppcp-gateway-payment-token"]';
const ORDER_ID_FIELD = 'paypal_order_id';

let mounted = null;
let mountedContainer = null;
// Bumped on every mount and unmount, so a mount that resolves after the buyer
// moved on is discarded.
let generation = 0;

/**
 * @return {?HTMLFormElement} The form that submits the order.
 */
function checkoutForm() {
	return (
		document.querySelector( 'form.checkout' ) ||
		document.querySelector( 'form#order_review' )
	);
}

/**
 * @param {string} orderId - The approved PayPal order id.
 */
function setOrderId( orderId ) {
	const form = checkoutForm();
	if ( ! form ) {
		return;
	}

	let input = form.querySelector( `input[name="${ ORDER_ID_FIELD }"]` );
	if ( ! input ) {
		input = document.createElement( 'input' );
		input.type = 'hidden';
		input.name = ORDER_ID_FIELD;
		form.appendChild( input );
	}
	input.value = orderId;
}

function clearOrderId() {
	document
		.querySelectorAll( `input[name="${ ORDER_ID_FIELD }"]` )
		.forEach( ( input ) => input.remove() );
}

/**
 * The server hides the row's own label in favor of the component; a component
 * that cannot render gives it back, so the buyer still sees what they select.
 *
 * @param {HTMLElement} container - The component's container.
 */
function revealTokenLabel( container ) {
	container
		.closest( 'li' )
		?.querySelector( 'label' )
		?.style.removeProperty( 'display' );
}

/**
 * @param {HTMLElement} container - The component's container.
 * @return {boolean} Whether the buyer pays with the PayPal gateway.
 */
function isGatewaySelected( container ) {
	const method = document.querySelector(
		'input[name="payment_method"]:checked'
	)?.value;

	return method === PAYPAL_GATEWAY_ID && container.isConnected;
}

/**
 * @param {Object} config - The wc_ppcp_sdk_v6 config object.
 * @return {boolean} Whether the buyer's saved PayPal token is selected.
 */
function isTokenSelected( config ) {
	const token = document.querySelector(
		`${ TOKEN_INPUT_SELECTOR }:checked`
	)?.value;

	return token === config.saved_payment_methods.wc_token_id;
}

/**
 * Editing the saved method means paying with it, so its radio gets selected.
 *
 * @param {Object} config - The wc_ppcp_sdk_v6 config object.
 */
function selectToken( config ) {
	if ( isTokenSelected( config ) ) {
		return;
	}

	const radio = document.querySelector(
		`${ TOKEN_INPUT_SELECTOR }[value="${ config.saved_payment_methods.wc_token_id }"]`
	);
	if ( radio ) {
		// WooCommerce toggles the new-method fields on this change event.
		jQuery( radio ).prop( 'checked', true ).trigger( 'change' );
	}
}

function unmount() {
	generation++;
	mounted?.destroy();
	mounted = null;
	mountedContainer = null;
	clearOrderId();
}

/**
 * @param {Object}      config    - The wc_ppcp_sdk_v6 config object.
 * @param {HTMLElement} container - The component's container.
 */
async function mount( config, container ) {
	const current = ++generation;
	mountedContainer = container;

	try {
		const method = await mountSavedMethod( container, config, {
			onApprove: ( orderId ) => {
				selectToken( config );
				setOrderId( orderId );
			},
			onCancel: clearOrderId,
			onError: ( error ) => {
				clearOrderId();
				handleError( error );
			},
		} );

		if ( current !== generation ) {
			method?.destroy();
			return;
		}
		mounted = method;
	} catch ( error ) {
		if ( current !== generation ) {
			return;
		}
		console.error(
			'[PPCP SDK v6] Saved PayPal payment method failed to render',
			error
		);
		revealTokenLabel( container );
	}
}

/**
 * @param {Object} config - The wc_ppcp_sdk_v6 config object.
 */
function sync( config ) {
	const container = document.querySelector( CONTAINER_SELECTOR );
	const show = !! container && isGatewaySelected( container );

	// An approved order belongs to the saved token; a new method ignores it.
	if ( ! isTokenSelected( config ) ) {
		clearOrderId();
	}

	if ( mountedContainer && ( ! show || mountedContainer !== container ) ) {
		unmount();
	}

	if ( show && ! mountedContainer ) {
		mount( config, container );
	}
}

/**
 * @param {Object} config - The wc_ppcp_sdk_v6 config object.
 */
export function initSavedPaymentMethod( config ) {
	if ( ! config.saved_payment_methods || ! hasJQuery() ) {
		return;
	}

	const onChange = () => sync( config );

	// updated_checkout rebuilds the saved-token rows, container included.
	jQuery( document.body ).on(
		'updated_checkout payment_method_selected',
		onChange
	);
	jQuery( document ).on( 'change', TOKEN_INPUT_SELECTOR, onChange );
	jQuery( document ).on( 'click', CONTAINER_SELECTOR, () =>
		selectToken( config )
	);

	sync( config );
}
