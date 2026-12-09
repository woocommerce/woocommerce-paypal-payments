/**
 * External dependencies
 */
import { expect, Product as ProductBase } from '@inpsyde/playwright-utils/build';
/**
 * Internal dependencies
 */
import { PayPalUiClassic } from './paypal-ui-classic';
import { ShopOrder } from '../../resources';

export class Product extends ProductBase {
	payPalUi: PayPalUiClassic;

	constructor( { page, payPalUi } ) {
		super( { page } );
		this.payPalUi = payPalUi;
	}

	// Locators
	variationsTable = () => this.page.locator( 'table.variations' );
	variationAttributeSelect = ( attributeName: string ) =>
		this.variationsTable()
			.locator( `select[name="attribute_${ attributeName }"]` );

	// Actions
	selectVariation = async ( variationAttributes: Record< string, string > ) => {
		for ( const [ attribute, value ] of Object.entries( variationAttributes ) ) {
			await expect(
				this.variationAttributeSelect( attribute ),
				`Assert variation attribute ${ attribute } select is visible`,
			).toBeVisible();

			await this.variationAttributeSelect( attribute )
				.selectOption( { label: value } );
		}
	};

	// Pays with the express button on the open product page; Pay Now off ends on checkout, the caller places the order
	payWithExpressButton = async ( order: ShopOrder ) => {
		const { products, payment, merchant, isPayNowEnabled = true } = order;
		const { type, variationToSelect } = products[ 0 ];
		const { title, shortcut } = payment.gateway;

		await expect(
			this.payPalUi.gatewayButton( shortcut ),
			`Assert ${ title } button is visible on product page`
		).toBeVisible();

		if ( type === 'variable' && variationToSelect ) {
			await this.assertPaymentBlockedBeforeVariationSelected(
				title,
				shortcut
			);
			await this.assertPaymentEnabledAfterVariationSelected(
				title,
				shortcut,
				variationToSelect
			);
		}

		await this.payPalUi.makePayment( {
			merchant,
			payment,
			isPayNowEnabled,
		} );
	};

	// Assertions
	assertPaymentBlockedBeforeVariationSelected = async (
		gatewayTitle: string,
		gatewayShortcut: string
	) => {
		await expect(
			this.payPalUi.gatewayButtonsContainer( gatewayShortcut ),
			'Assert PayPal gateway container is disabled before selecting variations'
		).toContainClass( 'ppcp-disabled' );

		this.page.once( 'dialog', async ( dialog ) => {
			expect(
				dialog.message(),
				`Assert dialog on clicking ${ gatewayTitle } button without selected variations`
			).toBe(
				'Please select some product options before adding this product to your cart.'
			);
			await dialog.accept();
		} );
		await this.payPalUi.gatewayButton( gatewayShortcut ).click( {
			force: true,
		} );
	};

	assertPaymentEnabledAfterVariationSelected = async (
		gatewayTitle: string,
		gatewayShortcut: string,
		variationToSelect: Record< string, string >
	) => {
		await this.selectVariation( variationToSelect );

		await expect(
			this.payPalUi.gatewayButtonsContainer( gatewayShortcut ),
			'Assert PayPal gateway container is enabled after selecting variations'
		).not.toContainClass( 'ppcp-disabled' );

		await expect(
			this.payPalUi.gatewayButton( gatewayShortcut ),
			`Assert ${ gatewayTitle } button is visible after selecting variations`
		).toBeVisible();
	};
}
