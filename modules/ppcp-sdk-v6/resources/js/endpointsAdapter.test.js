import '@ppcp-test/helpers/silenceConsole';

const mockGetProducts = jest.fn();

jest.mock(
	'@ppcp-button/ActionHandler/SingleProductActionHandler',
	() =>
		jest.fn().mockImplementation( () => ( {
			getProducts: mockGetProducts,
		} ) ),
	{ virtual: true }
);

const mockPayerData = jest.fn( () => null );

jest.mock(
	'@ppcp-button/Helper/PayerData',
	() => ( {
		payerData: () => mockPayerData(),
	} ),
	{ virtual: true }
);

const mockCartPayerData = jest.fn( () => null );

jest.mock(
	'@ppcp-button/Helper/CartPayerData',
	() => ( {
		cartPayerData: () => mockCartPayerData(),
	} ),
	{ virtual: true }
);

jest.mock( './utils/api', () => ( {
	postJson: jest.fn(),
	postStoreApi: jest.fn(),
} ) );

import {
	createOrder,
	approveOrder,
	createSubscription,
	approveSubscription,
	approveSubscriptionInSession,
	getSubscriber,
	createCardOrder,
	createVaultOrder,
	approveCardOrder,
	fetchCart,
	fetchCartTotal,
	simulateCart,
	updateCustomerAddress,
	quoteCartShipping,
	releaseCartShipping,
	selectShippingRate,
	navigation,
} from './endpointsAdapter';
import { postJson, postStoreApi } from './utils/api';

const config = {
	ajax: {
		change_cart: { endpoint: '/cc', nonce: 'n-cc' },
		create_order: { endpoint: '/co', nonce: 'n-co' },
		approve_order: { endpoint: '/ao', nonce: 'n-ao' },
		simulate_cart: { endpoint: '/sc', nonce: 'n-sc' },
		create_subscription: { endpoint: '/cs', nonce: 'n-cs' },
		approve_subscription: { endpoint: '/as', nonce: 'n-as' },
		validate_checkout: { endpoint: '/vc', nonce: 'n-vc' },
		wc_store_api: {
			cart: '/wp-json/wc/store/v1/cart',
			update_customer: '/wp-json/wc/store/v1/cart/update-customer',
			select_shipping_rate:
				'/wp-json/wc/store/v1/cart/select-shipping-rate',
			nonce: 'store-nonce',
		},
		wallet_shipping: { endpoint: '/ws', nonce: 'n-ws' },
	},
	urls: { checkout: '/checkout/' },
	card_fields: {
		payment_method: 'ppcp-credit-card-gateway',
		funding_source: 'card',
	},
};

afterEach( () => {
	postJson.mockReset();
	postStoreApi.mockReset();
	mockGetProducts.mockReset();
	document.body.innerHTML = '';
} );

describe( 'createOrder', () => {
	test( 'product context adds the product to the cart first and forwards purchase units', async () => {
		document.body.innerHTML =
			'<form class="wc-block-add-to-cart-with-options">' +
			'<input name="add-to-cart" value="1006" /></form>';
		mockGetProducts.mockReturnValue( [
			{ data: () => ( { id: 1006, quantity: 1, variations: [] } ) },
		] );
		const purchaseUnits = [ { reference_id: 'default' } ];
		postJson
			.mockResolvedValueOnce( purchaseUnits )
			.mockResolvedValueOnce( { id: 'PAYPAL1' } );

		const result = await createOrder( config, 'product', 'paypal' );

		expect( result ).toEqual( { orderId: 'PAYPAL1' } );
		expect( postJson ).toHaveBeenNthCalledWith(
			1,
			config.ajax.change_cart,
			{
				products: [ { id: 1006, quantity: 1, variations: [] } ],
			}
		);
		expect( postJson ).toHaveBeenNthCalledWith(
			2,
			config.ajax.create_order,
			{
				context: 'product',
				purchase_units: purchaseUnits,
				payment_method: 'ppcp-gateway',
				funding_source: 'paypal',
				save_order_in_session: 1,
			}
		);
	} );

	test( 'cart context skips the change-cart step', async () => {
		postJson.mockResolvedValueOnce( { id: 'PAYPAL2' } );

		await createOrder( config, 'cart', 'venmo' );

		expect( postJson ).toHaveBeenCalledTimes( 1 );
		expect( postJson ).toHaveBeenCalledWith( config.ajax.create_order, {
			context: 'cart',
			purchase_units: [],
			payment_method: 'ppcp-gateway',
			funding_source: 'venmo',
			save_order_in_session: 1,
		} );
	} );

	test( 'checkout context serializes the form for early validation and sends the payer', async () => {
		document.body.innerHTML =
			'<form class="checkout">' +
			'<input name="billing_email" value="a@b.com" />' +
			'<input type="checkbox" id="createaccount" name="createaccount" checked /></form>';
		mockPayerData.mockReturnValueOnce( {
			email_address: 'a@b.com',
		} );
		postJson.mockResolvedValueOnce( { id: 'PAYPAL3' } );

		await createOrder( config, 'checkout', 'paypal' );

		expect( postJson ).toHaveBeenCalledWith( config.ajax.create_order, {
			context: 'checkout',
			purchase_units: [],
			payment_method: 'ppcp-gateway',
			funding_source: 'paypal',
			save_order_in_session: 1,
			form_encoded: 'billing_email=a%40b.com&createaccount=on',
			createaccount: true,
			payer: { email_address: 'a@b.com' },
		} );
	} );

	test( 'product context fails clearly without a product form', async () => {
		await expect(
			createOrder( config, 'product', 'paypal' )
		).rejects.toThrow( 'Product form not found.' );
		expect( postJson ).not.toHaveBeenCalled();
	} );

	test( 'product context with supplied purchase units skips change-cart', async () => {
		const purchaseUnits = [ { reference_id: 'wallet' } ];
		postJson.mockResolvedValueOnce( { id: 'PAYPAL4' } );

		const result = await createOrder(
			config,
			'product',
			'paypal',
			purchaseUnits
		);

		expect( result ).toEqual( { orderId: 'PAYPAL4' } );
		expect( postJson ).toHaveBeenCalledTimes( 1 );
		expect( postJson ).toHaveBeenCalledWith( config.ajax.create_order, {
			context: 'product',
			purchase_units: purchaseUnits,
			payment_method: 'ppcp-gateway',
			funding_source: 'paypal',
			save_order_in_session: 1,
		} );
	} );

	test(
		'sends a supplied paymentMethod as payment_method instead of ' +
			'the express default',
		async () => {
			const purchaseUnits = [ { reference_id: 'wallet' } ];
			postJson.mockResolvedValueOnce( { id: 'PAYPAL6' } );

			await createOrder(
				config,
				'cart',
				'googlepay',
				purchaseUnits,
				'ppcp-googlepay'
			);

			expect( postJson ).toHaveBeenCalledWith(
				config.ajax.create_order,
				expect.objectContaining( { payment_method: 'ppcp-googlepay' } )
			);
		}
	);

	test( 'product context with an explicit empty array of purchase units skips change-cart', async () => {
		// The only test guarding this: a supplied [] must count as resolved
		// rather than fall through to changeCart(), which a truthiness or
		// .length check would get wrong. A non-empty array cannot catch it.
		postJson.mockResolvedValueOnce( { id: 'PAYPAL5' } );

		await createOrder( config, 'product', 'paypal', [] );

		expect( postJson ).toHaveBeenCalledTimes( 1 );
		expect( postJson ).toHaveBeenCalledWith(
			config.ajax.create_order,
			expect.objectContaining( { purchase_units: [] } )
		);
	} );

	test( 'pay-now context identifies the existing WC order to build from', async () => {
		postJson.mockResolvedValueOnce( { id: 'PAYPAL4' } );

		await createOrder(
			{ ...config, pay_now: { order_id: 123, order_key: 'wc_abc' } },
			'pay-now',
			'paypal'
		);

		expect( postJson ).toHaveBeenCalledWith( config.ajax.create_order, {
			context: 'pay-now',
			purchase_units: [],
			payment_method: 'ppcp-gateway',
			funding_source: 'paypal',
			save_order_in_session: 1,
			order_id: 123,
			order_key: 'wc_abc',
		} );
	} );

	test( 'checkout-block context sends the payer from the cart store, without form_encoded since there is no classic form', async () => {
		mockCartPayerData.mockReturnValueOnce( {
			email_address: 'a@b.com',
		} );
		postJson.mockResolvedValueOnce( { id: 'PAYPAL7' } );

		await createOrder( config, 'checkout-block', 'paypal' );

		expect( postJson ).toHaveBeenCalledWith( config.ajax.create_order, {
			context: 'checkout-block',
			purchase_units: [],
			payment_method: 'ppcp-gateway',
			funding_source: 'paypal',
			save_order_in_session: 1,
			payer: { email_address: 'a@b.com' },
		} );
	} );

	test( 'checkout-block context sends no payer when the cart store has no email', async () => {
		mockCartPayerData.mockReturnValueOnce( null );
		postJson.mockResolvedValueOnce( { id: 'PAYPAL8' } );

		await createOrder( config, 'checkout-block', 'paypal' );

		expect( postJson ).toHaveBeenCalledWith(
			config.ajax.create_order,
			expect.not.objectContaining( { payer: expect.anything() } )
		);
	} );

	test( 'a context with no billing form sends no payer', async () => {
		postJson.mockResolvedValueOnce( { id: 'PAYPAL9' } );

		await createOrder( config, 'cart', 'paypal' );

		expect( postJson ).toHaveBeenCalledWith(
			config.ajax.create_order,
			expect.not.objectContaining( { payer: expect.anything() } )
		);
	} );
} );

