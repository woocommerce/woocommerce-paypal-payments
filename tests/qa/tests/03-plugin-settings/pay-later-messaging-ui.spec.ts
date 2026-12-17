/**
 * Internal dependencies
 */
import { expect, test } from '../../utils';
import { merchants, storeConfigUsa, products } from '../../resources';

test.beforeAll( async ( { utils, pcpApi } ) => {
	await utils.configureStore( storeConfigUsa );
	await utils.installAndActivatePcp();
	await pcpApi.resetDb();
	await pcpApi.connectMerchant(
		merchants.usa.client_id,
		merchants.usa.client_secret
	);
} );

test( 'PCP-4336 | Settings - Pay Later Messaging - Default UI', async ( {
	utils,
	pcpPayLaterMessaging,
	product,
	cart,
	classicCart,
	checkout,
	classicCheckout,
} ) => {
	await utils.fillVisitorsCart( [ products.simple100 ] );

	await pcpPayLaterMessaging.visit();
	await pcpPayLaterMessaging.waitForLoadingMaskRemoved();
	await expect(
		pcpPayLaterMessaging.configContainer(),
		'Assert PLM configurator initial view is visible'
	).toBeVisible();

	await pcpPayLaterMessaging.expandAccordionSection( 'Product page' );
	await expect(
		pcpPayLaterMessaging.configContainer(),
		'Assert PLM Product page config is visible'
	).toBeVisible();

	await pcpPayLaterMessaging.expandAccordionSection( 'Cart' );
	await expect(
		pcpPayLaterMessaging.configContainer(),
		'Assert PLM Cart config is visible'
	).toBeVisible();

	await pcpPayLaterMessaging.expandAccordionSection( 'Checkout' );
	await expect(
		pcpPayLaterMessaging.configContainer(),
		'Assert PLM Checkout config is visible'
	).toBeVisible();

	await product.visit( products.simple100.slug );
	await expect(
		product.payPalUi.payLaterMessageContainer(),
		'Assert PLM is visible on product page'
	).toBeVisible();

	await cart.visit();
	await expect(
		cart.payPalUi.payLaterMessageContainer(),
		'Assert PLM is visible on cart'
	).toBeVisible();

	await classicCart.visit();
	await expect(
		classicCart.payPalUi.payLaterMessageContainer(),
		'Assert PLM is visible on classic cart'
	).toBeVisible();

	await checkout.visit();
	await expect(
		checkout.payPalUi.payLaterMessageContainer(),
		'Assert PLM is visible on checkout'
	).toBeVisible();

	await classicCheckout.visit();
	await expect(
		classicCheckout.payPalUi.payLaterMessageContainer(),
		'Assert PLM is visible on classic checkout'
	).toBeVisible();
} );

test( 'PCP-4337 | Settings - Pay Later Messaging - Disabled on all pages', async ( {
	utils,
	pcpPayLaterMessaging,
	product,
	cart,
	classicCart,
	checkout,
	classicCheckout,
} ) => {
	await utils.fillVisitorsCart( [ products.simple100 ] );

	await pcpPayLaterMessaging.visit();
	await pcpPayLaterMessaging.waitForLoadingMaskRemoved();

	await pcpPayLaterMessaging.disableMessagingForLocation( 'Product page' );
	await pcpPayLaterMessaging.disableMessagingForLocation( 'Cart' );
	await pcpPayLaterMessaging.disableMessagingForLocation( 'Checkout' );

	await pcpPayLaterMessaging.saveChanges();
	await pcpPayLaterMessaging.page.reload();
	await pcpPayLaterMessaging.waitForLoadingMaskRemoved();

	expect
		.soft(
			await pcpPayLaterMessaging.isMessagingForLocationEnabled(
				'Product page'
			),
			'Assert Product page messaging is disabled'
		)
		.toBeFalsy();
	expect
		.soft(
			await pcpPayLaterMessaging.isMessagingForLocationEnabled( 'Cart' ),
			'Assert Cart messaging is disabled'
		)
		.toBeFalsy();
	expect
		.soft(
			await pcpPayLaterMessaging.isMessagingForLocationEnabled(
				'Checkout'
			),
			'Assert Checkout messaging is disabled'
		)
		.toBeFalsy();

	await product.visit( products.simple100.slug );
	await expect
		.soft(
			product.payPalUi.payLaterMessageContainer(),
			'Assert PLM container is not visible on product when disabled'
		)
		.not.toBeVisible();

	await cart.visit();
	await expect
		.soft(
			cart.payPalUi.payLaterMessageContainer(),
			'Assert PLM container is not visible on cart when disabled'
		)
		.not.toBeVisible();

	await classicCart.visit();
	await expect
		.soft(
			classicCart.payPalUi.payLaterMessageContainer(),
			'Assert PLM container is not visible on classic cart when disabled'
		)
		.not.toBeVisible();

	await checkout.visit();
	await expect
		.soft(
			checkout.payPalUi.payLaterMessageContainer(),
			'Assert PLM container is not visible on checkout when disabled'
		)
		.not.toBeVisible();

	await classicCheckout.visit();
	await expect
		.soft(
			classicCheckout.payPalUi.payLaterMessageContainer(),
			'Assert PLM container is not visible on classic checkout when disabled'
		)
		.not.toBeVisible();
} );
