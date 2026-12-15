<?php
/**
 * Serves the client token scoped to the buyer's saved PayPal token.
 *
 * @package WooCommerce\PayPalCommerce\VaultComponent\Endpoint
 */

declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\VaultComponent\Endpoint;

use WooCommerce\PayPalCommerce\Vendor\Psr\Log\LoggerInterface;
use WooCommerce\PayPalCommerce\ApiClient\Exception\PayPalApiException;
use WooCommerce\PayPalCommerce\Button\Endpoint\EndpointInterface;
use WooCommerce\PayPalCommerce\Button\Exception\NonceValidationException;
use WooCommerce\PayPalCommerce\OrderEndpoints\Endpoint\RequestData;
use WooCommerce\PayPalCommerce\VaultComponent\Authentication\VaultClientToken;
use WooCommerce\PayPalCommerce\VaultComponent\VaultComponentData;

/**
 * The token grants access to one buyer's saved payment method, so unlike the
 * domain-scoped SDK token it is minted per request for the logged-in owner only,
 * never cached in the page, and the vault id never comes from the browser.
 */
class VaultClientTokenEndpoint implements EndpointInterface {

	public const ENDPOINT = 'ppc-vault-client-token';

	// The browser fetches a new token this many seconds before the current one expires.
	private const REFRESH_BEFORE_EXPIRY = 120;

	// Minimum seconds until the next browser refresh, also after a failed one.
	private const MIN_REFRESH_DELAY = 10;

	private RequestData $request_data;
	private VaultComponentData $vault_data;
	private VaultClientToken $client_token;
	private LoggerInterface $logger;

	public function __construct(
		RequestData $request_data,
		VaultComponentData $vault_data,
		VaultClientToken $client_token,
		LoggerInterface $logger
	) {
		$this->request_data = $request_data;
		$this->vault_data   = $vault_data;
		$this->client_token = $client_token;
		$this->logger       = $logger;
	}

	public static function nonce(): string {
		return self::ENDPOINT;
	}

	public function handle_request(): void {
		nocache_headers();

		if ( $this->has_valid_nonce() ) {
			$this->send_token();
		} else {
			wp_send_json_error( array( 'message' => 'Invalid request.' ), 403 );
		}
	}

	private function has_valid_nonce(): bool {
		try {
			$this->request_data->read_request( self::nonce() );
		} catch ( NonceValidationException $exception ) {
			return false;
		}

		return true;
	}

	private function send_token(): void {
		$token = $this->vault_data->primary_paypal_token();
		if ( ! $token ) {
			wp_send_json_error( array( 'message' => 'No saved PayPal payment method.' ), 404 );
		} else {
			try {
				$token_data = $this->client_token->client_token_data( (string) $token->get_token() );

				wp_send_json_success(
					array(
						'client_token' => $token_data['token'],
						'refresh_in'   => max( self::MIN_REFRESH_DELAY, $token_data['expires_in'] - self::REFRESH_BEFORE_EXPIRY ),
						'retry_in'     => self::MIN_REFRESH_DELAY,
					)
				);
			} catch ( \RuntimeException $exception ) {
				$message = $exception instanceof PayPalApiException
					? $exception->get_details( $exception->getMessage() )
					: $exception->getMessage();
				$this->logger->error( 'Failed to mint vault client_token: ' . $message );

				wp_send_json_error( array( 'message' => 'Failed to generate client token.' ), 500 );
			}
		}
	}
}
