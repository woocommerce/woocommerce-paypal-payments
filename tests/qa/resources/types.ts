export type ShopConfig = {
	enableWpDebugging?: boolean; // Is WP Debugging plugin activated
	enableSubscriptionsPlugin?: boolean; // Is WC Subscriptions plugin activated
	enableClassicPages?: boolean; // Are classic cart and checkout pages set in WC > Settings > Advanced
	settings?: WooCommerce.Settings; // WooCommerce settings by tabs (general, advanced, etc.)
	taxes?: {
		options: WooCommerce.Settings; // Tax settings in WC > Settings > General tab
		rates: WooCommerce.CreateTax[]; // Tax rates to be active in WC > Settings > Taxes > Tax rates tab
	};
	customer?: WooCommerce.CreateCustomer; // Registered customer to be created
	products?: WooCommerce.CreateProduct[]; // Products to be created if not existing
	isPayNowEnabled?: boolean; // Is Pay Now Experience option enabled in PCP Settings > Payment Methods
};

export type PayPalAccount = {
	email: string;
	password: string;
};

// WooCommerce product with PCP test-only options
export type ShopProduct = WooCommerce.CreateProduct & {
	variationToSelect?: Record< string, string >; // Attribute name => option to select on the product page
};

export type ShopOrder = WooCommerce.ShopOrder & {
	title?: string;
	payment?: Pcp.Payment;
	merchant?: Pcp.Merchant;
	products?: ShopProduct[];
	isPayNowEnabled?: boolean; // Is Pay Now Experience option enabled in PCP Settings > Payment Methods
	isCheckoutFormEmpty?: boolean; // Pay with an express button before filling the checkout form (guest only)
	isVaultTokenChecked?: boolean; // Vaulting guest tests: ask PayPal API that no vault token was created
	knownBug?: string; // Bug that fails this row: shown as an annotation, the result stays real
	testParameters?: XrayParameters; // Iteration of a parameterized Xray test
};

// Dataset values of one Xray iteration, keyed by dataset column name, in column order
export type XrayParameters = Record< string, string >;

// Where the buyer starts the payment: a page, and on block checkout the express button or the gateway list.
// Classic checkout has no express section: its PayPal button belongs to the PayPal gateway.
export type PaymentLocation =
	| 'product'
	| 'cart'
	| 'miniCart'
	| 'classicCart'
	| 'checkoutExpress'
	| 'checkoutGateway'
	| 'classicCheckoutGateway';

export type ShopRefund = ShopOrder & {
	isApiOrder?: boolean;
	refundPercentage?: number; // how much of order price to refund 0.01...100.00%
	refundOrderStatus?: WooCommerce.OrderStatus; // WooCommerce refunded order status
	refundPaymentStatus?: PayPal.PaymentStatus; // Payment status obtained from PayPal Payment
};

export namespace PayPal {
	export type PaymentStatus = 'REFUNDED' | 'PARTIALLY_REFUNDED' | string; // TODO: complete the type

	export type OrderStatus = 'COMPLETED' | 'PENDING_APPROVAL' | string; // TODO: complete the type
}

export namespace Pcp {
	export type Merchant = {
		email: string;
		client_id: string;
		client_secret: string;
		account_id: string;
	};

	export type GatewayId =
		| 'ppcp-gateway'
		| 'pay-later'
		| 'venmo'
		| 'ppcp-applepay'
		| 'ppcp-card-button-gateway'
		| 'ppcp-credit-card-gateway'
		| 'ppcp-axo-gateway'
		| 'ppcp-bancontact'
		| 'ppcp-blik'
		| 'ppcp-eps'
		| 'ppcp-googlepay'
		| 'ppcp-ideal'
		| 'ppcp-multibanco'
		| 'ppcp-mybank'
		| 'ppcp-oxxo-gateway'
		| 'ppcp-p24'
		| 'ppcp-pay-upon-invoice-gateway'
		| 'ppcp-trustly';

	export type GatewayShortcut = string;

	export type GatewayOptions = {
		fastlaneCardholderName?: boolean;
		fastlaneDisplayWatermark?: boolean;
		paypalShowLogo?: boolean;
		threeDSecure?:
			| 'no-3d-secure'
			| 'only-required-3d-secure'
			| 'always-3d-secure';
		puiBrandName?: string;
		puiCustomerServiceInstructions?: string;
		puiLogoUrl?: string;
		showCardLogos?: boolean;
	};

