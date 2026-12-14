/* global jest, describe, test, expect, beforeEach, afterEach */
jest.mock( '@ppcp-button/Helper/UpdateCart', () =>
	jest.fn().mockImplementation( () => ( {} ) )
);

const mockConfiguration = jest.fn( () => ( { standard: true } ) );
const mockSubscriptionsConfiguration = jest.fn( ( plan ) => ( { plan } ) );
const mockGetProducts = jest.fn( () => [] );
jest.mock( '@ppcp-button/ActionHandler/SingleProductActionHandler', () =>
	jest.fn().mockImplementation( () => ( {
		configuration: mockConfiguration,
		subscriptionsConfiguration: mockSubscriptionsConfiguration,
		getProducts: mockGetProducts,
		getSubscriptionProducts: mockGetProducts,
	} ) )
);

const mockLoadPaypalJsScript = jest.fn( () => Promise.resolve() );
jest.mock( '@ppcp-button/Helper/ScriptLoading', () => ( {
	loadPaypalJsScript: ( ...args ) => mockLoadPaypalJsScript( ...args ),
} ) );

const mockGetPlanIdFromVariation = jest.fn();
jest.mock( '@ppcp-button/Helper/Subscriptions', () => ( {
	getPlanIdFromVariation: ( ...args ) =>
		mockGetPlanIdFromVariation( ...args ),
} ) );

let simulateCartData = null;
const mockSimulate = jest.fn( ( onResolve ) => onResolve( simulateCartData ) );
jest.mock( '@ppcp-button/Helper/SimulateCart', () =>
	jest.fn().mockImplementation( () => ( {
		simulate: ( ...args ) => mockSimulate( ...args ),
	} ) )
);

jest.mock( '@ppcp-button/Helper/BootstrapHelper', () => ( {
	__esModule: true,
	default: { updateScriptData: jest.fn(), handleButtonStatus: jest.fn() },
} ) );

import SingleProductBootstrap from './SingleProductBootstrap';

/**
 * Builds a SingleProductBootstrap instance without running its constructor's
 * DOM/timer side effects (MutationObserver, throttle, debounce, ...), since
 * render() itself doesn't depend on any of them.
 *
 * @param {Object} overrides - Properties to set on the instance (gateway, variations, form, ...).
 * @return {SingleProductBootstrap} The bootstrap instance.
 */
function buildBootstrap( overrides = {} ) {
	const instance = Object.create( SingleProductBootstrap.prototype );
	instance.gateway = {
		ajax: {
			change_cart: { endpoint: '/cc', nonce: 'n' },
			simulate_cart: { endpoint: '/sim', nonce: 'n' },
		},
		url_params: {},
		button: { wrapper: '#ppc-button-ppcp-gateway' },
		vaultingEnabled: true,
		manualRenewalEnabled: '0',
		productType: 'subscription',
		simulate_cart: { enabled: true },
		single_product_buttons_enabled: '1',
	};
	instance.renderer = { render: jest.fn() };
	instance.errorHandler = {};
	instance.variations = jest.fn( () => null );
	instance.form = jest.fn( () => null );

	Object.assign( instance, overrides );

	return instance;
}

beforeEach( () => {
	jest.clearAllMocks();
	simulateCartData = null;
	document.body.innerHTML =
		'<div id="ppc-button-ppcp-gateway"></div><form class="cart"></form>';
	global.PayPalCommerceGateway = {
		data_client_id: {
			has_subscriptions: false,
			paypal_subscriptions_enabled: false,
		},
		client_id: 'client-1',
		currency: 'USD',
		subscription_plan_id: '',
	};
	global.jQuery = jest.fn( () => ( { trigger: jest.fn() } ) );
} );

afterEach( () => {
	delete global.PayPalCommerceGateway;
	delete global.jQuery;
	document.body.innerHTML = '';
} );