describe( 'createVaultOrder', () => {
	test( 'posts to the saved-payment-methods create-order endpoint and returns the order id', async () => {
		const vaultConfig = {
			saved_payment_methods: {
				ajax: { create_order: { endpoint: '/vco', nonce: 'n-vco' } },
			},
		};
		postJson.mockResolvedValueOnce( { id: 'VAULT-ORDER' } );

		const result = await createVaultOrder( vaultConfig );

		expect( result ).toEqual( { orderId: 'VAULT-ORDER' } );
		expect( postJson ).toHaveBeenCalledWith(
			vaultConfig.saved_payment_methods.ajax.create_order
		);
	} );

	test( 'propagates a failed request', async () => {
		postJson.mockRejectedValueOnce( new Error( 'no order' ) );

		await expect(
			createVaultOrder( {
				saved_payment_methods: { ajax: { create_order: {} } },
			} )
		).rejects.toThrow( 'no order' );
	} );
} );

describe( 'simulateCart', () => {
	test( 'posts the viewed product and returns the simulated total, without calling change_cart', async () => {
		document.body.innerHTML =
			'<form class="wc-block-add-to-cart-with-options">' +
			'<input name="add-to-cart" value="1006" /></form>';
		mockGetProducts.mockReturnValue( [
			{ data: () => ( { id: 1006, quantity: 1, variations: [] } ) },
		] );
		postJson.mockResolvedValueOnce( {
			total: '110.00',
			currency_code: 'USD',
		} );

		const result = await simulateCart( config );

		expect( result ).toEqual( { total: '110.00', currency_code: 'USD' } );
		expect( postJson ).toHaveBeenCalledTimes( 1 );
		expect( postJson ).toHaveBeenCalledWith( config.ajax.simulate_cart, {
			products: [ { id: 1006, quantity: 1, variations: [] } ],
		} );
		expect( postJson ).not.toHaveBeenCalledWith(
			config.ajax.change_cart,
			expect.anything()
		);
	} );

	test( 'fails clearly without a product form, leaving the real cart untouched', async () => {
		await expect( simulateCart( config ) ).rejects.toThrow(
			'Product form not found.'
		);
		expect( postJson ).not.toHaveBeenCalled();
	} );
} );

