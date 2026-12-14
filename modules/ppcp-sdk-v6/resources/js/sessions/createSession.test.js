const mockApproveOrder = jest.fn();
jest.mock( '../endpointsAdapter', () => ( {
	approveOrder: ( ...args ) => mockApproveOrder( ...args ),
} ) );

const mockAddressChange = jest.fn();
const mockOptionsChange = jest.fn();
jest.mock( './shippingHandler', () => ( {
	handleShippingAddressChange: ( ...args ) => mockAddressChange( ...args ),
	handleShippingOptionsChange: ( ...args ) => mockOptionsChange( ...args ),
} ) );

const mockRefreshCartUi = jest.fn();
jest.mock( '../utils/cartUi', () => ( {
	refreshCartUi: ( ...args ) => mockRefreshCartUi( ...args ),
} ) );

jest.mock( '../utils/api', () => ( { hasJQuery: () => false } ) );
jest.mock( '../utils/errorHandler', () => ( {
	handleError: jest.fn(),
	handleWarning: jest.fn(),
} ) );

import { createSession, SUPPORTED_METHODS } from './createSession';

// Captures the session config and requested factory so the built handlers can be inspected.
function fakeSdk() {
	const capture = {};
	const recordFactoryCall = ( factory ) => ( config ) => {
		capture.factory = factory;
		capture.config = config;
		return { session: true };
	};
	return {
		capture,
		createPayPalOneTimePaymentSession: recordFactoryCall(
			'createPayPalOneTimePaymentSession'
		),
		createVenmoOneTimePaymentSession: recordFactoryCall(
			'createVenmoOneTimePaymentSession'
		),
		createPayLaterOneTimePaymentSession: recordFactoryCall(
			'createPayLaterOneTimePaymentSession'
		),
		createGooglePayOneTimePaymentSession: recordFactoryCall(
			'createGooglePayOneTimePaymentSession'
		),
		createApplePayOneTimePaymentSession: recordFactoryCall(
			'createApplePayOneTimePaymentSession'
		),
		createPayPalGuestOneTimePaymentSession: recordFactoryCall(
			'createPayPalGuestOneTimePaymentSession'
		),
	};
}

beforeEach( () => {
	mockApproveOrder.mockReset();
	mockAddressChange.mockReset();
	mockOptionsChange.mockReset();
	mockRefreshCartUi.mockReset();
} );

describe( 'SUPPORTED_METHODS', () => {
	test( 'lists the methods a session factory exists for, driving the boot.js redraw check', () => {
		expect( SUPPORTED_METHODS ).toEqual( [
			'paypal',
			'venmo',
			'paylater',
			'googlepay',
			'applepay',
			'card',
		] );
	} );
} );

