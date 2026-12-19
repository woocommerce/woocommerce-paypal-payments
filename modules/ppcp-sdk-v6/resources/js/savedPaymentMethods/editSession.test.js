const mockLoadInstance = jest.fn();
jest.mock( './vaultInstance', () => ( {
	loadSavedPaymentMethodsInstance: ( ...args ) => mockLoadInstance( ...args ),
	SAVED_PAYMENT_METHODS_COMPONENT: 'paypal-saved-payment-methods',
} ) );

const mockCreateVaultOrder = jest.fn();
jest.mock( '../endpointsAdapter', () => ( {
	createVaultOrder: ( ...args ) => mockCreateVaultOrder( ...args ),
} ) );

import { mountSavedMethod } from './editSession';

const config = { saved_payment_methods: { ajax: {} } };

let container;
let session;
let sessionOptions;
let elementInDomAtCreation;
let handlers;

beforeEach( () => {
	jest.clearAllMocks();
	document.body.innerHTML = '<div id="host"></div>';
	container = document.getElementById( 'host' );

	session = {
		start: jest.fn().mockResolvedValue(),
		destroy: jest.fn(),
	};
	elementInDomAtCreation = null;
	const sdkInstance = {
		createPayPalEditSavedPaymentSession: jest.fn( ( options ) => {
			sessionOptions = options;
			elementInDomAtCreation = container.querySelector(
				'paypal-saved-payment-methods'
			);
			return session;
		} ),
	};
	mockLoadInstance.mockResolvedValue( sdkInstance );
	mockCreateVaultOrder.mockReturnValue( new Promise( () => {} ) );

	handlers = {
		onApprove: jest.fn(),
		onCancel: jest.fn(),
		onError: jest.fn(),
	};
} );

describe( 'mountSavedMethod', () => {
	test( 'renders the monogram, the PayPal label and the component into the container', async () => {
		await mountSavedMethod( container, config, handlers );

		expect( container.querySelector( 'paypal-monogram' ) ).not.toBeNull();
		// Without this class the SDK draws a black monogram.
		expect(
			container.querySelector( 'paypal-monogram' ).className
		).toBe( 'paypal-white' );
		expect(
			container.querySelector( '.ppcp-saved-payment-method__label' )
				.textContent
		).toBe( 'PayPal' );
		expect(
			container.querySelector( 'paypal-saved-payment-methods' )
		).not.toBeNull();
	} );

	test( 'puts the component in the DOM before the SDK creates the session, since the SDK looks it up then', async () => {
		await mountSavedMethod( container, config, handlers );

		expect( elementInDomAtCreation ).not.toBeNull();
	} );

	test( 'creates a session that does not commit the order', async () => {
		await mountSavedMethod( container, config, handlers );

		expect( sessionOptions.commit ).toBe( false );
	} );

	test( 'returns null and renders nothing when the container left the DOM while the instance loaded', async () => {
		container.remove();

		const result = await mountSavedMethod( container, config, handlers );

		expect( result ).toBeNull();
		expect( container.childElementCount ).toBe( 0 );
	} );

	describe( 'session callbacks', () => {
		test( 'onApprove hands the approved order id to the handler', async () => {
			await mountSavedMethod( container, config, handlers );

			sessionOptions.onApprove( { orderId: 'ORDER-1' } );

			expect( handlers.onApprove ).toHaveBeenCalledWith( 'ORDER-1' );
		} );

		test( 'onCancel and onError reach the handlers', async () => {
			await mountSavedMethod( container, config, handlers );
			const error = new Error( 'boom' );

			sessionOptions.onCancel();
			sessionOptions.onError( error );

			expect( handlers.onCancel ).toHaveBeenCalledTimes( 1 );
			expect( handlers.onError ).toHaveBeenCalledWith( error );
		} );
	} );

	describe( 'clicking the component', () => {
		const click = () =>
			container
				.querySelector( 'paypal-saved-payment-methods' )
				.dispatchEvent( new Event( 'click' ) );

		test( 'starts the session in auto presentation mode with the order promise left unawaited', async () => {
			const orderPromise = new Promise( () => {} );
			mockCreateVaultOrder.mockReturnValue( orderPromise );
			await mountSavedMethod( container, config, handlers );

			click();

			// Synchronous: awaiting the order first would lose the click's user
			// activation and the paysheet would be blocked.
			expect( session.start ).toHaveBeenCalledTimes( 1 );
			expect( session.start ).toHaveBeenCalledWith(
				{ presentationMode: 'auto' },
				orderPromise
			);
			expect( mockCreateVaultOrder ).toHaveBeenCalledWith( config );
		} );

		test( 'reports a rejected start to onError', async () => {
			const error = new Error( 'paysheet blocked' );
			session.start.mockRejectedValue( error );
			await mountSavedMethod( container, config, handlers );

			click();
			await new Promise( ( r ) => setTimeout( r, 0 ) );

			expect( handlers.onError ).toHaveBeenCalledWith( error );
		} );

		test( 'reports a start that throws synchronously to onError instead of leaving it uncaught', async () => {
			const error = new Error( 'sync failure' );
			session.start.mockImplementation( () => {
				throw error;
			} );
			await mountSavedMethod( container, config, handlers );

			expect( click ).not.toThrow();
			await new Promise( ( r ) => setTimeout( r, 0 ) );

			expect( handlers.onError ).toHaveBeenCalledWith( error );
		} );
	} );

	describe( 'destroy()', () => {
		test( 'ends the session and removes the markup', async () => {
			const mounted = await mountSavedMethod(
				container,
				config,
				handlers
			);

			mounted.destroy();

			expect( session.destroy ).toHaveBeenCalledTimes( 1 );
			expect( container.childElementCount ).toBe( 0 );
		} );

		test( 'stops reacting to clicks on the removed component', async () => {
			const mounted = await mountSavedMethod(
				container,
				config,
				handlers
			);
			const element = container.querySelector(
				'paypal-saved-payment-methods'
			);

			mounted.destroy();
			element.dispatchEvent( new Event( 'click' ) );

			expect( session.start ).not.toHaveBeenCalled();
		} );
	} );
} );