describe( 'approveOrder', () => {
	let navigationAssignSpy;

	beforeEach( () => {
		navigationAssignSpy = jest
			.spyOn( navigation, 'assign' )
			.mockImplementation( () => {} );
	} );

	afterEach( () => {
		navigationAssignSpy.mockRestore();
	} );

	test( 'product context requests should_create_wc_order and continues on checkout without order_received_url', async () => {
		postJson.mockResolvedValueOnce( {} );

		await approveOrder( config, 'product', 'paypal', 'ORDER1' );

		expect( postJson ).toHaveBeenCalledWith( config.ajax.approve_order, {
			order_id: 'ORDER1',
			funding_source: 'paypal',
			should_create_wc_order: true,
		} );
		expect( navigation.assign.mock.calls[ 0 ][ 0 ] ).toContain(
			'/checkout/'
		);
		// Cache-busted so a cached checkout cannot drop the buyer back
		// into the express flow with an order already approved.
		expect( navigation.assign.mock.calls[ 0 ][ 0 ] ).toContain(
			'ppcp-continuation-redirect='
		);
	} );

	test( 'redirects to order_received_url when the server creates the WC order (Pay Now)', async () => {
		postJson.mockResolvedValueOnce( {
			order_received_url: '/checkout/order-received/123/?key=wc_abc',
		} );

		await approveOrder( config, 'product', 'paypal', 'ORDER1' );

		expect( navigation.assign ).toHaveBeenCalledWith(
			'/checkout/order-received/123/?key=wc_abc'
		);
	} );

	test( 'falls back to the continuation approval when WC order creation fails', async () => {
		postJson
			.mockRejectedValueOnce(
				new Error( 'No shipping method has been selected.' )
			)
			.mockResolvedValueOnce( {} );

		await approveOrder( config, 'product', 'paypal', 'ORDER1' );

		expect( postJson ).toHaveBeenCalledTimes( 2 );
		expect( postJson ).toHaveBeenNthCalledWith(
			2,
			config.ajax.approve_order,
			{
				order_id: 'ORDER1',
				funding_source: 'paypal',
				should_create_wc_order: false,
			}
		);
		expect( navigation.assign.mock.calls[ 0 ][ 0 ] ).toContain(
			'/checkout/'
		);
		// Cache-busted so a cached checkout cannot drop the buyer back
		// into the express flow with an order already approved.
		expect( navigation.assign.mock.calls[ 0 ][ 0 ] ).toContain(
			'ppcp-continuation-redirect='
		);
	} );

	test( 'never requests a WC order for the card button, regardless of vaulting', async () => {
		postJson.mockResolvedValueOnce( {} );

		await approveOrder(
			{ ...config, vaulting_enabled: true },
			'product',
			'card',
			'ORDER1',
			{},
			'ppcp-card-button-gateway'
		);

		expect( postJson ).toHaveBeenCalledWith( config.ajax.approve_order, {
			order_id: 'ORDER1',
			funding_source: 'card',
			should_create_wc_order: false,
		} );
	} );

	test( 'does not request a WC order for Venmo when vaulting is enabled', async () => {
		postJson.mockResolvedValueOnce( {} );

		await approveOrder(
			{ ...config, vaulting_enabled: true },
			'product',
			'venmo',
			'ORDER1'
		);

		expect( postJson ).toHaveBeenCalledWith( config.ajax.approve_order, {
			order_id: 'ORDER1',
			funding_source: 'venmo',
			should_create_wc_order: false,
		} );
		expect( navigation.assign.mock.calls[ 0 ][ 0 ] ).toContain(
			'/checkout/'
		);
		// Cache-busted so a cached checkout cannot drop the buyer back
		// into the express flow with an order already approved.
		expect( navigation.assign.mock.calls[ 0 ][ 0 ] ).toContain(
			'ppcp-continuation-redirect='
		);
	} );

	test( 'checkout context pins the PayPal gateway radio and submits the form', async () => {
		postJson.mockResolvedValueOnce( {} );
		document.body.innerHTML =
			'<form class="checkout">' +
			'<input type="radio" id="payment_method_ppcp-gateway" /></form>';
		const trigger = jest.fn();
		global.jQuery = jest.fn( ( selector ) =>
			typeof selector === 'string' ? { length: 1, trigger } : { trigger }
		);

		await approveOrder( config, 'checkout', 'paypal', 'ORDER2' );

		expect(
			document.querySelector( '#payment_method_ppcp-gateway' ).checked
		).toBe( true );
		expect( trigger ).toHaveBeenCalledWith( 'submit' );

		delete global.jQuery;
	} );

	test(
		'checkout context still switches an unrelated radio to PayPal ' +
			'on the express path, leaving the buyer with the express gateway',
		async () => {
			postJson.mockResolvedValueOnce( {} );
			document.body.innerHTML =
				'<form class="checkout">' +
				'<input type="radio" id="payment_method_ppcp-gateway" />' +
				'<input type="radio" id="payment_method_ppcp-googlepay" checked /></form>';
			const radioTrigger = jest.fn();
			const formTrigger = jest.fn();
			global.jQuery = jest.fn( ( selector ) =>
				typeof selector === 'string'
					? { length: 1, trigger: formTrigger }
					: { trigger: radioTrigger }
			);

			await approveOrder( config, 'checkout', 'paypal', 'ORDER2b' );

			expect(
				document.querySelector( '#payment_method_ppcp-gateway' ).checked
			).toBe( true );
			expect( radioTrigger ).toHaveBeenCalledWith( 'change' );
			expect( formTrigger ).toHaveBeenCalledWith( 'submit' );

			delete global.jQuery;
		}
	);

	test(
		"checkout context leaves the buyer's own selection unchanged " +
			'when the wallet is its own gateway row',
		async () => {
			postJson.mockResolvedValueOnce( {} );
			document.body.innerHTML =
				'<form class="checkout">' +
				'<input type="radio" id="payment_method_ppcp-googlepay" checked /></form>';
			const radioTrigger = jest.fn();
			const formTrigger = jest.fn();
			global.jQuery = jest.fn( ( selector ) =>
				typeof selector === 'string'
					? { length: 1, trigger: formTrigger }
					: { trigger: radioTrigger }
			);

			await approveOrder(
				config,
				'checkout',
				'googlepay',
				'ORDER3',
				{},
				'ppcp-googlepay'
			);

			expect(
				document.querySelector( '#payment_method_ppcp-googlepay' )
					.checked
			).toBe( true );
			expect( radioTrigger ).not.toHaveBeenCalled();
			expect( formTrigger ).toHaveBeenCalledWith( 'submit' );

			delete global.jQuery;
		}
	);

	describe( 'classic checkout never creates the WC order here', () => {
		test( 'sends should_create_wc_order false and drops a supplied contact, then submits the form', async () => {
			postJson.mockResolvedValueOnce( {} );
			document.body.innerHTML = '<form class="checkout"></form>';
			const trigger = jest.fn();
			global.jQuery = jest.fn( ( selector ) =>
				typeof selector === 'string'
					? { length: 1, trigger }
					: { trigger }
			);

			await approveOrder(
				config,
				'checkout',
				'paypal',
				'ORDER-CHECKOUT',
				{
					payer: { email_address: 'a@b.com' },
					shippingAddress: { country_code: 'US' },
				}
			);

			expect( postJson ).toHaveBeenCalledTimes( 1 );
			expect( postJson ).toHaveBeenCalledWith(
				config.ajax.approve_order,
				{
					order_id: 'ORDER-CHECKOUT',
					funding_source: 'paypal',
					should_create_wc_order: false,
				}
			);
			expect( trigger ).toHaveBeenCalledWith( 'submit' );

			delete global.jQuery;
		} );

		test( 'rejects on a failed approve request without retrying, so the form is never submitted', async () => {
			const error = new Error( 'No shipping method has been selected.' );
			postJson.mockRejectedValueOnce( error );
			document.body.innerHTML = '<form class="checkout"></form>';
			const trigger = jest.fn();
			global.jQuery = jest.fn( ( selector ) =>
				typeof selector === 'string'
					? { length: 1, trigger }
					: { trigger }
			);

			await expect(
				approveOrder(
					config,
					'checkout',
					'paypal',
					'ORDER-CHECKOUT-FAIL'
				)
			).rejects.toThrow( error );

			expect( postJson ).toHaveBeenCalledTimes( 1 );
			expect( trigger ).not.toHaveBeenCalled();

			delete global.jQuery;
		} );

		test( "a wallet's own gateway on classic checkout also sends should_create_wc_order false", async () => {
			postJson.mockResolvedValueOnce( {} );
			document.body.innerHTML =
				'<form class="checkout">' +
				'<input type="radio" id="payment_method_ppcp-googlepay" checked /></form>';
			const trigger = jest.fn();
			global.jQuery = jest.fn( ( selector ) =>
				typeof selector === 'string'
					? { length: 1, trigger }
					: { trigger }
			);

			await approveOrder(
				config,
				'checkout',
				'googlepay',
				'ORDER-CHECKOUT-WALLET',
				{},
				'ppcp-googlepay'
			);

			expect( postJson ).toHaveBeenCalledWith(
				config.ajax.approve_order,
				{
					order_id: 'ORDER-CHECKOUT-WALLET',
					funding_source: 'googlepay',
					should_create_wc_order: false,
				}
			);

			delete global.jQuery;
		} );
	} );

	describe( 'contact handling', () => {
		const contact = {
			payer: { email_address: 'a@b.com' },
			shippingAddress: { country_code: 'US' },
		};

		test( 'sends payer and shipping_address from the supplied contact', async () => {
			postJson.mockResolvedValueOnce( {} );

			await approveOrder(
				config,
				'product',
				'paypal',
				'ORDER1',
				contact
			);

			expect( postJson ).toHaveBeenCalledWith(
				config.ajax.approve_order,
				{
					order_id: 'ORDER1',
					funding_source: 'paypal',
					should_create_wc_order: true,
					payer: contact.payer,
					shipping_address: contact.shippingAddress,
				}
			);
		} );

		test.each( [
			[
				'only payer',
				{ payer: { email_address: 'a@b.com' } },
				{
					order_id: 'ORDER1',
					funding_source: 'paypal',
					should_create_wc_order: true,
					payer: { email_address: 'a@b.com' },
				},
			],
			[
				'only shipping_address',
				{ shippingAddress: { country_code: 'US' } },
				{
					order_id: 'ORDER1',
					funding_source: 'paypal',
					should_create_wc_order: true,
					shipping_address: { country_code: 'US' },
				},
			],
			[
				'neither',
				undefined,
				{
					order_id: 'ORDER1',
					funding_source: 'paypal',
					should_create_wc_order: true,
				},
			],
		] )(
			'sends %s from the supplied contact',
			async ( label, partialContact, expectedBody ) => {
				postJson.mockResolvedValueOnce( {} );

				await approveOrder(
					config,
					'product',
					'paypal',
					'ORDER1',
					partialContact
				);

				expect( postJson ).toHaveBeenCalledWith(
					config.ajax.approve_order,
					expectedBody
				);
			}
		);

		test( 'omits the contact from the fallback retry after WC order creation fails', async () => {
			postJson
				.mockRejectedValueOnce(
					new Error( 'No shipping method has been selected.' )
				)
				.mockResolvedValueOnce( {} );

			await approveOrder(
				config,
				'product',
				'paypal',
				'ORDER1',
				contact
			);

			expect( postJson ).toHaveBeenCalledTimes( 2 );
			expect( postJson ).toHaveBeenNthCalledWith(
				2,
				config.ajax.approve_order,
				{
					order_id: 'ORDER1',
					funding_source: 'paypal',
					should_create_wc_order: false,
				}
			);
		} );

		test( 'omits the contact for Venmo when vaulting is enabled', async () => {
			postJson.mockResolvedValueOnce( {} );

			await approveOrder(
				{ ...config, vaulting_enabled: true },
				'product',
				'venmo',
				'ORDER1',
				contact
			);

			expect( postJson ).toHaveBeenCalledWith(
				config.ajax.approve_order,
				{
					order_id: 'ORDER1',
					funding_source: 'venmo',
					should_create_wc_order: false,
				}
			);
		} );
	} );

	describe( 'pay-now context', () => {
		test( 'approves the order in the session and submits the pay-order form, without creating a WC order', async () => {
			postJson.mockResolvedValueOnce( {} );
			document.body.innerHTML =
				'<form id="order_review">' +
				'<input type="radio" id="payment_method_ppcp-gateway" /></form>';
			const trigger = jest.fn();
			global.jQuery = jest.fn( ( selector ) =>
				typeof selector === 'string'
					? { length: 1, trigger }
					: { trigger }
			);

			await approveOrder( config, 'pay-now', 'paypal', 'ORDER3' );

			expect( postJson ).toHaveBeenCalledTimes( 1 );
			expect( postJson ).toHaveBeenCalledWith( config.ajax.approve_order, {
				order_id: 'ORDER3',
				funding_source: 'paypal',
				should_create_wc_order: false,
			} );
			expect(
				document.querySelector( '#payment_method_ppcp-gateway' ).checked
			).toBe( true );
			expect( trigger ).toHaveBeenCalledWith( 'submit' );

			delete global.jQuery;
		} );

		test( "ticks the card button gateway's own radio, not the default PayPal gateway selector", async () => {
			postJson.mockResolvedValueOnce( {} );
			// No #payment_method_ppcp-gateway element exists, so a fallback to
			// the default selector would leave the radio unticked.
			document.body.innerHTML =
				'<form id="order_review">' +
				'<input type="radio" id="payment_method_ppcp-card-button-gateway" /></form>';
			const trigger = jest.fn();
			global.jQuery = jest.fn( ( selector ) =>
				typeof selector === 'string'
					? { length: 1, trigger }
					: { trigger }
			);

			await approveOrder(
				config,
				'pay-now',
				'card',
				'ORDER3',
				{},
				'ppcp-card-button-gateway'
			);

			expect(
				document.querySelector(
					'#payment_method_ppcp-card-button-gateway'
				).checked
			).toBe( true );
			expect( trigger ).toHaveBeenCalledWith( 'submit' );

			delete global.jQuery;
		} );

		test( 'throws instead of falling through to the classic continuation when the pay-order form is missing', async () => {
			postJson.mockResolvedValueOnce( {} );
			document.body.innerHTML = '';
			global.jQuery = jest.fn( () => ( { length: 0 } ) );

			await expect(
				approveOrder( config, 'pay-now', 'paypal', 'ORDER3' )
			).rejects.toThrow( 'Order form not found.' );

			delete global.jQuery;
		} );
	} );
} );