describe( 'createSession', () => {
	test( 'default onApprove routes to the classic approveOrder flow, passing no paymentMethod for paypal', async () => {
		const sdk = fakeSdk();
		const config = { shipping: {} };

		createSession( sdk, 'paypal', config, 'cart' );
		await sdk.capture.config.onApprove( { orderId: 'ORDER1' } );

		expect( mockApproveOrder ).toHaveBeenCalledWith(
			config,
			'cart',
			'paypal',
			'ORDER1',
			{},
			undefined
		);
	} );

	test( 'a provided onApprove replaces the default', async () => {
		const sdk = fakeSdk();
		const onApprove = jest.fn();

		createSession( sdk, 'paypal', { shipping: {} }, 'checkout-block', {
			onApprove,
		} );
		await sdk.capture.config.onApprove( { orderId: 'ORDER2' } );

		expect( onApprove ).toHaveBeenCalledWith( { orderId: 'ORDER2' } );
		expect( mockApproveOrder ).not.toHaveBeenCalled();
	} );

	test( 'provided shipping handlers attach even when the classic condition is false', () => {
		const sdk = fakeSdk();
		const onShippingAddressChange = jest.fn();
		const onShippingOptionsChange = jest.fn();

		// shipping.in_context has no entry for this context, so the classic path would attach nothing.
		createSession( sdk, 'paypal', { shipping: {} }, 'checkout-block', {
			onShippingAddressChange,
			onShippingOptionsChange,
		} );

		expect( sdk.capture.config.onShippingAddressChange ).toBe(
			onShippingAddressChange
		);
		expect( sdk.capture.config.onShippingOptionsChange ).toBe(
			onShippingOptionsChange
		);
	} );

	test( 'no shipping handlers when neither an override nor the classic condition applies', () => {
		const sdk = fakeSdk();

		createSession( sdk, 'paypal', { shipping: {} }, 'cart' );

		expect( sdk.capture.config.onShippingAddressChange ).toBeUndefined();
		expect( sdk.capture.config.onShippingOptionsChange ).toBeUndefined();
	} );

	test( 'classic default attaches the fetch-based shipping handlers when the context collects shipping', async () => {
		const sdk = fakeSdk();
		const config = {
			shipping: { in_context: { cart: true } },
		};

		createSession( sdk, 'paypal', config, 'cart' );
		await sdk.capture.config.onShippingAddressChange( { any: true } );

		expect( mockAddressChange ).toHaveBeenCalledWith(
			{ any: true },
			config
		);
	} );

	test.each( [ 'checkout', 'pay-now' ] )(
		'no popup shipping handlers on %s even when the context collects shipping, because PayPal is given a fixed address there',
		( context ) => {
			const sdk = fakeSdk();
			const config = {
				shipping: { in_context: { [ context ]: true } },
			};

			createSession( sdk, 'paypal', config, context );

			expect(
				sdk.capture.config.onShippingAddressChange
			).toBeUndefined();
			expect(
				sdk.capture.config.onShippingOptionsChange
			).toBeUndefined();
		}
	);

	describe.each( [
		[ 'googlepay', 'createGooglePayOneTimePaymentSession' ],
		[ 'applepay', 'createApplePayOneTimePaymentSession' ],
	] )( '%s', ( method, factoryName ) => {
		test( `is created through ${ factoryName }`, () => {
			const sdk = fakeSdk();

			createSession( sdk, method, { shipping: {} }, 'checkout' );

			expect( sdk.capture.factory ).toBe( factoryName );
		} );

		test( 'the session config has no onApprove, but keeps onCancel and onError', () => {
			const sdk = fakeSdk();

			createSession( sdk, method, { shipping: {} }, 'checkout' );

			expect( sdk.capture.config.onApprove ).toBeUndefined();
			expect( sdk.capture.config.onCancel ).toEqual(
				expect.any( Function )
			);
			expect( sdk.capture.config.onError ).toEqual(
				expect.any( Function )
			);
		} );

		test( 'gets neither in-sheet shipping handler even when the context collects shipping', () => {
			const sdk = fakeSdk();
			const config = {
				shipping: { in_context: { product: true } },
			};

			createSession( sdk, method, config, 'product' );

			expect(
				sdk.capture.config.onShippingAddressChange
			).toBeUndefined();
			expect(
				sdk.capture.config.onShippingOptionsChange
			).toBeUndefined();
		} );
	} );

	describe( 'commit', () => {
		const payNowConfig = ( overrides = {} ) => ( {
			shipping: {},
			pay_now_contexts: [ 'checkout', 'pay-now' ],
			...overrides,
		} );

		test.each( [
			[ 'paypal', 'checkout', true ],
			[ 'paypal', 'pay-now', true ],
			[ 'paypal', 'cart', false ],
			[ 'paylater', 'checkout', true ],
			[ 'paylater', 'cart', false ],
		] )(
			'%s in the %s context gets commit: %s',
			( method, context, expected ) => {
				const sdk = fakeSdk();

				createSession( sdk, method, payNowConfig(), context );

				expect( sdk.capture.config.commit ).toBe( expected );
			}
		);

		test.each( [ 'venmo', 'googlepay', 'applepay', 'card' ] )(
			'%s gets no commit key even when its context is a pay-now context',
			( method ) => {
				const sdk = fakeSdk();

				createSession( sdk, method, payNowConfig(), 'checkout' );

				expect( sdk.capture.config ).not.toHaveProperty( 'commit' );
			}
		);

		test.each( [ 'paypal', 'paylater' ] )(
			'%s gets no commit key when pay_now_contexts is absent',
			( method ) => {
				const sdk = fakeSdk();

				createSession(
					sdk,
					method,
					payNowConfig( { pay_now_contexts: undefined } ),
					'checkout'
				);

				expect( sdk.capture.config ).not.toHaveProperty( 'commit' );
			}
		);
	} );

	describe( 'card', () => {
		test( 'is created through createPayPalGuestOneTimePaymentSession', () => {
			const sdk = fakeSdk();

			createSession( sdk, 'card', { shipping: {} }, 'checkout' );

			expect( sdk.capture.factory ).toBe(
				'createPayPalGuestOneTimePaymentSession'
			);
		} );

		test( 'gets onWarn and onComplete, unlike paypal and venmo', () => {
			const sdk = fakeSdk();

			createSession(
				sdk,
				'card',
				{ shipping: {}, card_button: { payment_method: 'x' } },
				'checkout'
			);

			expect( sdk.capture.config.onWarn ).toEqual( expect.any( Function ) );
			expect( sdk.capture.config.onComplete ).toEqual(
				expect.any( Function )
			);
		} );

		test.each( [ 'paypal', 'venmo' ] )(
			'%s gets neither onWarn nor onComplete',
			( method ) => {
				const sdk = fakeSdk();

				createSession( sdk, method, { shipping: {} }, 'checkout' );

				expect( sdk.capture.config.onWarn ).toBeUndefined();
				expect( sdk.capture.config.onComplete ).toBeUndefined();
			}
		);

		test( "onApprove forwards config.card_button.payment_method as approveOrder's paymentMethod", async () => {
			const sdk = fakeSdk();
			const config = {
				shipping: {},
				card_button: { payment_method: 'ppcp-card-button-gateway' },
			};

			createSession( sdk, 'card', config, 'checkout' );
			await sdk.capture.config.onApprove( { orderId: 'ORDER1' } );

			expect( mockApproveOrder ).toHaveBeenCalledWith(
				config,
				'checkout',
				'card',
				'ORDER1',
				{},
				'ppcp-card-button-gateway'
			);
		} );

		describe( 'onCardFormClosed', () => {
			const callOrder = [];
			const recorder = ( name ) =>
				jest.fn( () => {
					callOrder.push( name );
					return `${ name }-result`;
				} );

			beforeEach( () => {
				callOrder.length = 0;
			} );

			test.each( [ 'onCancel', 'onComplete' ] )(
				'card %s calls onCardFormClosed first, then the override with the same arguments, returning its result',
				( key ) => {
					const sdk = fakeSdk();
					const onCardFormClosed = recorder( 'closed' );
					const override = recorder( 'override' );

					createSession( sdk, 'card', { shipping: {} }, 'checkout', {
						onCardFormClosed,
						[ key ]: override,
					} );
					const result = sdk.capture.config[ key ]( 'a', 2 );

					expect( callOrder ).toEqual( [ 'closed', 'override' ] );
					expect( override ).toHaveBeenCalledWith( 'a', 2 );
					expect( result ).toBe( 'override-result' );
				}
			);

			test( 'card onCancel calls onCardFormClosed before the default refresh of the cart UI', () => {
				const sdk = fakeSdk();
				const onCardFormClosed = recorder( 'closed' );
				mockRefreshCartUi.mockImplementation( () => {
					callOrder.push( 'default' );
				} );

				createSession( sdk, 'card', { shipping: {} }, 'checkout', {
					onCardFormClosed,
				} );
				sdk.capture.config.onCancel();

				expect( callOrder ).toEqual( [ 'closed', 'default' ] );
			} );

			test( 'card onComplete calls onCardFormClosed before the default completion log', () => {
				const sdk = fakeSdk();
				const onCardFormClosed = recorder( 'closed' );
				const debugSpy = jest
					.spyOn( console, 'debug' )
					.mockImplementation( () => {
						callOrder.push( 'default' );
					} );

				createSession( sdk, 'card', { shipping: {} }, 'checkout', {
					onCardFormClosed,
				} );
				sdk.capture.config.onComplete();
				debugSpy.mockRestore();

				expect( callOrder ).toEqual( [ 'closed', 'default' ] );
			} );

			test( 'card onError does not call onCardFormClosed, because the form may stay open', () => {
				const sdk = fakeSdk();
				const onCardFormClosed = recorder( 'closed' );
				const onError = jest.fn();

				createSession( sdk, 'card', { shipping: {} }, 'checkout', {
					onCardFormClosed,
					onError,
				} );
				sdk.capture.config.onError( new Error( 'boom' ) );

				expect( onError ).toHaveBeenCalledTimes( 1 );
				expect( onCardFormClosed ).not.toHaveBeenCalled();
			} );

			test.each( [ 'paypal', 'venmo' ] )(
				'%s onCancel ignores onCardFormClosed',
				( method ) => {
					const sdk = fakeSdk();
					const onCardFormClosed = recorder( 'closed' );
					const onCancel = jest.fn();

					createSession( sdk, method, { shipping: {} }, 'checkout', {
						onCardFormClosed,
						onCancel,
					} );
					sdk.capture.config.onCancel();

					expect( onCancel ).toHaveBeenCalledTimes( 1 );
					expect( onCardFormClosed ).not.toHaveBeenCalled();
				}
			);

			test( 'card callbacks stay the plain overrides when onCardFormClosed is absent', () => {
				const sdk = fakeSdk();
				const onCancel = jest.fn();
				const onComplete = jest.fn();

				createSession( sdk, 'card', { shipping: {} }, 'checkout', {
					onCancel,
					onComplete,
				} );

				expect( sdk.capture.config.onCancel ).toBe( onCancel );
				expect( sdk.capture.config.onComplete ).toBe( onComplete );
			} );
		} );

		test( "paypal's onApprove leaves approveOrder's paymentMethod undefined", async () => {
			const sdk = fakeSdk();
			const config = { shipping: {}, card_button: { payment_method: 'x' } };

			createSession( sdk, 'paypal', config, 'checkout' );
			await sdk.capture.config.onApprove( { orderId: 'ORDER2' } );

			expect( mockApproveOrder ).toHaveBeenCalledWith(
				config,
				'checkout',
				'paypal',
				'ORDER2',
				{},
				undefined
			);
		} );
	} );
} );
