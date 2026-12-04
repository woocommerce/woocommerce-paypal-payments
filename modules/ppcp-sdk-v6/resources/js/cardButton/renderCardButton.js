/**
 * Renders the Basic Card button (BCDC) as its own payment-method row, which only
 * the classic pages have. Block checkout redirects to PayPal's hosted card page
 * instead; see checkout-block.js.
 *
 * @package
 */

import { __ } from '@wordpress/i18n';

import { createOrder } from '../endpointsAdapter';
import { handleError } from '../utils/errorHandler';
import { FundingSources } from '../utils/fundingSources';
import { revealMethodGateway } from '../methods/gatewayPlacement';
import {
	CARD_BUTTON_CLICK_EVENT as CLICK_EVENT,
	createCardButtonElements,
} from './cardButtonElement';

/**
 * The session whose card form the buyer last opened. The open form keeps the
 * PayPal order it created on click, so closeCardForm() needs it when the total
 * changes.
 *
 * @type {?Object}
 */
let openedSession = null;

const CLOSED_NOTICE_CLASS = 'ppcp-card-form-closed-notice';

/**
 * Renders the card button into its gateway row, if it belongs on this page.
 *
 * Idempotent, because it runs again on every checkout update. The wrapper is
 * printed outside #payment, so the update keeps it and its button; a pass only
 * renders into a wrapper that is still empty.
 *
 * @param {Object}   config         - The wc_ppcp_sdk_v6 config object.
 * @param {Function} ensureSessions - Resolves the sessions for a context.
 * @return {Promise<void>} Resolves once the pass is done.
 */
export async function initCardButton( config, ensureSessions ) {
	if ( ! config.card_button?.row ) {
		return;
	}

	const findEmptyWrapper = () => {
		const el = document.querySelector( config.card_button.wrapper );
		return el && el.childElementCount === 0 ? el : null;
	};

	if ( ! findEmptyWrapper() ) {
		return;
	}

	const context = config.page_context;
	const { map } = await ensureSessions( context );

	// Asked again after the await, never only before it: the initial render and
	// the updated_checkout that follows it overlap, and a check that straddles
	// the await lets both through, appending the button twice.
	const target = findEmptyWrapper();
	if ( ! target ) {
		return;
	}

	// No session means the buyer is not eligible for cards; the row stays hidden
	// and "Place order" stays visible, so the checkout still offers a way to pay.
	const session = map[ FundingSources.CARD ];
	if ( ! session ) {
		return;
	}

	const { container, button } = createCardButtonElements(
		config.card_button.styles,
		config.buyer_country
	);
	target.appendChild( container );

	button.addEventListener( CLICK_EVENT, async () => {
		openedSession = session;
		removeClosedNotice();

		try {
			await session.start(
				// Naming the target beats the SDK's "last clicked button"
				// fallback, ambient state on a page that also carries the
				// express buttons. 'auto' is the only mode this session takes.
				{ presentationMode: 'auto', targetElement: button },
				createOrder(
					config,
					context,
					FundingSources.CARD,
					undefined,
					config.card_button.payment_method
				)
			);
		} catch ( error ) {
			handleError( error );
		}
	} );

	// After insertion, so the row counts as rendered when the placement logic
	// decides what to do with "Place order".
	revealMethodGateway( {
		id: config.card_button.payment_method,
		wrapper: config.card_button.wrapper,
	} );
}

/**
 * Closes the card form, if the buyer opened one, after the checkout total changed.
 *
 * The form keeps the PayPal order it created on click, so it would go on showing
 * the old total. Closed, the next click creates an order for the new total.
 * Updating the open form instead would be smoother, but the guest session offers
 * no way to change its amount; replace this if PayPal adds one.
 *
 * The button is removed as well, and the caller renders a new one with
 * initCardButton(): after a cancel() the SDK sometimes leaves the button disabled.
 * A notice above it tells the buyer why the form closed, but only while the card
 * method is selected: with another method picked, the buyer cannot see the form,
 * and a notice about it closing would only confuse them. Coming back, they find a
 * fresh button that opens a form for the new total.
 *
 * The session is not tracked as closed when the buyer closes the form, so this may
 * cancel a session with no open form; the SDK is expected to ignore that. A failure
 * is only logged: the buyer did nothing, so an error notice would confuse them.
 *
 * @param {Object} config - The wc_ppcp_sdk_v6 config object.
 */
export function closeCardForm( config ) {
	const session = openedSession;
	if ( ! session ) {
		return;
	}

	openedSession = null;

	try {
		session.cancel();
	} catch ( error ) {
		console.error( '[PPCP SDK v6]', error );
	}

	const wrapper = document.querySelector( config.card_button?.wrapper );
	if ( ! wrapper ) {
		return;
	}

	wrapper.replaceChildren();

	if ( isCardMethodSelected( config ) ) {
		showClosedNotice( wrapper );
	}
}

/**
 * Whether the buyer has the card button's payment method selected.
 *
 * WooCommerce keeps the radio checked even when it hides it because only one
 * method is offered.
 *
 * @param {Object} config - The wc_ppcp_sdk_v6 config object.
 * @return {boolean} True when the card method's radio is checked.
 */
function isCardMethodSelected( config ) {
	return (
		document.querySelector( 'input[name="payment_method"]:checked' )
			?.value === config.card_button?.payment_method
	);
}

/**
 * Tells the buyer why the card form disappeared, above the card button.
 *
 * Next to the wrapper, not in it: initCardButton() renders only into an empty
 * wrapper. Never shown twice: a close needs a click first, and the click removes
 * the notice.
 *
 * Removed when the buyer picks another payment method: the wrapper is hidden
 * then, and the notice outside it would be left behind. A native change event,
 * because WooCommerce's payment_method_selected also fires on checkout updates.
 *
 * @param {HTMLElement} wrapper - The card button's wrapper.
 */
function showClosedNotice( wrapper ) {
	const notice = document.createElement( 'div' );
	notice.className = `woocommerce-info ${ CLOSED_NOTICE_CLASS }`;
	notice.setAttribute( 'role', 'status' );
	notice.textContent = __(
		'Your order total changed, so the card form was closed. Click the card button again to pay the new total.',
		'woocommerce-paypal-payments'
	);

	wrapper.before( notice );
	document.addEventListener( 'change', removeOnPaymentMethodChange );
}

function removeOnPaymentMethodChange( event ) {
	if ( event.target?.name === 'payment_method' ) {
		removeClosedNotice();
	}
}

function removeClosedNotice() {
	document.querySelector( `.${ CLOSED_NOTICE_CLASS }` )?.remove();
	document.removeEventListener( 'change', removeOnPaymentMethodChange );
}
