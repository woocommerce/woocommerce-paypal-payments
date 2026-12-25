import '@ppcp-test/helpers/silenceConsole';

const mockHasJQuery = jest.fn();
jest.mock( '../utils/api', () => ( {
	hasJQuery: () => mockHasJQuery(),
} ) );

const mockHandleError = jest.fn();
jest.mock( '../utils/errorHandler', () => ( {
	handleError: ( ...args ) => mockHandleError( ...args ),
} ) );

const mockMountSavedMethod = jest.fn();
jest.mock( './editSession', () => ( {
	mountSavedMethod: ( ...args ) => mockMountSavedMethod( ...args ),
} ) );

const baseConfig = ( overrides = {} ) => ( {
	saved_payment_methods: { wc_token_id: '42' },
	...overrides,
} );

const CHECKOUT_DOM = `
	<form class="checkout">
		<input type="radio" name="payment_method" value="ppcp-gateway" checked />
		<input type="radio" name="payment_method" value="cod" />
		<ul>
			<li>
				<input type="radio" name="wc-ppcp-gateway-payment-token" value="42" checked />
				<label style="display: none">Saved PayPal</label>
				<div id="ppcp-vault-component"></div>
			</li>
			<li>
				<input type="radio" name="wc-ppcp-gateway-payment-token" value="new" />
			</li>
		</ul>
	</form>
`;

/**
 * A jQuery stand-in that collects every handler bound through on() and lets a
 * test fire one event, which runs the handlers of all bindings.
 */
function createFakeJQuery() {
	const handlers = {};

	const fakeJQuery = ( element ) => ( {
		on: ( eventNames, ...rest ) => {
			const handler = rest[ rest.length - 1 ];
			eventNames.split( /\s+/ ).forEach( ( name ) => {
				handlers[ name ] = handlers[ name ] || [];
				handlers[ name ].push( handler );
			} );
		},
		prop: ( name, value ) => {
			element[ name ] = value;
			return fakeJQuery( element );
		},
		trigger: ( name ) => fakeJQuery.fire( name ),
	} );

	fakeJQuery.fire = ( name ) =>
		( handlers[ name ] || [] ).forEach( ( handler ) =>
			handler( { type: name } )
		);

	return fakeJQuery;
}

const flush = () => new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

const selectToken = ( value ) => {
	document.querySelector(
		`input[name="wc-ppcp-gateway-payment-token"][value="${ value }"]`
	).checked = true;
	global.jQuery.fire( 'change' );
};

const selectGateway = ( value ) => {
	document.querySelector(
		`input[name="payment_method"][value="${ value }"]`
	).checked = true;
	global.jQuery.fire( 'payment_method_selected' );
};

const orderIdInput = () =>
	document.querySelector( 'input[name="paypal_order_id"]' );

/**
 * Loads the module fresh: it keeps the mounted state at module level.
 *
 * @param {Object} config - The wc_ppcp_sdk_v6 config object.
 */
function init( config ) {
	jest.isolateModules( () => {
		require( './classic' ).initSavedPaymentMethod( config );
	} );
}

let destroy;
let sessionHandlers;

beforeEach( () => {
	jest.clearAllMocks();
	document.body.innerHTML = CHECKOUT_DOM;
	mockHasJQuery.mockReturnValue( true );
	global.jQuery = createFakeJQuery();

	destroy = jest.fn();
	sessionHandlers = null;
	mockMountSavedMethod.mockImplementation( async ( container, config, h ) => {
		sessionHandlers = h;
		return { destroy };
	} );
} );

afterEach( () => {
	document.body.innerHTML = '';
	delete global.jQuery;
} );

