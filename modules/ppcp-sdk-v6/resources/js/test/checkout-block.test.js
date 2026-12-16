import '@ppcp-test/helpers/silenceConsole';

const mockRegisterExpressPaymentMethod = jest.fn();
const mockRegisterPaymentMethod = jest.fn();
const mockRegisterCheckoutFilters = jest.fn();
// virtual: webpack resolves this to the wc.wcBlocksRegistry global, so there is
// no package under node_modules for Jest to find.
jest.mock(
	'@woocommerce/blocks-registry',
	() => ( {
		registerExpressPaymentMethod: ( ...args ) =>
			mockRegisterExpressPaymentMethod( ...args ),
		registerPaymentMethod: ( ...args ) =>
			mockRegisterPaymentMethod( ...args ),
	} ),
	{ virtual: true }
);

const mockLoadSdkV6 = jest.fn();
jest.mock( '../sdkLoader', () => ( {
	loadSdkV6: ( ...args ) => mockLoadSdkV6( ...args ),
} ) );
const mockCheckEligibility = jest.fn();
const mockCheckSubscriptionEligibility = jest.fn();
jest.mock( '../eligibility', () => ( {
	checkEligibility: ( ...args ) => mockCheckEligibility( ...args ),
	checkSubscriptionEligibility: ( ...args ) =>
		mockCheckSubscriptionEligibility( ...args ),
} ) );
jest.mock( '../utils/errorHandler', () => ( { setErrorLabels: jest.fn() } ) );
jest.mock( '../blocks/V6ExpressComponent', () => ( {
	V6ExpressComponent: () => null,
} ) );
jest.mock( '../blocks/V6WalletComponent', () => ( {
	V6WalletComponent: () => null,
} ) );
jest.mock( '../blocks/V6ContinuationComponent', () => ( {
	V6ContinuationComponent: () => null,
} ) );
jest.mock( '../blocks/V6CardFieldsComponent', () => ( {
	V6CardFieldsComponent: () => null,
} ) );
jest.mock( '../blocks/V6EditorPreview', () => ( {
	V6EditorPreview: () => null,
} ) );
jest.mock( '../blocks/V6SavedPayPalToken', () => ( {
	V6SavedPayPalToken: () => null,
} ) );
jest.mock( '../wallets/applePay', () => ( {
	isDeviceEligible: jest.fn( () => true ),
} ) );
jest.mock( '../messages/renderer', () => ( {
	initMessages: jest.fn( () => Promise.resolve() ),
	updateMessagesAmount: jest.fn(),
} ) );
jest.mock( '../messages/cartTotalWatcher', () => ( {
	watchBlockCartTotal: jest.fn(),
} ) );

/**
 * The wc_ppcp_sdk_v6 config shape checkout-block.js reads for a normal
 * (non-continuation) checkout, with both wallets enabled and styled so the
 * express registration loop reaches every funding source.
 */
const baseConfig = ( overrides = {} ) => ( {
	id: 'ppcp-gateway',
	page_context: 'checkout',
	buttons_enabled: true,
	supported_features: [ 'products', 'subscriptions' ],
	pay_later_button: { checkout: true },
	venmo_button: { checkout: true },
	google_pay: {
		enabled: true,
		styles: { checkout: {} },
		supported_features: [ 'products' ],
	},
	apple_pay: {
		enabled: true,
		styles: { checkout: {} },
		supported_features: [ 'products' ],
	},
	...overrides,
} );

/**
 * Sets the wcSettings global the module reads at import time, then imports it
 * fresh so its module-scope registration runs against this test's config.
 *
 * @param {Object} config - The 'ppcp-sdk-v6' payment method data.
 */
function loadCheckoutBlock( config ) {
	window.wc = {
		wcSettings: {
			getSetting: ( key ) =>
				key === 'paymentMethodData' ? { 'ppcp-sdk-v6': config } : undefined,
		},
		blocksCheckout: {
			registerCheckoutFilters: ( ...args ) =>
				mockRegisterCheckoutFilters( ...args ),
		},
	};
	jest.isolateModules( () => {
		require( '../checkout-block.js' );
	} );
}

