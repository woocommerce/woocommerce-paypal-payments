<?php
declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\VaultComponent\Authentication;

use Mockery;
use Psr\Log\LoggerInterface;
use Requests_Utility_CaseInsensitiveDictionary;
use WooCommerce\PayPalCommerce\ApiClient\Authentication\ClientCredentials;
use WooCommerce\PayPalCommerce\ApiClient\Helper\Cache;
use WooCommerce\PayPalCommerce\TestCase;
use function Brain\Monkey\Functions\expect;
use function Brain\Monkey\Functions\when;

class VaultClientTokenTest extends TestCase {

	private const CLOCK_TOLERANCE = 5;
	private const VAULT_ID        = 'vault-id-1';
	private const CACHE_KEY       = VaultClientToken::CACHE_KEY_PREFIX . self::VAULT_ID;

	private array $store        = array();
	private array $cache_writes = array();
	private VaultClientToken $sut;

	public function setUp(): void {
		parent::setUp();

		$this->store        = array();
		$this->cache_writes = array();

		$credentials = Mockery::mock( ClientCredentials::class );
		$credentials->shouldReceive( 'credentials' )->andReturn( 'Basic xxx' );

		$cache = Mockery::mock( Cache::class );
		$cache->shouldReceive( 'get' )->andReturnUsing(
			function ( string $key ) {
				return $this->store[ $key ] ?? false;
			}
		);
		$cache->shouldReceive( 'set' )->andReturnUsing(
			function ( string $key, $value, int $lifetime ): bool {
				$this->cache_writes[] = array( $key, $value, $lifetime );
				$this->store[ $key ]  = $value;
				return true;
			}
		);

		when( 'trailingslashit' )->alias(
			static function ( string $url ): string {
				return rtrim( $url, '/' ) . '/';
			}
		);

		$this->sut = new VaultClientToken(
			'https://example.com',
			Mockery::mock( LoggerInterface::class )->shouldIgnoreMissing(),
			$credentials,
			$cache
		);
	}

	private function headers() {
		$headers = Mockery::mock( Requests_Utility_CaseInsensitiveDictionary::class );
		$headers->shouldReceive( 'getAll' );

		return $headers;
	}

	private function paypal_returns_token( string $token, int $expires_in ): void {
		expect( 'wp_remote_get' )->once()->andReturn(
			array(
				'body'    => '{"access_token":"' . $token . '","expires_in":' . $expires_in . '}',
				'headers' => $this->headers(),
			)
		);
		when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
	}

	/**
	 * GIVEN a token cached for the vault id that is valid for another 1000 seconds
	 * WHEN the token data is requested
	 * THEN the cached token is returned with its remaining lifetime
	 * AND PayPal is not called
	 */
	public function test_cached_token_is_returned_with_its_remaining_lifetime(): void {
		$this->store[ self::CACHE_KEY ] = array(
			'token'      => 'cached-token',
			'expires_at' => time() + 1000,
		);

		expect( 'wp_remote_get' )->never();

		$data = $this->sut->client_token_data( self::VAULT_ID );

		$this->assertSame( 'cached-token', $data['token'] );
		$this->assertEqualsWithDelta( 1000, $data['expires_in'], self::CLOCK_TOLERANCE );
	}

	/**
	 * GIVEN no token is cached for the vault id
	 * WHEN the token data is requested and PayPal issues a token valid for 3600 seconds
	 * THEN the new token is returned with its lifetime
	 * AND it is cached with its expiry time for 3300 seconds, 300 less than its lifetime
	 * AND PayPal is asked for a client token scoped to the vault id
	 */
	public function test_cache_miss_requests_a_token_and_caches_it_for_its_lifetime_minus_the_reuse_margin(): void {
		$request_args = null;
		expect( 'wp_remote_get' )->once()->andReturnUsing(
			function ( string $url, array $args ) use ( &$request_args ) {
				$request_args = array( $url, $args );
				return array(
					'body'    => '{"access_token":"new-token","expires_in":3600}',
					'headers' => $this->headers(),
				);
			}
		);
		when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );

		$data = $this->sut->client_token_data( self::VAULT_ID );

		$this->assertSame( 'new-token', $data['token'] );
		$this->assertSame( 3600, $data['expires_in'] );
		$this->assertCount( 1, $this->cache_writes );
		$this->assertSame( self::CACHE_KEY, $this->cache_writes[0][0] );
		$this->assertSame( 'new-token', $this->cache_writes[0][1]['token'] );
		$this->assertEqualsWithDelta( time() + 3600, $this->cache_writes[0][1]['expires_at'], self::CLOCK_TOLERANCE );
		$this->assertSame( 3300, $this->cache_writes[0][2] );
		$this->assertSame( 'https://example.com/v1/oauth2/token', $request_args[0] );
		$this->assertStringContainsString( 'claims%5B%5D=vault_id%3A' . self::VAULT_ID, $request_args[1]['body'] );
	}

	/**
	 * GIVEN no token is cached for the vault id
	 * WHEN PayPal issues a token that is valid for 300 seconds or less
	 * THEN the token is returned
	 * AND it is not cached, because it would expire before the buyer can use it
	 *
	 * @dataProvider short_lived_token_provider
	 */
	public function test_short_lived_token_is_returned_but_not_cached( int $expires_in ): void {
		$this->paypal_returns_token( 'short-token', $expires_in );

		$data = $this->sut->client_token_data( self::VAULT_ID );

		$this->assertSame( 'short-token', $data['token'] );
		$this->assertSame( $expires_in, $data['expires_in'] );
		$this->assertSame( array(), $this->cache_writes );
	}

	public function short_lived_token_provider(): array {
		return array(
			'exactly 300 seconds'   => array( 300 ),
			'less than 300 seconds' => array( 120 ),
			'no lifetime reported'  => array( 0 ),
		);
	}

	/**
	 * GIVEN a cache entry in the legacy format, a plain token string
	 * WHEN the token data is requested
	 * THEN the legacy value is ignored and a new token is requested from PayPal
	 */
	public function test_legacy_string_cache_value_is_ignored(): void {
		$this->store[ self::CACHE_KEY ] = 'legacy-token-string';
		$this->paypal_returns_token( 'fresh-token', 3600 );

		$data = $this->sut->client_token_data( self::VAULT_ID );

		$this->assertSame( 'fresh-token', $data['token'] );
	}

	/**
	 * GIVEN a token cached for the vault id
	 * WHEN only the token string is requested
	 * THEN just the token string is returned
	 */
	public function test_client_token_returns_only_the_token_string(): void {
		$this->store[ self::CACHE_KEY ] = array(
			'token'      => 'cached-token',
			'expires_at' => time() + 1000,
		);

		$this->assertSame( 'cached-token', $this->sut->client_token( self::VAULT_ID ) );
	}
}
