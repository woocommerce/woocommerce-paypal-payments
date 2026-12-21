/**
 * External dependencies
 */
import { BrowserContext, TestInfo } from '@playwright/test';

/**
 * [Temporary] PCP-7300: prints PayPal's eligibility request and response to the
 * console, because CI runs without traces. Remove after the investigation.
 *
 * @param context
 * @param testInfo
 * @return Callback for the end of the test: logs when no eligibility call was made.
 */
export const logPayLaterEligibility = (
	context: BrowserContext,
	testInfo: TestInfo
) => {
	const prefix = `[PCP-7300] ${ testInfo.title.split( ' | ' )[ 0 ] }`;
	let calls = 0;

	context.on( 'response', async ( response ) => {
		if (
			! response.url().includes( '/v2/payments/find-eligible-methods' )
		) {
			return;
		}
		calls++;
		try {
			const request = response.request().postDataJSON();
			const body = await response.json();
			console.log(
				prefix,
				JSON.stringify( {
					status: response.status(),
					sentCountry: request?.customer?.country_code ?? null,
					amount: request?.purchase_units?.[ 0 ]?.amount ?? null,
					eligible: Object.keys( body?.eligible_methods ?? {} ),
					payLater: body?.eligible_methods?.paypal_pay_later ?? null,
					buyerCountry:
						body?.supplementary_data?.buyer_country_code ?? null,
				} )
			);
		} catch ( error ) {
			console.log(
				prefix,
				`status ${ response.status() }, body not readable: ${
					( error as Error ).message
				}`
			);
		}
	} );

	return () => {
		if ( calls === 0 ) {
			console.log( prefix, 'no find-eligible-methods call' );
		}
	};
};