describe( 'createSubscription', () => {
	test.each( [
		[
			'the add-to-cart field',
			'<input name="add-to-cart" value="1006" />' +
				'<input name="variation_id" value="1010" />',
			{ product_id: '1006', variation_id: '1010' },
		],
		[
			'the product_id field when there is no add-to-cart field',
			'<input name="product_id" value="2002" />',
			{ product_id: '2002', variation_id: '' },
		],
	] )(
		'product context posts the product read from %s and returns the subscription id',
		async ( label, fields, expectedBody ) => {
			document.body.innerHTML = `<form class="cart">${ fields }</form>`;
			postJson.mockResolvedValueOnce( { subscription_id: 'I-SUB1' } );

			const result = await createSubscription( config, 'product' );

			expect( result ).toEqual( { subscriptionId: 'I-SUB1' } );
			expect( postJson ).toHaveBeenCalledTimes( 1 );
			expect( postJson ).toHaveBeenCalledWith(
				config.ajax.create_subscription,
				expectedBody
			);
		}
	);

	test( 'product context fails clearly without a product form', async () => {
		await expect(
			createSubscription( config, 'product' )
		).rejects.toThrow( 'Product form not found.' );
		expect( postJson ).not.toHaveBeenCalled();
	} );

	test( 'cart context posts an empty body, leaving the plan to the server', async () => {
		postJson.mockResolvedValueOnce( { subscription_id: 'I-SUB2' } );

		const result = await createSubscription( config, 'cart' );

		expect( result ).toEqual( { subscriptionId: 'I-SUB2' } );
		expect( postJson ).toHaveBeenCalledWith(
			config.ajax.create_subscription,
			{}
		);
	} );

	describe( 'checkout context', () => {
		const checkoutForm =
			'<form class="checkout"><input name="billing_email" value="a@b.com" /></form>';

		test( 'validates the form before creating the subscription when early validation is on', async () => {
			document.body.innerHTML = checkoutForm;
			postJson
				.mockResolvedValueOnce( {} )
				.mockResolvedValueOnce( { subscription_id: 'I-SUB3' } );

			const result = await createSubscription(
				{ ...config, early_validation: true },
				'checkout'
			);

			expect( result ).toEqual( { subscriptionId: 'I-SUB3' } );
			expect( postJson ).toHaveBeenNthCalledWith(
				1,
				config.ajax.validate_checkout,
				{ form_encoded: 'billing_email=a%40b.com' }
			);
			expect( postJson ).toHaveBeenNthCalledWith(
				2,
				config.ajax.create_subscription,
				{}
			);
		} );

		test( 'rejects without creating the subscription when validation fails', async () => {
			document.body.innerHTML = checkoutForm;
			const error = new Error( 'Billing email is required.' );
			postJson.mockRejectedValueOnce( error );

			await expect(
				createSubscription(
					{ ...config, early_validation: true },
					'checkout'
				)
			).rejects.toThrow( error );

			expect( postJson ).toHaveBeenCalledTimes( 1 );
			expect( postJson ).not.toHaveBeenCalledWith(
				config.ajax.create_subscription,
				expect.anything()
			);
		} );

		test( 'skips validation when early validation is off', async () => {
			document.body.innerHTML = checkoutForm;
			postJson.mockResolvedValueOnce( { subscription_id: 'I-SUB4' } );

			await createSubscription( config, 'checkout' );

			expect( postJson ).toHaveBeenCalledTimes( 1 );
			expect( postJson ).toHaveBeenCalledWith(
				config.ajax.create_subscription,
				{}
			);
		} );
	} );
} );

