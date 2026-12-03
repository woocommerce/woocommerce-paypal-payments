import UpdateCart from '@ppcp-button/Helper/UpdateCart';
import SingleProductActionHandler from '@ppcp-button/ActionHandler/SingleProductActionHandler';
import { hide, show } from '@ppcp-button/Helper/Hiding';
import BootstrapHelper from '@ppcp-button/Helper/BootstrapHelper';
import { loadPaypalJsScript } from '@ppcp-button/Helper/ScriptLoading';
import { getPlanIdFromVariation } from '@ppcp-button/Helper/Subscriptions';
import SimulateCart from '@ppcp-button/Helper/SimulateCart';
import { strRemoveWord, strAddWord, throttle } from '@ppcp-button/Helper/Utils';
import merge from 'deepmerge';
import ResumeFlowHelper from '@ppcp-button/Helper/ResumeFlowHelper';
import { debounce } from '@ppcp-blocks/Helper/debounce';


class SingleProductBootstrap {
	constructor( gateway, renderer, errorHandler ) {
		this.gateway = gateway;
		this.renderer = renderer;
		this.errorHandler = errorHandler;
		this.mutationObserver = new MutationObserver(
			this.handleChange.bind( this )
		);
		this.formSelector = 'form.cart';

		// Prevent simulate cart being called too many times in a burst.
		this.simulateCartThrottled = throttle(
			this.simulateCart.bind( this ),
			this.gateway.simulate_cart.throttling || 5000
		);
		this.debouncedHandleChange = debounce(
			this.handleChange.bind( this ),
			100
		);

		this.renderer.onButtonsInit(
			this.gateway.button.wrapper,
			() => {
				this.handleChange();
			},
			true
		);

		this.subscriptionButtonsLoaded = false;
		this.subscriptionButtonsPlan = null;
	}

	form() {
		return document.querySelector( this.formSelector );
	}

	handleChange() {
		this.subscriptionButtonsLoaded = false;

		if ( ! this.shouldRender() ) {
			this.renderer.disableSmartButtons( this.gateway.button.wrapper );
			hide( this.gateway.button.wrapper, this.formSelector );
			return;
		}

		// Avoid re-rendering during the resume flow to prevent duplicate onApprove callbacks.
		if ( ! ResumeFlowHelper.isResumeFlow() ) {
			this.render();
		}

		this.renderer.enableSmartButtons( this.gateway.button.wrapper );
		show( this.gateway.button.wrapper );

		this.handleButtonStatus();
	}

	handleButtonStatus( simulateCart = true ) {
		BootstrapHelper.handleButtonStatus( this, {
			formSelector: this.formSelector,
		} );

		if ( simulateCart ) {
			this.simulateCartThrottled();
		}
	}

	init() {
		const form = this.form();

		if ( ! form ) {
			return;
		}

		jQuery( document ).on( 'change', this.formSelector, () => {
			this.debouncedHandleChange();
		} );
		this.mutationObserver.observe( form, {
			childList: true,
			subtree: true,
		} );

		const addToCartButton = form.querySelector(
			'.single_add_to_cart_button'
		);

		if ( addToCartButton ) {
			new MutationObserver(
				this.handleButtonStatus.bind( this )
			).observe( addToCartButton, { attributes: true } );
		}

		jQuery( document ).on( 'ppcp_should_show_messages', ( e, data ) => {
			if ( ! this.shouldRender() ) {
				data.result = false;
			}
		} );

		if ( ! this.shouldRender() ) {
			return;
		}

		this.render();
		this.handleChange();
	}

	shouldRender() {
		return this.form() !== null && ! this.isWcsattSubscriptionMode();
	}

	shouldEnable() {
		const form = this.form();
		const addToCartButton = form
			? form.querySelector( '.single_add_to_cart_button' )
			: null;

		return (
			BootstrapHelper.shouldEnable( this ) &&
			! this.priceAmountIsZero() &&
			( null === addToCartButton ||
				! addToCartButton.classList.contains( 'disabled' ) )
		);
	}

