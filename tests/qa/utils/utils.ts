/**
 * External dependencies
 */
import {
	WooCommerceApi,
	RequestUtils,
	Plugins,
	WooCommerceUtils,
	restLogin,
	WpCli,
} from '@inpsyde/playwright-utils/build';
/**
 * Internal dependencies
 */
import {
	PayForOrder,
	Checkout,
	ClassicCheckout,
	OrderReceived,
	CustomerPaymentMethods,
} from './frontend';
import {
	subscriptionsPlugin,
	pcpPlugin,
	orders,
	Pcp,
	ShopConfig,
	ShopOrder,
	ShopProduct,
} from '../resources';
import { getCustomerStorageStateName } from './helpers/';
import urls from './urls';

export class Utils {
	requestUtils: RequestUtils;
	wooCommerceApi: WooCommerceApi;
	visitorWooCommerceApi: WooCommerceApi;
	wooCommerceUtils: WooCommerceUtils;
	plugins: Plugins;
	payForOrder: PayForOrder;
	checkout: Checkout;
	classicCheckout: ClassicCheckout;
	orderReceived: OrderReceived;
	customerPaymentMethods: CustomerPaymentMethods;
	cli: WpCli;

	constructor( {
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
	} ) {
		this.requestUtils = requestUtils;
		this.wooCommerceApi = wooCommerceApi;
		this.visitorWooCommerceApi = visitorWooCommerceApi;
		this.wooCommerceUtils = wooCommerceUtils;
		this.plugins = plugins;
		this.payForOrder = payForOrder;
		this.checkout = checkout;
		this.classicCheckout = classicCheckout;
		this.orderReceived = orderReceived;
		this.customerPaymentMethods = customerPaymentMethods;
		this.cli = cli;
	}

	/**
	 * Deletes the customers with the given emails, e.g. a guest from the last run.
	 * Skips empty emails (ACDC has no PayPal account): the REST API rejects them.
	 *
	 * @param emails
	 */
	deleteCustomers = async ( emails: ( string | undefined )[] ) => {
		for ( const email of emails.filter( Boolean ) ) {
			await this.wooCommerceUtils.deleteCustomer( { email } );
		}
	};

	/**
	 * (Re)creates registered customer and refreshes his storage state.
	 * May be required for testing subscriptions/vaulting.
	 *
	 * @param customer
	 */
	restoreCustomer = async ( customer: WooCommerce.CreateCustomer ) => {
		await this.wooCommerceUtils.deleteCustomer( customer );
		await this.wooCommerceUtils.createCustomer( customer );
		const storageStateName = getCustomerStorageStateName( customer );
		const storageStatePath = `${ process.env.STORAGE_STATE_PATH }/${ storageStateName }.json`;
		await restLogin( {
			baseURL: process.env.WP_BASE_URL,
			httpCredentials: {
				username: process.env.WP_BASIC_AUTH_USER,
				password: process.env.WP_BASIC_AUTH_PASS,
			},
			storageStatePath,
			user: {
				username: customer.username,
				password: customer.password,
			},
		} );
	};

	/**
	 * Fills cart with array of products.
	 *
	 * - Creates WooCommerce.CartProduct from WooCommerce.CreateProduct (or gets CartProduct from process.env).
	 * - Clears cart.
	 * - Adds provided products.
	 *
	 * Variable products are added as the variation from `variationToSelect`.
	 *
	 * @param products
	 */
	fillVisitorsCart = async ( products: ShopProduct[] ) => {
		const cartProducts = [];
		// One by one: createCartProducts() does not keep the input order
		for ( const product of products ) {
			const [ cartProduct ] =
				await this.wooCommerceUtils.createCartProducts( [ product ] );
			cartProducts.push( {
				...cartProduct,
				variation: Object.entries( product.variationToSelect ?? {} ).map(
					( [ attribute, value ] ) => ( { attribute, value } )
				),
			} );
		}
		await this.visitorWooCommerceApi.clearCart();
		await this.visitorWooCommerceApi.addProductsToCart( cartProducts );
	};

	/**
	 * Saves a card by paying for a default order with "Save to account" checked.
	 * Precondition for tests that need a saved card, so they don't depend on
	 * My Account "Add payment method", which has its own tests (PCP-4500, PCP-5381).
	 *
	 * @param customer          The logged-in visitor.
	 * @param payment           ACDC payment with the card to save.
	 * @param isClassicCheckout Pay on the classic checkout: use it when the spec activates classic pages.
	 */
	saveCardViaCheckout = async (
		customer: WooCommerce.CreateCustomer,
		payment: Pcp.Payment,
		isClassicCheckout = false
	) => {
		const order: ShopOrder = {
			...orders.default,
			customer,
			payment: { ...payment, isVaulted: false, saveToAccount: true },
		};

		await this.fillVisitorsCart( order.products );
		if ( isClassicCheckout ) {
			await this.classicCheckout.visit();
			await this.classicCheckout.completeCheckoutDetails( order );
			await this.classicCheckout.payPalUi.makePayment( {
				merchant: order.merchant,
				payment: order.payment,
			} );
		} else {
			await this.checkout.visit();
			await this.checkout.completeCheckoutDetails( order );
			await this.checkout.payPalUi.makePayment( {
				merchant: order.merchant,
				payment: order.payment,
			} );
		}
		await this.orderReceived.assertOrderDetails( order );

		await this.customerPaymentMethods.visit();
		await this.customerPaymentMethods.assertIsSavedPaymentMethod( payment );
	};

