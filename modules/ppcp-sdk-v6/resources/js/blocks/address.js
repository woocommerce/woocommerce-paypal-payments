/**
 * Converts a PayPal order (Orders v2 shape, as returned by ppc-get-order)
 * into WooCommerce billing/shipping address objects.
 *
 * Ported from the v5 blocks Helper/Address so this module does not
 * source-depend on the ppcp-blocks module it replaces.
 *
 * @package
 */

import { splitShippingName } from '../utils/name';

/**
 * Maps a PayPal API address (snake_case Orders v2 fields) to WC fields.
 *
 * @param {Object} address - The PayPal address.
 * @return {Object} WC address fields.
 */
function paypalAddressToWc( address ) {
	const map = {
		country_code: 'country',
		address_line_1: 'address_1',
		address_line_2: 'address_2',
		admin_area_1: 'state',
		admin_area_2: 'city',
		postal_code: 'postcode',
	};

	const result = {};
	Object.entries( map ).forEach( ( [ paypalKey, wcKey ] ) => {
		if ( address?.[ paypalKey ] ) {
			result[ wcKey ] = address[ paypalKey ];
		}
	} );

	return {
		first_name: '',
		last_name: '',
		company: '',
		address_1: '',
		address_2: '',
		city: '',
		state: '',
		postcode: '',
		country: '',
		phone: '',
		...result,
	};
}

/**
 * Maps a PayPal order shipping block to a WC address.
 *
 * @param {Object} order - The PayPal order.
 * @return {Object} WC address fields.
 */
function paypalOrderToWcShippingAddress( order ) {
	const shipping = order?.purchase_units?.[ 0 ]?.shipping;
	if ( ! shipping ) {
		return {};
	}

	const [ firstName, lastName ] = shipping.name?.full_name
		? splitShippingName( shipping.name.full_name, order.payer?.name )
		: [ '', '' ];

	return {
		...paypalAddressToWc( shipping.address ),
		first_name: firstName,
		last_name: lastName,
	};
}

/**
 * Maps a PayPal payer to a WC billing address.
 *
 * @param {Object} payer - The PayPal payer.
 * @return {Object} WC address fields.
 */
function paypalPayerToWc( payer ) {
	const address = payer?.address ? paypalAddressToWc( payer.address ) : {};
	return {
		...address,
		first_name: payer?.name?.given_name ?? '',
		last_name: payer?.name?.surname ?? '',
		email: payer?.email_address ?? '',
		phone: payer?.phone?.phone_number?.national_number ?? '',
	};
}

/**
 * Derives WC billing and shipping addresses from a PayPal subscriber, who has
 * one address only: it serves as both, as on v5.
 *
 * @param {Object} subscriber - The subscriber (Subscriptions v1 shape).
 * @return {{billingAddress: Object, shippingAddress: Object}} WC addresses.
 */
export function paypalSubscriberToWcAddresses( subscriber ) {
	const shipping = subscriber?.shipping_address;
	const address = shipping?.address
		? paypalAddressToWc( shipping.address )
		: {};

	const shippingAddress = {
		...address,
		first_name: subscriber?.name?.given_name ?? '',
		last_name: subscriber?.name?.surname ?? '',
	};

	return {
		billingAddress: {
			...shippingAddress,
			email: subscriber?.email_address ?? '',
		},
		shippingAddress,
	};
}

/**
 * Derives WC billing and shipping addresses from a PayPal order.
 *
 * @param {Object} order - The PayPal order (Orders v2 shape).
 * @return {{billingAddress: Object, shippingAddress: Object}} WC addresses.
 */
export function paypalOrderToWcAddresses( order ) {
	const shippingAddress = paypalOrderToWcShippingAddress( order );
	// A copy, not the same reference: callers dispatch these as separate
	// billing/shipping payloads.
	let billingAddress = { ...shippingAddress };

	if ( order?.payer ) {
		billingAddress = paypalPayerToWc( order.payer );
		// No billing address (e.g. retrieval not allowed): keep the shipping
		// one, overlaid with non-empty payer fields so an empty payer country
		// does not blank out the shipping country.
		if ( ! billingAddress.address_1 ) {
			const payerFields = Object.fromEntries(
				Object.entries( billingAddress ).filter(
					( [ key, value ] ) => value !== '' && key !== 'country'
				)
			);
			billingAddress = { ...shippingAddress, ...payerFields };
		}
	}

	return { billingAddress, shippingAddress };
}
