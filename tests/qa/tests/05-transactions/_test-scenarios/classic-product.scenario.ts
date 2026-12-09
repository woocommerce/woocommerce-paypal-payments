/**
 * Internal dependencies
 */
import { PayPalPaymentDetails, ShopOrder } from '../../../resources';
import {
	annotateVisitor,
	test,
	expect,
	waitForTransactionId,
} from '../../../utils';

export const transactionsOnClassicProduct = ( testOrder: ShopOrder ) => {
	const { products, payment, merchant, isPayNowEnabled = true } = testOrder;

	test(
		testOrder.title,
		annotateVisitor( testOrder.customer ),
		async ( {
			product,
			classicCheckout,
			wooCommerceApi,
			orderReceived,
			payPalApi,
			wooCommerceOrderEdit,
		} ) => {
			const { type: productType, variationToSelect } = products[ 0 ];
			const { title: gatewayTitle, shortcut: gatewayShortcut } = payment.gateway;
			await test.step( `Visit product page and assert ${ gatewayTitle } button visibility`, async () => {
				await product.visit( products[ 0 ].slug );
				await expect(
					product.payPalUi.gatewayButton( gatewayShortcut ),
					`Assert ${ gatewayTitle } button is visible on product page`,
				).toBeVisible();
			} );

			if ( productType === 'variable' && variationToSelect ) {
				await test.step( `Assert payment impossible with ${ gatewayTitle } before selecting variations`, async () => {
					await product.assertPaymentBlockedBeforeVariationSelected(
						gatewayTitle,
						gatewayShortcut
					);
				} );
				await test.step( `Assert ${ gatewayTitle } button enabled after selecting variations`, async () => {
					await product.assertPaymentEnabledAfterVariationSelected(
						gatewayTitle,
						gatewayShortcut,
						variationToSelect
					);
				} );
			}
			
			await test.step( `Complete payment with ${ gatewayTitle }`, async () => {
				await product.payPalUi.makePayment( {
					merchant,
					payment,
					isPayNowEnabled,
				} );
				if ( ! isPayNowEnabled ) {
					await classicCheckout.completeOrderFromProduct( testOrder );
				}
			} );
				
			let orderId: number;
			let payPalPaymentDetails: PayPalPaymentDetails;

			await test.step( `Assert order received`, async () => {
				await orderReceived.assertOrderDetails( testOrder );
				await orderReceived.assertNoErrors();

				orderId = await orderReceived.getOrderNumber();
				const transactionId = await waitForTransactionId(
					wooCommerceApi,
					orderId
				);

				payPalPaymentDetails = await payPalApi.getPayPalPaymentDetails(
					transactionId,
					testOrder,
				);

				if( payPalPaymentDetails.amount !== '0' ) { // can be 0 for free trial or free orders
					await orderReceived.assertTotalEqualsPayPalTotal(
						payPalPaymentDetails.amount,
						testOrder.currency
					);
				}
			} );

			await test.step( `Assert details on order edit page`, async () => {
				await wooCommerceOrderEdit.visit( orderId );
				await wooCommerceOrderEdit.assertOrderDetails( testOrder, payPalPaymentDetails );
			} );
		}
	);
};