describe( 'approveSubscription', () => {
	let navigationAssignSpy;

	beforeEach( () => {
		navigationAssignSpy = jest
			.spyOn( navigation, 'assign' )
			.mockImplementation( () => {} );
	} );

	afterEach( () => {
		navigationAssignSpy.mockRestore();
		delete global.jQuery;
	} );

	test( 'product context adds the product to the cart before approving', async () => {
		document.body.innerHTML =
			'<form class="cart"><input name="add-to-cart" value="1006" /></form>';
		mockGetProducts.mockReturnValue( [
			{ data: () => ( { id: 1006, quantity: 1, variations: [] } ) },
		] );
		postJson.mockResolvedValueOnce( [] ).mockResolvedValueOnce( {} );

		await approveSubscription( config, 'product', 'I-SUB', 'ORDER1' );

		expect( postJson ).toHaveBeenNthCalledWith(
			1,
			config.ajax.change_cart,
			{ products: [ { id: 1006, quantity: 1, variations: [] } ] }
		);
		expect( postJson ).toHaveBeenNthCalledWith(
			2,
			config.ajax.approve_subscription,
			{
				order_id: 'ORDER1',
				subscription_id: 'I-SUB',
				should_create_wc_order: true,
			}
		);
	} );

	test( 'cart context approves without touching the cart', async () => {
		postJson.mockResolvedValueOnce( {} );

		await approveSubscription( config, 'cart', 'I-SUB', 'ORDER1' );

		expect( postJson ).toHaveBeenCalledTimes( 1 );
		expect( postJson ).toHaveBeenCalledWith(
			config.ajax.approve_subscription,
			{
				order_id: 'ORDER1',
				subscription_id: 'I-SUB',
				should_create_wc_order: true,
			}
		);
	} );

	test( 'redirects to order_received_url when the server creates the WC order', async () => {
		postJson.mockResolvedValueOnce( {
			order_received_url: '/checkout/order-received/123/?key=wc_abc',
		} );

		await approveSubscription( config, 'cart', 'I-SUB', 'ORDER1' );

		expect( navigation.assign ).toHaveBeenCalledWith(
			'/checkout/order-received/123/?key=wc_abc'
		);
	} );

	test( 'continues on the checkout page when the server returns no order_received_url', async () => {
		postJson.mockResolvedValueOnce( {} );

		await approveSubscription( config, 'cart', 'I-SUB', 'ORDER1' );

		const url = navigation.assign.mock.calls[ 0 ][ 0 ];
		expect( url ).toContain( '/checkout/' );
		expect( url ).toContain( 'ppcp-continuation-redirect=' );
	} );

	describe( 'checkout context', () => {
		const fakeJQuery = ( { radioTrigger, formTrigger } ) =>
			jest.fn( ( selector ) =>
				typeof selector === 'string'
					? { length: 1, trigger: formTrigger }
					: { trigger: radioTrigger }
			);

		test( 'does not request a WC order, selects the PayPal gateway and submits the checkout form', async () => {
			postJson.mockResolvedValueOnce( {} );
			document.body.innerHTML =
				'<form class="checkout">' +
				'<input type="radio" id="payment_method_ppcp-gateway" />' +
				'<input type="radio" id="payment_method_cod" checked /></form>';
			const formTrigger = jest.fn();
			global.jQuery = fakeJQuery( {
				radioTrigger: jest.fn(),
				formTrigger,
			} );

			await approveSubscription( config, 'checkout', 'I-SUB', 'ORDER2' );

			expect( postJson ).toHaveBeenCalledWith(
				config.ajax.approve_subscription,
				{
					order_id: 'ORDER2',
					subscription_id: 'I-SUB',
					should_create_wc_order: false,
				}
			);
			expect(
				document.querySelector( '#payment_method_ppcp-gateway' ).checked
			).toBe( true );
			expect( formTrigger ).toHaveBeenCalledWith( 'submit' );
			expect( navigation.assign ).not.toHaveBeenCalled();
		} );

		test( 'prefers order_received_url over submitting the form', async () => {
			postJson.mockResolvedValueOnce( {
				order_received_url: '/order-received/9/',
			} );
			const formTrigger = jest.fn();
			global.jQuery = fakeJQuery( {
				radioTrigger: jest.fn(),
				formTrigger,
			} );

			await approveSubscription( config, 'checkout', 'I-SUB', 'ORDER2' );

			expect( navigation.assign ).toHaveBeenCalledWith(
				'/order-received/9/'
			);
			expect( formTrigger ).not.toHaveBeenCalled();
		} );

		test( 'continues on the checkout page when the checkout form is absent', async () => {
			postJson.mockResolvedValueOnce( {} );
			global.jQuery = jest.fn( () => ( { length: 0 } ) );

			await approveSubscription( config, 'checkout', 'I-SUB', 'ORDER2' );

			expect( navigation.assign.mock.calls[ 0 ][ 0 ] ).toContain(
				'ppcp-continuation-redirect='
			);
		} );
	} );

	test( 'propagates a rejected approval without navigating', async () => {
		const error = new Error( 'Subscription does not match the cart.' );
		postJson.mockRejectedValueOnce( error );

		await expect(
			approveSubscription( config, 'cart', 'I-SUB', 'ORDER1' )
		).rejects.toThrow( error );
		expect( navigation.assign ).not.toHaveBeenCalled();
	} );
} );