/**
 * The registerExpressPaymentMethod call for one registered name.
 *
 * @param {string} name - The registration name to find.
 * @return {Object} The args object passed to registerExpressPaymentMethod.
 */
function expressCallFor( name ) {
	const call = mockRegisterExpressPaymentMethod.mock.calls.find(
		( [ args ] ) => args.name === name
	);
	return call[ 0 ];
}

/**
 * The registerPaymentMethod calls for one registered name.
 *
 * @param {string} name - The registration name to find.
 * @return {Object[]} The args objects passed to registerPaymentMethod.
 */
function regularCallsFor( name ) {
	return mockRegisterPaymentMethod.mock.calls
		.filter( ( [ args ] ) => args.name === name )
		.map( ( [ args ] ) => args );
}

/**
 * The single registerPaymentMethod call for one registered name.
 *
 * @param {string} name - The registration name to find.
 * @return {Object|undefined} The args object passed to registerPaymentMethod,
 *                            or undefined when no such call was made.
 */
function regularCallFor( name ) {
	return regularCallsFor( name )[ 0 ];
}

/**
 * The checkout filters object registered for one gateway id.
 *
 * @param {string} gatewayId - The gateway id passed to registerCheckoutFilters.
 * @return {Object|undefined} The filters object, or undefined when no such
 *                             call was made.
 */
function checkoutFiltersFor( gatewayId ) {
	const call = mockRegisterCheckoutFilters.mock.calls.find(
		( [ id ] ) => id === gatewayId
	);
	return call ? call[ 1 ] : undefined;
}

beforeEach( () => {
	jest.clearAllMocks();
} );

afterEach( () => {
	delete window.wc;
	delete window.wp;
} );

