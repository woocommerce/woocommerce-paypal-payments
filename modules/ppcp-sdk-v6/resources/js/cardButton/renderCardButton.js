/**
 * Renders the Basic Card button (BCDC) as its own payment-method row, which only
 * the classic pages have. Block checkout redirects to PayPal's hosted card page
 * instead; see checkout-block.js.
 *
 * @package
 */

import { speak } from '@wordpress/a11y';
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
 * The session whose card form is open, for closeCardForm().
 *
 * @type {?Object}
 */
let openedSession = null;

const CLOSED_NOTICE_CLASS = 'ppcp-card-form-closed-notice';

/**
 * Renders the card button into its gateway row, if it belongs on this page.
 *
 * Idempotent: it runs on every checkout update, which keeps the wrapper (it is
 * outside #payment), so a pass renders only into an empty wrapper.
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
 * Closes the open card form after the checkout total changed.
 *
 * The form keeps the order it created on click, so it would show the old total;
 * the next click creates an order for the new one. The guest session cannot
 * update an open form's amount; switch to that if PayPal adds it.
 *
 * Empties the wrapper for the caller to render a new button: the SDK can leave
 * the old one disabled after cancel(). The notice shows only while the card
 * method is selected, since otherwise the buyer never saw the form close.
 *
 * After an SDK error the form may already be closed; the SDK is expected to
 * ignore that cancel. A cancel failure is only logged: the buyer did nothing,
 * so an error notice would confuse them.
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
 * Forgets the open card form once the buyer closed or completed it, so a later
 * total change does not report closing it.
 */
export function markCardFormClosed() {
	openedSession = null;
}

/**
 * Whether the card button's payment method is selected. WooCommerce hides the
 * radio of a sole method but keeps it checked.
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
 * Tells the buyer why the card form closed, above the card button.
 *
 * Outside the wrapper, which initCardButton() renders into only when empty.
 * Removed on the next click, or on a payment method change, which hides the
 * wrapper but not the notice. A native change event, because WooCommerce's
 * payment_method_selected also fires on checkout updates.
 *
 * Announced through speak(), not role="status": screen readers often skip a
 * live region added together with its text.
 *
 * @param {HTMLElement} wrapper - The card button's wrapper.
 */
function showClosedNotice( wrapper ) {
	const message = __(
		'Your order total changed, so the card form was closed. Click the card button again to pay the new total.',
		'woocommerce-paypal-payments'
	);

	const notice = document.createElement( 'div' );
	notice.className = `woocommerce-info ${ CLOSED_NOTICE_CLASS }`;
	notice.textContent = message;

	wrapper.before( notice );
	speak( message );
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