describe( 'SingleProductBootstrap render', () => {
	test( 'renders the standard button when the product is not a PayPal subscription', () => {
		const instance = buildBootstrap();

		instance.render();

		expect( instance.renderer.render ).toHaveBeenCalledWith( {
			standard: true,
		} );
		expect( mockLoadPaypalJsScript ).not.toHaveBeenCalled();
	} );

	test( 'renders the PayPal subscription button when a plan is connected', () => {
		global.PayPalCommerceGateway.data_client_id.has_subscriptions = true;
		global.PayPalCommerceGateway.data_client_id.paypal_subscriptions_enabled = true;
		global.PayPalCommerceGateway.subscription_plan_id = 'PLAN-1';
		const instance = buildBootstrap();
		instance.gateway.url_params = { 'disable-funding': 'card,venmo' };

		instance.render();

		expect( mockSubscriptionsConfiguration ).toHaveBeenCalledWith(
			'PLAN-1'
		);
		expect( mockLoadPaypalJsScript ).toHaveBeenCalledTimes( 1 );
		const [ options ] = mockLoadPaypalJsScript.mock.calls[ 0 ];
		expect( options.disableFunding ).toBe( 'card,venmo' );
		expect( options ).not.toHaveProperty( 'disable_funding' );
		expect( options.dataNamespace ).toBe( 'ppcpPaypalSubscriptions' );
		expect( instance.subscriptionButtonsPlan ).toBe( 'PLAN-1' );
		expect( instance.renderer.render ).not.toHaveBeenCalled();
	} );

	test( 'does not reload the PayPal subscription button once already loaded', () => {
		global.PayPalCommerceGateway.data_client_id.has_subscriptions = true;
		global.PayPalCommerceGateway.data_client_id.paypal_subscriptions_enabled = true;
		global.PayPalCommerceGateway.subscription_plan_id = 'PLAN-1';
		const instance = buildBootstrap( { subscriptionButtonsPlan: 'PLAN-1' } );

		instance.render();

		expect( mockLoadPaypalJsScript ).not.toHaveBeenCalled();
	} );

	test( 'renders nothing for a subscription product with no connected plan and no manual-renewal fallback', () => {
		global.PayPalCommerceGateway.data_client_id.has_subscriptions = true;
		global.PayPalCommerceGateway.data_client_id.paypal_subscriptions_enabled = true;
		global.PayPalCommerceGateway.subscription_plan_id = '';
		const instance = buildBootstrap( {
			gateway: {
				ajax: { change_cart: { endpoint: '/cc', nonce: 'n' } },
				url_params: {},
				button: { wrapper: '#ppc-button-ppcp-gateway' },
				vaultingEnabled: true,
				manualRenewalEnabled: '0',
				productType: 'subscription',
			},
		} );

		instance.render();

		expect( mockLoadPaypalJsScript ).not.toHaveBeenCalled();
		expect( instance.renderer.render ).not.toHaveBeenCalled();
	} );

	test( 'renders the standard button for a subscription with no connected plan when manual renewals are enabled and vaulting is disabled', () => {
		global.PayPalCommerceGateway.data_client_id.has_subscriptions = true;
		global.PayPalCommerceGateway.data_client_id.paypal_subscriptions_enabled = true;
		global.PayPalCommerceGateway.subscription_plan_id = '';
		const instance = buildBootstrap( {
			gateway: {
				ajax: { change_cart: { endpoint: '/cc', nonce: 'n' } },
				url_params: {},
				button: { wrapper: '#ppc-button-ppcp-gateway' },
				vaultingEnabled: false,
				manualRenewalEnabled: '1',
				productType: 'subscription',
			},
		} );

		instance.render();

		expect( mockLoadPaypalJsScript ).not.toHaveBeenCalled();
		expect( instance.renderer.render ).toHaveBeenCalledWith( {
			standard: true,
		} );
	} );

	// The standard renderer's own isAlreadyRendered() guard skips re-rendering while
	// the wrapper still holds its previously rendered button. Clearing the wrapper on
	// every render() call defeats that guard on every re-render triggered by the
	// renderer's own onButtonsInit callback, destroying and recreating the button
	// endlessly.
	test( 'does not clear the button wrapper when falling through to the standard renderer', () => {
		global.PayPalCommerceGateway.data_client_id.has_subscriptions = true;
		global.PayPalCommerceGateway.data_client_id.paypal_subscriptions_enabled = true;
		global.PayPalCommerceGateway.subscription_plan_id = '';
		document.getElementById( 'ppc-button-ppcp-gateway' ).innerHTML =
			'<div class="already-rendered-button"></div>';
		const instance = buildBootstrap( {
			gateway: {
				ajax: { change_cart: { endpoint: '/cc', nonce: 'n' } },
				url_params: {},
				button: { wrapper: '#ppc-button-ppcp-gateway' },
				vaultingEnabled: false,
				manualRenewalEnabled: '1',
				productType: 'subscription',
			},
		} );

		instance.render();

		expect(
			document.querySelector(
				'#ppc-button-ppcp-gateway .already-rendered-button'
			)
		).not.toBeNull();
	} );

	test( 'clears the button wrapper before rendering the PayPal subscription button', () => {
		global.PayPalCommerceGateway.data_client_id.has_subscriptions = true;
		global.PayPalCommerceGateway.data_client_id.paypal_subscriptions_enabled = true;
		global.PayPalCommerceGateway.subscription_plan_id = 'PLAN-1';
		document.getElementById( 'ppc-button-ppcp-gateway' ).innerHTML =
			'<div class="stale-button"></div>';
		const instance = buildBootstrap();

		instance.render();

		expect(
			document.querySelector( '#ppc-button-ppcp-gateway .stale-button' )
		).toBeNull();
	} );

	describe( 'with a PayPal subscription plan', () => {
		let mockButtonsRender;

		const enableSubscriptions = ( plan = 'PLAN-1' ) => {
			global.PayPalCommerceGateway.data_client_id.has_subscriptions = true;
			global.PayPalCommerceGateway.data_client_id.paypal_subscriptions_enabled = true;
			global.PayPalCommerceGateway.subscription_plan_id = plan;
		};

		beforeEach( () => {
			mockButtonsRender = jest.fn();
			window.paypal = {
				Buttons: jest.fn( () => ( { render: mockButtonsRender } ) ),
			};
		} );

		afterEach( () => {
			delete window.paypal;
		} );

		test( 'reuses the page SDK when it already has subscription intent', () => {
			enableSubscriptions();
			const instance = buildBootstrap();
			instance.gateway.url_params = { intent: 'subscription' };

			instance.render();

			expect( window.paypal.Buttons ).toHaveBeenCalledWith( {
				plan: 'PLAN-1',
			} );
			expect( mockButtonsRender ).toHaveBeenCalledWith(
				'#ppc-button-ppcp-gateway'
			);
			expect( mockLoadPaypalJsScript ).not.toHaveBeenCalled();
			expect( instance.subscriptionButtonsPlan ).toBe( 'PLAN-1' );
		} );

		test.each( [
			[ 'the page SDK intent is not subscription', 'capture', true ],
			[ 'window.paypal.Buttons is not a function', 'subscription', false ],
		] )( 'loads a separate SDK when %s', ( _name, intent, hasButtons ) => {
			enableSubscriptions();
			if ( ! hasButtons ) {
				window.paypal = {};
			}
			const instance = buildBootstrap();
			instance.gateway.url_params = { intent };

			instance.render();

			expect( mockLoadPaypalJsScript ).toHaveBeenCalledTimes( 1 );
			expect( mockButtonsRender ).not.toHaveBeenCalled();
		} );

		test( 'retries loading the separate SDK on the next render after a load failure', async () => {
			const consoleError = jest
				.spyOn( console, 'error' )
				.mockImplementation( () => {} );
			mockLoadPaypalJsScript.mockImplementationOnce( () =>
				Promise.reject( new Error( 'load failed' ) )
			);
			enableSubscriptions();
			const instance = buildBootstrap();
			instance.gateway.url_params = { intent: 'capture' };

			instance.render();
			await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

			expect( instance.subscriptionButtonsPlan ).toBeNull();

			instance.render();

			expect( mockLoadPaypalJsScript ).toHaveBeenCalledTimes( 2 );
			consoleError.mockRestore();
		} );

		test( 'does not render the same plan again', () => {
			enableSubscriptions();
			const instance = buildBootstrap();
			instance.gateway.url_params = { intent: 'subscription' };

			instance.render();
			document.getElementById( 'ppc-button-ppcp-gateway' ).innerHTML =
				'<div class="rendering-button"></div>';
			instance.render();

			expect( window.paypal.Buttons ).toHaveBeenCalledTimes( 1 );
			expect( mockLoadPaypalJsScript ).not.toHaveBeenCalled();
			expect(
				document.querySelector( '.rendering-button' )
			).not.toBeNull();
		} );

		test( 'renders again when the plan changes', () => {
			enableSubscriptions( 'PLAN-1' );
			const instance = buildBootstrap();
			instance.gateway.url_params = { intent: 'subscription' };

			instance.render();
			global.PayPalCommerceGateway.subscription_plan_id = 'PLAN-2';
			instance.render();

			expect( window.paypal.Buttons ).toHaveBeenCalledTimes( 2 );
			expect( window.paypal.Buttons ).toHaveBeenLastCalledWith( {
				plan: 'PLAN-2',
			} );
		} );

		test( 'renders the plan again after a standard render in between', () => {
			enableSubscriptions( 'PLAN-1' );
			const instance = buildBootstrap();
			instance.gateway.url_params = { intent: 'subscription' };

			instance.render();
			instance.gateway.vaultingEnabled = false;
			instance.gateway.manualRenewalEnabled = '1';
			global.PayPalCommerceGateway.subscription_plan_id = '';
			instance.render();
			global.PayPalCommerceGateway.subscription_plan_id = 'PLAN-1';
			instance.render();

			expect( instance.renderer.render ).toHaveBeenCalledTimes( 1 );
			expect( window.paypal.Buttons ).toHaveBeenCalledTimes( 2 );
		} );
	} );
} );

