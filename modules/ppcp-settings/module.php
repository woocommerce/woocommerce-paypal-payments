<?php
/**
 * The Settings module.
 *
 * @package WooCommerce\PayPalCommerce\Settings
 */

declare( strict_types = 1 );

namespace WooCommerce\PayPalCommerce\Settings;

return static function (): \WooCommerce\PayPalCommerce\Settings\SettingsModule {
	return new \WooCommerce\PayPalCommerce\Settings\SettingsModule();
};
