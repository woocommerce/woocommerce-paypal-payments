import '@ppcp-test/helpers/silenceConsole';

const mockCreateOrder = jest.fn();
jest.mock( '../endpointsAdapter', () => ( {
	createOrder: ( ...args ) => mockCreateOrder( ...args ),
} ) );

const mockHandleError = jest.fn();
jest.mock( '../utils/errorHandler', () => ( {
	handleError: ( ...args ) => mockHandleError( ...args ),
} ) );

const mockRevealWalletGateway = jest.fn();
jest.mock( '../methods/gatewayPlacement', () => ( {
	revealMethodGateway: ( ...args ) => mockRevealWalletGateway( ...args ),
} ) );

jest.mock( '@wordpress/a11y', () => ( {
	speak: jest.fn(),
} ) );

import { speak } from '@wordpress/a11y';
import {
	closeCardForm,
	initCardButton,
	markCardFormClosed,
} from './renderCardButton';

const baseConfig = ( overrides = {} ) => ( {
	page_context: 'checkout',
	buyer_country: 'US',
	card_button: {
		row: true,
		wrapper: '#card-button-wrapper',
		payment_method: 'ppcp-card-button-gateway',
		styles: {},
	},
	...overrides,
} );

function sessionsWithCard( session ) {
	return jest.fn().mockResolvedValue( { map: { card: session } } );
}

beforeEach( () => {
	jest.clearAllMocks();
	document.body.innerHTML = '<div id="card-button-wrapper"></div>';
} );

// The opened session is module state; forget it so no test inherits one.
afterEach( () => {
	closeCardForm( baseConfig() );
} );

