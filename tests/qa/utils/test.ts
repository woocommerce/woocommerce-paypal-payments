/**
 * External dependencies
 */
import fs from 'fs';
import { APIRequestContext, Page } from '@playwright/test';
import {
	test as base,
	expect,
	WooCommerceApi,
	BaseExtend as BaseExtendBase,
	shouldRecordScreencast,
	startPageScreencast,
	stopPageScreencast,
} from '@inpsyde/playwright-utils/build';
/**
 * Internal dependencies
 */
import { PayPalApi, PcpApi, Utils } from '.';
import { logPayLaterEligibility } from './helpers/pay-later-eligibility.helper';
import { WpEnvTestsCli } from './wp-env-tests-cli';

// PCP tabs
import {
	PcpOnboarding,
	PcpOverview,
	PcpPaymentMethods,
	PcpSettings,
	PcpStyling,
	PcpPayLaterMessaging,
	WooCommerceOrderEdit,
	WooCommerceSubscriptionEdit,
} from './admin';

// WooCommerce front end
import {
	PayPalUi,
	PayPalUiClassic,
	Shop,
	Product,
	Cart,
	Checkout,
	ClassicCart,
	ClassicCheckout,
	PayForOrder,
	OrderReceived,
	CustomerAccount,
	CustomerPaymentMethods,
	CustomerSubscriptions,
	ClassicPayForOrder,
	ApmHostedCheckout,
} from './frontend';

export type BaseExtend = BaseExtendBase & {
	payPalApi: PayPalApi;
	pcpApi: PcpApi;
	visitorPage: Page;
	visitorRequest: APIRequestContext;
	visitorWooCommerceApi: WooCommerceApi;
	payPalUi: PayPalUi;
	payPalUiClassic: PayPalUiClassic;

	// PCP tabs
	pcpOnboarding: PcpOnboarding;
	pcpOverview: PcpOverview;
	pcpPaymentMethods: PcpPaymentMethods;
	pcpSettings: PcpSettings;
	pcpStyling: PcpStyling;
	pcpPayLaterMessaging: PcpPayLaterMessaging;

	// WooCommerce dashboard
	wooCommerceOrderEdit: WooCommerceOrderEdit;
	wooCommerceSubscriptionEdit: WooCommerceSubscriptionEdit;

	// WooCommerce Guest front end
	shop: Shop;
	product: Product;
	cart: Cart;
	checkout: Checkout;
	classicCart: ClassicCart;
	classicCheckout: ClassicCheckout;
	classicPayForOrder: ClassicPayForOrder;
	payForOrder: PayForOrder;
	orderReceived: OrderReceived;
	customerAccount: CustomerAccount;
	customerPaymentMethods: CustomerPaymentMethods;
	customerSubscriptions: CustomerSubscriptions;
	apmHostedCheckout: ApmHostedCheckout;

	// Utils & preconditions
	utils: Utils;
};

