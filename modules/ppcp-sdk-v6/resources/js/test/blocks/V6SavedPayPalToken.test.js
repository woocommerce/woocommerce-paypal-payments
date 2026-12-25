import '@ppcp-test/helpers/silenceConsole';

const mockMountSavedMethod = jest.fn();
jest.mock( '../../savedPaymentMethods/editSession', () => ( {
	mountSavedMethod: ( ...args ) => mockMountSavedMethod( ...args ),
} ) );

let mockCartTotals;
jest.mock( '@wordpress/data', () => ( {
	useSelect: ( mapSelect ) =>
		mapSelect( () => ( { getCartTotals: () => mockCartTotals } ) ),
} ) );

import '@testing-library/jest-dom';
import { render, screen, waitFor, act } from '@testing-library/react';
import { createElement } from '@wordpress/element';
import { V6SavedPayPalToken } from '../../blocks/V6SavedPayPalToken';

const baseConfig = ( overrides = {} ) => ( {
	id: 'ppcp-gateway',
	saved_payment_methods: { wc_token_id: '42' },
	...overrides,
} );

const OPTION_DOM = `
	<div class="wc-block-components-radio-control__option">
		<input type="radio" name="radio-control-wc-payment-method-saved-tokens" value="42" />
		<div class="wc-block-components-radio-control__option-layout">Saved PayPal</div>
	</div>
`;

const responseTypes = { SUCCESS: 'success', ERROR: 'error' };

let setupCallback;
let sessionHandlers;
let destroy;

function renderToken( props = {} ) {
	const onPaymentSetup = jest.fn( ( callback ) => {
		setupCallback = callback;
		return () => {};
	} );
	const defaults = {
		config: baseConfig(),
		token: '42',
		eventRegistration: { onPaymentSetup },
		emitResponse: { responseTypes },
	};

	return render(
		createElement( V6SavedPayPalToken, { ...defaults, ...props } )
	);
}

const layout = () =>
	document.querySelector(
		'.wc-block-components-radio-control__option-layout'
	);
const mountedContainer = () =>
	document.querySelector( '.ppcp-saved-payment-method-container' );

beforeEach( () => {
	jest.clearAllMocks();
	document.body.innerHTML = OPTION_DOM;
	mockCartTotals = { total_price: '4900', currency_minor_unit: 2 };
	setupCallback = null;
	sessionHandlers = null;
	destroy = jest.fn();
	mockMountSavedMethod.mockImplementation( async ( container, config, h ) => {
		sessionHandlers = h;
		return { destroy };
	} );
} );

