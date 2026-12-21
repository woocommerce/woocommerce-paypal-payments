<?php
/**
 * Plugin Name:	E2E Snippets
 *
 * Description:	Snippets used in E2E tests.
 */

/**
 * Disable the "Disable Welcome Messages" in the Gutenberg Editor.
 */
add_filter(
	'block_editor_settings_all',
	function (array $settings): array {
		$settings['welcomeGuide'] = false;
		return $settings;
	}
);

/**
 * Disable WooCommerce Setup Wizard
 */
delete_transient('_wc_activation_redirect');
add_filter('woocommerce_enable_setup_wizard', '__return_false');


/**
 * Disable webhook verification
 */
const PAYPAL_WEBHOOK_REQUEST_VERIFICATION = false;
if ( ! defined( 'PAYPAL_WEBHOOK_REQUEST_VERIFICATION' ) ) {
	define( 'PAYPAL_WEBHOOK_REQUEST_VERIFICATION', false );
}

/**
 * Disable nonce check
 */
add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );

/**
 * Enable New PCP UI
 */
add_filter('woocommerce.feature-flags.woocommerce_paypal_payments.settings_enabled', '__return_true');

/**
 * Disable the WooCommerce order milestone celebration
 */
add_filter( 'wc_order_milestone_egg_enabled', '__return_false' );

/**
 * Disable the server-side shipping callback on non-HTTPS sites (wp-env in CI and WSL).
 * A simulated webhook turns it on, but PayPal rejects the private http callback_url with INVALID_PARAMETER_VALUE.
 */
add_filter(
	'woocommerce.feature-flags.woocommerce_paypal_payments.server_side_shipping_callback_enabled',
	function ( $enabled ) {
		return is_ssl() ? $enabled : false;
	}
);

/**
 * Load NGROK_HOST from a CI-written file, since wp-env can't pass env vars.
 */
if ( ! getenv( 'NGROK_HOST' ) ) {
	$ngrok_host_file = __DIR__ . '/ngrok-host.txt';
	if ( file_exists( $ngrok_host_file ) ) {
		$ngrok_host = trim( (string) file_get_contents( $ngrok_host_file ) );
		if ( $ngrok_host ) {
			putenv( 'NGROK_HOST=' . $ngrok_host );
		}
	}
}

/**
 * [Temporary] PCP-7300: prints the runtime values that decide the SDK v6 test buyer country
 * (see SdkV6Manager::test_buyer_country()), for the Pay Later eligibility log. Remove after the investigation.
 */
add_action(
	'wp_footer',
	function () {
		$customer = function_exists( 'WC' ) && WC()->customer instanceof WC_Customer ? WC()->customer : null;
		$data     = array(
			'wpDebug'                => defined( 'WP_DEBUG' ) && WP_DEBUG,
			'hasCustomer'            => null !== $customer,
			'customerId'             => $customer ? $customer->get_id() : null,
			'billingCountry'         => $customer ? $customer->get_billing_country() : null,
			'defaultCustomerAddress' => get_option( 'woocommerce_default_customer_address' ),
			'baseCountry'            => function_exists( 'WC' ) ? WC()->countries->get_base_country() : null,
			'isSsl'                  => is_ssl(),
		);
		printf( '<script>window.ppcpQaDebug = %s;</script>', wp_json_encode( $data ) );
	}
);
