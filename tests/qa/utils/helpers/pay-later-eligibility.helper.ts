/**
 * External dependencies
 */
import { BrowserContext, Response, TestInfo } from '@playwright/test';

/**
 * Reads the buyer country values the plugin put into the page's SDK v6 config:
 * `wc_ppcp_sdk_v6` on classic pages, `paymentMethodData['ppcp-sdk-v6']` on block pages.
 *
 * @param response The eligibility response, used to find its page.
 */
const readPageConfig = async ( response: Response ) => {
	try {
		const page = response.frame().page();
		return await page.evaluate( () => {
			const w = window as any;
			const classic = w.wc_ppcp_sdk_v6;
			const block =
				w.wc?.wcSettings?.getSetting?.( 'paymentMethodData' )?.[
					'ppcp-sdk-v6'
				];
			const pick = ( config ) => {
				if ( ! config ) {
					return null;
				}
				return {
					test_buyer_country: config.test_buyer_country,
					buyer_country: config.buyer_country,
				};
			};
			return {
				path: location.pathname,
				classic: pick( classic ),
				block: pick( block ),
				// Runtime values from the e2e-snippets plugin (CI only)
				runtime: w.ppcpQaDebug ?? null,
			};
		} );
	} catch ( error ) {
		return `not readable: ${ ( error as Error ).message }`;
	}
};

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
			const pageConfig = await readPageConfig( response );
			console.log(
				prefix,
				JSON.stringify( {
					pageConfig,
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
