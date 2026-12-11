const mockSelect = jest.fn();
const mockSubscribe = jest.fn();
jest.mock( '@wordpress/data', () => ( {
	select: ( ...args ) => mockSelect( ...args ),
	subscribe: ( ...args ) => mockSubscribe( ...args ),
} ) );

import {
	keepAddressFieldFocused,
	savePendingAddress,
} from '../../blocks/pendingAddress';

const flushPromises = () => new Promise( ( resolve ) => setTimeout( resolve ) );

describe( 'keepAddressFieldFocused()', () => {
	const pressOn = ( element ) => {
		const event = new window.MouseEvent( 'mousedown', {
			bubbles: true,
			cancelable: true,
		} );
		element.dispatchEvent( event );
		return event;
	};

	let button;
	let other;

	beforeEach( () => {
		document.body.innerHTML =
			'<button id="express">Pay</button><button id="other">Other</button>';
		button = document.getElementById( 'express' );
		other = document.getElementById( 'other' );
	} );

	test( 'prevents the default action of a mousedown on the button', () => {
		keepAddressFieldFocused( button );

		expect( pressOn( button ).defaultPrevented ).toBe( true );
	} );

	test( 'stops preventing the default action after the returned function is called', () => {
		const remove = keepAddressFieldFocused( button );
		remove();

		expect( pressOn( button ).defaultPrevented ).toBe( false );
	} );

	test( 'leaves a mousedown on another element alone', () => {
		keepAddressFieldFocused( button );

		expect( pressOn( other ).defaultPrevented ).toBe( false );
	} );
} );

describe( 'savePendingAddress()', () => {
	let updating;

	beforeEach( () => {
		jest.clearAllMocks();
		document.body.innerHTML = '';
		updating = false;
		mockSelect.mockImplementation( () => ( {
			isCustomerDataUpdating: () => updating,
		} ) );
		mockSubscribe.mockImplementation( () => jest.fn() );
	} );

	describe( 'flushing the field being edited', () => {
		test( 'blurs a focused input inside the checkout block', async () => {
			document.body.innerHTML =
				'<div class="wc-block-checkout"><input id="postcode" /></div>';
			const input = document.getElementById( 'postcode' );
			input.focus();
			expect( document.activeElement ).toBe( input );

			await savePendingAddress();

			expect( document.activeElement ).not.toBe( input );
		} );

		test( 'keeps focus on an input outside the checkout block', async () => {
			document.body.innerHTML =
				'<input id="search" /><div class="wc-block-checkout"></div>';
			const input = document.getElementById( 'search' );
			input.focus();

			await savePendingAddress();

			expect( document.activeElement ).toBe( input );
		} );

		test( 'keeps focus on a non-input element inside the checkout block', async () => {
			document.body.innerHTML =
				'<div class="wc-block-checkout"><button id="btn">Pay</button></div>';
			const button = document.getElementById( 'btn' );
			button.focus();

			await savePendingAddress();

			expect( document.activeElement ).toBe( button );
		} );

		test( 'resolves when there is no checkout block on the page', async () => {
			await expect( savePendingAddress() ).resolves.toBeUndefined();
		} );
	} );

	describe( 'waiting for the customer data update', () => {
		test( 'resolves without subscribing when no update is running', async () => {
			await expect( savePendingAddress() ).resolves.toBeUndefined();

			expect( mockSubscribe ).not.toHaveBeenCalled();
		} );

		test( 'stays pending until the store reports the update finished, then unsubscribes', async () => {
			updating = true;
			const unsubscribe = jest.fn();
			let listener;
			mockSubscribe.mockImplementation( ( cb ) => {
				listener = cb;
				return unsubscribe;
			} );

			let resolved = false;
			const promise = savePendingAddress().then( () => {
				resolved = true;
			} );

			// Store emissions unrelated to the save must not release the order.
			listener();
			await flushPromises();
			expect( resolved ).toBe( false );
			expect( unsubscribe ).not.toHaveBeenCalled();

			updating = false;
			listener();
			await promise;

			expect( resolved ).toBe( true );
			expect( unsubscribe ).toHaveBeenCalledTimes( 1 );
		} );

		test( 'subscribes to the cart store only', () => {
			updating = true;

			savePendingAddress();

			expect( mockSubscribe ).toHaveBeenCalledWith(
				expect.any( Function ),
				'wc/store/cart'
			);
		} );
	} );
} );