describe( 'approveSubscriptionInSession', () => {
	afterEach( () => {
		delete global.jQuery;
	} );

	test( 'posts the approval without requesting a WC order and without navigating', async () => {
		const navigationAssignSpy = jest
			.spyOn( navigation, 'assign' )
			.mockImplementation( () => {} );
		postJson.mockResolvedValueOnce( {
			order_received_url: '/order-received/9/',
		} );
		global.jQuery = jest.fn();

		await approveSubscriptionInSession( config, 'I-SUB', 'ORDER1' );

		expect( postJson ).toHaveBeenCalledWith(
			config.ajax.approve_subscription,
			{
				order_id: 'ORDER1',
				subscription_id: 'I-SUB',
				should_create_wc_order: false,
			}
		);
		expect( navigationAssignSpy ).not.toHaveBeenCalled();
		expect( global.jQuery ).not.toHaveBeenCalled();
		navigationAssignSpy.mockRestore();
	} );

	test( 'propagates a rejected approval', async () => {
		const error = new Error( 'Subscription does not match the cart.' );
		postJson.mockRejectedValueOnce( error );

		await expect(
			approveSubscriptionInSession( config, 'I-SUB', 'ORDER1' )
		).rejects.toThrow( error );
	} );
} );

describe( 'getSubscriber', () => {
	const subscriberConfig = {
		ajax: { get_subscription: { endpoint: '/gs', nonce: 'n-gs' } },
	};

	test( 'posts the subscription id and returns the subscriber', async () => {
		const subscriber = { email_address: 'buyer@example.com' };
		postJson.mockResolvedValueOnce( { subscriber } );

		await expect(
			getSubscriber( subscriberConfig, 'I-SUB' )
		).resolves.toBe( subscriber );
		expect( postJson ).toHaveBeenCalledWith(
			subscriberConfig.ajax.get_subscription,
			{ subscription_id: 'I-SUB' }
		);
	} );

	test.each( [
		[ 'the response has no subscriber', {} ],
		[ 'the response is empty', undefined ],
		[ 'the response is null', null ],
	] )( 'returns an empty object when %s', async ( label, response ) => {
		postJson.mockResolvedValueOnce( response );

		await expect(
			getSubscriber( subscriberConfig, 'I-SUB' )
		).resolves.toEqual( {} );
	} );

	test( 'propagates a failed request', async () => {
		const error = new Error( 'not found' );
		postJson.mockRejectedValueOnce( error );

		await expect(
			getSubscriber( subscriberConfig, 'I-SUB' )
		).rejects.toThrow( error );
	} );
} );