describe( 'initSavedPaymentMethod', () => {
	describe( 'when it does nothing', () => {
		test( 'ignores a config without saved_payment_methods', async () => {
			init( {} );
			await flush();

			expect( mockMountSavedMethod ).not.toHaveBeenCalled();
		} );

		test( 'ignores the page when jQuery is unavailable', async () => {
			mockHasJQuery.mockReturnValue( false );

			init( baseConfig() );
			await flush();

			expect( mockMountSavedMethod ).not.toHaveBeenCalled();
		} );
	} );

	describe( 'mounting', () => {
		test( 'mounts into the container when PayPal and the saved token are selected', async () => {
			const config = baseConfig();

			init( config );
			await flush();

			expect( mockMountSavedMethod ).toHaveBeenCalledTimes( 1 );
			expect( mockMountSavedMethod.mock.calls[ 0 ][ 0 ] ).toBe(
				document.getElementById( 'ppcp-vault-component' )
			);
			expect( mockMountSavedMethod.mock.calls[ 0 ][ 1 ] ).toBe( config );
		} );

		test( 'does not mount when another gateway is selected', async () => {
			document.querySelector(
				'input[name="payment_method"][value="cod"]'
			).checked = true;

			init( baseConfig() );
			await flush();

			expect( mockMountSavedMethod ).not.toHaveBeenCalled();
		} );

		test.each( [ '42', 'new' ] )(
			'mounts when the %s token radio is checked, so the row never shows up empty',
			async ( value ) => {
				selectToken( value );

				init( baseConfig() );
				await flush();

				expect( mockMountSavedMethod ).toHaveBeenCalledTimes( 1 );
			}
		);

		test( 'does not mount when the page has no container', async () => {
			document.getElementById( 'ppcp-vault-component' ).remove();

			init( baseConfig() );
			await flush();

			expect( mockMountSavedMethod ).not.toHaveBeenCalled();
		} );

		test( 'mounts once the buyer selects the PayPal gateway', async () => {
			selectGateway( 'cod' );
			init( baseConfig() );
			await flush();
			expect( mockMountSavedMethod ).not.toHaveBeenCalled();

			selectGateway( 'ppcp-gateway' );
			await flush();

			expect( mockMountSavedMethod ).toHaveBeenCalledTimes( 1 );
		} );

		test( 'stays mounted when the buyer switches between the saved token and a new method', async () => {
			init( baseConfig() );
			await flush();

			selectToken( 'new' );
			selectToken( '42' );
			await flush();

			expect( mockMountSavedMethod ).toHaveBeenCalledTimes( 1 );
			expect( destroy ).not.toHaveBeenCalled();
		} );

		test( 'does not mount a second time while the same container stays mounted', async () => {
			init( baseConfig() );
			await flush();

			global.jQuery.fire( 'updated_checkout' );
			await flush();

			expect( mockMountSavedMethod ).toHaveBeenCalledTimes( 1 );
			expect( destroy ).not.toHaveBeenCalled();
		} );

		test( 'remounts into the new container after updated_checkout rebuilds the rows', async () => {
			init( baseConfig() );
			await flush();

			const old = document.getElementById( 'ppcp-vault-component' );
			const fresh = document.createElement( 'div' );
			fresh.id = 'ppcp-vault-component';
			old.replaceWith( fresh );
			global.jQuery.fire( 'updated_checkout' );
			await flush();

			expect( destroy ).toHaveBeenCalledTimes( 1 );
			expect( mockMountSavedMethod ).toHaveBeenCalledTimes( 2 );
			expect( mockMountSavedMethod.mock.calls[ 1 ][ 0 ] ).toBe( fresh );
		} );
	} );

	describe( 'unmounting', () => {
		test( 'destroys the session and clears the order id when the buyer switches to another gateway', async () => {
			init( baseConfig() );
			await flush();
			sessionHandlers.onApprove( 'ORDER-1' );
			expect( orderIdInput() ).not.toBeNull();

			selectGateway( 'cod' );

			expect( destroy ).toHaveBeenCalledTimes( 1 );
			expect( orderIdInput() ).toBeNull();
		} );

		test( 'discards a mount that resolves after the buyer moved on', async () => {
			let resolveMount;
			mockMountSavedMethod.mockImplementation(
				() =>
					new Promise( ( resolve ) => {
						resolveMount = resolve;
					} )
			);
			init( baseConfig() );

			selectGateway( 'cod' );
			resolveMount( { destroy } );
			await flush();

			expect( destroy ).toHaveBeenCalledTimes( 1 );
		} );
	} );

	describe( 'the approved order id', () => {
		test( 'onApprove stores it in a hidden paypal_order_id input of the checkout form', async () => {
			init( baseConfig() );
			await flush();

			sessionHandlers.onApprove( 'ORDER-1' );

			const input = orderIdInput();
			expect( input.type ).toBe( 'hidden' );
			expect( input.value ).toBe( 'ORDER-1' );
			expect( input.closest( 'form.checkout' ) ).not.toBeNull();
		} );

		test( 'a second approval replaces the value instead of adding another input', async () => {
			init( baseConfig() );
			await flush();

			sessionHandlers.onApprove( 'ORDER-1' );
			sessionHandlers.onApprove( 'ORDER-2' );

			expect(
				document.querySelectorAll( 'input[name="paypal_order_id"]' )
			).toHaveLength( 1 );
			expect( orderIdInput().value ).toBe( 'ORDER-2' );
		} );

		test( 'uses the pay-for-order form when there is no checkout form', async () => {
			document.body.innerHTML = CHECKOUT_DOM.replace(
				'class="checkout"',
				'id="order_review"'
			);
			init( baseConfig() );
			await flush();

			sessionHandlers.onApprove( 'ORDER-1' );

			expect(
				orderIdInput().closest( 'form#order_review' )
			).not.toBeNull();
		} );

		test( 'onApprove selects the saved token radio when a new method was checked, and keeps the order id', async () => {
			init( baseConfig() );
			await flush();
			selectToken( 'new' );

			sessionHandlers.onApprove( 'ORDER-1' );

			expect(
				document.querySelector(
					'input[name="wc-ppcp-gateway-payment-token"][value="42"]'
				).checked
			).toBe( true );
			expect( orderIdInput().value ).toBe( 'ORDER-1' );
		} );

		test( 'selecting a new method clears the order id but keeps the component mounted', async () => {
			init( baseConfig() );
			await flush();
			sessionHandlers.onApprove( 'ORDER-1' );

			selectToken( 'new' );

			expect( orderIdInput() ).toBeNull();
			expect( destroy ).not.toHaveBeenCalled();
		} );

		test( 'a stale order id is cleared on load when the saved token is not selected', () => {
			selectToken( 'new' );
			document
				.querySelector( 'form.checkout' )
				.insertAdjacentHTML(
					'beforeend',
					'<input type="hidden" name="paypal_order_id" value="OLD" />'
				);

			init( baseConfig() );

			expect( orderIdInput() ).toBeNull();
		} );

		test( 'clicking the component selects the saved token radio', async () => {
			selectToken( 'new' );
			init( baseConfig() );
			await flush();

			global.jQuery.fire( 'click' );

			expect(
				document.querySelector(
					'input[name="wc-ppcp-gateway-payment-token"][value="42"]'
				).checked
			).toBe( true );
		} );

		test( 'onCancel removes it', async () => {
			init( baseConfig() );
			await flush();
			sessionHandlers.onApprove( 'ORDER-1' );

			sessionHandlers.onCancel();

			expect( orderIdInput() ).toBeNull();
		} );

		test( 'onError removes it and surfaces the error to the buyer', async () => {
			init( baseConfig() );
			await flush();
			sessionHandlers.onApprove( 'ORDER-1' );
			const error = new Error( 'declined' );

			sessionHandlers.onError( error );

			expect( orderIdInput() ).toBeNull();
			expect( mockHandleError ).toHaveBeenCalledWith( error );
		} );
	} );

	describe( 'when the mount fails', () => {
		test( 'gives the row its own label back, so the buyer still sees what they select', async () => {
			mockMountSavedMethod.mockRejectedValue( new Error( 'sdk down' ) );
			const label = document.querySelector( 'li label' );
			expect( label.style.display ).toBe( 'none' );

			init( baseConfig() );
			await flush();

			expect( label.style.display ).toBe( '' );
		} );

		test( 'leaves the label alone when the failure is from a mount the buyer already left', async () => {
			let rejectMount;
			mockMountSavedMethod.mockImplementation(
				() =>
					new Promise( ( resolve, reject ) => {
						rejectMount = reject;
					} )
			);
			const label = document.querySelector( 'li label' );
			init( baseConfig() );

			selectGateway( 'cod' );
			rejectMount( new Error( 'sdk down' ) );
			await flush();

			expect( label.style.display ).toBe( 'none' );
		} );
	} );
} );