describe( 'initCardButton', () => {
	test( 'does nothing when card_button.row is false', async () => {
		const ensureSessions = jest.fn();

		await initCardButton(
			baseConfig( { card_button: { row: false } } ),
			ensureSessions
		);

		expect( ensureSessions ).not.toHaveBeenCalled();
		expect( document.querySelector( '#card-button-wrapper' ).childElementCount ).toBe( 0 );
	} );

	test( 'does nothing when the wrapper is not in the DOM', async () => {
		document.body.innerHTML = '';
		const ensureSessions = jest.fn();

		await initCardButton( baseConfig(), ensureSessions );

		expect( ensureSessions ).not.toHaveBeenCalled();
	} );

	test( 'does nothing when the wrapper already has children', async () => {
		document.querySelector( '#card-button-wrapper' ).innerHTML =
			'<button></button>';
		const ensureSessions = jest.fn();

		await initCardButton( baseConfig(), ensureSessions );

		expect( ensureSessions ).not.toHaveBeenCalled();
	} );

	test( 'renders one button when the initial render and a checkout update overlap', async () => {
		const session = { start: jest.fn() };
		const config = baseConfig();
		const ensureSessions = sessionsWithCard( session );

		const first = initCardButton( config, ensureSessions );
		const second = initCardButton( config, ensureSessions );
		await Promise.all( [ first, second ] );

		const wrapper = document.querySelector( '#card-button-wrapper' );
		expect( wrapper.childElementCount ).toBe( 1 );
		expect(
			wrapper.querySelectorAll( 'paypal-basic-card-container' )
		).toHaveLength( 1 );
	} );

	test( 'lands the button in the replacement wrapper when the order-review DOM is swapped mid-flight', async () => {
		const session = { start: jest.fn() };
		const config = baseConfig();
		const oldWrapper = document.querySelector( '#card-button-wrapper' );

		const ensureSessions = jest.fn().mockImplementation( async () => {
			oldWrapper.remove();
			const newWrapper = document.createElement( 'div' );
			newWrapper.id = 'card-button-wrapper';
			document.body.appendChild( newWrapper );
			return { map: { card: session } };
		} );

		await initCardButton( config, ensureSessions );

		expect( oldWrapper.childElementCount ).toBe( 0 );
		expect(
			document.querySelector( '#card-button-wrapper' )
				.childElementCount
		).toBe( 1 );
	} );

	test( 'leaves the row empty and does not reveal the gateway when no card session exists (buyer ineligible)', async () => {
		const ensureSessions = jest
			.fn()
			.mockResolvedValue( { map: {} } );

		await initCardButton( baseConfig(), ensureSessions );

		expect(
			document.querySelector( '#card-button-wrapper' ).childElementCount
		).toBe( 0 );
		expect( mockRevealWalletGateway ).not.toHaveBeenCalled();
	} );

	test( 'assembles the button inside its container before either enters the document', async () => {
		const session = { start: jest.fn() };
		const target = document.querySelector( '#card-button-wrapper' );
		let containerAtInsertion = null;
		const originalAppendChild = target.appendChild.bind( target );
		target.appendChild = jest.fn( ( node ) => {
			containerAtInsertion = {
				tagName: node.tagName,
				childTagName: node.firstElementChild?.tagName,
				childAlreadyConnected: node.firstElementChild?.isConnected,
			};
			return originalAppendChild( node );
		} );

		await initCardButton( baseConfig(), sessionsWithCard( session ) );

		expect( containerAtInsertion.tagName ).toBe(
			'PAYPAL-BASIC-CARD-CONTAINER'
		);
		expect( containerAtInsertion.childTagName ).toBe(
			'PAYPAL-BASIC-CARD-BUTTON'
		);
		// The button was inside the container before either node was connected.
		expect( containerAtInsertion.childAlreadyConnected ).toBe( false );
	} );

	test( 'reveals the wallet gateway row after the button is inserted', async () => {
		const session = { start: jest.fn() };

		await initCardButton( baseConfig(), sessionsWithCard( session ) );

		expect(
			document.querySelector( '#card-button-wrapper' ).childElementCount
		).toBeGreaterThan( 0 );
		expect( mockRevealWalletGateway ).toHaveBeenCalledWith( {
			id: 'ppcp-card-button-gateway',
			wrapper: '#card-button-wrapper',
		} );
	} );

	test( 'does not react to a plain click event', async () => {
		const session = { start: jest.fn() };

		await initCardButton( baseConfig(), sessionsWithCard( session ) );

		const button = document.querySelector(
			'#card-button-wrapper paypal-basic-card-button'
		);
		button.dispatchEvent( new Event( 'click', { bubbles: true } ) );

		expect( session.start ).not.toHaveBeenCalled();
	} );

	test( 'starts the session with the button as target and forwards the gateway id to createOrder on bcdc-click', async () => {
		const session = {
			start: jest.fn().mockResolvedValue( undefined ),
			cancel: jest.fn(),
		};
		const config = baseConfig();
		mockCreateOrder.mockReturnValue( 'ORDER_PROMISE' );

		await initCardButton( config, sessionsWithCard( session ) );

		const button = document.querySelector(
			'#card-button-wrapper paypal-basic-card-button'
		);
		button.dispatchEvent( new Event( 'bcdc-click' ) );
		await Promise.resolve();
		await Promise.resolve();

		expect( mockCreateOrder ).toHaveBeenCalledWith(
			config,
			'checkout',
			'card',
			undefined,
			'ppcp-card-button-gateway'
		);
		expect( session.start ).toHaveBeenCalledWith(
			{ presentationMode: 'auto', targetElement: button },
			'ORDER_PROMISE'
		);
	} );

	test( 'routes a thrown session.start error to handleError', async () => {
		const error = new Error( 'card session failed' );
		const session = {
			start: jest.fn().mockRejectedValue( error ),
			cancel: jest.fn(),
		};

		await initCardButton( baseConfig(), sessionsWithCard( session ) );

		const button = document.querySelector(
			'#card-button-wrapper paypal-basic-card-button'
		);
		button.dispatchEvent( new Event( 'bcdc-click' ) );
		await Promise.resolve();
		await Promise.resolve();

		expect( mockHandleError ).toHaveBeenCalledWith( error );
	} );
} );

