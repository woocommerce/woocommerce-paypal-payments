import '@ppcp-test/helpers/silenceConsole';

const mockHostedFieldTextStyles = jest.fn( () => ( {
	color: 'rgb(0, 0, 0)',
} ) );
jest.mock( '../cardFields/cardFieldStyles', () => ( {
	hostedFieldTextStyles: ( field, overrides ) =>
		mockHostedFieldTextStyles( field, overrides ),
} ) );

const mockHide = jest.fn();
jest.mock(
	'@ppcp-button/Helper/Hiding',
	() => ( { hide: ( ...args ) => mockHide( ...args ) } ),
	{ virtual: true }
);

const mockSpinnerBlock = jest.fn();
const mockSpinnerUnblock = jest.fn();
jest.mock(
	'@ppcp-button/Helper/Spinner',
	() => ( {
		__esModule: true,
		default: {
			fullPage: () => ( {
				block: mockSpinnerBlock,
				unblock: mockSpinnerUnblock,
			} ),
		},
	} ),
	{ virtual: true }
);

const mockLoadSdkV6 = jest.fn();
jest.mock( '../sdkLoader', () => ( {
	loadSdkV6: ( ...args ) => mockLoadSdkV6( ...args ),
} ) );

const mockCreateCardOrder = jest.fn();
const mockApproveCardOrder = jest.fn();
jest.mock( '../endpointsAdapter', () => ( {
	createCardOrder: ( ...args ) => mockCreateCardOrder( ...args ),
	approveCardOrder: ( ...args ) => mockApproveCardOrder( ...args ),
} ) );

const mockHasJQuery = jest.fn( () => true );
jest.mock( '../utils/api', () => ( {
	hasJQuery: () => mockHasJQuery(),
} ) );

const mockHandleError = jest.fn();
jest.mock( '../utils/errorHandler', () => ( {
	handleError: ( ...args ) => mockHandleError( ...args ),
} ) );

const mockCreateCardSetupToken = jest.fn();
const mockExchangeSetupToken = jest.fn();
jest.mock( '../sessions/freeTrialSave', () => ( {
	createCardSetupToken: ( ...args ) => mockCreateCardSetupToken( ...args ),
	exchangeSetupToken: ( ...args ) => mockExchangeSetupToken( ...args ),
} ) );

import { initCardFields } from '../cardFields/renderer';

/**
 * Drains all pending microtasks (unlike chained `await Promise.resolve()`,
 * this doesn't require knowing exactly how many promise hops the code
 * under test awaits internally).
 *
 * @return {Promise<void>}
 */
const flushPromises = () =>
	new Promise( ( resolve ) => setImmediate( resolve ) );

/**
 * Builds the classic-checkout DOM this module expects: the card gateway
 * radio plus the three (number/expiry/cvv) WC input fields it replaces.
 *
 * @param {string} selectedGateway - The initially checked payment_method value.
 */
function buildCheckoutDom( selectedGateway = 'ppcp-credit-card-gateway' ) {
	document.body.innerHTML = `
		<form class="checkout">
			<input type="radio" name="payment_method" value="ppcp-gateway" ${
				selectedGateway === 'ppcp-gateway' ? 'checked' : ''
			} />
			<input type="radio" name="payment_method" value="ppcp-credit-card-gateway" ${
				selectedGateway === 'ppcp-credit-card-gateway' ? 'checked' : ''
			} />
			<div class="input-wrapper"><input id="ppcp-credit-card-gateway-card-number" /></div>
			<div class="input-wrapper"><input id="ppcp-credit-card-gateway-card-expiry" /></div>
			<div class="input-wrapper"><input id="ppcp-credit-card-gateway-card-cvc" /></div>
			<button id="place_order" type="button">Place order</button>
		</form>
	`;
}

/**
 * Simulates WC's checkout refresh on a page where #place_order sits outside
 * #payment: the card inputs are new nodes, the button is the same node.
 */
function replaceCardInputsKeepingPlaceOrder() {
	document
		.querySelectorAll( '.input-wrapper' )
		.forEach( ( wrapper ) => wrapper.remove() );
	document.querySelector( '#place_order' ).insertAdjacentHTML(
		'beforebegin',
		`
			<div class="input-wrapper"><input id="ppcp-credit-card-gateway-card-number" /></div>
			<div class="input-wrapper"><input id="ppcp-credit-card-gateway-card-expiry" /></div>
			<div class="input-wrapper"><input id="ppcp-credit-card-gateway-card-cvc" /></div>
		`
	);
}

const labels = {
	fields_empty: 'Please fill in your card details.',
	fields_not_valid: 'Please check your card details.',
};

const filledField = { isEmpty: false, isValid: true, isFocused: false };

const validFieldData = {
	number: filledField,
	expiry: filledField,
	cvv: filledField,
};

const baseConfig = ( overrides = {} ) => ( {
	labels,
	card_fields: {
		enabled: true,
		payment_method: 'ppcp-credit-card-gateway',
		funding_source: 'card',
		fields: {
			number: '#ppcp-credit-card-gateway-card-number',
			expiry: '#ppcp-credit-card-gateway-card-expiry',
			cvv: '#ppcp-credit-card-gateway-card-cvc',
		},
	},
	...overrides,
} );

function makeCardSession( {
	state = 'succeeded',
	id = 'session',
	fieldData = validFieldData,
} = {} ) {
	return {
		on: jest.fn( ( event, handler ) => {
			if ( event === 'change' ) {
				handler( { data: fieldData } );
			}
		} ),
		createCardFieldsComponent: jest.fn( () => {
			const element = document.createElement( 'div' );
			element.dataset.session = id;
			return element;
		} ),
		submit: jest.fn().mockResolvedValue( { state, data: {} } ),
	};
}

let bodyHandlers = {};

/**
 * Simulates jQuery(document.body).trigger(event) for handlers registered
 * through the mock below.
 *
 * @param {string} event - The event name.
 */
function triggerBodyEvent( event ) {
	( bodyHandlers[ event ] || [] ).forEach( ( handler ) => handler() );
}

beforeEach( () => {
	jest.clearAllMocks();
	mockHasJQuery.mockReturnValue( true );
	mockCreateCardSetupToken.mockReset();
	mockExchangeSetupToken.mockReset();
	bodyHandlers = {};
	mockLoadSdkV6.mockReset();
	mockCreateCardOrder.mockReset();
	mockApproveCardOrder.mockReset();
	global.jQuery = jest.fn( () => ( {
		on: ( event, handler ) => {
			bodyHandlers[ event ] = bodyHandlers[ event ] || [];
			bodyHandlers[ event ].push( handler );
		},
	} ) );
} );