	/**
	 * Checks if the product type is "subscription", connected to PayPal
	 *
	 * @param product
	 */
	isPayPalSubscriptionProduct = (
		product: WooCommerce.CreateProduct
	): boolean => {
		if ( product.type !== 'subscription' ) {
			return false;
		}

		const payPalMeta = product.meta_data.find(
			( meta ) => meta.key === '_ppcp_enable_subscription_product'
		);

		if ( ! payPalMeta ) {
			return false;
		}

		return payPalMeta.value === 'yes';
	};

	/**
	 * Connects existing Subscription product to PayPal plan
	 *
	 * @param subscriptionId
	 */
	connectPayPalSubscriptionProduct = async ( subscriptionId: number ) => {
		const url = urls.admin.post.edit + subscriptionId;
		const wpnonce = await this.requestUtils.getPageNonce( url );
		const wcsnonce = await this.requestUtils.getRegexMatchValueOnPage(
			url,
			/<input[^>]*id="_wcsnonce"[^>]*value="([^"]*)"/
		);
		const formData = {
			_wpnonce: wpnonce,
			_wcsnonce: wcsnonce,
			_ppcp_enable_subscription_product: 'yes',
			_ppcp_subscription_plan_name: 'test',
			post_ID: subscriptionId,
			action: 'editpost',
		};
		const response = await this.requestUtils.submitPageForm(
			url,
			formData
		);
		return response.ok();
	};

	/**
	 * Configures store according to the data provided:
	 *
	 * wpDebugging: Is WP Debugging plugin activated
	 * subscription: Is WC Subscriptions plugin activated
	 * classicPages: Are classic cart and checkout pages set in WC > Settings > Advanced
	 * settings: WooCommerce settings by tabs (general, advanced, etc.)
	 * taxes: Tax settings in WC > Settings > General tab and Taxes > Tax rates tab
	 * customer: Registered customer to be created
	 *
	 * @param { ShopConfig } data see also /resources/woocommerce-config.ts
	 */
	configureStore = async ( data: ShopConfig ) => {
		const {
			enableWpDebugging,
			enableSubscriptionsPlugin,
			enableClassicPages,
			settings,
			taxes,
			customer,
			products,
		}: ShopConfig = data;

		if ( enableSubscriptionsPlugin === true ) {
			await this.requestUtils.activatePlugin( subscriptionsPlugin.slug );
			
			await this.wooCommerceApi.updateSubscriptionsSettings( {
				woocommerce_subscriptions_enable_simple_subscription: 'yes',
				woocommerce_subscriptions_enable_variable_subscription: 'yes',
			} );
		}

		if ( enableSubscriptionsPlugin === false ) {
			await this.requestUtils.deactivatePlugin(
				subscriptionsPlugin.slug
			);
		}

		if ( enableWpDebugging === true ) {
			await this.cli.setWpConst( { WP_DEBUG: true, SCRIPT_DEBUG: true } );
		}

		if ( enableWpDebugging === false ) {
			await this.cli.setWpConst( {
				WP_DEBUG: false,
				SCRIPT_DEBUG: false,
			} );
		}

		if ( enableClassicPages === true ) {
			await this.wooCommerceUtils.activateClassicCartPage();
			await this.wooCommerceUtils.activateClassicCheckoutPage();
		}

		if ( enableClassicPages === false ) {
			await this.wooCommerceUtils.activateBlockCartPage();
			await this.wooCommerceUtils.activateBlockCheckoutPage();
		}

		if ( settings?.general ) {
			await this.wooCommerceApi.updateGeneralSettings( settings.general );
		}

		if ( taxes ) {
			await this.wooCommerceUtils.setTaxes( taxes );
		}

		if ( customer ) {
			await this.restoreCustomer( customer );
		}

		if ( products ) {
			// create test products
			const cartItems = {};
			await Promise.all(
				products.map( async ( product ) => {
					const createdProduct =
						await this.wooCommerceUtils.createProduct( product );
					if ( this.isPayPalSubscriptionProduct( product ) ) {
						await this.connectPayPalSubscriptionProduct(
							createdProduct.id
						);
					}
					// Create cart items { id: 123 }
					cartItems[ product.slug ] = { id: createdProduct.id };
				} )
			);

			// Parse existing PRODUCTS, if any
			const existingProducts = process.env.PRODUCTS
				? JSON.parse( process.env.PRODUCTS )
				: {};

			// Merge created products with existing and store back as JSON string
			process.env.PRODUCTS = JSON.stringify( {
				...existingProducts,
				...cartItems,
			} );
		}
	};

	/**
	 * Installs and activates PCP plugin
	 */
	installAndActivatePcp = async () => {
		if (
			! ( await this.requestUtils.isPluginInstalled( pcpPlugin.slug ) )
		) {
			await this.plugins.installPluginFromFile( pcpPlugin.zipFilePath );
		}
		await this.requestUtils.activatePlugin( pcpPlugin.slug );
	};
}