describe( 'checkout-block', () => {
	describe( 'express method registration', () => {
		test.each( [
			[ 'ppcp-gateway-paypal', [ 'products', 'subscriptions' ] ],
			[ 'ppcp-gateway-venmo', [ 'products', 'subscriptions' ] ],
			[ 'ppcp-gateway-paylater', [ 'products', 'subscriptions' ] ],
			[ 'ppcp-googlepay', [ 'products' ] ],
			[ 'ppcp-applepay', [ 'products' ] ],
		] )(
			'%s declares ppcp_continuation alongside its own supported features',
			( name, ownFeatures ) => {
				loadCheckoutBlock( baseConfig() );

				const { supports } = expressCallFor( name );

				expect( supports.features ).toEqual( [
					...ownFeatures,
					'ppcp_continuation',
				] );
			}
		);

		/**
		 * Regression test: WooCommerce Blocks withdraws any payment method whose
		 * supports.features misses a cart requirement. The plugin's Store API
		 * requirement flips to ['ppcp_continuation'] the moment the buyer
		 * approves in the express sheet, i.e. mid-flow for the very method that
		 * is submitting the checkout. Without the feature here that method is
		 * withdrawn along with the rest, activePaymentMethod clears, and the
		 * checkout POST goes out with no payment_method.
		 */
		test( 'ppcp_continuation is present even when the gateway declares no supported_features of its own', () => {
			loadCheckoutBlock( baseConfig( { supported_features: undefined } ) );

			const { supports } = expressCallFor( 'ppcp-gateway-paypal' );

			expect( supports.features ).toEqual( [
				'products',
				'ppcp_continuation',
			] );
		} );

		test( 'a wallet with no supported_features of its own still gets ppcp_continuation', () => {
			loadCheckoutBlock(
				baseConfig( {
					google_pay: {
						enabled: true,
						styles: { checkout: {} },
						supported_features: undefined,
					},
				} )
			);

			const { supports } = expressCallFor( 'ppcp-googlepay' );

			expect( supports.features ).toEqual( [
				'products',
				'ppcp_continuation',
			] );
		} );

		test.each( [
			[ 'the flag for the page context is false', { checkout: false } ],
			[ 'only another context has the flag', { cart: true } ],
			[ 'venmo_button is missing', undefined ],
		] )(
			'does not register the Venmo express method when %s',
			( label, venmoButton ) => {
				loadCheckoutBlock(
					baseConfig( { venmo_button: venmoButton } )
				);

				const names = mockRegisterExpressPaymentMethod.mock.calls.map(
					( [ args ] ) => args.name
				);
				expect( names ).not.toContain( 'ppcp-gateway-venmo' );
				expect( names ).toContain( 'ppcp-gateway-paypal' );
			}
		);

		test( 'ppcp-gateway-paypal processes through the gateway id the server supplied', () => {
			loadCheckoutBlock( baseConfig( { id: 'ppcp-gateway-custom' } ) );

			expect( expressCallFor( 'ppcp-gateway-paypal' ).gatewayId ).toBe(
				'ppcp-gateway-custom'
			);
		} );
	} );

	describe( 'when buttons_enabled is false', () => {
		const registeredExpressNames = () =>
			mockRegisterExpressPaymentMethod.mock.calls.map(
				( [ args ] ) => args.name
			);

		test( 'still registers the wallet express methods and the regular ppcp-gateway method', () => {
			loadCheckoutBlock(
				baseConfig( {
					buttons_enabled: false,
					place_order_enabled: true,
				} )
			);

			expect( registeredExpressNames().sort() ).toEqual( [
				'ppcp-applepay',
				'ppcp-googlepay',
			] );
			expect( regularCallFor( 'ppcp-gateway' ) ).toBeDefined();
		} );
	} );

	describe( 'canMakePayment on a subscription cart (cart_needs_vaulting)', () => {
		const eligibleForEveryMethod = {
			paypal: true,
			venmo: true,
			paylater: true,
			googlepay: true,
			applepay: true,
		};

		beforeEach( () => {
			mockLoadSdkV6.mockResolvedValue( {} );
			mockCheckEligibility.mockResolvedValue( eligibleForEveryMethod );
		} );

		test( 'a cart that became $0 after page load is a free trial even though the server said it was not', async () => {
			loadCheckoutBlock(
				baseConfig( {
					cart_needs_vaulting: true,
					is_free_trial_cart: false,
				} )
			);
			const cartTotals = { total_price: '0', currency_minor_unit: 2 };

			const results = await Promise.all(
				[
					'ppcp-gateway-paypal',
					'ppcp-gateway-venmo',
					'ppcp-gateway-paylater',
					'ppcp-googlepay',
					'ppcp-applepay',
				].map( ( name ) =>
					expressCallFor( name ).canMakePayment( { cartTotals } )
				)
			);

			expect( results ).toEqual( [ true, false, false, false, false ] );
		} );

		test( 'a cart that rose above $0 after page load is not a free trial even though the server said it was', async () => {
			loadCheckoutBlock(
				baseConfig( {
					cart_needs_vaulting: true,
					is_free_trial_cart: true,
				} )
			);
			const cartTotals = {
				total_price: '4900',
				currency_minor_unit: 2,
			};

			const results = await Promise.all(
				[
					'ppcp-gateway-paypal',
					'ppcp-gateway-venmo',
					'ppcp-gateway-paylater',
					'ppcp-googlepay',
					'ppcp-applepay',
				].map( ( name ) =>
					expressCallFor( name ).canMakePayment( { cartTotals } )
				)
			);

			expect( results ).toEqual( [ true, true, true, true, true ] );
		} );

		test( 'a non-subscription cart at $0 is unaffected: eligibility alone decides', async () => {
			loadCheckoutBlock(
				baseConfig( {
					cart_needs_vaulting: false,
					is_free_trial_cart: false,
				} )
			);
			const cartTotals = { total_price: '0', currency_minor_unit: 2 };

			const results = await Promise.all(
				[
					'ppcp-gateway-paypal',
					'ppcp-gateway-venmo',
					'ppcp-gateway-paylater',
					'ppcp-googlepay',
					'ppcp-applepay',
				].map( ( name ) =>
					expressCallFor( name ).canMakePayment( { cartTotals } )
				)
			);

			expect( results ).toEqual( [ true, true, true, true, true ] );
		} );
	} );

	describe( 'canMakePayment on a native PayPal Subscription page', () => {
		const NAMES = [
			'ppcp-gateway-paypal',
			'ppcp-gateway-venmo',
			'ppcp-gateway-paylater',
			'ppcp-googlepay',
			'ppcp-applepay',
		];
		const nativeConfig = ( nativeSubscription, overrides = {} ) =>
			baseConfig( { native_subscription: nativeSubscription, ...overrides } );
		const canMake = ( name, cartTotals ) =>
			expressCallFor( name ).canMakePayment( { cartTotals } );

		beforeEach( () => {
			mockLoadSdkV6.mockResolvedValue( {} );
			mockCheckEligibility.mockResolvedValue( {
				paypal: true,
				venmo: true,
				paylater: true,
				googlepay: true,
				applepay: true,
			} );
			mockCheckSubscriptionEligibility.mockResolvedValue( true );
		} );

		test( 'offers PayPal alone when the subscription button may render and the buyer is eligible', async () => {
			loadCheckoutBlock( nativeConfig( { checkout: true } ) );

			const results = await Promise.all( NAMES.map( ( n ) => canMake( n ) ) );

			expect( results ).toEqual( [ true, false, false, false, false ] );
		} );

		test( 'offers nothing when the subscription button may not render', async () => {
			loadCheckoutBlock( nativeConfig( { checkout: false } ) );

			const results = await Promise.all( NAMES.map( ( n ) => canMake( n ) ) );

			expect( results ).toEqual( [ false, false, false, false, false ] );
			expect( mockCheckSubscriptionEligibility ).not.toHaveBeenCalled();
		} );

		test( 'denies PayPal when the buyer is not eligible for a subscription', async () => {
			mockCheckSubscriptionEligibility.mockResolvedValue( false );
			loadCheckoutBlock( nativeConfig( { checkout: true } ) );

			await expect( canMake( 'ppcp-gateway-paypal' ) ).resolves.toBe( false );
		} );

		test( 'decides before the free trial: a $0 native cart still follows the subscription rules', async () => {
			loadCheckoutBlock(
				nativeConfig(
					{ checkout: true },
					{ cart_needs_vaulting: true, amount: '0.00' }
				)
			);
			const cartTotals = { total_price: '0', currency_minor_unit: 2 };

			await expect(
				canMake( 'ppcp-gateway-paypal', cartTotals )
			).resolves.toBe( true );
			expect( mockCheckSubscriptionEligibility ).toHaveBeenCalled();
		} );

		test( 'does not run the amount-based eligibility check', async () => {
			loadCheckoutBlock( nativeConfig( { checkout: true } ) );

			await canMake( 'ppcp-gateway-paypal' );

			expect( mockCheckEligibility ).not.toHaveBeenCalled();
		} );

		test( 'a page context outside the map keeps the ordinary eligibility rules', async () => {
			loadCheckoutBlock( nativeConfig( { cart: true } ) );

			const results = await Promise.all( NAMES.map( ( n ) => canMake( n ) ) );

			expect( results ).toEqual( [ true, true, true, true, true ] );
			expect( mockCheckSubscriptionEligibility ).not.toHaveBeenCalled();
		} );

		test( 'asks the subscription eligibility once per page', async () => {
			loadCheckoutBlock( nativeConfig( { checkout: true } ) );

			await canMake( 'ppcp-gateway-paypal' );
			await canMake( 'ppcp-gateway-paypal' );

			expect( mockCheckSubscriptionEligibility ).toHaveBeenCalledTimes( 1 );
		} );

		test( 'a failed eligibility check resolves false and is retried on the next update', async () => {
			mockCheckSubscriptionEligibility
				.mockRejectedValueOnce( new Error( 'sdk failed' ) )
				.mockResolvedValue( true );
			loadCheckoutBlock( nativeConfig( { checkout: true } ) );

			await expect( canMake( 'ppcp-gateway-paypal' ) ).resolves.toBe( false );
			await expect( canMake( 'ppcp-gateway-paypal' ) ).resolves.toBe( true );
		} );
	} );

	describe( 'regular ppcp-gateway registration', () => {
		describe( 'when the place-order row is enabled', () => {
			test( 'registers ppcp-gateway as a regular payment method even with no vault component', () => {
				loadCheckoutBlock(
					baseConfig( {
						place_order_enabled: true,
					} )
				);

				expect( regularCallFor( 'ppcp-gateway' ) ).toBeDefined();
			} );

			test( 'does not show saved cards when the buyer has no saved PayPal method', () => {
				loadCheckoutBlock(
					baseConfig( {
						place_order_enabled: true,
					} )
				);

				expect(
					regularCallFor( 'ppcp-gateway' ).supports.showSavedCards
				).toBe( false );
			} );

			test.each( [
				{
					name: 'a subscription cart is allowed even at a $0 live total',
					hasSubscriptions: true,
					totalPrice: '0',
					expected: true,
				},
				{
					name: 'a non-subscription cart at a $0 live total is not allowed',
					hasSubscriptions: false,
					totalPrice: '0',
					expected: false,
				},
				{
					name: 'a non-subscription cart with a positive live total is allowed',
					hasSubscriptions: false,
					totalPrice: '4900',
					expected: true,
				},
				{
					name: 'a free-trial subscription cart at a $0 live total is allowed: the gateway completes it via a server-side vault-approval redirect',
					hasSubscriptions: true,
					totalPrice: '0',
					cartNeedsVaulting: true,
					expected: true,
				},
			] )(
				'$name',
				( {
					hasSubscriptions,
					totalPrice,
					cartNeedsVaulting,
					expected,
				} ) => {
					loadCheckoutBlock(
						baseConfig( {
							place_order_enabled: true,
							has_subscriptions: hasSubscriptions,
							cart_needs_vaulting: cartNeedsVaulting,
							amount: '10.00',
						} )
					);

					const { canMakePayment } = regularCallFor(
						'ppcp-gateway'
					);

					expect(
						canMakePayment( {
							cartTotals: {
								total_price: totalPrice,
								currency_minor_unit: 2,
							},
						} )
					).toBe( expected );
				}
			);
		} );

		describe( 'when only the saved-PayPal row is eligible', () => {
			const savedMethods = { wc_token_id: '42' };

			test( 'registers ppcp-gateway with the V6 saved-token component, no placeOrderButtonLabel, and unconditional canMakePayment', () => {
				loadCheckoutBlock(
					baseConfig( { saved_payment_methods: savedMethods } )
				);

				const call = regularCallFor( 'ppcp-gateway' );

				expect( call.supports.showSavedCards ).toBe( true );
				// By name: each isolated load gets its own copy of the mocked module.
				expect( call.savedTokenComponent.type.name ).toBe(
					'V6SavedPayPalToken'
				);
				expect( call.savedTokenComponent.props.config ).toEqual(
					expect.objectContaining( {
						saved_payment_methods: savedMethods,
					} )
				);
				expect( call ).not.toHaveProperty( 'placeOrderButtonLabel' );
				expect(
					call.canMakePayment( {
						cartTotals: {
							total_price: '0',
							currency_minor_unit: 2,
						},
					} )
				).toBe( true );
			} );

			test( 'also gives the place-order row a saved-token component and shows saved cards when both apply', () => {
				loadCheckoutBlock(
					baseConfig( {
						place_order_enabled: true,
						saved_payment_methods: savedMethods,
					} )
				);

				const call = regularCallFor( 'ppcp-gateway' );

				expect( call.supports.showSavedCards ).toBe( true );
				expect( call.savedTokenComponent.type.name ).toBe(
					'V6SavedPayPalToken'
				);
			} );

			test( 'ignores the legacy vault_component flag', () => {
				loadCheckoutBlock(
					baseConfig( { vault_component: { is_eligible: true } } )
				);

				expect( regularCallFor( 'ppcp-gateway' ) ).toBeUndefined();
			} );
		} );

		test( 'registers the regular row under the gateway id the server supplied, not the literal ppcp-gateway', () => {
			loadCheckoutBlock(
				baseConfig( {
					id: 'ppcp-gateway-custom',
					place_order_enabled: true,
				} )
			);

			expect( regularCallFor( 'ppcp-gateway' ) ).toBeUndefined();
			expect( regularCallFor( 'ppcp-gateway-custom' ) ).toBeDefined();
		} );

		test( 'does not register ppcp-gateway when neither the place-order row nor vault eligibility apply', () => {
			loadCheckoutBlock( baseConfig() );

			expect( regularCallFor( 'ppcp-gateway' ) ).toBeUndefined();
		} );

		test( 'continuation mode registers ppcp-gateway once, keeping the continuation shape', () => {
			loadCheckoutBlock(
				baseConfig( {
					continuation: { funding_source: 'paypal' },
					place_order_enabled: true,
					saved_payment_methods: { wc_token_id: '42' },
				} )
			);

			const calls = regularCallsFor( 'ppcp-gateway' );

			expect( calls ).toHaveLength( 1 );
			expect( calls[ 0 ].supports.features ).toContain(
				'ppcp_continuation'
			);
		} );
	} );

	/**
	 * The place order button is WooCommerce's, so nothing here renames it. An
	 * override only arrives when a merchant filters one in, and then it has to
	 * reach both the registration property and the Checkout Actions filter.
	 */
	describe( 'place order button label', () => {
		/**
		 * The filters registered for one namespace.
		 *
		 * @param {string} namespace - The registerCheckoutFilters namespace.
		 * @return {Object|undefined} The filters object, or undefined when none registered.
		 */
		const filtersFor = ( namespace ) =>
			mockRegisterCheckoutFilters.mock.calls.find(
				( [ ns ] ) => ns === namespace
			)?.[ 1 ];

		test( 'leaves the label alone when no override is filtered in', () => {
			loadCheckoutBlock(
				baseConfig( { place_order_enabled: true } )
			);

			expect( regularCallFor( 'ppcp-gateway' ) ).not.toHaveProperty(
				'placeOrderButtonLabel'
			);
			expect( filtersFor( 'ppcp-gateway' ) ).toBeUndefined();
		} );

		test( 'applies a filtered override to both the registration and the checkout filter', () => {
			loadCheckoutBlock(
				baseConfig( {
					place_order_enabled: true,
					placeOrderButtonLabel: 'Complete order',
				} )
			);

			expect(
				regularCallFor( 'ppcp-gateway' ).placeOrderButtonLabel
			).toBe( 'Complete order' );

			const payment = { getActivePaymentMethod: () => 'ppcp-gateway' };
			window.wp = { data: { select: () => payment } };

			expect(
				filtersFor( 'ppcp-gateway' ).placeOrderButtonLabel(
					'Place order'
				)
			).toBe( 'Complete order' );

			delete window.wp;
		} );

		test( 'leaves the label alone in continuation mode', () => {
			loadCheckoutBlock(
				baseConfig( {
					continuation: { funding_source: 'venmo' },
					place_order_enabled: true,
					placeOrderButtonLabel: 'Complete order',
				} )
			);

			expect( regularCallFor( 'ppcp-gateway' ) ).not.toHaveProperty(
				'placeOrderButtonLabel'
			);
			expect( filtersFor( 'ppcp-gateway' ) ).toBeUndefined();
		} );
	} );

	describe( 'BCDC registration', () => {
		const cardButtonConfig = ( overrides = {} ) => ( {
			block_method: true,
			payment_method: 'ppcp-card-button-gateway',
			title: 'Debit & Credit Cards',
			supported_features: [ 'products' ],
			...overrides,
		} );

		test( 'registers BCDC as a regular method, not an express one, when card_button.block_method is true', () => {
			loadCheckoutBlock(
				baseConfig( { card_button: cardButtonConfig() } )
			);

			expect(
				regularCallFor( 'ppcp-card-button-gateway' )
			).toBeDefined();
			expect( mockRegisterExpressPaymentMethod ).not.toHaveBeenCalledWith(
				expect.objectContaining( { name: 'ppcp-card-button-gateway' } )
			);
		} );

		test( 'does not register BCDC when card_button.block_method is false', () => {
			loadCheckoutBlock(
				baseConfig( {
					card_button: cardButtonConfig( { block_method: false } ),
				} )
			);

			expect(
				regularCallFor( 'ppcp-card-button-gateway' )
			).toBeUndefined();
		} );

		test( 'does not register BCDC in continuation mode', () => {
			loadCheckoutBlock(
				baseConfig( {
					card_button: cardButtonConfig(),
					continuation: { funding_source: 'paypal' },
				} )
			);

			expect(
				regularCallFor( 'ppcp-card-button-gateway' )
			).toBeUndefined();
		} );

		test( 'takes its label and ariaLabel from card_button.title', () => {
			loadCheckoutBlock(
				baseConfig( {
					card_button: cardButtonConfig( {
						title: 'Pay with Card',
					} ),
				} )
			);

			const { ariaLabel } = regularCallFor( 'ppcp-card-button-gateway' );

			expect( ariaLabel ).toBe( 'Pay with Card' );
		} );

		test( 'declares card_button.supported_features with no ppcp_continuation appended', () => {
			loadCheckoutBlock(
				baseConfig( {
					card_button: cardButtonConfig( {
						supported_features: [ 'products', 'refunds' ],
					} ),
				} )
			);

			const { supports } = regularCallFor( 'ppcp-card-button-gateway' );

			expect( supports.features ).toEqual( [ 'products', 'refunds' ] );
		} );

		test( 'falls back to the "products" feature when card_button declares none of its own', () => {
			loadCheckoutBlock(
				baseConfig( {
					card_button: cardButtonConfig( {
						supported_features: undefined,
					} ),
				} )
			);

			const { supports } = regularCallFor( 'ppcp-card-button-gateway' );

			expect( supports.features ).toEqual( [ 'products' ] );
		} );

		test( 'registers with no checkout filter and no placeOrderButtonLabel when no override is filtered in', () => {
			loadCheckoutBlock(
				baseConfig( { card_button: cardButtonConfig() } )
			);

			expect(
				regularCallFor( 'ppcp-card-button-gateway' )
			).not.toHaveProperty( 'placeOrderButtonLabel' );
			expect(
				checkoutFiltersFor( 'ppcp-card-button-gateway' )
			).toBeUndefined();
		} );

		test( 'applies a filtered override to both the registration and the checkout filter for the card gateway id', () => {
			loadCheckoutBlock(
				baseConfig( {
					card_button: cardButtonConfig(),
					placeOrderButtonLabel: 'Proceed to PayPal',
				} )
			);

			expect(
				regularCallFor( 'ppcp-card-button-gateway' )
					.placeOrderButtonLabel
			).toBe( 'Proceed to PayPal' );
			expect(
				checkoutFiltersFor( 'ppcp-card-button-gateway' )
			).toBeDefined();
		} );

		describe( 'the registered placeOrderButtonLabel filter', () => {
			beforeEach( () => {
				loadCheckoutBlock(
					baseConfig( {
						card_button: cardButtonConfig(),
						placeOrderButtonLabel: 'Proceed to PayPal',
					} )
				);
			} );

			test( 'returns the configured label while the card gateway is the active payment method', () => {
				window.wp = {
					data: {
						select: () => ( {
							getActivePaymentMethod: () =>
								'ppcp-card-button-gateway',
						} ),
					},
				};
				const { placeOrderButtonLabel } = checkoutFiltersFor(
					'ppcp-card-button-gateway'
				);

				expect( placeOrderButtonLabel( 'Place order' ) ).toBe(
					'Proceed to PayPal'
				);
			} );

			test( 'returns the passed-in default label while a different method is active', () => {
				window.wp = {
					data: {
						select: () => ( {
							getActivePaymentMethod: () => 'ppcp-gateway',
						} ),
					},
				};
				const { placeOrderButtonLabel } = checkoutFiltersFor(
					'ppcp-card-button-gateway'
				);

				expect( placeOrderButtonLabel( 'Place order' ) ).toBe(
					'Place order'
				);
			} );
		} );
	} );

	describe( 'PayPal express canMakePayment()', () => {
		const cartTotals = { total_price: '0', currency_minor_unit: 2 };

		test( 'resolves to true on a free-trial cart without checking eligibility', async () => {
			loadCheckoutBlock(
				baseConfig( {
					is_free_trial_cart: true,
					cart_needs_vaulting: true,
				} )
			);

			const { canMakePayment } = expressCallFor( 'ppcp-gateway-paypal' );

			await expect( canMakePayment( { cartTotals } ) ).resolves.toBe(
				true
			);
			expect( mockLoadSdkV6 ).not.toHaveBeenCalled();
			expect( mockCheckEligibility ).not.toHaveBeenCalled();
		} );

		test.each( [
			{
				name: 'resolves to false for a guest on the block cart with a free-trial cart',
				pageContext: 'cart-block',
				user: { is_logged: false },
				expected: false,
			},
			{
				name: 'resolves to true for a logged-in user on the block cart with a free-trial cart',
				pageContext: 'cart-block',
				user: { is_logged: true },
				expected: true,
			},
			{
				name: 'resolves to true for a guest on the block checkout with a free-trial cart',
				pageContext: 'checkout-block',
				user: { is_logged: false },
				expected: true,
			},
		] )( '$name', async ( { pageContext, user, expected } ) => {
			loadCheckoutBlock(
				baseConfig( {
					page_context: pageContext,
					user,
					cart_needs_vaulting: true,
				} )
			);

			const { canMakePayment } = expressCallFor( 'ppcp-gateway-paypal' );

			await expect( canMakePayment( { cartTotals } ) ).resolves.toBe(
				expected
			);
		} );

		test.each( [
			[ { paypal: true }, true ],
			[ { paypal: false }, false ],
		] )(
			'on a non-free-trial cart, eligibility %s resolves to %s',
			async ( eligibility, expected ) => {
				mockLoadSdkV6.mockResolvedValue( {} );
				mockCheckEligibility.mockResolvedValue( eligibility );
				loadCheckoutBlock( baseConfig() );

				const { canMakePayment } = expressCallFor(
					'ppcp-gateway-paypal'
				);

				await expect(
					canMakePayment( { cartTotals } )
				).resolves.toBe( expected );
				expect( mockCheckEligibility ).toHaveBeenCalled();
			}
		);

		test( 'checks eligibility without a countryCode so PayPal geolocates the buyer', async () => {
			mockLoadSdkV6.mockResolvedValue( {} );
			mockCheckEligibility.mockResolvedValue( { paypal: true } );
			loadCheckoutBlock( baseConfig( { buyer_country: 'DE' } ) );

			const { canMakePayment } = expressCallFor( 'ppcp-gateway-paypal' );
			await canMakePayment( { cartTotals } );

			expect( mockCheckEligibility ).toHaveBeenCalled();
			expect( mockCheckEligibility.mock.calls[ 0 ][ 1 ] ).not.toHaveProperty(
				'countryCode'
			);
		} );
	} );
} );