afterEach( () => {
	delete global.jQuery;
	document.body.innerHTML = '';
} );

describe( 'initCardFields', () => {
	test( 'mounts nothing until the card gateway is selected', async () => {
		buildCheckoutDom( 'ppcp-gateway' );
		const cardSession = makeCardSession();
		mockLoadSdkV6.mockResolvedValue( {
			createCardFieldsOneTimePaymentSession: () => cardSession,
		} );
		await initCardFields( baseConfig() );
		await flushPromises();
		expect(
			document.querySelectorAll( '.ppcp-sdk-v6-card-field' )
		).toHaveLength( 0 );

		document.querySelector( 'input[value="ppcp-gateway"]' ).checked = false;
		document.querySelector(
			'input[value="ppcp-credit-card-gateway"]'
		).checked = true;
		triggerBodyEvent( 'payment_method_selected' );
		await flushPromises();

		expect(
			document.querySelectorAll( '.ppcp-sdk-v6-card-field' )
		).toHaveLength( 3 );
	} );

	test( 'does nothing when card fields are disabled', async () => {
		buildCheckoutDom();
		await initCardFields(
			baseConfig( { card_fields: { enabled: false } } )
		);

		expect( mockLoadSdkV6 ).not.toHaveBeenCalled();
	} );

	test( 'does nothing when the expected WC input fields are missing', async () => {
		document.body.innerHTML = '<form class="checkout"></form>';
		await initCardFields( baseConfig() );

		expect( mockLoadSdkV6 ).not.toHaveBeenCalled();
	} );

	test( 'mounts number/expiry/cvv into the existing WC inputs and hides them, when the card gateway is preselected', async () => {
		buildCheckoutDom( 'ppcp-credit-card-gateway' );
		const cardSession = makeCardSession();
		mockLoadSdkV6.mockResolvedValue( {
			createCardFieldsOneTimePaymentSession: () => cardSession,
		} );

		await initCardFields( baseConfig() );
		// ensureCardSession() is fired-and-forgotten from the preselected check; flush microtasks.
		await flushPromises();

		expect( cardSession.createCardFieldsComponent ).toHaveBeenCalledTimes(
			3
		);
		expect( mockHide ).toHaveBeenCalledTimes( 3 );
		// The v6 SDK rejects the option object without a valid `type`
		// (number|expiry|cvv); a `field` key is silently wrong at runtime.
		for ( const type of [ 'number', 'expiry', 'cvv' ] ) {
			expect(
				cardSession.createCardFieldsComponent
			).toHaveBeenCalledWith( expect.objectContaining( { type } ) );
		}
	} );

	test( 'forwards config.card_fields.styles as merchant overrides for the hosted field text style', async () => {
		buildCheckoutDom( 'ppcp-credit-card-gateway' );
		const cardSession = makeCardSession();
		mockLoadSdkV6.mockResolvedValue( {
			createCardFieldsOneTimePaymentSession: () => cardSession,
		} );
		const styles = { fontSize: '20px' };

		await initCardFields(
			baseConfig( {
				card_fields: { ...baseConfig().card_fields, styles },
			} )
		);
		await flushPromises();

		expect( mockHostedFieldTextStyles ).toHaveBeenCalledWith(
			expect.anything(),
			styles
		);
	} );

	test( 'never mounts a name field, since the server no longer emits a name selector', async () => {
		buildCheckoutDom( 'ppcp-credit-card-gateway' );
		document.body.insertAdjacentHTML(
			'beforeend',
			'<input id="ppcp-credit-card-gateway-card-name" value="Jane Doe" />'
		);
		const cardSession = makeCardSession();
		mockLoadSdkV6.mockResolvedValue( {
			createCardFieldsOneTimePaymentSession: () => cardSession,
		} );

		await initCardFields( baseConfig() );
		await flushPromises();

		expect(
			cardSession.createCardFieldsComponent
		).toHaveBeenCalledTimes( 3 );
		expect(
			cardSession.createCardFieldsComponent
		).not.toHaveBeenCalledWith(
			expect.objectContaining( { type: 'name' } )
		);
		const nameInput = document.querySelector(
			'#ppcp-credit-card-gateway-card-name'
		);
		expect( nameInput.hidden ).toBe( false );
	} );

	test( "sizes the mounted field's height to the original input's own box, since style.input only styles what is inside it, and fills the field's own column width", async () => {
		buildCheckoutDom( 'ppcp-credit-card-gateway' );
		const numberInput = document.querySelector(
			'#ppcp-credit-card-gateway-card-number'
		);
		numberInput.style.width = '300px';
		numberInput.style.height = '45px';

		const cardSession = makeCardSession();
		mockLoadSdkV6.mockResolvedValue( {
			createCardFieldsOneTimePaymentSession: () => cardSession,
		} );

		await initCardFields( baseConfig() );
		await flushPromises();

		expect( numberInput.nextSibling.style.width ).toBe( '100%' );
		expect( numberInput.nextSibling.style.height ).toBe( '45px' );
	} );

	test( 'leaves no bogus height on the field when the original input has no layout box at mount time, and does not throw without ResizeObserver support', async () => {
		buildCheckoutDom( 'ppcp-credit-card-gateway' );
		const numberInput = document.querySelector(
			'#ppcp-credit-card-gateway-card-number'
		);
		numberInput.style.width = '300px';
		// With no height set, jsdom reports "" rather than a px value, the
		// same as a real "auto" from display:none.

		const cardSession = makeCardSession();
		mockLoadSdkV6.mockResolvedValue( {
			createCardFieldsOneTimePaymentSession: () => cardSession,
		} );

		await expect(
			initCardFields( baseConfig() )
		).resolves.not.toThrow();
		await flushPromises();

		expect( numberInput.nextSibling.style.height ).toBe( '' );
	} );

	describe( 'correcting the field height once the input gains a box', () => {
		let observers;

		function fireObserverFor( target ) {
			const observer = observers.find( ( o ) => o.target === target );
			observer.callback();
		}

		function disconnectMockFor( target ) {
			return observers.find( ( o ) => o.target === target )
				.disconnectMock;
		}

		beforeEach( () => {
			observers = [];
			global.ResizeObserver = class {
				constructor( callback ) {
					this.callback = callback;
					this.disconnectMock = jest.fn();
				}
				observe( target ) {
					observers.push( {
						target,
						callback: this.callback,
						disconnectMock: this.disconnectMock,
					} );
				}
				disconnect( ...args ) {
					this.disconnectMock( ...args );
				}
			};
		} );

		afterEach( () => {
			delete global.ResizeObserver;
		} );

		test( 'applies the height and disconnects once the input gains a box', async () => {
			buildCheckoutDom( 'ppcp-credit-card-gateway' );
			const numberInput = document.querySelector(
				'#ppcp-credit-card-gateway-card-number'
			);
			const cardSession = makeCardSession();
			mockLoadSdkV6.mockResolvedValue( {
				createCardFieldsOneTimePaymentSession: () => cardSession,
			} );

			await initCardFields( baseConfig() );
			await flushPromises();
			expect( observers.length ).toBe( 3 );

			numberInput.style.height = '45px';
			fireObserverFor( numberInput.nextSibling );

			expect( numberInput.nextSibling.style.height ).toBe( '45px' );
			expect( disconnectMockFor( numberInput.nextSibling ) ).toHaveBeenCalled();
		} );

		test( 'does not write a height or disconnect when the observer fires while the input is still unmeasurable', async () => {
			buildCheckoutDom( 'ppcp-credit-card-gateway' );
			const numberInput = document.querySelector(
				'#ppcp-credit-card-gateway-card-number'
			);
			const cardSession = makeCardSession();
			mockLoadSdkV6.mockResolvedValue( {
				createCardFieldsOneTimePaymentSession: () => cardSession,
			} );

			await initCardFields( baseConfig() );
			await flushPromises();

			fireObserverFor( numberInput.nextSibling );

			expect( numberInput.nextSibling.style.height ).toBe( '' );
			expect(
				disconnectMockFor( numberInput.nextSibling )
			).not.toHaveBeenCalled();
		} );

		test( 'restores the input\'s own hidden state and !important display after reading through them', async () => {
			buildCheckoutDom( 'ppcp-credit-card-gateway' );
			const numberInput = document.querySelector(
				'#ppcp-credit-card-gateway-card-number'
			);
			const cardSession = makeCardSession();
			mockLoadSdkV6.mockResolvedValue( {
				createCardFieldsOneTimePaymentSession: () => cardSession,
			} );

			await initCardFields( baseConfig() );
			await flushPromises();
			// The real hide() is mocked away in this suite, so its !important
			// display:none is applied here instead.
			numberInput.style.setProperty( 'display', 'none', 'important' );

			numberInput.style.height = '45px';
			fireObserverFor( numberInput.nextSibling );

			expect( numberInput.nextSibling.style.height ).toBe( '45px' );
			expect( numberInput.hidden ).toBe( true );
			expect( numberInput.style.getPropertyValue( 'display' ) ).toBe(
				'none'
			);
			expect(
				numberInput.style.getPropertyPriority( 'display' )
			).toBe( 'important' );
		} );
	} );

	test( 're-attaches to the fresh #payment DOM after WC replaces it on updated_checkout', async () => {
		buildCheckoutDom( 'ppcp-credit-card-gateway' );
		const firstSession = makeCardSession();
		const secondSession = makeCardSession();
		mockLoadSdkV6
			.mockResolvedValueOnce( {
				createCardFieldsOneTimePaymentSession: () => firstSession,
			} )
			.mockResolvedValueOnce( {
				createCardFieldsOneTimePaymentSession: () => secondSession,
			} );

		await initCardFields( baseConfig() );
		await flushPromises();

		expect( firstSession.createCardFieldsComponent ).toHaveBeenCalledTimes(
			3
		);

		// WC's update_checkout AJAX replaces the whole #payment box
		// (inputs + #place_order) with brand new nodes on every call.
		buildCheckoutDom( 'ppcp-credit-card-gateway' );
		triggerBodyEvent( 'updated_checkout' );
		await flushPromises();

		expect( secondSession.createCardFieldsComponent ).toHaveBeenCalledTimes(
			3
		);

		const newPlaceOrder = document.querySelector( '#place_order' );
		let nativeSubmits = 0;
		newPlaceOrder.addEventListener( 'click', () => nativeSubmits++ );
		mockCreateCardOrder.mockResolvedValue( { orderId: 'CARDORDER1' } );
		mockApproveCardOrder.mockResolvedValue( undefined );

		newPlaceOrder.click();
		await flushPromises();

		// The new button must be intercepted (not a stale, unbound node).
		expect( mockCreateCardOrder ).toHaveBeenCalled();
		expect( secondSession.submit ).toHaveBeenCalledWith( 'CARDORDER1' );
		expect( nativeSubmits ).toBe( 1 );
	} );

	test( 'mounts the fields into the new inputs when updated_checkout replaces them but keeps #place_order', async () => {
		buildCheckoutDom( 'ppcp-credit-card-gateway' );
		const firstSession = makeCardSession( { id: 'first' } );
		const secondSession = makeCardSession( { id: 'second' } );
		mockLoadSdkV6
			.mockResolvedValueOnce( {
				createCardFieldsOneTimePaymentSession: () => firstSession,
			} )
			.mockResolvedValueOnce( {
				createCardFieldsOneTimePaymentSession: () => secondSession,
			} );

		await initCardFields( baseConfig() );
		await flushPromises();

		replaceCardInputsKeepingPlaceOrder();
		triggerBodyEvent( 'updated_checkout' );
		await flushPromises();

		const newNumberInput = document.querySelector(
			'#ppcp-credit-card-gateway-card-number'
		);
		expect( secondSession.createCardFieldsComponent ).toHaveBeenCalledTimes(
			3
		);
		expect( newNumberInput.nextSibling.dataset.session ).toBe( 'second' );
	} );

	test( 'runs the card flow once on the new session when #place_order is clicked after a refresh that kept it', async () => {
		buildCheckoutDom( 'ppcp-credit-card-gateway' );
		const firstSession = makeCardSession( { id: 'first' } );
		const secondSession = makeCardSession( { id: 'second' } );
		mockLoadSdkV6
			.mockResolvedValueOnce( {
				createCardFieldsOneTimePaymentSession: () => firstSession,
			} )
			.mockResolvedValueOnce( {
				createCardFieldsOneTimePaymentSession: () => secondSession,
			} );
		mockCreateCardOrder.mockResolvedValue( { orderId: 'CARDORDER1' } );
		mockApproveCardOrder.mockResolvedValue( undefined );

		await initCardFields( baseConfig() );
		await flushPromises();

		replaceCardInputsKeepingPlaceOrder();
		triggerBodyEvent( 'updated_checkout' );
		await flushPromises();

		const placeOrder = document.querySelector( '#place_order' );
		let nativeSubmits = 0;
		placeOrder.addEventListener( 'click', () => nativeSubmits++ );
		placeOrder.click();
		await flushPromises();

		expect( mockCreateCardOrder ).toHaveBeenCalledTimes( 1 );
		expect( secondSession.submit ).toHaveBeenCalledTimes( 1 );
		expect( firstSession.submit ).not.toHaveBeenCalled();
		expect( nativeSubmits ).toBe( 1 );
	} );

	describe( 'switching to the card gateway, then a refresh that keeps #place_order', () => {
		const emptyField = { isEmpty: true, isValid: false, isFocused: false };

		function selectCardGateway() {
			document.querySelector( 'input[value="ppcp-gateway"]' ).checked = false;
			document.querySelector(
				'input[value="ppcp-credit-card-gateway"]'
			).checked = true;
			triggerBodyEvent( 'payment_method_selected' );
		}

		function deferred() {
			const result = {};
			result.promise = new Promise( ( resolve, reject ) => {
				result.resolve = resolve;
				result.reject = reject;
			} );
			return result;
		}

		const sdkFor = ( session ) => ( {
			createCardFieldsOneTimePaymentSession: () => session,
		} );

		beforeEach( () => {
			buildCheckoutDom( 'ppcp-gateway' );
			mockCreateCardOrder.mockResolvedValue( { orderId: 'CARDORDER1' } );
			mockApproveCardOrder.mockResolvedValue( undefined );
		} );

		test( 'mounts the fields into the new inputs and submits through the new session when the SDK had already loaded', async () => {
			const firstSession = makeCardSession( { id: 'first' } );
			const secondSession = makeCardSession( { id: 'second' } );
			mockLoadSdkV6
				.mockResolvedValueOnce( sdkFor( firstSession ) )
				.mockResolvedValueOnce( sdkFor( secondSession ) );

			await initCardFields( baseConfig() );
			selectCardGateway();
			await flushPromises();

			replaceCardInputsKeepingPlaceOrder();
			triggerBodyEvent( 'updated_checkout' );
			await flushPromises();

			const newNumberInput = document.querySelector(
				'#ppcp-credit-card-gateway-card-number'
			);
			expect(
				secondSession.createCardFieldsComponent
			).toHaveBeenCalledTimes( 3 );
			expect( newNumberInput.nextSibling.dataset.session ).toBe(
				'second'
			);

			document.querySelector( '#place_order' ).click();
			await flushPromises();

			expect( mockCreateCardOrder ).toHaveBeenCalledTimes( 1 );
			expect( secondSession.submit ).toHaveBeenCalledWith( 'CARDORDER1' );
			expect( firstSession.submit ).not.toHaveBeenCalled();
			expect( mockHandleError ).not.toHaveBeenCalled();
		} );

		test( 'ignores a stale SDK load that resolves after the refresh, mounting and reading field state only from the new session', async () => {
			// The first session reports empty fields: if its stale run overwrote
			// the field-state tracker, the submit would fail with fields_empty.
			const firstSession = makeCardSession( {
				id: 'first',
				fieldData: {
					number: emptyField,
					expiry: emptyField,
					cvv: emptyField,
				},
			} );
			const secondSession = makeCardSession( { id: 'second' } );
			const firstLoad = deferred();
			mockLoadSdkV6
				.mockReturnValueOnce( firstLoad.promise )
				.mockResolvedValueOnce( sdkFor( secondSession ) );

			await initCardFields( baseConfig() );
			selectCardGateway();
			await flushPromises();

			replaceCardInputsKeepingPlaceOrder();
			triggerBodyEvent( 'updated_checkout' );
			await flushPromises();

			firstLoad.resolve( sdkFor( firstSession ) );
			await flushPromises();

			const newNumberInput = document.querySelector(
				'#ppcp-credit-card-gateway-card-number'
			);
			expect(
				firstSession.createCardFieldsComponent
			).not.toHaveBeenCalled();
			expect(
				secondSession.createCardFieldsComponent
			).toHaveBeenCalledTimes( 3 );
			expect( newNumberInput.nextSibling.dataset.session ).toBe(
				'second'
			);

			document.querySelector( '#place_order' ).click();
			await flushPromises();

			expect( mockCreateCardOrder ).toHaveBeenCalledTimes( 1 );
			expect( secondSession.submit ).toHaveBeenCalledWith( 'CARDORDER1' );
			expect( firstSession.submit ).not.toHaveBeenCalled();
			expect( mockHandleError ).not.toHaveBeenCalledWith(
				expect.objectContaining( { message: labels.fields_empty } )
			);
		} );

		test( 'keeps the new session when a stale SDK load rejects after the refresh', async () => {
			const secondSession = makeCardSession( { id: 'second' } );
			const firstLoad = deferred();
			mockLoadSdkV6
				.mockReturnValueOnce( firstLoad.promise )
				.mockResolvedValueOnce( sdkFor( secondSession ) );

			await initCardFields( baseConfig() );
			selectCardGateway();
			await flushPromises();

			replaceCardInputsKeepingPlaceOrder();
			triggerBodyEvent( 'updated_checkout' );
			await flushPromises();

			firstLoad.reject( new Error( 'sdk load failed' ) );
			await flushPromises();

			document.querySelector( '#place_order' ).click();
			await flushPromises();

			expect( mockLoadSdkV6 ).toHaveBeenCalledTimes( 2 );
			expect( mockCreateCardOrder ).toHaveBeenCalledTimes( 1 );
			expect( secondSession.submit ).toHaveBeenCalledWith( 'CARDORDER1' );
		} );
	} );

	test( 'does not re-bind when updated_checkout fires without actually replacing the DOM', async () => {
		buildCheckoutDom( 'ppcp-credit-card-gateway' );
		const cardSession = makeCardSession();
		mockLoadSdkV6.mockResolvedValue( {
			createCardFieldsOneTimePaymentSession: () => cardSession,
		} );

		const placeOrder = document.querySelector( '#place_order' );
		const addEventListenerSpy = jest.spyOn(
			placeOrder,
			'addEventListener'
		);

		await initCardFields( baseConfig() );
		await flushPromises();
		expect( addEventListenerSpy ).toHaveBeenCalledTimes( 1 );
		cardSession.createCardFieldsComponent.mockClear();

		// Same #place_order node as before (DOM wasn't actually replaced):
		// attach() must no-op, not remount fields or double-bind a second
		// click listener onto it.
		triggerBodyEvent( 'updated_checkout' );
		await flushPromises();

		expect( cardSession.createCardFieldsComponent ).not.toHaveBeenCalled();
		expect( addEventListenerSpy ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'keeps the mounted session usable after an updated_checkout that changed nothing', async () => {
		buildCheckoutDom( 'ppcp-credit-card-gateway' );
		const firstSession = makeCardSession();
		const secondSession = makeCardSession();
		mockLoadSdkV6
			.mockResolvedValueOnce( {
				createCardFieldsOneTimePaymentSession: () => firstSession,
			} )
			.mockResolvedValueOnce( {
				createCardFieldsOneTimePaymentSession: () => secondSession,
			} );

		await initCardFields( baseConfig() );
		await flushPromises();
		expect( firstSession.createCardFieldsComponent ).toHaveBeenCalledTimes(
			3
		);

		// WC skips replacing an unchanged fragment, so the mounted fields and
		// #place_order survive and the session must survive with them.
		triggerBodyEvent( 'updated_checkout' );
		await flushPromises();

		mockCreateCardOrder.mockResolvedValue( { orderId: 'CARDORDER1' } );
		mockApproveCardOrder.mockResolvedValue( undefined );

		document.querySelector( '#place_order' ).click();
		await flushPromises();

		// The submitting session must be the one holding the buyer's fields.
		expect( firstSession.submit ).toHaveBeenCalledWith( 'CARDORDER1' );
		expect( secondSession.submit ).not.toHaveBeenCalled();
	} );

	test( 'lets the native click through untouched when a saved payment token is selected', async () => {
		buildCheckoutDom( 'ppcp-credit-card-gateway' );
		document.body.insertAdjacentHTML(
			'beforeend',
			'<input type="radio" name="wc-ppcp-credit-card-gateway-payment-token" value="123" checked />'
		);
		mockLoadSdkV6.mockResolvedValue( {
			createCardFieldsOneTimePaymentSession: () => makeCardSession(),
		} );

		await initCardFields( baseConfig() );

		const event = new MouseEvent( 'click', {
			bubbles: true,
			cancelable: true,
		} );
		document.querySelector( '#place_order' ).dispatchEvent( event );
		await Promise.resolve();

		expect( event.defaultPrevented ).toBe( false );
		expect( mockCreateCardOrder ).not.toHaveBeenCalled();
	} );

	test( 'lets the native click through untouched when a different gateway is selected', async () => {
		buildCheckoutDom( 'ppcp-gateway' );
		mockLoadSdkV6.mockResolvedValue( {
			createCardFieldsOneTimePaymentSession: () => makeCardSession(),
		} );

		await initCardFields( baseConfig() );

		const event = new MouseEvent( 'click', {
			bubbles: true,
			cancelable: true,
		} );
		document.querySelector( '#place_order' ).dispatchEvent( event );
		await Promise.resolve();

		expect( event.defaultPrevented ).toBe( false );
		expect( mockCreateCardOrder ).not.toHaveBeenCalled();
	} );

	test( 'a new-card submission creates the order, submits the card session, approves it, then re-clicks place_order', async () => {
		buildCheckoutDom( 'ppcp-credit-card-gateway' );
		const cardSession = makeCardSession( { state: 'succeeded' } );
		mockLoadSdkV6.mockResolvedValue( {
			createCardFieldsOneTimePaymentSession: () => cardSession,
		} );
		mockCreateCardOrder.mockResolvedValue( { orderId: 'CARDORDER1' } );
		mockApproveCardOrder.mockResolvedValue( undefined );

		await initCardFields( baseConfig() );
		await flushPromises();

		const placeOrder = document.querySelector( '#place_order' );
		let nativeSubmits = 0;
		placeOrder.addEventListener( 'click', () => nativeSubmits++ );

		placeOrder.click();
		// Flush the async submit chain (createCardOrder -> submit -> approveCardOrder).
		await flushPromises();

		expect( mockCreateCardOrder ).toHaveBeenCalledWith(
			baseConfig(),
			'checkout',
			false
		);
		expect( cardSession.submit ).toHaveBeenCalledWith( 'CARDORDER1' );
		expect( mockApproveCardOrder ).toHaveBeenCalledWith(
			expect.anything(),
			'CARDORDER1'
		);
		// One native submit from our own re-click; the guard must have let
		// that second click through instead of re-intercepting it.
		expect( nativeSubmits ).toBe( 1 );
		expect( mockHandleError ).not.toHaveBeenCalled();
	} );

	test.each( [
		[ 'a country and a postcode', '<input id="billing_postcode" value="90001" /><input id="billing_country" value="US" />' ],
		[ 'only a country', '<input id="billing_country" value="US" />' ],
		[ 'only a postcode', '<input id="billing_postcode" value="90001" />' ],
		[ 'no address fields', '' ],
	] )(
		'submits the card session with the order ID only when the checkout form has %s',
		async ( _label, addressHtml ) => {
			buildCheckoutDom( 'ppcp-credit-card-gateway' );
			document.body.insertAdjacentHTML( 'beforeend', addressHtml );
			const cardSession = makeCardSession( { state: 'succeeded' } );
			mockLoadSdkV6.mockResolvedValue( {
				createCardFieldsOneTimePaymentSession: () => cardSession,
			} );
			mockCreateCardOrder.mockResolvedValue( { orderId: 'CARDORDER1' } );
			mockApproveCardOrder.mockResolvedValue( undefined );

			await initCardFields( baseConfig() );
			await flushPromises();

			document.querySelector( '#place_order' ).click();
			await flushPromises();

			expect( cardSession.submit ).toHaveBeenCalledTimes( 1 );
			expect( cardSession.submit.mock.calls[ 0 ] ).toEqual( [
				'CARDORDER1',
			] );
		}
	);

	test( 'passes save_payment_method true to createCardOrder when the buyer checks the save-card box', async () => {
		buildCheckoutDom( 'ppcp-credit-card-gateway' );
		document.body.insertAdjacentHTML(
			'beforeend',
			'<input type="checkbox" id="wc-ppcp-credit-card-gateway-new-payment-method" checked />'
		);
		const cardSession = makeCardSession( { state: 'succeeded' } );
		mockLoadSdkV6.mockResolvedValue( {
			createCardFieldsOneTimePaymentSession: () => cardSession,
		} );
		mockCreateCardOrder.mockResolvedValue( { orderId: 'CARDORDER1' } );
		mockApproveCardOrder.mockResolvedValue( undefined );

		await initCardFields( baseConfig() );
		await flushPromises();

		document.querySelector( '#place_order' ).click();
		await flushPromises();

		expect( mockCreateCardOrder ).toHaveBeenCalledWith(
			baseConfig(),
			'checkout',
			true
		);
	} );

	test( 'passes save_payment_method false to createCardOrder when the save-card box is unchecked', async () => {
		buildCheckoutDom( 'ppcp-credit-card-gateway' );
		document.body.insertAdjacentHTML(
			'beforeend',
			'<input type="checkbox" id="wc-ppcp-credit-card-gateway-new-payment-method" />'
		);
		const cardSession = makeCardSession( { state: 'succeeded' } );
		mockLoadSdkV6.mockResolvedValue( {
			createCardFieldsOneTimePaymentSession: () => cardSession,
		} );
		mockCreateCardOrder.mockResolvedValue( { orderId: 'CARDORDER1' } );
		mockApproveCardOrder.mockResolvedValue( undefined );

		await initCardFields( baseConfig() );
		await flushPromises();

		document.querySelector( '#place_order' ).click();
		await flushPromises();

		expect( mockCreateCardOrder ).toHaveBeenCalledWith(
			baseConfig(),
			'checkout',
			false
		);
	} );

	describe( 'card field state', () => {
		const emptyField = { isEmpty: true, isValid: false, isFocused: false };
		const invalidField = { isEmpty: false, isValid: false, isFocused: false };

		async function clickPlaceOrder( cardSession, config = baseConfig() ) {
			mockLoadSdkV6.mockResolvedValue( {
				createCardFieldsOneTimePaymentSession: () => cardSession,
				createCardFieldsSavePaymentSession: () => cardSession,
			} );
			mockCreateCardOrder.mockResolvedValue( { orderId: 'CARDORDER1' } );
			mockApproveCardOrder.mockResolvedValue( undefined );
			mockCreateCardSetupToken.mockResolvedValue( 'SETUP1' );

			await initCardFields( config );
			await flushPromises();

			document.querySelector( '#place_order' ).click();
			await flushPromises();
		}

		beforeEach( () => {
			buildCheckoutDom( 'ppcp-credit-card-gateway' );
		} );

		test.each( [
			[ 'no field has reported a state yet', {}, labels.fields_empty ],
			[
				'every field is empty',
				{ number: emptyField, expiry: emptyField, cvv: emptyField },
				labels.fields_empty,
			],
			[
				'one field is empty and the others are valid',
				{ ...validFieldData, expiry: emptyField },
				labels.fields_empty,
			],
			[
				'a filled field is invalid',
				{ ...validFieldData, cvv: invalidField },
				labels.fields_not_valid,
			],
		] )(
			'creates no order and shows the message when %s',
			async ( _label, fieldData, expectedMessage ) => {
				const cardSession = makeCardSession( { fieldData } );

				await clickPlaceOrder( cardSession );

				expect( mockHandleError ).toHaveBeenCalledWith(
					expect.objectContaining( { message: expectedMessage } )
				);
				expect( mockCreateCardOrder ).not.toHaveBeenCalled();
				expect( cardSession.submit ).not.toHaveBeenCalled();
			}
		);

		test( 'lets a later click through once the buyer has completed the fields', async () => {
			let reportState;
			const cardSession = makeCardSession( { fieldData: {} } );
			cardSession.on.mockImplementation( ( event, handler ) => {
				if ( event === 'change' ) {
					reportState = ( data ) => handler( { data } );
				}
			} );
			await clickPlaceOrder( cardSession );
			expect( mockCreateCardOrder ).not.toHaveBeenCalled();

			reportState( validFieldData );
			document.querySelector( '#place_order' ).click();
			await flushPromises();

			expect( mockCreateCardOrder ).toHaveBeenCalled();
		} );

		test( 'creates no setup token for a free-trial cart with empty fields', async () => {
			const cardSession = makeCardSession( { fieldData: {} } );

			await clickPlaceOrder(
				cardSession,
				baseConfig( {
					cart_needs_vaulting: true,
					is_free_trial_cart: true,
				} )
			);

			expect( mockHandleError ).toHaveBeenCalledWith(
				expect.objectContaining( { message: labels.fields_empty } )
			);
			expect( mockCreateCardSetupToken ).not.toHaveBeenCalled();
			expect( cardSession.submit ).not.toHaveBeenCalled();
		} );
	} );

	test( 'a failed card session submit surfaces the error and does not click place_order again', async () => {
		buildCheckoutDom( 'ppcp-credit-card-gateway' );
		const cardSession = makeCardSession( { state: 'failed' } );
		mockLoadSdkV6.mockResolvedValue( {
			createCardFieldsOneTimePaymentSession: () => cardSession,
		} );
		mockCreateCardOrder.mockResolvedValue( { orderId: 'CARDORDER1' } );

		await initCardFields( baseConfig() );
		await flushPromises();

		const placeOrder = document.querySelector( '#place_order' );
		let nativeSubmits = 0;
		placeOrder.addEventListener( 'click', () => nativeSubmits++ );

		placeOrder.click();
		await flushPromises();

		expect( mockHandleError ).toHaveBeenCalledWith(
			expect.objectContaining( {
				message:
					'This card could not be authorized. Please try a different payment method.',
			} )
		);
		expect( mockApproveCardOrder ).not.toHaveBeenCalled();
		expect( nativeSubmits ).toBe( 0 );
	} );

	describe( 'card submit failure log', () => {
		const loggingConfig = () =>
			baseConfig( {
				ajax: {
					frontend_log: { endpoint: '/log', nonce: 'n-log' },
				},
			} );

		let originalFetch;

		beforeEach( () => {
			originalFetch = global.fetch;
			global.fetch = jest.fn().mockResolvedValue( {} );
		} );

		afterEach( () => {
			global.fetch = originalFetch;
		} );

		async function submitWithResult( result ) {
			buildCheckoutDom( 'ppcp-credit-card-gateway' );
			document.body.insertAdjacentHTML(
				'beforeend',
				'<input id="billing_postcode" value="90001" /><input id="billing_country" value="US" />'
			);
			const cardSession = makeCardSession();
			cardSession.submit.mockResolvedValue( result );
			mockLoadSdkV6.mockResolvedValue( {
				createCardFieldsOneTimePaymentSession: () => cardSession,
			} );
			mockCreateCardOrder.mockResolvedValue( { orderId: 'CARDORDER1' } );
			mockApproveCardOrder.mockResolvedValue( undefined );

			await initCardFields( loggingConfig() );
			await flushPromises();

			document.querySelector( '#place_order' ).click();
			await flushPromises();
		}

		test.each( [ 'failed', 'declined' ] )(
			'writes one error entry with the checkout type and order ID when the state is %s',
			async ( state ) => {
				await submitWithResult( { state, data: {} } );

				expect( global.fetch ).toHaveBeenCalledTimes( 1 );
				const body = JSON.parse( global.fetch.mock.calls[ 0 ][ 1 ].body );
				expect( body.level ).toBe( 'error' );
				expect( body.message ).toContain( 'classic' );
				expect( body.message ).toContain( 'CARDORDER1' );
			}
		);

		test( 'includes the error code when the result carries one', async () => {
			await submitWithResult( {
				state: 'failed',
				data: { errorCode: 'PAYER_CANNOT_PAY' },
			} );

			const body = JSON.parse( global.fetch.mock.calls[ 0 ][ 1 ].body );
			expect( body.message ).toContain( 'PAYER_CANNOT_PAY' );
		} );

		test( 'contains no address or card data', async () => {
			await submitWithResult( {
				state: 'failed',
				data: {
					errorCode: 'X',
					billingAddress: { postalCode: '90001', countryCode: 'US' },
					cardNumber: '4111111111111111',
				},
			} );

			const sent = global.fetch.mock.calls[ 0 ][ 1 ].body;
			expect( sent ).not.toContain( '90001' );
			expect( sent ).not.toContain( '4111' );
			expect( sent ).not.toContain( 'US' );
		} );

		test.each( [ 'canceled', 'succeeded' ] )(
			'writes no entry when the state is %s',
			async ( state ) => {
				await submitWithResult( { state, data: {} } );

				expect( global.fetch ).not.toHaveBeenCalled();
			}
		);
	} );

	test( 'a canceled 3DS challenge is silent (no error) and does not click place_order again', async () => {
		buildCheckoutDom( 'ppcp-credit-card-gateway' );
		const cardSession = makeCardSession( { state: 'canceled' } );
		mockLoadSdkV6.mockResolvedValue( {
			createCardFieldsOneTimePaymentSession: () => cardSession,
		} );
		mockCreateCardOrder.mockResolvedValue( { orderId: 'CARDORDER1' } );

		await initCardFields( baseConfig() );
		await flushPromises();

		const placeOrder = document.querySelector( '#place_order' );
		let nativeSubmits = 0;
		placeOrder.addEventListener( 'click', () => nativeSubmits++ );

		placeOrder.click();
		await flushPromises();

		expect( mockHandleError ).not.toHaveBeenCalled();
		expect( mockApproveCardOrder ).not.toHaveBeenCalled();
		expect( nativeSubmits ).toBe( 0 );
	} );

	describe( 'free-trial ($0 subscription) cart', () => {
		function freeTrialConfig( overrides = {} ) {
			return baseConfig( {
				cart_needs_vaulting: true,
				is_free_trial_cart: true,
				...overrides,
			} );
		}

		test( 'mounts the fields from the card save session instead of the one-time session', async () => {
			buildCheckoutDom( 'ppcp-credit-card-gateway' );
			const cardSession = makeCardSession();
			mockLoadSdkV6.mockResolvedValue( {
				createCardFieldsSavePaymentSession: () => cardSession,
			} );

			await initCardFields( freeTrialConfig() );
			await flushPromises();

			expect( cardSession.createCardFieldsComponent ).toHaveBeenCalledTimes(
				3
			);
		} );

		test( 'a new-card submission creates a setup token, confirms it through the save session, exchanges it, then re-clicks place_order', async () => {
			buildCheckoutDom( 'ppcp-credit-card-gateway' );
			const cardSession = makeCardSession( { state: 'succeeded' } );
			mockLoadSdkV6.mockResolvedValue( {
				createCardFieldsSavePaymentSession: () => cardSession,
			} );
			mockCreateCardSetupToken.mockResolvedValue( 'SETUP1' );
			mockExchangeSetupToken.mockResolvedValue( undefined );

			await initCardFields( freeTrialConfig() );
			await flushPromises();

			const placeOrder = document.querySelector( '#place_order' );
			let nativeSubmits = 0;
			placeOrder.addEventListener( 'click', () => nativeSubmits++ );

			placeOrder.click();
			await flushPromises();

			expect( mockCreateCardSetupToken ).toHaveBeenCalledWith(
				freeTrialConfig()
			);
			expect( cardSession.submit ).toHaveBeenCalledWith( 'SETUP1' );
			expect( mockExchangeSetupToken ).toHaveBeenCalledWith(
				freeTrialConfig(),
				'SETUP1'
			);
			expect( mockCreateCardOrder ).not.toHaveBeenCalled();
			expect( mockApproveCardOrder ).not.toHaveBeenCalled();
			expect( nativeSubmits ).toBe( 1 );
			expect( mockHandleError ).not.toHaveBeenCalled();
		} );

		test( 'a canceled 3DS challenge on the save session is silent and does not re-click place_order', async () => {
			buildCheckoutDom( 'ppcp-credit-card-gateway' );
			const cardSession = makeCardSession( { state: 'canceled' } );
			mockLoadSdkV6.mockResolvedValue( {
				createCardFieldsSavePaymentSession: () => cardSession,
			} );
			mockCreateCardSetupToken.mockResolvedValue( 'SETUP1' );

			await initCardFields( freeTrialConfig() );
			await flushPromises();

			const placeOrder = document.querySelector( '#place_order' );
			let nativeSubmits = 0;
			placeOrder.addEventListener( 'click', () => nativeSubmits++ );

			placeOrder.click();
			await flushPromises();

			expect( mockExchangeSetupToken ).not.toHaveBeenCalled();
			expect( mockHandleError ).not.toHaveBeenCalled();
			expect( nativeSubmits ).toBe( 0 );
		} );

		test( 'a failed save session surfaces the error and does not re-click place_order', async () => {
			buildCheckoutDom( 'ppcp-credit-card-gateway' );
			const cardSession = makeCardSession( { state: 'failed' } );
			mockLoadSdkV6.mockResolvedValue( {
				createCardFieldsSavePaymentSession: () => cardSession,
			} );
			mockCreateCardSetupToken.mockResolvedValue( 'SETUP1' );

			await initCardFields( freeTrialConfig() );
			await flushPromises();

			const placeOrder = document.querySelector( '#place_order' );
			let nativeSubmits = 0;
			placeOrder.addEventListener( 'click', () => nativeSubmits++ );

			placeOrder.click();
			await flushPromises();

			expect( mockExchangeSetupToken ).not.toHaveBeenCalled();
			expect( mockHandleError ).toHaveBeenCalled();
			expect( nativeSubmits ).toBe( 0 );
		} );
	} );

	describe( 'live total read through the getTotal getter', () => {
		test( 'a total dropping to zero after mount routes the submit to the setup-token path', async () => {
			buildCheckoutDom( 'ppcp-credit-card-gateway' );
			let currentTotal = '49.00';
			const cardSession = makeCardSession( { state: 'succeeded' } );
			mockLoadSdkV6.mockResolvedValue( {
				createCardFieldsOneTimePaymentSession: () => cardSession,
			} );
			mockCreateCardSetupToken.mockResolvedValue( 'SETUP1' );
			mockExchangeSetupToken.mockResolvedValue( undefined );

			await initCardFields(
				baseConfig( {
					cart_needs_vaulting: true,
					is_free_trial_cart: false,
				} ),
				() => currentTotal
			);
			await flushPromises();

			// A coupon applied after mount drops the cart to $0.
			currentTotal = '0.00';

			document.querySelector( '#place_order' ).click();
			await flushPromises();

			expect( mockCreateCardSetupToken ).toHaveBeenCalled();
			expect( cardSession.submit ).toHaveBeenCalledWith( 'SETUP1' );
			expect( mockExchangeSetupToken ).toHaveBeenCalledWith(
				expect.anything(),
				'SETUP1'
			);
			expect( mockCreateCardOrder ).not.toHaveBeenCalled();
		} );
	} );

	describe( 'subscription cart (force-save the tokenization checkbox)', () => {
		function subscriptionConfig( {
			has_subscriptions = true,
			is_vaulting_enabled = true,
		} = {} ) {
			return baseConfig( {
				has_subscriptions,
				card_fields: {
					...baseConfig().card_fields,
					is_vaulting_enabled,
				},
			} );
		}

		test( 'checks and disables the save-to-account checkbox on attach when the cart has a subscription and vaulting is enabled', async () => {
			buildCheckoutDom( 'ppcp-credit-card-gateway' );
			document.body.insertAdjacentHTML(
				'beforeend',
				'<input type="checkbox" id="wc-ppcp-credit-card-gateway-new-payment-method" />'
			);
			mockLoadSdkV6.mockResolvedValue( {
				createCardFieldsOneTimePaymentSession: () =>
					makeCardSession(),
			} );

			await initCardFields( subscriptionConfig() );
			await flushPromises();

			const checkbox = document.querySelector(
				'#wc-ppcp-credit-card-gateway-new-payment-method'
			);
			expect( checkbox.checked ).toBe( true );
			expect( checkbox.disabled ).toBe( true );
		} );

		test( 'leaves the save-to-account checkbox untouched when the cart has no subscription', async () => {
			buildCheckoutDom( 'ppcp-credit-card-gateway' );
			document.body.insertAdjacentHTML(
				'beforeend',
				'<input type="checkbox" id="wc-ppcp-credit-card-gateway-new-payment-method" />'
			);
			mockLoadSdkV6.mockResolvedValue( {
				createCardFieldsOneTimePaymentSession: () =>
					makeCardSession(),
			} );

			await initCardFields(
				subscriptionConfig( { has_subscriptions: false } )
			);
			await flushPromises();

			const checkbox = document.querySelector(
				'#wc-ppcp-credit-card-gateway-new-payment-method'
			);
			expect( checkbox.checked ).toBe( false );
			expect( checkbox.disabled ).toBe( false );
		} );

		test( 'leaves the save-to-account checkbox untouched when vaulting is disabled', async () => {
			buildCheckoutDom( 'ppcp-credit-card-gateway' );
			document.body.insertAdjacentHTML(
				'beforeend',
				'<input type="checkbox" id="wc-ppcp-credit-card-gateway-new-payment-method" />'
			);
			mockLoadSdkV6.mockResolvedValue( {
				createCardFieldsOneTimePaymentSession: () =>
					makeCardSession(),
			} );

			await initCardFields(
				subscriptionConfig( { is_vaulting_enabled: false } )
			);
			await flushPromises();

			const checkbox = document.querySelector(
				'#wc-ppcp-credit-card-gateway-new-payment-method'
			);
			expect( checkbox.checked ).toBe( false );
			expect( checkbox.disabled ).toBe( false );
		} );

		test( 'is a no-op when the checkbox is absent from the DOM (vaulting off server-side)', async () => {
			buildCheckoutDom( 'ppcp-credit-card-gateway' );
			mockLoadSdkV6.mockResolvedValue( {
				createCardFieldsOneTimePaymentSession: () =>
					makeCardSession(),
			} );

			await expect(
				initCardFields( subscriptionConfig() )
			).resolves.not.toThrow();
			await flushPromises();

			expect(
				document.querySelector(
					'#wc-ppcp-credit-card-gateway-new-payment-method'
				)
			).toBeNull();
		} );

		test( 'force-checks the checkbox again when payment_method_selected fires with the card gateway now selected', async () => {
			// The checkbox is only in the DOM once the card gateway's fields
			// show, which selecting the method is what does; simulate that
			// by starting on a different gateway with no checkbox present.
			buildCheckoutDom( 'ppcp-gateway' );
			mockLoadSdkV6.mockResolvedValue( {
				createCardFieldsOneTimePaymentSession: () =>
					makeCardSession(),
			} );

			await initCardFields( subscriptionConfig() );
			await flushPromises();

			document.querySelector(
				'input[value="ppcp-gateway"]'
			).checked = false;
			document.querySelector(
				'input[value="ppcp-credit-card-gateway"]'
			).checked = true;
			document.body.insertAdjacentHTML(
				'beforeend',
				'<input type="checkbox" id="wc-ppcp-credit-card-gateway-new-payment-method" />'
			);

			triggerBodyEvent( 'payment_method_selected' );
			await flushPromises();

			const checkbox = document.querySelector(
				'#wc-ppcp-credit-card-gateway-new-payment-method'
			);
			expect( checkbox.checked ).toBe( true );
			expect( checkbox.disabled ).toBe( true );
		} );
	} );
} );