describe( 'createCardOrder', () => {
	test( 'sends the card payment method/funding source and never sets save_order_in_session', async () => {
		document.body.innerHTML =
			'<form class="checkout">' +
			'<input name="billing_email" value="a@b.com" /></form>';
		mockPayerData.mockReturnValueOnce( null );
		postJson.mockResolvedValueOnce( { id: 'CARDORDER1' } );

		const result = await createCardOrder( config );

		expect( result ).toEqual( { orderId: 'CARDORDER1' } );
		expect( postJson ).toHaveBeenCalledWith( config.ajax.create_order, {
			context: 'checkout',
			purchase_units: [],
			payment_method: 'ppcp-credit-card-gateway',
			funding_source: 'card',
			save_payment_method: false,
			form_encoded: 'billing_email=a%40b.com',
			createaccount: false,
		} );
	} );

	test( 'sends save_payment_method true when the buyer opts to vault the card', async () => {
		document.body.innerHTML = '<form class="checkout"></form>';
		mockPayerData.mockReturnValueOnce( null );
		postJson.mockResolvedValueOnce( { id: 'CARDORDER5' } );

		await createCardOrder( config, 'checkout', true );

		expect( postJson ).toHaveBeenCalledWith(
			config.ajax.create_order,
			expect.objectContaining( { save_payment_method: true } )
		);
	} );

	test( 'forwards the payer when available', async () => {
		document.body.innerHTML = '<form class="checkout"></form>';
		mockPayerData.mockReturnValueOnce( { email_address: 'a@b.com' } );
		postJson.mockResolvedValueOnce( { id: 'CARDORDER2' } );

		await createCardOrder( config );

		expect( postJson ).toHaveBeenCalledWith(
			config.ajax.create_order,
			expect.objectContaining( { payer: { email_address: 'a@b.com' } } )
		);
	} );

	test( 'defaults to the checkout context when none is passed', async () => {
		document.body.innerHTML = '<form class="checkout"></form>';
		mockPayerData.mockReturnValueOnce( null );
		postJson.mockResolvedValueOnce( { id: 'CARDORDER3' } );

		await createCardOrder( config );

		expect( postJson ).toHaveBeenCalledWith(
			config.ajax.create_order,
			expect.objectContaining( { context: 'checkout' } )
		);
	} );

	test( 'never sends card_name', async () => {
		document.body.innerHTML = '<form class="checkout"></form>';
		mockPayerData.mockReturnValueOnce( null );
		postJson.mockResolvedValueOnce( { id: 'CARDORDER6' } );

		await createCardOrder( config );

		expect( postJson ).toHaveBeenCalledWith(
			config.ajax.create_order,
			expect.not.objectContaining( { card_name: expect.anything() } )
		);
	} );

	test( 'pay-now context identifies the existing WC order to build from', async () => {
		postJson.mockResolvedValueOnce( { id: 'CARDORDER7' } );

		await createCardOrder(
			{ ...config, pay_now: { order_id: 456, order_key: 'wc_def' } },
			'pay-now'
		);

		expect( postJson ).toHaveBeenCalledWith( config.ajax.create_order, {
			context: 'pay-now',
			purchase_units: [],
			payment_method: 'ppcp-credit-card-gateway',
			funding_source: 'card',
			save_payment_method: false,
			order_id: 456,
			order_key: 'wc_def',
		} );
	} );

	test( 'the checkout-block context sends no classic-form data even with a checkout form present', async () => {
		document.body.innerHTML =
			'<form class="checkout">' +
			'<input name="billing_email" value="a@b.com" />' +
			'<input type="checkbox" id="createaccount" name="createaccount" checked /></form>';
		mockPayerData.mockReturnValueOnce( { email_address: 'a@b.com' } );
		postJson.mockResolvedValueOnce( { id: 'CARDORDER4' } );

		const result = await createCardOrder( config, 'checkout-block' );

		expect( result ).toEqual( { orderId: 'CARDORDER4' } );
		expect( postJson ).toHaveBeenCalledWith( config.ajax.create_order, {
			context: 'checkout-block',
			purchase_units: [],
			payment_method: 'ppcp-credit-card-gateway',
			funding_source: 'card',
			save_payment_method: false,
		} );
	} );

	test( 'the checkout-block context sends the payer from the cart store', async () => {
		mockCartPayerData.mockReturnValueOnce( {
			email_address: 'a@b.com',
		} );
		postJson.mockResolvedValueOnce( { id: 'CARDORDER8' } );

		await createCardOrder( config, 'checkout-block' );

		expect( postJson ).toHaveBeenCalledWith(
			config.ajax.create_order,
			expect.objectContaining( { payer: { email_address: 'a@b.com' } } )
		);
	} );

	test( 'the checkout-block context sends no payer when the cart store has no email', async () => {
		mockCartPayerData.mockReturnValueOnce( null );
		postJson.mockResolvedValueOnce( { id: 'CARDORDER9' } );

		await createCardOrder( config, 'checkout-block' );

		expect( postJson ).toHaveBeenCalledWith(
			config.ajax.create_order,
			expect.not.objectContaining( { payer: expect.anything() } )
		);
	} );

	test( 'a context with no billing form sends no payer', async () => {
		postJson.mockResolvedValueOnce( { id: 'CARDORDER10' } );

		await createCardOrder(
			{ ...config, pay_now: { order_id: 456, order_key: 'wc_def' } },
			'pay-now'
		);

		expect( postJson ).toHaveBeenCalledWith(
			config.ajax.create_order,
			expect.not.objectContaining( { payer: expect.anything() } )
		);
	} );
} );

describe( 'approveCardOrder', () => {
	test( 'posts the order id and card funding source', async () => {
		postJson.mockResolvedValueOnce( {} );

		await approveCardOrder( config, 'CARDORDER1' );

		expect( postJson ).toHaveBeenCalledWith( config.ajax.approve_order, {
			order_id: 'CARDORDER1',
			funding_source: 'card',
		} );
	} );

	test( 'propagates a rejected (declined/disabled-card/3DS) approval', async () => {
		postJson.mockRejectedValueOnce(
			new Error( 'Unfortunately, we do not accept this card.' )
		);

		await expect(
			approveCardOrder( config, 'CARDORDER1' )
		).rejects.toThrow( 'Unfortunately, we do not accept this card.' );
	} );
} );

describe( 'fetchCartTotal', () => {
	afterEach( () => {
		global.fetch = undefined;
	} );

	test( 'converts Store API minor units to a decimal string', async () => {
		global.fetch = jest.fn().mockResolvedValue( {
			json: async () => ( {
				totals: { total_price: '11000', currency_minor_unit: 2 },
			} ),
		} );

		await expect( fetchCartTotal( config ) ).resolves.toBe( '110.00' );
	} );

	test( 'returns an empty string on failure', async () => {
		global.fetch = jest.fn().mockRejectedValue( new Error( 'down' ) );

		await expect( fetchCartTotal( config ) ).resolves.toBe( '' );
	} );
} );

