const mockPostJson = jest.fn();
jest.mock( '../utils/api', () => ( {
	postJson: ( ...args ) => mockPostJson( ...args ),
} ) );

const mockLoadScript = jest.fn();
jest.mock( '../utils/scriptLoaders', () => ( {
	loadScript: ( ...args ) => mockLoadScript( ...args ),
} ) );

jest.mock( '../sdkLoader', () => ( {
	clientMetadataId: () => 'METADATA-ID',
} ) );

const mockRefreshStart = jest.fn();
jest.mock( '../tokenRefresh', () => ( {
	TokenRefreshHandler: jest.fn().mockImplementation( () => ( {
		start: ( ...args ) => mockRefreshStart( ...args ),
	} ) ),
} ) );

import { loadSavedPaymentMethodsInstance } from './vaultInstance';

const tokenEndpoint = { endpoint: '/vault-token', nonce: 'n-vt' };

const baseConfig = ( overrides = {} ) => ( {
	sdk_url: 'https://sdk.example/v6/core',
	locale: '',
	bn_code: 'BN_CODE',
	saved_payment_methods: { ajax: { client_token: tokenEndpoint } },
	...overrides,
} );

let sdkInstance;

beforeEach( () => {
	jest.clearAllMocks();
	delete window.__ppcpV6SavedPaymentMethodsInstance;
	sdkInstance = { createPayPalEditSavedPaymentSession: jest.fn() };
	window.paypal = {
		createInstance: jest.fn().mockResolvedValue( sdkInstance ),
	};
	mockLoadScript.mockResolvedValue();
	mockPostJson.mockResolvedValue( { client_token: 'VAULT-TOKEN' } );
} );

afterEach( () => {
	delete window.paypal;
	delete window.__ppcpV6SavedPaymentMethodsInstance;
} );

describe( 'loadSavedPaymentMethodsInstance', () => {
	test( 'creates the instance from the vault-scoped token for the saved-payment-methods component', async () => {
		const config = baseConfig();

		const result = await loadSavedPaymentMethodsInstance( config );

		expect( result ).toBe( sdkInstance );
		expect( mockPostJson ).toHaveBeenCalledWith( tokenEndpoint );
		expect( mockLoadScript ).toHaveBeenCalledWith( config.sdk_url );
		expect( window.paypal.createInstance ).toHaveBeenCalledWith( {
			clientToken: 'VAULT-TOKEN',
			components: [ 'paypal-saved-payment-methods' ],
			pageType: 'checkout',
			clientMetadataId: 'METADATA-ID',
			partnerAttributionId: 'BN_CODE',
		} );
	} );

	test( 'passes a configured locale through to the SDK', async () => {
		await loadSavedPaymentMethodsInstance(
			baseConfig( { locale: 'en_US' } )
		);

		expect( window.paypal.createInstance ).toHaveBeenCalledWith(
			expect.objectContaining( { locale: 'en_US' } )
		);
	} );

	test( 'omits partnerAttributionId when the config has no bn_code', async () => {
		await loadSavedPaymentMethodsInstance(
			baseConfig( { bn_code: undefined } )
		);

		expect(
			window.paypal.createInstance.mock.calls[ 0 ][ 0 ]
		).not.toHaveProperty( 'partnerAttributionId' );
	} );

	test( 'starts a token refresh that fetches from the same vault token endpoint', async () => {
		const tokenData = { client_token: 'VAULT-TOKEN', refresh_in: 240 };
		mockPostJson.mockResolvedValue( tokenData );

		await loadSavedPaymentMethodsInstance( baseConfig() );

		expect( mockRefreshStart ).toHaveBeenCalledTimes( 1 );
		const [ instance, fetchTokenData, initial ] =
			mockRefreshStart.mock.calls[ 0 ];
		expect( instance ).toBe( sdkInstance );
		expect( initial ).toBe( tokenData );

		mockPostJson.mockClear();
		await fetchTokenData();
		expect( mockPostJson ).toHaveBeenCalledWith( tokenEndpoint );
	} );

	describe( 'memoization', () => {
		test( 'concurrent and later callers share one instance and one token fetch', async () => {
			const config = baseConfig();

			const [ first, second ] = await Promise.all( [
				loadSavedPaymentMethodsInstance( config ),
				loadSavedPaymentMethodsInstance( config ),
			] );
			const third = await loadSavedPaymentMethodsInstance( config );

			expect( first ).toBe( second );
			expect( third ).toBe( first );
			expect( mockPostJson ).toHaveBeenCalledTimes( 1 );
			expect( window.paypal.createInstance ).toHaveBeenCalledTimes( 1 );
		} );

		test( 'a failed attempt is forgotten so the next call tries again', async () => {
			mockPostJson.mockRejectedValueOnce( new Error( 'token down' ) );

			await expect(
				loadSavedPaymentMethodsInstance( baseConfig() )
			).rejects.toThrow( 'token down' );
			expect(
				window.__ppcpV6SavedPaymentMethodsInstance
			).toBeUndefined();

			await expect(
				loadSavedPaymentMethodsInstance( baseConfig() )
			).resolves.toBe( sdkInstance );
		} );
	} );

	test( 'rejects when the SDK global is missing after the script loaded', async () => {
		delete window.paypal;

		await expect(
			loadSavedPaymentMethodsInstance( baseConfig() )
		).rejects.toThrow( 'PayPal SDK v6 global not found' );
		expect( mockRefreshStart ).not.toHaveBeenCalled();
	} );
} );
