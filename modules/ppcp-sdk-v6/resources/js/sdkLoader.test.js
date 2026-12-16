const mockPostJson = jest.fn();
jest.mock( './utils/api', () => ( {
	postJson: ( ...args ) => mockPostJson( ...args ),
} ) );

const mockLoadScript = jest.fn();
jest.mock( './utils/scriptLoaders', () => ( {
	loadScript: ( ...args ) => mockLoadScript( ...args ),
} ) );

const mockLogEvent = jest.fn();
jest.mock( './utils/diagnostics', () => ( {
	logEvent: ( ...args ) => mockLogEvent( ...args ),
} ) );

// loadSdkV6() memoizes on window-level state (shared across webpack bundles),
// which survives jest.resetModules(), so each test also needs its own window keys.
let loadSdkV6;
let isSdkLoadAbandoned;
let pageListeners;

const PAGE_EVENTS = [ 'visibilitychange', 'online', 'pageshow' ];

function baseConfig( overrides = {} ) {
	return {
		sdk_url: 'https://example.test/sdk.js',
		ajax: { client_token: { endpoint: '/token' } },
		locale: 'en_US',
		bn_code: 'Woo_PPCP',
		...overrides,
	};
}

beforeEach( () => {
	jest.resetModules();
	mockPostJson.mockReset();
	mockLoadScript.mockReset();
	mockLogEvent.mockReset();
	mockLoadScript.mockResolvedValue( undefined );
	mockPostJson.mockResolvedValue( { client_token: 'TOKEN' } );
	Object.keys( window )
		.filter( ( key ) => key.startsWith( '__ppcpV6' ) )
		.forEach( ( key ) => delete window[ key ] );

	// The loader and the token refresh never remove their page listeners, so
	// listeners of earlier tests would act in later ones.
	pageListeners = [];
	for ( const target of [ document, window ] ) {
		const original = target.addEventListener.bind( target );
		jest.spyOn( target, 'addEventListener' ).mockImplementation(
			( type, listener, ...rest ) => {
				if ( PAGE_EVENTS.includes( type ) ) {
					pageListeners.push( [ target, type, listener ] );
				}
				original( type, listener, ...rest );
			}
		);
	}

	( { loadSdkV6, isSdkLoadAbandoned } = require( './sdkLoader' ) );
	window.paypal = { createInstance: jest.fn().mockResolvedValue( {} ) };
} );

afterEach( () => {
	pageListeners.forEach( ( [ target, type, listener ] ) =>
		target.removeEventListener( type, listener )
	);
	jest.restoreAllMocks();
	delete window.paypal;
} );