describe( 'closeCardForm', () => {
	const cardButton = () =>
		document.querySelector(
			'#card-button-wrapper paypal-basic-card-button'
		);

	async function renderAndClick( session ) {
		await initCardButton( baseConfig(), sessionsWithCard( session ) );
		cardButton().dispatchEvent( new Event( 'bcdc-click' ) );
		await Promise.resolve();
	}

	const openSession = () => ( {
		start: jest.fn().mockResolvedValue( undefined ),
		cancel: jest.fn(),
	} );

	test( 'cancels the session whose card form the buyer opened', async () => {
		const session = openSession();
		await renderAndClick( session );

		closeCardForm( baseConfig() );

		expect( session.cancel ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'empties the card wrapper after the form was closed, because the SDK can leave the old button disabled', async () => {
		await renderAndClick( openSession() );

		closeCardForm( baseConfig() );

		expect(
			document.querySelector( '#card-button-wrapper' ).childElementCount
		).toBe( 0 );
	} );

	test( 'does nothing when the buyer never opened the card form', async () => {
		const session = openSession();
		await initCardButton( baseConfig(), sessionsWithCard( session ) );

		closeCardForm( baseConfig() );

		expect( session.cancel ).not.toHaveBeenCalled();
		expect( cardButton() ).not.toBeNull();
	} );

	test( 'renders a fresh button into the emptied wrapper', async () => {
		const session = openSession();
		await renderAndClick( session );
		const oldButton = cardButton();
		closeCardForm( baseConfig() );

		await initCardButton( baseConfig(), sessionsWithCard( session ) );

		expect( cardButton() ).not.toBeNull();
		expect( cardButton() ).not.toBe( oldButton );
	} );

	test( 'cancels only once when called again after the form was closed', async () => {
		const session = openSession();
		await renderAndClick( session );

		closeCardForm( baseConfig() );
		closeCardForm( baseConfig() );

		expect( session.cancel ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'cancels again after the buyer reopens the form on the fresh button', async () => {
		const session = openSession();
		await renderAndClick( session );
		closeCardForm( baseConfig() );
		await initCardButton( baseConfig(), sessionsWithCard( session ) );
		cardButton().dispatchEvent( new Event( 'bcdc-click' ) );
		await Promise.resolve();

		closeCardForm( baseConfig() );

		expect( session.cancel ).toHaveBeenCalledTimes( 2 );
	} );

	describe( 'after markCardFormClosed', () => {
		const NOTICE_SELECTOR = '.ppcp-card-form-closed-notice';

		beforeEach( () => {
			const radio = document.createElement( 'input' );
			radio.type = 'radio';
			radio.name = 'payment_method';
			radio.value = 'ppcp-card-button-gateway';
			radio.checked = true;
			document.body.appendChild( radio );
		} );

		test( 'closeCardForm does not cancel, empty the wrapper or show the notice, because the buyer closed the form themselves', async () => {
			const session = openSession();
			await renderAndClick( session );

			markCardFormClosed();
			closeCardForm( baseConfig() );

			expect( session.cancel ).not.toHaveBeenCalled();
			expect( cardButton() ).not.toBeNull();
			expect( document.querySelector( NOTICE_SELECTOR ) ).toBeNull();
		} );

		test( 'closeCardForm cancels again once the buyer clicks the card button again', async () => {
			const session = openSession();
			await renderAndClick( session );
			markCardFormClosed();

			cardButton().dispatchEvent( new Event( 'bcdc-click' ) );
			await Promise.resolve();
			closeCardForm( baseConfig() );

			expect( session.cancel ).toHaveBeenCalledTimes( 1 );
			expect( document.querySelector( NOTICE_SELECTOR ) ).not.toBeNull();
		} );
	} );

	test( 'swallows a cancel failure without showing a checkout error notice', async () => {
		const session = openSession();
		session.cancel.mockImplementation( () => {
			throw new Error( 'cancel failed' );
		} );
		await renderAndClick( session );

		expect( () => closeCardForm( baseConfig() ) ).not.toThrow();
		expect( mockHandleError ).not.toHaveBeenCalled();
	} );

	test( 'still empties the card wrapper when cancel fails', async () => {
		const session = openSession();
		session.cancel.mockImplementation( () => {
			throw new Error( 'cancel failed' );
		} );
		await renderAndClick( session );

		closeCardForm( baseConfig() );

		expect(
			document.querySelector( '#card-button-wrapper' ).childElementCount
		).toBe( 0 );
	} );

	describe( 'closed notice', () => {
		const NOTICE_SELECTOR = '.ppcp-card-form-closed-notice';
		const notices = () => document.querySelectorAll( NOTICE_SELECTOR );

		const changePaymentMethodInput = ( name ) => {
			const input = document.createElement( 'input' );
			input.name = name;
			document.body.appendChild( input );
			input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		};

		const selectPaymentMethod = ( value, { hidden = false } = {} ) => {
			document
				.querySelectorAll( 'input[name="payment_method"]' )
				.forEach( ( radio ) => radio.remove() );
			const radio = document.createElement( 'input' );
			radio.type = 'radio';
			radio.name = 'payment_method';
			radio.value = value;
			radio.checked = true;
			if ( hidden ) {
				radio.style.display = 'none';
			}
			document.body.appendChild( radio );
		};

		beforeEach( () => {
			selectPaymentMethod( 'ppcp-card-button-gateway' );
		} );

		async function openAndClose( session = openSession() ) {
			await renderAndClick( session );
			closeCardForm( baseConfig() );
			return session;
		}

		test( 'shows the notice right before the card wrapper, outside it', async () => {
			await openAndClose();

			const wrapper = document.querySelector( '#card-button-wrapper' );
			const notice = wrapper.previousElementSibling;
			expect( notice ).toBe( document.querySelector( NOTICE_SELECTOR ) );
			expect( notice.classList.contains( 'woocommerce-info' ) ).toBe(
				true
			);
			expect( notice.textContent ).toBe(
				'Your order total changed, so the card form was closed. Click the card button again to pay the new total.'
			);
			expect( wrapper.contains( notice ) ).toBe( false );
		} );

		test( 'announces the notice text through speak() instead of marking the notice as a live region', async () => {
			await openAndClose();

			const notice = document.querySelector( NOTICE_SELECTOR );
			expect( notice.hasAttribute( 'role' ) ).toBe( false );
			expect( speak ).toHaveBeenCalledTimes( 1 );
			expect( speak ).toHaveBeenCalledWith( notice.textContent );
		} );

		test( 'shows the notice when the card radio is checked but hidden, as WooCommerce does with a single method', async () => {
			selectPaymentMethod( 'ppcp-card-button-gateway', { hidden: true } );

			await openAndClose();

			expect( notices() ).toHaveLength( 1 );
		} );

		test( 'shows no notice when another payment method is selected, yet still cancels the session and empties the wrapper', async () => {
			selectPaymentMethod( 'ppcp-gateway' );

			const session = await openAndClose();

			expect( notices() ).toHaveLength( 0 );
			expect( speak ).not.toHaveBeenCalled();
			expect( session.cancel ).toHaveBeenCalledTimes( 1 );
			expect(
				document.querySelector( '#card-button-wrapper' )
					.childElementCount
			).toBe( 0 );
		} );

		test( 'shows no notice when no payment method radio is checked, yet still cancels the session and empties the wrapper', async () => {
			document
				.querySelectorAll( 'input[name="payment_method"]' )
				.forEach( ( radio ) => radio.remove() );

			const session = await openAndClose();

			expect( notices() ).toHaveLength( 0 );
			expect( session.cancel ).toHaveBeenCalledTimes( 1 );
			expect(
				document.querySelector( '#card-button-wrapper' )
					.childElementCount
			).toBe( 0 );
		} );

		test( 'shows only one notice when the form is reopened and closed again', async () => {
			const session = await openAndClose();
			await initCardButton( baseConfig(), sessionsWithCard( session ) );
			cardButton().dispatchEvent( new Event( 'bcdc-click' ) );
			await Promise.resolve();

			closeCardForm( baseConfig() );

			expect( notices() ).toHaveLength( 1 );
		} );

		test( 'shows no notice when no form was opened', async () => {
			await initCardButton(
				baseConfig(),
				sessionsWithCard( openSession() )
			);

			closeCardForm( baseConfig() );

			expect( notices() ).toHaveLength( 0 );
			expect( speak ).not.toHaveBeenCalled();
		} );

		test( 'shows no notice when the card wrapper is missing', async () => {
			await renderAndClick( openSession() );
			document.querySelector( '#card-button-wrapper' ).remove();

			expect( () => closeCardForm( baseConfig() ) ).not.toThrow();

			expect( notices() ).toHaveLength( 0 );
		} );

		test( 'removes the notice when the buyer clicks the new card button', async () => {
			const session = await openAndClose();
			await initCardButton( baseConfig(), sessionsWithCard( session ) );
			expect( notices() ).toHaveLength( 1 );

			cardButton().dispatchEvent( new Event( 'bcdc-click' ) );

			expect( notices() ).toHaveLength( 0 );
		} );

		test( 'removes the notice when the buyer picks a payment method', async () => {
			await openAndClose();

			changePaymentMethodInput( 'payment_method' );

			expect( notices() ).toHaveLength( 0 );
		} );

		test( 'keeps the notice when another input changes', async () => {
			await openAndClose();

			changePaymentMethodInput( 'billing_email' );

			expect( notices() ).toHaveLength( 1 );
		} );

		test( 'removes a later notice on a payment method change after an earlier one was removed', async () => {
			const session = await openAndClose();
			changePaymentMethodInput( 'payment_method' );
			await initCardButton( baseConfig(), sessionsWithCard( session ) );
			cardButton().dispatchEvent( new Event( 'bcdc-click' ) );
			await Promise.resolve();
			closeCardForm( baseConfig() );
			expect( notices() ).toHaveLength( 1 );

			changePaymentMethodInput( 'payment_method' );

			expect( notices() ).toHaveLength( 0 );
		} );
	} );
} );