describe( 'V6SavedPayPalToken', () => {
	describe( 'onPaymentSetup', () => {
		// Blocks replaces the payment data with this response, so the selected
		// token must travel in it or the gateway loses it.
		const tokenOnly = ( id ) => ( {
			type: 'success',
			meta: {
				paymentMethodData: {
					token: id,
					'wc-ppcp-gateway-payment-token': id,
				},
			},
		} );

		test( 'keeps the selected token in the payment data before the buyer approved anything', async () => {
			renderToken();
			await waitFor( () => expect( sessionHandlers ).not.toBeNull() );

			expect( setupCallback() ).toEqual( tokenOnly( '42' ) );
		} );

		test( 'adds the approved order id and the paypal funding source to the token data', async () => {
			renderToken();
			await waitFor( () => expect( sessionHandlers ).not.toBeNull() );

			act( () => sessionHandlers.onApprove( 'ORDER-1' ) );

			expect( setupCallback() ).toEqual( {
				type: 'success',
				meta: {
					paymentMethodData: {
						token: '42',
						'wc-ppcp-gateway-payment-token': '42',
						paypal_order_id: 'ORDER-1',
						funding_source: 'paypal',
					},
				},
			} );
		} );

		test.each( [
			[ 'onCancel', ( h ) => h.onCancel() ],
			[ 'onError', ( h ) => h.onError( new Error( 'declined' ) ) ],
		] )( 'drops the order id again after %s', async ( label, act1 ) => {
			renderToken();
			await waitFor( () => expect( sessionHandlers ).not.toBeNull() );
			act( () => sessionHandlers.onApprove( 'ORDER-1' ) );

			act( () => act1( sessionHandlers ) );

			expect( setupCallback() ).toEqual( tokenOnly( '42' ) );
		} );

		test( 'sends the other token and no order id once another saved token is selected', async () => {
			const view = renderToken();
			await waitFor( () => expect( sessionHandlers ).not.toBeNull() );
			act( () => sessionHandlers.onApprove( 'ORDER-1' ) );

			view.rerender(
				createElement( V6SavedPayPalToken, {
					config: baseConfig(),
					token: '7',
					eventRegistration: {
						onPaymentSetup: ( cb ) => {
							setupCallback = cb;
							return () => {};
						},
					},
					emitResponse: { responseTypes },
				} )
			);

			expect( setupCallback() ).toEqual( tokenOnly( '7' ) );
		} );
	} );

	describe( 'mounting', () => {
		test( 'renders the saved method into the selected token option', async () => {
			renderToken();

			await waitFor( () =>
				expect( mockMountSavedMethod ).toHaveBeenCalledTimes( 1 )
			);
			const container = mountedContainer();
			expect( container.parentElement ).toBe(
				document.querySelector(
					'.wc-block-components-radio-control__option'
				)
			);
			expect( mockMountSavedMethod.mock.calls[ 0 ][ 0 ] ).toBe(
				container
			);
		} );

		test( 'does not mount for a different saved token', () => {
			renderToken( { token: '7' } );

			expect( mockMountSavedMethod ).not.toHaveBeenCalled();
			expect( mountedContainer() ).toBeNull();
			expect( layout().style.display ).toBe( '' );
		} );

		test( 'does not mount on a free-trial cart, which is vaulted without a purchase', () => {
			mockCartTotals = { total_price: '0', currency_minor_unit: 2 };

			renderToken( {
				config: baseConfig( { cart_needs_vaulting: true } ),
			} );

			expect( mockMountSavedMethod ).not.toHaveBeenCalled();
			expect( mountedContainer() ).toBeNull();
		} );

		test( 'mounts on a zero-total cart that is not a subscription', async () => {
			mockCartTotals = { total_price: '0', currency_minor_unit: 2 };

			renderToken( {
				config: baseConfig( { cart_needs_vaulting: false } ),
			} );

			await waitFor( () =>
				expect( mockMountSavedMethod ).toHaveBeenCalledTimes( 1 )
			);
		} );

		test( 'does not mount when the token option is not in the page', () => {
			document.body.innerHTML = '';

			renderToken();

			expect( mockMountSavedMethod ).not.toHaveBeenCalled();
		} );
	} );

	describe( 'the option label', () => {
		test( 'is hidden while the saved method renders in its place', async () => {
			renderToken();

			await waitFor( () =>
				expect( mockMountSavedMethod ).toHaveBeenCalled()
			);
			expect( layout().style.display ).toBe( 'none' );
		} );

		test( 'comes back, and the markup goes, when the component unmounts', async () => {
			const view = renderToken();
			await waitFor( () =>
				expect( mockMountSavedMethod ).toHaveBeenCalled()
			);
			await act( async () => {} );

			view.unmount();

			expect( layout().style.display ).toBe( '' );
			expect( mountedContainer() ).toBeNull();
			expect( destroy ).toHaveBeenCalledTimes( 1 );
		} );

		test( 'comes back when the saved method fails to render', async () => {
			mockMountSavedMethod.mockRejectedValue( new Error( 'sdk down' ) );

			renderToken();

			await waitFor( () => expect( layout().style.display ).toBe( '' ) );
			expect( screen.getByText( 'Saved PayPal' ) ).toBeVisible();
		} );

		test( 'destroys a mount that resolves after the component unmounted', async () => {
			let resolveMount;
			mockMountSavedMethod.mockImplementation(
				() =>
					new Promise( ( resolve ) => {
						resolveMount = resolve;
					} )
			);
			const view = renderToken();
			view.unmount();

			await act( async () => resolveMount( { destroy } ) );

			expect( destroy ).toHaveBeenCalledTimes( 1 );
		} );
	} );
} );