describe( 'fetchCart', () => {
	afterEach( () => {
		global.fetch = undefined;
	} );

	test( 'returns the parsed Store API cart', async () => {
		const cart = { totals: { total_price: '1000' } };
		global.fetch = jest.fn().mockResolvedValue( {
			json: async () => cart,
		} );

		await expect( fetchCart( config ) ).resolves.toEqual( cart );
		expect( global.fetch ).toHaveBeenCalledWith( config.ajax.wc_store_api.cart, {
			credentials: 'same-origin',
		} );
	} );

	test( 'returns null when the request fails', async () => {
		global.fetch = jest.fn().mockRejectedValue( new Error( 'down' ) );

		await expect( fetchCart( config ) ).resolves.toBeNull();
	} );
} );

describe( 'updateCustomerAddress', () => {
	test( 'posts the address as shipping only to the Store API and returns the recalculated cart', async () => {
		const cart = { totals: { total_price: '1100' } };
		postStoreApi.mockResolvedValueOnce( cart );

		const address = { country: 'US', state: 'CA' };
		const result = await updateCustomerAddress( config, address );

		expect( result ).toEqual( cart );
		expect( postStoreApi ).toHaveBeenCalledWith(
			config.ajax.wc_store_api,
			config.ajax.wc_store_api.update_customer,
			{ shipping_address: address }
		);
	} );

	test( 'never sends a billing_address', async () => {
		postStoreApi.mockResolvedValueOnce( {} );

		await updateCustomerAddress( config, { country: 'US' } );

		expect( postStoreApi ).toHaveBeenCalledWith(
			config.ajax.wc_store_api,
			config.ajax.wc_store_api.update_customer,
			expect.not.objectContaining( { billing_address: expect.anything() } )
		);
	} );
} );

describe( 'quoteCartShipping', () => {
	test.each( [
		[ 'a rate id is selected', 'flat_rate:1', 'flat_rate:1' ],
		[ 'no rateId is passed', undefined, '' ],
		[ 'rateId is explicitly null', null, '' ],
	] )( 'posts the address and rate_id when %s', async ( label, rateId, expectedRateId ) => {
		const quote = { total: '110.00' };
		postJson.mockResolvedValueOnce( quote );
		const address = { country: 'US', state: 'CA' };

		const result = await quoteCartShipping( config, { address, rateId } );

		expect( result ).toEqual( quote );
		expect( postJson ).toHaveBeenCalledWith( config.ajax.wallet_shipping, {
			address,
			rate_id: expectedRateId,
		} );
	} );

	test( 'includes billing_address in the posted body when one is given', async () => {
		postJson.mockResolvedValueOnce( { total: '110.00' } );
		const address = { country: 'US', state: 'CA' };
		const billingAddress = { country: 'US', state: 'NY' };

		await quoteCartShipping( config, { address, billingAddress } );

		expect( postJson ).toHaveBeenCalledWith( config.ajax.wallet_shipping, {
			address,
			rate_id: '',
			billing_address: billingAddress,
		} );
	} );

	test.each( [
		[ 'billingAddress is null', null ],
		[ 'billingAddress is not passed', undefined ],
	] )(
		'omits billing_address entirely when %s, so the endpoint leaves the customer\'s own untouched',
		async ( label, billingAddress ) => {
			postJson.mockResolvedValueOnce( { total: '110.00' } );
			const address = { country: 'US', state: 'CA' };

			await quoteCartShipping( config, { address, billingAddress } );

			expect( postJson ).toHaveBeenCalledWith(
				config.ajax.wallet_shipping,
				expect.not.objectContaining( {
					billing_address: expect.anything(),
				} )
			);
		}
	);

	test( 'includes expected_total in the posted body when one is given', async () => {
		postJson.mockResolvedValueOnce( { total: '110.00' } );
		const address = { country: 'US', state: 'CA' };

		await quoteCartShipping( config, {
			address,
			expectedTotal: '110.00',
		} );

		expect( postJson ).toHaveBeenCalledWith( config.ajax.wallet_shipping, {
			address,
			rate_id: '',
			expected_total: '110.00',
		} );
	} );

	test( 'posts exact_total as 1 when an exact total is required', async () => {
		postJson.mockResolvedValueOnce( { total: '110.00' } );
		const address = { country: 'US', state: 'CA' };

		await quoteCartShipping( config, {
			address,
			expectedTotal: '110.00',
			exactTotal: true,
		} );

		expect( postJson ).toHaveBeenCalledWith( config.ajax.wallet_shipping, {
			address,
			rate_id: '',
			expected_total: '110.00',
			exact_total: 1,
		} );
	} );

	test.each( [
		[ 'exactTotal is false', false ],
		[ 'exactTotal is not passed', undefined ],
	] )( 'omits exact_total entirely when %s', async ( label, exactTotal ) => {
		postJson.mockResolvedValueOnce( { total: '110.00' } );
		const address = { country: 'US', state: 'CA' };

		await quoteCartShipping( config, { address, exactTotal } );

		expect( postJson ).toHaveBeenCalledWith(
			config.ajax.wallet_shipping,
			expect.not.objectContaining( { exact_total: expect.anything() } )
		);
	} );

	test.each( [
		[ 'expectedTotal is null', null ],
		[ 'expectedTotal is not passed', undefined ],
	] )(
		'omits expected_total entirely when %s, leaving the server to charge whatever it prices',
		async ( label, expectedTotal ) => {
			postJson.mockResolvedValueOnce( { total: '110.00' } );
			const address = { country: 'US', state: 'CA' };

			await quoteCartShipping( config, { address, expectedTotal } );

			expect( postJson ).toHaveBeenCalledWith(
				config.ajax.wallet_shipping,
				expect.not.objectContaining( {
					expected_total: expect.anything(),
				} )
			);
		}
	);
} );

describe( 'releaseCartShipping', () => {
	test( 'posts a release flag to the wallet-shipping endpoint', async () => {
		postJson.mockResolvedValueOnce( { released: true } );

		const result = await releaseCartShipping( config );

		expect( result ).toEqual( { released: true } );
		expect( postJson ).toHaveBeenCalledWith( config.ajax.wallet_shipping, {
			release: true,
		} );
	} );
} );

describe( 'selectShippingRate', () => {
	test( 'posts the rate id to the Store API and returns the recalculated cart', async () => {
		const cart = { totals: { total_price: '1150' } };
		postStoreApi.mockResolvedValueOnce( cart );

		const result = await selectShippingRate( config, 'flat_rate:1' );

		expect( result ).toEqual( cart );
		expect( postStoreApi ).toHaveBeenCalledWith(
			config.ajax.wc_store_api,
			config.ajax.wc_store_api.select_shipping_rate,
			{ rate_id: 'flat_rate:1' }
		);
	} );
} );
