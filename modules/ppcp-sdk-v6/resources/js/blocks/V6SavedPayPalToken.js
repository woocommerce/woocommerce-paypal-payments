/**
 * The saved PayPal payment method on the block checkout.
 *
 * WooCommerce Blocks renders this for the selected saved token of the PayPal
 * row. The component renders into that token's radio option in place of its
 * label. An approved order id is handed to the gateway as `paypal_order_id`;
 * without one the gateway charges the saved payment method directly.
 *
 * @package
 */

import { useEffect, useLayoutEffect, useState } from '@wordpress/element';
import { useSelect } from '@wordpress/data';
import { mountSavedMethod } from '../savedPaymentMethods/editSession';
import { amountFromCartTotals } from '../utils/amount';
import { isFreeTrialCart } from '../utils/freeTrial';
import { FundingSources } from '../utils/fundingSources';

/**
 * @param {string} wcTokenId - The WC token id.
 * @return {?HTMLElement} The token's radio option.
 */
function savedTokenOption( wcTokenId ) {
	return (
		document
			.querySelector(
				`input[name="radio-control-wc-payment-method-saved-tokens"][value="${ wcTokenId }"]`
			)
			?.closest( '.wc-block-components-radio-control__option' ) ?? null
	);
}

/**
 * @param {HTMLElement} option - The token's radio option.
 * @return {?HTMLElement} The option's visible label.
 */
function optionLabel( option ) {
	return (
		option.querySelector(
			'.wc-block-components-radio-control__option-layout'
		) ?? option.querySelector( '.wc-block-components-radio-control__label' )
	);
}

/**
 * @param {Object} props                   - The props WooCommerce Blocks passes
 *                                         to a saved-token component, plus the
 *                                         config.
 * @param {Object} props.config            - The ppcp-sdk-v6 payment method data.
 * @param {string} props.token             - The selected WC token id.
 * @param {Object} props.eventRegistration - The checkout event registration.
 * @param {Object} props.emitResponse      - The checkout response helpers.
 * @return {null} Renders into the token's option, outside the React tree.
 */
export function V6SavedPayPalToken( {
	config,
	token,
	eventRegistration,
	emitResponse,
} ) {
	const { onPaymentSetup } = eventRegistration;
	const { responseTypes } = emitResponse;
	const wcTokenId = config.saved_payment_methods.wc_token_id;

	const [ approvedOrderId, setApprovedOrderId ] = useState( null );

	const total = useSelect(
		( select ) =>
			amountFromCartTotals(
				select( 'wc/store/cart' )?.getCartTotals?.()
			),
		[]
	);

	// A zero-total cart is vaulted without a purchase, so there is no order for
	// the buyer to edit.
	const show =
		String( token ) === wcTokenId && ! isFreeTrialCart( config, total );

	useEffect(
		() =>
			onPaymentSetup( () => {
				// A successful setup response replaces the payment data, so it must
				// carry the selected token itself; without it the gateway never sees
				// the saved payment method.
				const paymentMethodData = {
					token: String( token ),
					[ `wc-${ config.id }-payment-token` ]: String( token ),
				};

				if ( show && approvedOrderId ) {
					paymentMethodData.paypal_order_id = approvedOrderId;
					paymentMethodData.funding_source = FundingSources.PAYPAL;
				}

				return {
					type: responseTypes.SUCCESS,
					meta: { paymentMethodData },
				};
			} ),
		[ onPaymentSetup, responseTypes, approvedOrderId, show, token, config ]
	);

	useLayoutEffect( () => {
		if ( ! show ) {
			return undefined;
		}

		const option = savedTokenOption( wcTokenId );
		if ( ! option ) {
			return undefined;
		}

		const label = optionLabel( option );
		const labelDisplay = label?.style.display ?? '';
		const restoreLabel = () => {
			if ( label ) {
				label.style.display = labelDisplay;
			}
		};
		if ( label ) {
			label.style.display = 'none';
		}

		const container = document.createElement( 'div' );
		container.className = 'ppcp-saved-payment-method-container';
		option.appendChild( container );

		let active = true;
		let mounted = null;

		mountSavedMethod( container, config, {
			onApprove: ( orderId ) => active && setApprovedOrderId( orderId ),
			onCancel: () => active && setApprovedOrderId( null ),
			onError: ( error ) => {
				console.error( '[ppcp-sdk-v6] saved PayPal session', error );
				if ( active ) {
					setApprovedOrderId( null );
				}
			},
		} )
			.then( ( method ) => {
				if ( ! active ) {
					method?.destroy();
					return;
				}
				mounted = method;
			} )
			.catch( ( error ) => {
				console.error(
					'[ppcp-sdk-v6] saved PayPal render failed',
					error
				);
				if ( active ) {
					restoreLabel();
				}
			} );

		return () => {
			active = false;
			mounted?.destroy();
			container.remove();
			restoreLabel();
			setApprovedOrderId( null );
		};
	}, [ show, wcTokenId, config ] );

	return null;
}
