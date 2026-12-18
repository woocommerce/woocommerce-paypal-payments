<?php
/**
 * The vaulting module services.
 *
 * @package WooCommerce\PayPalCommerce\WcPaymentTokens
 */

declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\WcPaymentTokens;

use WooCommerce\PayPalCommerce\Vendor\Psr\Container\ContainerInterface;

return array(
	'wc-payment-tokens.wc-payment-tokens' => static function ( ContainerInterface $container ): WooCommercePaymentTokens {
		return new WooCommercePaymentTokens(
			$container->get( 'api.endpoint.payment-tokens' ),
			$container->get( 'woocommerce.logger.woocommerce' )
		);
	},
	'wc-payment-tokens.vault-customer-ownership' => static function ( ContainerInterface $container ): VaultCustomerOwnership {
		return new VaultCustomerOwnership(
			$container->get( 'woocommerce.logger.woocommerce' )
		);
	},
);