	priceAmount( returnOnUndefined = 0 ) {
		const priceText = [
			() =>
				document.querySelector(
					'form.cart ins .woocommerce-Price-amount'
				)?.innerText,
			() =>
				document.querySelector( 'form.cart .woocommerce-Price-amount' )
					?.innerText,
			() => {
				const priceEl = document.querySelector(
					'.product .woocommerce-Price-amount'
				);
				// variable products show price like 10.00 - 20.00 here
				// but the second price also can be the suffix with the price incl/excl tax
				if ( priceEl ) {
					const allPriceElements = Array.from(
						priceEl.parentElement.querySelectorAll(
							'.woocommerce-Price-amount'
						)
					).filter(
						( el ) =>
							! el.parentElement.classList.contains(
								'woocommerce-price-suffix'
							)
					);
					if ( allPriceElements.length === 1 ) {
						return priceEl.innerText;
					}
				}
				return null;
			},
		]
			.map( ( f ) => f() )
			.filter( ( val ) => val !== null && val !== undefined )
			.sort( ( a, b ) => {
				if (
					parseInt( a.replace( /\D/g, '' ) ) <
					parseInt( b.replace( /\D/g, '' ) )
				) {
					return 1;
				}
				return -1;
			} )
			.find( ( val ) => val );

		if ( typeof priceText === 'undefined' ) {
			return returnOnUndefined;
		}

		if ( ! priceText ) {
			return 0;
		}

		return parseFloat(
			priceText.replace( /,/g, '.' ).replace( /([^\d,\.\s]*)/g, '' )
		);
	}

	priceAmountIsZero() {
		const price = this.priceAmount( -1 );

		// if we can't find the price in the DOM we want to return true so the button is visible.
		if ( price === -1 ) {
			return false;
		}

		return ! price || price === 0;
	}

	isWcsattSubscriptionMode() {
		// Check "All products for subscriptions" plugin.
		return (
			document.querySelector(
				'.wcsatt-options-product:not(.wcsatt-options-product--hidden) .subscription-option input[type="radio"]:checked'
			) !== null ||
			document.querySelector(
				'.wcsatt-options-prompt-label-subscription input[type="radio"]:checked'
			) !== null
		); // grouped
	}

	variations() {
		if ( ! this.hasVariations() ) {
			return null;
		}

		return [
			...document
				.querySelector( 'form.cart' )
				?.querySelectorAll( "[name^='attribute_']" ),
		].map( ( element ) => {
			return {
				value: element.value,
				name: element.name,
			};
		} );
	}

	hasVariations() {
		return document
			.querySelector( 'form.cart' )
			?.classList.contains( 'variations_form' );
	}

	render() {
		const actionHandler = new SingleProductActionHandler(
			this.gateway,
			new UpdateCart(
				this.gateway.ajax.change_cart.endpoint,
				this.gateway.ajax.change_cart.nonce
			),
			this.form(),
			this.errorHandler
		);

		if (
			PayPalCommerceGateway.data_client_id.has_subscriptions &&
			PayPalCommerceGateway.data_client_id.paypal_subscriptions_enabled
		) {
			const subscription_plan =
				this.variations() !== null
					? getPlanIdFromVariation( this.variations() )
					: PayPalCommerceGateway.subscription_plan_id;

			// Manual renewals mean the merchant bills renewals themselves, so
			// no PayPal subscription plan is required; fall through to the
			// standard button below instead of leaving the wrapper empty.
			const manualRenewalStandardCheckout =
				! this.gateway.vaultingEnabled &&
				this.gateway.manualRenewalEnabled === '1';

			if ( ! subscription_plan && ! manualRenewalStandardCheckout ) {
				return;
			}

			if ( subscription_plan ) {
				// handleChange() resets subscriptionButtonsLoaded and calls
				// render() again, also right after init() rendered. Clearing
				// the wrapper then would remove buttons still rendering, so
				// only re-render when the plan changed.
				if (
					this.subscriptionButtonsLoaded ||
					this.subscriptionButtonsPlan === subscription_plan
				) {
					return;
				}

				// Only clear the wrapper right before this render path
				// actually uses it: the standard renderer below has its own
				// isAlreadyRendered() guard, which clearing here would
				// defeat on every re-render triggered by its own
				// onButtonsInit callback, causing a destroy/recreate loop.
				const buttonWrapper = document.getElementById(
					'ppc-button-ppcp-gateway'
				);
				buttonWrapper.innerHTML = '';

				const buttonsConfig =
					actionHandler.subscriptionsConfiguration(
						subscription_plan
					);

				// The page's SDK already has subscription intent (the server
				// sets it for PayPal subscription products): render with it.
				// A second v5 SDK would share zoid's global state and destroy
				// the main SDK's components, such as Pay Later messages.
				if (
					this.gateway.url_params?.intent === 'subscription' &&
					typeof window.paypal?.Buttons === 'function'
				) {
					window.paypal
						.Buttons( buttonsConfig )
						.render( this.gateway.button.wrapper );

					this.subscriptionButtonsLoaded = true;
					this.subscriptionButtonsPlan = subscription_plan;
					return;
				}

				loadPaypalJsScript(
					{
						clientId: PayPalCommerceGateway.client_id,
						currency: PayPalCommerceGateway.currency,
						intent: 'subscription',
						vault: true,
						disableFunding:
							this.gateway.url_params[ 'disable-funding' ],
						// A separate namespace keeps this SDK from replacing
						// window.paypal, which would destroy the components
						// (e.g. Pay Later messages) of the page's main SDK.
						dataNamespace: 'ppcpPaypalSubscriptions',
					},
					buttonsConfig,
					this.gateway.button.wrapper
				);

				this.subscriptionButtonsLoaded = true;
				this.subscriptionButtonsPlan = subscription_plan;
				return;
			}
		}

		if (
			! this.gateway.vaultingEnabled &&
			[ 'subscription', 'variable-subscription' ].includes(
				this.gateway.productType
			) &&
			this.gateway.manualRenewalEnabled !== '1'
		) {
			return;
		}

		this.subscriptionButtonsPlan = null;
		this.renderer.render( actionHandler.configuration() );
	}