const test = base.extend< BaseExtend >( {
	// [Temporary] Until pw-utils 6.3.0: then set cliConfig.wpEnvContainer instead
	cli: async ( { cli, cliConfig }, use ) => {
		if ( cliConfig?.envType === 'wpenv' ) {
			await use( new WpEnvTestsCli( cliConfig.path ) );
			return;
		}
		await use( cli );
	},
	payPalApi: async ( { request }, use ) => {
		await use( new PayPalApi( { request } ) );
	},
	pcpApi: async ( { request, requestUtils }, use ) => {
		await use( new PcpApi( { request, requestUtils } ) );
	},
	visitorPage: async (
		{ browser, screencastOptions, httpCredentials },
		use,
		testInfo
	) => {
		// check if visitor is specified in test otherwise use guest
		const storageStateName =
			testInfo.annotations?.find( ( el ) => el.type === 'visitor' )
				?.description || 'guest';
		const storageStatePath = `${ process.env.STORAGE_STATE_PATH }/${ storageStateName }.json`;
		// apply current visitor's storage state to the context
		const context = await browser.newContext( {
			...testInfo.project.use, // Spread project's use config
			// Allow per-test overrides (e.g. `test.use({ httpCredentials: undefined })`)
			httpCredentials,
			storageState: fs.existsSync( storageStatePath )
				? storageStatePath
				: undefined
		} );

		const page = await context.newPage();

		// [Temporary] PCP-7300: remove together with the helper
		const reportNoEligibilityCall = testInfo.title.includes( 'Pay Later' )
			? logPayLaterEligibility( context, testInfo )
			: undefined;

		const record = shouldRecordScreencast( screencastOptions, testInfo );

		if ( record ) {
			await startPageScreencast(
				page,
				screencastOptions,
				testInfo,
				'visitorPage'
			);
		}

		await use( page );

		if ( record ) {
			await stopPageScreencast(
				page,
				screencastOptions,
				testInfo,
				'visitorPage'
			);
		}

		reportNoEligibilityCall?.();
		await page.close();
		await context.close();
	},
	visitorRequest: async ( { visitorPage }, use ) => {
		const request = visitorPage.request;
		await use( request );
	},
	visitorWooCommerceApi: async ( { visitorRequest }, use ) => {
		await use( new WooCommerceApi( { request: visitorRequest } ) );
	},
	payPalUi: async ( { visitorPage, payPalApi }, use ) => {
		await use( new PayPalUi( { page: visitorPage, payPalApi } ) );
	},
	payPalUiClassic: async ( { visitorPage, payPalApi }, use ) => {
		await use( new PayPalUiClassic( { page: visitorPage, payPalApi } ) );
	},

	// PCP settings
	pcpOnboarding: async ( { page }, use ) => {
		await use( new PcpOnboarding( { page } ) );
	},
	pcpOverview: async ( { page }, use ) => {
		await use( new PcpOverview( { page } ) );
	},
	pcpPaymentMethods: async ( { page }, use ) => {
		await use( new PcpPaymentMethods( { page } ) );
	},
	pcpSettings: async ( { page }, use ) => {
		await use( new PcpSettings( { page } ) );
	},
	pcpStyling: async ( { page }, use ) => {
		const pcpStyling = new PcpStyling( { page } );
		await use( pcpStyling );
	},
	pcpPayLaterMessaging: async ( { page }, use ) => {
		const pcpPayLaterMessaging = new PcpPayLaterMessaging( { page } );
		await use( pcpPayLaterMessaging );
	},

	// WooCommerce dashboard
	wooCommerceOrderEdit: async ( { page }, use ) => {
		await use( new WooCommerceOrderEdit( { page } ) );
	},
	wooCommerceSubscriptionEdit: async ( { page, requestUtils }, use ) => {
		await use( new WooCommerceSubscriptionEdit( { page, requestUtils } ) );
	},

	// WooCommerce front end
	shop: async ( { visitorPage, payPalUiClassic }, use ) => {
		await use(
			new Shop( { page: visitorPage, payPalUi: payPalUiClassic } )
		);
	},
	product: async ( { visitorPage, payPalUiClassic }, use ) => {
		await use(
			new Product( { page: visitorPage, payPalUi: payPalUiClassic } )
		);
	},
	cart: async ( { visitorPage, payPalUi }, use ) => {
		await use( new Cart( { page: visitorPage, payPalUi } ) );
	},
	checkout: async ( { visitorPage, payPalUi }, use ) => {
		await use( new Checkout( { page: visitorPage, payPalUi } ) );
	},
	classicCart: async ( { visitorPage, payPalUiClassic }, use ) => {
		await use(
			new ClassicCart( { page: visitorPage, payPalUi: payPalUiClassic } )
		);
	},
	classicCheckout: async ( { visitorPage, payPalUiClassic }, use ) => {
		await use(
			new ClassicCheckout( {
				page: visitorPage,
				payPalUi: payPalUiClassic,
			} )
		);
	},
	classicPayForOrder: async ( { visitorPage, payPalUiClassic }, use ) => {
		await use(
			new ClassicPayForOrder( {
				page: visitorPage,
				payPalUi: payPalUiClassic,
			} )
		);
	},
	payForOrder: async ( { visitorPage, payPalUiClassic }, use ) => {
		await use(
			new PayForOrder( { page: visitorPage, payPalUi: payPalUiClassic } )
		);
	},
	orderReceived: async ( { visitorPage }, use ) => {
		await use( new OrderReceived( { page: visitorPage } ) );
	},
	customerAccount: async ( { visitorPage }, use ) => {
		await use( new CustomerAccount( { page: visitorPage } ) );
	},
	customerPaymentMethods: async ( { visitorPage, payPalUiClassic }, use ) => {
		await use(
			new CustomerPaymentMethods( {
				page: visitorPage,
				payPalUi: payPalUiClassic,
			} )
		);
	},
	customerSubscriptions: async ( { visitorPage }, use ) => {
		await use( new CustomerSubscriptions( { page: visitorPage } ) );
	},
	apmHostedCheckout: async ( { visitorPage }, use ) => {
		await use( new ApmHostedCheckout( visitorPage ) );
	},

	// Utils & preconditions
	utils: async (
		{
			requestUtils,
			wooCommerceApi,
			visitorWooCommerceApi,
			wooCommerceUtils,
			plugins,
			payForOrder,
			checkout,
			classicCheckout,
			orderReceived,
			customerPaymentMethods,
			cli,
		},
		use
	) => {
		await use(
			new Utils( {
				requestUtils,
				wooCommerceApi,
				visitorWooCommerceApi,
				wooCommerceUtils,
				plugins,
				payForOrder,
				checkout,
				classicCheckout,
				orderReceived,
				customerPaymentMethods,
				cli,
			} )
		);
	},
} );

export { test, expect };