describe( 'loadSdkV6', () => {
	test.each( [
		[
			'no optional components enabled',
			{},
			[ 'paypal-payments' ],
		],
		[
			'card fields enabled',
			{ card_fields: { enabled: true } },
			[ 'paypal-payments', 'card-fields' ],
		],
		[
			'google pay enabled',
			{ google_pay: { enabled: true } },
			[ 'paypal-payments', 'googlepay-payments' ],
		],
		[
			'apple pay enabled',
			{ apple_pay: { enabled: true } },
			[ 'paypal-payments', 'applepay-payments' ],
		],
		[
			'card fields and google pay both enabled',
			{ card_fields: { enabled: true }, google_pay: { enabled: true } },
			[
				'paypal-payments',
				'card-fields',
				'googlepay-payments',
			],
		],
		[
			'the card button rendering its classic row',
			{ card_button: { row: true } },
			[ 'paypal-payments', 'paypal-guest-payments' ],
		],
		[
			'fastlane enabled',
			{ fastlane: { enabled: true } },
			[ 'paypal-payments', 'fastlane' ],
		],
		[
			'a native subscription context that allows the button',
			{ native_subscription: { checkout: true } },
			[ 'paypal-payments', 'paypal-subscriptions' ],
		],
		[
			'one allowed native subscription context among blocked ones',
			{ native_subscription: { checkout: false, 'mini-cart': true } },
			[ 'paypal-payments', 'paypal-subscriptions' ],
		],
		[
			'native subscription contexts that all block the button',
			{ native_subscription: { checkout: false, cart: false } },
			[ 'paypal-payments' ],
		],
		[
			'an empty native subscription map',
			{ native_subscription: {} },
			[ 'paypal-payments' ],
		],
	] )( 'requests %s', async ( label, overrides, expectedComponents ) => {
		await loadSdkV6( baseConfig( overrides ), 'checkout' );

		expect( window.paypal.createInstance ).toHaveBeenCalledWith(
			expect.objectContaining( { components: expectedComponents } )
		);
	} );

	test.each( [
		[ 'venmo is on for one context only', { checkout: true, cart: false }, true ],
		[ 'venmo is on for every context', { product: true, cart: true }, true ],
		[ 'venmo is off for every context', { checkout: false, cart: false }, false ],
		[ 'venmo_button is an empty map', {}, false ],
		[ 'venmo_button is missing', undefined, false ],
	] )(
		'requests venmo-payments only when at least one context enables it: %s',
		async ( label, venmoButton, expected ) => {
			await loadSdkV6(
				baseConfig( { venmo_button: venmoButton } ),
				'checkout'
			);

			const { components } =
				window.paypal.createInstance.mock.calls[ 0 ][ 0 ];
			expect( components.includes( 'venmo-payments' ) ).toBe( expected );
		}
	);

	test( 'requests fastlane, card fields and apple pay all enabled', async () => {
		await loadSdkV6(
			baseConfig( {
				fastlane: { enabled: true },
				card_fields: { enabled: true },
				apple_pay: { enabled: true },
			} ),
			'checkout'
		);

		// components is a set of names passed to createInstance; push order in
		// the source carries no meaning, so compare contents, not order.
		const { components } =
			window.paypal.createInstance.mock.calls[ 0 ][ 0 ];
		expect( [ ...components ].sort() ).toEqual(
			[
				'paypal-payments',
				'card-fields',
				'applepay-payments',
				'fastlane',
			].sort()
		);
	} );

	test( 'does not request card-fields, googlepay-payments or fastlane when all are explicitly disabled', async () => {
		await loadSdkV6(
			baseConfig( {
				card_fields: { enabled: false },
				google_pay: { enabled: false },
				fastlane: { enabled: false },
			} ),
			'checkout'
		);

		expect( window.paypal.createInstance ).toHaveBeenCalledWith(
			expect.objectContaining( {
				components: [ 'paypal-payments' ],
			} )
		);
	} );

	test( 'does not request paypal-guest-payments when the card button has no classic row', async () => {
		await loadSdkV6(
			baseConfig( { card_button: { row: false } } ),
			'checkout'
		);

		expect( window.paypal.createInstance ).toHaveBeenCalledWith(
			expect.objectContaining( {
				components: [ 'paypal-payments' ],
			} )
		);
	} );

	test( 'requests paypal-messages only when config.messages.enabled is true', async () => {
		await loadSdkV6(
			baseConfig( { messages: { enabled: true } } ),
			'product'
		);

		expect( window.paypal.createInstance ).toHaveBeenCalledWith(
			expect.objectContaining( {
				components: expect.arrayContaining( [ 'paypal-messages' ] ),
			} )
		);
	} );

	test( 'omits paypal-messages when config.messages.enabled is false', async () => {
		await loadSdkV6(
			baseConfig( { messages: { enabled: false } } ),
			'product'
		);

		expect( window.paypal.createInstance ).toHaveBeenCalledWith(
			expect.objectContaining( {
				components: expect.not.arrayContaining( [ 'paypal-messages' ] ),
			} )
		);
	} );

	test( 'requests card-fields regardless of the messages setting', async () => {
		await loadSdkV6(
			baseConfig( {
				card_fields: { enabled: true },
				messages: { enabled: true },
			} ),
			'checkout'
		);

		expect( window.paypal.createInstance ).toHaveBeenCalledWith(
			expect.objectContaining( {
				components: expect.arrayContaining( [
					'card-fields',
					'paypal-messages',
				] ),
			} )
		);
	} );

	describe( 'testBuyerCountry', () => {
		test( 'passes test_buyer_country to createInstance', async () => {
			await loadSdkV6(
				baseConfig( { test_buyer_country: 'US' } ),
				'checkout'
			);

			expect( window.paypal.createInstance ).toHaveBeenCalledWith(
				expect.objectContaining( { testBuyerCountry: 'US' } )
			);
		} );

		// An undefined testBuyerCountry key would still be sent to the SDK.
		test.each( [
			[ 'an empty string', { test_buyer_country: '' } ],
			[ 'missing', {} ],
		] )(
			'omits the testBuyerCountry key when test_buyer_country is %s',
			async ( _label, overrides ) => {
				await loadSdkV6( baseConfig( overrides ), 'checkout' );

				const options =
					window.paypal.createInstance.mock.calls[ 0 ][ 0 ];
				expect( options ).not.toHaveProperty( 'testBuyerCountry' );
			}
		);
	} );

	test( 'retries without the locale when the SDK rejects it', async () => {
		window.paypal.createInstance
			.mockReset()
			.mockRejectedValueOnce(
				Object.assign( new Error(), {
					code: 'ERR_DEV_UNSUPPORTED_LOCALE',
				} )
			)
			.mockResolvedValueOnce( {} );

		await loadSdkV6( baseConfig( { locale: 'tr_TR' } ), 'checkout' );

		expect(
			window.paypal.createInstance.mock.calls[ 1 ][ 0 ]
		).not.toHaveProperty( 'locale' );
	} );

	test( 'shares one instance across concurrent callers: one createInstance call and one client-token fetch', async () => {
		const config = baseConfig();

		const first = loadSdkV6( config, 'cart' );
		const second = loadSdkV6( config, 'checkout' );

		const [ firstSdk, secondSdk ] = await Promise.all( [ first, second ] );

		expect( firstSdk ).toBe( secondSdk );
		expect( window.paypal.createInstance ).toHaveBeenCalledTimes( 1 );
		expect( mockPostJson ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'uses the page type of the first caller for the shared instance', async () => {
		const config = baseConfig();

		const first = loadSdkV6( config, 'cart' );
		const second = loadSdkV6( config, 'checkout' );
		await Promise.all( [ first, second ] );

		expect( window.paypal.createInstance ).toHaveBeenCalledWith(
			expect.objectContaining( { pageType: 'cart' } )
		);
	} );

	test( 'passes a stable clientMetadataId across two loadSdkV6 calls on the same page', async () => {
		await loadSdkV6( baseConfig(), 'checkout' );
		const firstId =
			window.paypal.createInstance.mock.calls[ 0 ][ 0 ].clientMetadataId;

		// Resetting only the instance cache forces a second createInstance call
		// while leaving the page-level metadata id cache intact.
		delete window.__ppcpV6InstancePromise;
		window.paypal.createInstance.mockClear();

		await loadSdkV6( baseConfig(), 'checkout' );
		const secondId =
			window.paypal.createInstance.mock.calls[ 0 ][ 0 ].clientMetadataId;

		expect( firstId ).toEqual( expect.any( String ) );
		expect( secondId ).toBe( firstId );
	} );

	test( 'passes config.bn_code as partnerAttributionId', async () => {
		await loadSdkV6( baseConfig( { bn_code: 'Woo_PPCP' } ), 'checkout' );

		expect( window.paypal.createInstance ).toHaveBeenCalledWith(
			expect.objectContaining( { partnerAttributionId: 'Woo_PPCP' } )
		);
		expect( mockLogEvent ).not.toHaveBeenCalled();
	} );

	test.each( [
		[ 'bn_code is missing', { bn_code: undefined } ],
		[ 'bn_code is an empty string', { bn_code: '' } ],
	] )(
		'omits partnerAttributionId and logs a missing-bn-code warning when %s',
		async ( label, overrides ) => {
			const config = baseConfig( overrides );

			await loadSdkV6( config, 'checkout' );

			expect(
				window.paypal.createInstance.mock.calls[ 0 ][ 0 ]
			).not.toHaveProperty( 'partnerAttributionId' );
			expect( mockLogEvent ).toHaveBeenCalledWith(
				config,
				'missing-bn-code',
				'',
				'warning'
			);
		}
	);

	describe( 'load timeout', () => {
		const TIMEOUT_MESSAGE = 'PayPal SDK v6 did not load within 15000 ms.';
		const neverSettles = () => new Promise( () => {} );

		let onReady;

		const track = ( promise ) => {
			const state = { settled: false, error: null, value: null };
			promise.then(
				( value ) => {
					state.settled = true;
					state.value = value;
				},
				( error ) => {
					state.settled = true;
					state.error = error;
				}
			);
			return state;
		};

		beforeEach( () => {
			jest.useFakeTimers();
			onReady = jest.fn();
			document.addEventListener( 'ppcp-sdk-v6-ready', onReady );
		} );

		afterEach( () => {
			document.removeEventListener( 'ppcp-sdk-v6-ready', onReady );
			jest.useRealTimers();
		} );

		test( 'stays pending just before the limit and rejects with the timeout error at 15000 ms', async () => {
			window.paypal.createInstance.mockImplementation( neverSettles );

			const state = track( loadSdkV6( baseConfig(), 'checkout' ) );

			await jest.advanceTimersByTimeAsync( 14999 );
			expect( state.settled ).toBe( false );

			await jest.advanceTimersByTimeAsync( 1 );
			expect( state.settled ).toBe( true );
			expect( state.error ).toEqual( new Error( TIMEOUT_MESSAGE ) );
		} );

		test( 'times out when the script never loads', async () => {
			mockLoadScript.mockImplementation( neverSettles );

			const state = track( loadSdkV6( baseConfig(), 'checkout' ) );
			await jest.advanceTimersByTimeAsync( 15000 );

			expect( state.error ).toEqual( new Error( TIMEOUT_MESSAGE ) );
		} );

		test( 'starts a fresh load on the first call after the wait that follows a timeout', async () => {
			window.paypal.createInstance.mockImplementationOnce( neverSettles );
			const freshInstance = { fresh: true };
			window.paypal.createInstance.mockResolvedValueOnce( freshInstance );

			const first = track( loadSdkV6( baseConfig(), 'checkout' ) );
			await jest.advanceTimersByTimeAsync( 15000 );
			expect( first.error ).toBeInstanceOf( Error );

			await jest.advanceTimersByTimeAsync( 5000 );
			const second = await loadSdkV6( baseConfig(), 'checkout' );

			expect( second ).toBe( freshInstance );
			expect( mockLoadScript ).toHaveBeenCalledTimes( 2 );
			expect( mockPostJson ).toHaveBeenCalledTimes( 2 );
			expect( window.paypal.createInstance ).toHaveBeenCalledTimes( 2 );
		} );

		test( 'drops an instance that resolves only after the timeout', async () => {
			let resolveInstance;
			window.paypal.createInstance.mockImplementation(
				() =>
					new Promise( ( resolve ) => {
						resolveInstance = resolve;
					} )
			);

			const state = track( loadSdkV6( baseConfig(), 'checkout' ) );
			await jest.advanceTimersByTimeAsync( 15000 );
			resolveInstance( { late: true } );
			await jest.advanceTimersByTimeAsync( 1000 );

			expect( onReady ).not.toHaveBeenCalled();
			expect( state.error ).toEqual( new Error( TIMEOUT_MESSAGE ) );
			expect( state.value ).toBeNull();
		} );

		test( 'does not start a token refresh for an instance that resolves only after the timeout', async () => {
			mockPostJson.mockResolvedValue( {
				client_token: 'LATE',
				refresh_in: 240,
				retry_in: 15,
			} );
			let resolveInstance;
			window.paypal.createInstance.mockImplementation(
				() =>
					new Promise( ( resolve ) => {
						resolveInstance = resolve;
					} )
			);
			const lateInstance = { late: true, updateClientToken: jest.fn() };

			track( loadSdkV6( baseConfig(), 'checkout' ) );
			await jest.advanceTimersByTimeAsync( 15000 );
			resolveInstance( lateInstance );
			await jest.advanceTimersByTimeAsync( 10 * 240 * 1000 );

			expect( window.paypal.createInstance ).toHaveBeenCalledTimes( 1 );
			expect( lateInstance.updateClientToken ).not.toHaveBeenCalled();
		} );

		test( 'dispatches ppcp-sdk-v6-ready once with the instance and leaves no timer behind when the load succeeds in time', async () => {
			const instance = { ready: true };
			window.paypal.createInstance.mockResolvedValue( instance );

			const result = await loadSdkV6( baseConfig(), 'checkout' );

			expect( result ).toBe( instance );
			expect( onReady ).toHaveBeenCalledTimes( 1 );
			expect( onReady.mock.calls[ 0 ][ 0 ].detail.sdkInstance ).toBe(
				instance
			);
			expect( jest.getTimerCount() ).toBe( 0 );
		} );

		test( 'rejects with the original error, not the timeout one, when the load fails in time', async () => {
			mockPostJson.mockRejectedValue(
				new Error( 'token request failed' )
			);

			await expect(
				loadSdkV6( baseConfig(), 'checkout' )
			).rejects.toThrow( 'token request failed' );
			expect( onReady ).not.toHaveBeenCalled();
			expect( jest.getTimerCount() ).toBe( 0 );
		} );
	} );

	describe( 'after a failed load', () => {
		const ONE_DAY_MS = 24 * 60 * 60 * 1000;

		const failure = ( status, extra = {} ) =>
			Object.assign(
				new Error( 'token request failed' ),
				status ? { status } : {},
				extra
			);

		const failedLoad = () =>
			expect( loadSdkV6( baseConfig(), 'checkout' ) ).rejects.toThrow();

		const attempt = () =>
			loadSdkV6( baseConfig(), 'checkout' ).then(
				() => true,
				() => false
			);

		beforeEach( () => {
			jest.useFakeTimers();
		} );

		afterEach( () => {
			jest.useRealTimers();
		} );

		test( 'answers every caller during the wait with the last error, without a new token request', async () => {
			const error = failure( 500 );
			mockPostJson.mockRejectedValue( error );
			await failedLoad();

			const callers = Array.from( { length: 20 }, () =>
				loadSdkV6( baseConfig(), 'checkout' ).catch( ( e ) => e )
			);

			await expect( Promise.all( callers ) ).resolves.toEqual(
				Array( 20 ).fill( error )
			);
			expect( mockPostJson ).toHaveBeenCalledTimes( 1 );
		} );

		test( 'loads again once the wait has passed, and waits twice as long after the next failure', async () => {
			mockPostJson.mockRejectedValue( failure( 500 ) );
			await failedLoad();

			await jest.advanceTimersByTimeAsync( 4999 );
			await failedLoad();
			expect( mockPostJson ).toHaveBeenCalledTimes( 1 );

			await jest.advanceTimersByTimeAsync( 1 );
			await failedLoad();
			expect( mockPostJson ).toHaveBeenCalledTimes( 2 );

			await jest.advanceTimersByTimeAsync( 9999 );
			await failedLoad();
			expect( mockPostJson ).toHaveBeenCalledTimes( 2 );

			await jest.advanceTimersByTimeAsync( 1 );
			mockPostJson.mockResolvedValueOnce( { client_token: 'TOKEN' } );
			await expect( attempt() ).resolves.toBe( true );
			expect( mockPostJson ).toHaveBeenCalledTimes( 3 );
		} );

		test( 'shares one token request among the callers that arrive when the wait ends', async () => {
			mockPostJson.mockRejectedValueOnce( failure( 500 ) );
			await failedLoad();
			await jest.advanceTimersByTimeAsync( 5000 );

			const callers = Array.from( { length: 20 }, attempt );

			await expect( Promise.all( callers ) ).resolves.toEqual(
				Array( 20 ).fill( true )
			);
			expect( mockPostJson ).toHaveBeenCalledTimes( 2 );
		} );

		test( 'keeps trying while the endpoint fails, at most once a minute, though callers keep asking', async () => {
			const requestedAt = [];
			mockPostJson.mockImplementation( async () => {
				requestedAt.push( Date.now() );
				throw failure( 500 );
			} );

			for ( let seconds = 0; seconds < 600; seconds += 5 ) {
				await attempt();
				await jest.advanceTimersByTimeAsync( 5000 );
			}

			const gaps = requestedAt
				.slice( 1 )
				.map( ( at, i ) => ( at - requestedAt[ i ] ) / 1000 );
			expect( gaps ).toEqual( [
				5, 10, 20, 40, 60, 60, 60, 60, 60, 60, 60, 60,
			] );
		} );

		test( 'loads the SDK once the endpoint recovers from an outage of several minutes', async () => {
			const recoversAt = Date.now() + 5 * 60 * 1000;
			mockPostJson.mockImplementation( async () => {
				if ( Date.now() < recoversAt ) {
					throw failure( 500 );
				}
				return { client_token: 'TOKEN' };
			} );

			let loaded = false;
			for (
				let seconds = 0;
				seconds < 7 * 60 && ! loaded;
				seconds += 5
			) {
				loaded = await attempt();
				await jest.advanceTimersByTimeAsync( 5000 );
			}

			expect( loaded ).toBe( true );
		} );

		test( 'waits as long as the server asks when that is longer than the backoff', async () => {
			mockPostJson.mockRejectedValueOnce(
				failure( 503, { retryIn: 120 } )
			);
			await failedLoad();

			await jest.advanceTimersByTimeAsync( 119999 );
			await failedLoad();
			expect( mockPostJson ).toHaveBeenCalledTimes( 1 );

			await jest.advanceTimersByTimeAsync( 1 );
			await expect( attempt() ).resolves.toBe( true );
		} );

		test.each( [
			[ 'a failure without an answer', undefined ],
			[ 'a request timeout', 408 ],
			[ 'a rate limit', 429 ],
			[ 'a server error', 500 ],
		] )(
			'keeps trying after %s, also when it repeats',
			async ( label, status ) => {
				mockPostJson.mockRejectedValue( failure( status ) );

				for ( const wait of [ 0, 5000, 10000, 20000 ] ) {
					await jest.advanceTimersByTimeAsync( wait );
					await attempt();
				}

				expect( mockPostJson ).toHaveBeenCalledTimes( 4 );
			}
		);

		test( 'counts a load that times out as a failure and waits before the next one', async () => {
			window.paypal.createInstance.mockImplementationOnce(
				() => new Promise( () => {} )
			);
			const first = attempt();
			await jest.advanceTimersByTimeAsync( 15000 );
			await expect( first ).resolves.toBe( false );

			await expect( attempt() ).resolves.toBe( false );
			expect( mockPostJson ).toHaveBeenCalledTimes( 1 );

			await jest.advanceTimersByTimeAsync( 5000 );
			await expect( attempt() ).resolves.toBe( true );
			expect( mockPostJson ).toHaveBeenCalledTimes( 2 );
		} );

		test.each( [
			[ 'a blocked request', 403 ],
			[ 'a missing endpoint', 404 ],
		] )(
			'stops loading for the page view after %s (%d) twice in a row',
			async ( label, status ) => {
				mockPostJson.mockRejectedValue( failure( status ) );
				await failedLoad();
				await jest.advanceTimersByTimeAsync( 5000 );
				await failedLoad();

				await jest.advanceTimersByTimeAsync( ONE_DAY_MS );
				window.dispatchEvent( new Event( 'online' ) );
				await failedLoad();

				expect( mockPostJson ).toHaveBeenCalledTimes( 2 );
			}
		);

		describe( 'isSdkLoadAbandoned()', () => {
			test( 'is false before any load has failed', () => {
				expect( isSdkLoadAbandoned() ).toBe( false );
			} );

			test( 'is false after a successful load', async () => {
				await loadSdkV6( baseConfig(), 'checkout' );

				expect( isSdkLoadAbandoned() ).toBe( false );
			} );

			test( 'is false after a single 4xx failure', async () => {
				mockPostJson.mockRejectedValue( failure( 403 ) );
				await failedLoad();

				expect( isSdkLoadAbandoned() ).toBe( false );
			} );

			test( 'is true after two 4xx failures in a row', async () => {
				mockPostJson.mockRejectedValue( failure( 403 ) );
				await failedLoad();
				await jest.advanceTimersByTimeAsync( 5000 );
				await failedLoad();

				expect( isSdkLoadAbandoned() ).toBe( true );
			} );

			test( 'is false after repeated 500 failures', async () => {
				mockPostJson.mockRejectedValue( failure( 500 ) );
				await failedLoad();
				await jest.advanceTimersByTimeAsync( 5000 );
				await failedLoad();

				expect( isSdkLoadAbandoned() ).toBe( false );
			} );

			test( 'is false when a 4xx failure is followed by a 500', async () => {
				mockPostJson
					.mockRejectedValueOnce( failure( 403 ) )
					.mockRejectedValueOnce( failure( 500 ) );
				await failedLoad();
				await jest.advanceTimersByTimeAsync( 5000 );
				await failedLoad();

				expect( isSdkLoadAbandoned() ).toBe( false );
			} );
		} );

		test( 'keeps trying when a single 4xx answer is followed by a different failure', async () => {
			mockPostJson
				.mockRejectedValueOnce( failure( 403 ) )
				.mockRejectedValueOnce( failure( 500 ) )
				.mockRejectedValueOnce( failure( 403 ) );

			for ( const wait of [ 0, 5000, 10000, 20000 ] ) {
				await jest.advanceTimersByTimeAsync( wait );
				await attempt();
			}

			expect( mockPostJson ).toHaveBeenCalledTimes( 4 );
		} );

		test.each( [
			[ 'the browser is back online', () => new Event( 'online' ) ],
			[
				'the page is restored from the back/forward cache',
				() =>
					Object.assign( new Event( 'pageshow' ), {
						persisted: true,
					} ),
			],
		] )( 'loads at once when %s', async ( label, event ) => {
			mockPostJson.mockRejectedValueOnce( new TypeError( 'offline' ) );
			await failedLoad();

			window.dispatchEvent( event() );

			await expect( attempt() ).resolves.toBe( true );
			expect( mockPostJson ).toHaveBeenCalledTimes( 2 );
		} );

		test( 'keeps the wait on a page show that is not a restore', async () => {
			mockPostJson.mockRejectedValueOnce( failure( 500 ) );
			await failedLoad();

			window.dispatchEvent(
				Object.assign( new Event( 'pageshow' ), { persisted: false } )
			);

			await expect( attempt() ).resolves.toBe( false );
			expect( mockPostJson ).toHaveBeenCalledTimes( 1 );
		} );

		test( 'also waits after the SDK script fails to load', async () => {
			mockLoadScript.mockRejectedValueOnce(
				new Error( 'script blocked' )
			);
			await failedLoad();

			await failedLoad();

			expect( mockLoadScript ).toHaveBeenCalledTimes( 1 );
		} );
	} );
} );

describe( 'client token refresh wiring', () => {
	const REFRESH_IN = 240;
	const REFRESH_MS = REFRESH_IN * 1000;

	const tokenResponse = ( token ) => ( {
		client_token: token,
		refresh_in: REFRESH_IN,
		retry_in: 15,
	} );

	const tick = ( ms ) => jest.advanceTimersByTimeAsync( ms );

	let sdk;

	beforeEach( () => {
		jest.useFakeTimers();
		sdk = { updateClientToken: jest.fn() };
		window.paypal.createInstance.mockReset().mockResolvedValue( sdk );
		mockPostJson
			.mockReset()
			.mockResolvedValueOnce( tokenResponse( 'T1' ) )
			.mockResolvedValueOnce( tokenResponse( 'T2' ) );
	} );

	afterEach( () => {
		jest.useRealTimers();
	} );

	test( 'updates the instance with the new token after refresh_in', async () => {
		await loadSdkV6( baseConfig(), 'checkout' );

		await tick( REFRESH_MS - 1 );
		expect( sdk.updateClientToken ).not.toHaveBeenCalled();

		await tick( 1 );
		expect( sdk.updateClientToken ).toHaveBeenCalledWith( 'T2' );
	} );

	test( 'keeps resolving later loadSdkV6 calls to the same instance after a refresh', async () => {
		await expect( loadSdkV6( baseConfig(), 'checkout' ) ).resolves.toBe(
			sdk
		);

		await tick( REFRESH_MS );

		await expect( loadSdkV6( baseConfig(), 'checkout' ) ).resolves.toBe(
			sdk
		);
		expect( window.paypal.createInstance ).toHaveBeenCalledTimes( 1 );
	} );
} );