	simulateCart() {
		if ( ! this.gateway.simulate_cart.enabled ) {
			return;
		}

		const actionHandler = new SingleProductActionHandler(
			null,
			null,
			this.form(),
			this.errorHandler
		);

		const hasSubscriptions =
			PayPalCommerceGateway.data_client_id.has_subscriptions &&
			PayPalCommerceGateway.data_client_id.paypal_subscriptions_enabled;

		const products = hasSubscriptions
			? actionHandler.getSubscriptionProducts()
			: actionHandler.getProducts();

		new SimulateCart(
			this.gateway.ajax.simulate_cart.endpoint,
			this.gateway.ajax.simulate_cart.nonce
		).simulate( ( data ) => {
			jQuery( document.body ).trigger( 'ppcp_product_total_updated', [
				data.total,
			] );

			let newData = {};
			if ( typeof data.button.is_disabled === 'boolean' ) {
				newData = merge( newData, {
					button: { is_disabled: data.button.is_disabled },
				} );
			}
			if ( typeof data.messages.is_hidden === 'boolean' ) {
				newData = merge( newData, {
					messages: { is_hidden: data.messages.is_hidden },
				} );
			}
			if ( newData ) {
				BootstrapHelper.updateScriptData( this, newData );
			}

			if ( this.gateway.single_product_buttons_enabled !== '1' ) {
				return;
			}

			let enableFunding = this.gateway.url_params[ 'enable-funding' ];
			let disableFunding = this.gateway.url_params[ 'disable-funding' ];

			for ( const [ fundingSource, funding ] of Object.entries(
				data.funding
			) ) {
				if ( funding.enabled === true ) {
					enableFunding = strAddWord( enableFunding, fundingSource );
					disableFunding = strRemoveWord(
						disableFunding,
						fundingSource
					);
				} else if ( funding.enabled === false ) {
					enableFunding = strRemoveWord(
						enableFunding,
						fundingSource
					);
					disableFunding = strAddWord(
						disableFunding,
						fundingSource
					);
				}
			}

			if (
				enableFunding !== this.gateway.url_params[ 'enable-funding' ] ||
				disableFunding !== this.gateway.url_params[ 'disable-funding' ]
			) {
				this.gateway.url_params[ 'enable-funding' ] = enableFunding;
				this.gateway.url_params[ 'disable-funding' ] = disableFunding;
				jQuery( this.gateway.button.wrapper ).trigger(
					'ppcp-reload-buttons'
				);
			}

			this.handleButtonStatus( false );
		}, products );
	}
}

export default SingleProductBootstrap;