	export type Gateway = WooCommerce.PaymentGateway &
		GatewayOptions & {
			id?: GatewayId;
			shortcut?: GatewayShortcut; // data-funding-source - an attribute of  payment method container on frontend pages
			country?: string;
			currency?: string;
			minAmount?: string;
			maxAmount?: string;
			titleInWcSettings?: string; // gateway title on WooCommerce > Settings > Payments tab
			titleInPcpSettings?: string; // gateway title in PCP Settings > Payment Methods
			titleInModal?: string; // title shown in the PCP Settings > Payment Methods modal
			titleInOrder?: string; // payment method title on the WooCommerce order, when it differs from titleInModal
			hasSettingsButton?: boolean; // gateway has Settings icon on PCP Settings > Payment Methods tab
			dependsOn?: GatewayShortcut; // gateway can be enabled if leading gateway is enabled on PCP Settings > Payment Methods tab
		};

	export type Payment = {
		gateway: Gateway;
		payPalAccount?: PayPalAccount;
		fastlaneFlow?: 'gary' | 'ryan'; // gary = new user, ryan = user with stored data
		fastlaneOtp?: string;
		card?: WooCommerce.CreditCard;
		isVaulted?: boolean;
		birthDate?: string;
		phone?: string;
		useNotVaultedAccount?: PayPalAccount;
		isAuthorized?: boolean;
		saveToAccount?: boolean;
		isFreeTrialSubscription?: boolean; // cart total is 0 (free trial or 100% coupon) - PayPal renders the saved-token radio instead of the vault component, see FreeTrialSubscriptionHelper::is_free_trial_cart()
		isPayPalSubscription?: boolean; // native PayPal Subscription (subscriptions_api mode, "Save PayPal and Venmo" off) rather than a vaulted WC Subscriptions renewal - see SdkV6Manager::is_native_paypal_subscription_page()
	};

	export namespace Api {
		export type PaymentMethods = GatewayOptions & {
			[ key in GatewayId ]?: WooCommerce.PaymentGateway;
		};

		export type OnboardingOptions = {
			useSandbox?: boolean; // See advanced options > Enable Sandbox Mode
			areOptionalPaymentMethodsEnabled?: boolean; // Choose checkout options
			completed?: boolean;
			gatewaysRefreshed?: boolean;
			gatewaysSynced?: boolean;
			isCasualSeller?: boolean; // Set up store type: Business = false, Personal = true
			products?: ( 'physical' | 'virtual' | 'subscriptions' )[]; // Select product types
		};

		export type Settings = {
			authorizeOnly?: boolean;
			brandName?: string;
			buttonLanguage?:
				| 'en_EN'
				| 'de_DE'
				| 'es_ES'
				| 'it_IT'
				| ( string & {} );
			captureVirtualOrders?: boolean;
			disabledCards?: (
				| 'mastercard'
				| 'visa'
				| 'amex'
				| 'jcb'
				| 'diners-club'
			)[];
			enableLogging?: boolean;
			enablePayNow?: boolean;
			invoicePrefix?: string;
			landingPage?: string;
			saveCardDetails?: boolean;
			savePaypalAndVenmo?: boolean;
			softDescriptor?: string;
			subtotalAdjustment?: string;
		};

		export namespace Styling {
			// Top-level styling keys (camelCase) — addresses each location's config
			export type LocationPageKey =
				| 'cart'
				| 'classicCheckout'
				| 'expressCheckout'
				| 'miniCart'
				| 'product';

			// Value echoed in the `location` field of a styling block (snake_case)
			export type LocationPageSlug =
				| 'cart'
				| 'classic_checkout'
				| 'express_checkout'
				| 'mini_cart'
				| 'product';

			// API value of Admin.Styling.ButtonLayout
			export type ButtonLayout = 'vertical' | 'horizontal';

			// API value of Admin.Styling.ButtonShape
			export type ButtonShape = 'rect' | 'pill';

			// API value of Admin.Styling.ButtonLabel
			// 'paypal' = PayPal, 'checkout' = Checkout, 'buynow' = PayPal Buy Now, 'pay' = Pay with PayPal
			export type ButtonLabel = 'paypal' | 'checkout' | 'buynow' | 'pay';

			// API value of Admin.Styling.ButtonColor
			export type ButtonColor =
				| 'gold'
				| 'blue'
				| 'silver'
				| 'black'
				| 'white';

			// Per-location styling block (mirrors Admin.Styling.Config)
			export type LocationPageConfig = {
				enabled?: boolean;
				methods?: GatewayId[]; // Button gateways: PayPal, Pay Later, Venmo, Google Pay, Apple Pay
				label?: ButtonLabel;
				shape?: ButtonShape;
				color?: ButtonColor;
				location?: LocationPageSlug;
				layout?: ButtonLayout;
				tagline?: boolean;
			};