describe( 'SingleProductBootstrap simulateCart', () => {
	// PHP only sets url_params['enable-funding']/['disable-funding'] when there is
	// something to enable/disable for the current context, so both are commonly absent
	// (undefined) rather than an empty string. strAddWord()/strRemoveWord() call
	// .split() on their first argument, which previously crashed here whenever the
	// simulated cart response toggled a funding source's eligibility.
	test( 'does not throw when url_params has no enable-funding/disable-funding keys', () => {
		simulateCartData = {
			total: '10.00',
			button: { is_disabled: false },
			messages: { is_hidden: false },
			funding: { venmo: { enabled: false } },
		};
		const instance = buildBootstrap();

		expect( () => instance.simulateCart() ).not.toThrow();
		expect( instance.gateway.url_params[ 'disable-funding' ] ).toBe(
			'venmo'
		);
	} );

	test( 'adds and removes funding sources from the existing lists', () => {
		simulateCartData = {
			total: '10.00',
			button: { is_disabled: false },
			messages: { is_hidden: false },
			funding: { venmo: { enabled: true } },
		};
		const instance = buildBootstrap();
		instance.gateway.url_params = { 'disable-funding': 'venmo,card' };

		instance.simulateCart();

		expect( instance.gateway.url_params[ 'disable-funding' ] ).toBe(
			'card'
		);
		expect( instance.gateway.url_params[ 'enable-funding' ] ).toBe(
			'venmo'
		);
	} );
} );