			export type Settings = Partial <
				Record < LocationPageKey, LocationPageConfig >
			>;
		}
	}

	export namespace Admin {
		export namespace Onboarding {
			export type StepTitle =
				| 'PayPal Payments'
				| 'Set up store type'
				| 'Select product types'
				| 'Choose checkout options'
				| 'Connect your PayPal account';

			export type AdvancedOptions = {
				enableSandboxMode: boolean;
				enableManualConnection: boolean;
				merchant: Pcp.Merchant;
			};

			export type ProductTypes = {
				enableVirtual: boolean;
				enablePhysicalGoods: boolean;
			};

			export type CheckoutOptions = {
				enableOptionalPaymentMethods: boolean;
			};
		}

		export namespace PaymentMethods {
			export type ThreeDSecure =
				| 'No 3D Secure'
				| 'Only when required'
				| 'Always require 3D Secure';
		}

		export type Settings = {
			invoicePrefix: string;
			// TODO: add other settings
		};

		export namespace Styling {
			export type LocationPage =
				| 'Cart'
				| 'Classic Checkout'
				| 'Express Checkout'
				| 'Mini Cart'
				| 'Product Page';

			export type PaymentMethods =
				| 'PayPal'
				| 'Venmo'
				| 'Pay Later'
				| 'Google Pay'
				| 'Apple Pay';

			export type ButtonLayout = 'Vertical' | 'Horizontal';

			export type ButtonShape = 'Rectangle' | 'Pill';

			export type ButtonLabel =
				| 'PayPal'
				| 'Checkout'
				| 'PayPal Buy Now'
				| 'Pay with PayPal';

			export type ButtonColor =
				| 'Gold (recommended)'
				| 'Gold (Recommended)'
				| 'Blue'
				| 'Silver'
				| 'Black'
				| 'White';

			export type LocationPageConfig = {
				location?: LocationPage;
				enablePaymentMethodsInLocation?: boolean;
				paymentMethods?: PaymentMethods;
				buttonLayout?: ButtonLayout;
				enableTagline?: boolean;
				buttonShape?: ButtonShape;
				buttonLabel?: ButtonLabel;
				buttonColor?: ButtonColor;
			};
		}

		export namespace Plm {
			export type Location =
				| 'Product page'
				| 'Cart'
				| 'Checkout'
				| 'Home'
				| 'Shop'
				| 'WooCommerce Block';

			export type LogoType =
				| 'Full logo'
				| 'Monogram'
				| 'Inline'
				| 'Message only';

			export type TextColor =
				| 'Black / Blue logo'
				| 'White / White logo'
				| 'Monochrome'
				| 'Black / Gray logo';

			export type LogoPosition = 'Left' | 'Right' | 'Top';

			export type TextSize = 'Small' | 'Medium' | 'Large';

			export type BannerColor =
				| 'Blue'
				| 'Black'
				| 'White'
				| 'White (no border)';

			export type BannerSize = '20 x 1' | '8 x 1';

			export type PreviewLayout = 'Text' | 'Desktop' | 'Mobile';

			// Checkout locations - pages where checkout can be done with paypal (Products, Carts, Checkouts)
			export type CheckoutLocation = {
				enabled?: boolean;
				logoType?: LogoType;
				logoPosition?: LogoPosition;
				textColor?: TextColor;
				textSize?: TextSize;
			};

			// Banner locations - pages where only banner is displayed (Home, Shop)
			export type BannerLocation = {
				enabled?: boolean;
				bannerColor?: BannerColor;
				bannerSize?: BannerSize;
			};

			export type Config = {
				enabledDarkMode?: boolean;
				product?: CheckoutLocation;
				cart?: CheckoutLocation;
				checkout?: CheckoutLocation;
				home?: BannerLocation;
				shop?: BannerLocation;
				enabledWooCommerceBlock?: boolean; // TODO: check for deprecation
			};
		}

		export type Config = {
			merchant?: Merchant;
			paymentMethods?: Gateway[];
			settings?: Settings;
			styling?: Styling.LocationPageConfig;
			payLaterMessaging?: Plm.Config;
		};
	}
}

export type PayPalPaymentDetails = {
	transactionId?: string;
	currency?: string;
	amount?: string;
	grossAmount?: string;
	payPalFee?: string;
	netAmount?: string;
};
