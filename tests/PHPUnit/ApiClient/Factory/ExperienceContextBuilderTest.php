<?php
declare(strict_types=1);

namespace PHPUnit\ApiClient\Factory;

use WooCommerce\PayPalCommerce\ApiClient\Entity\ExperienceContext;
use WooCommerce\PayPalCommerce\ApiClient\Factory\ExperienceContextBuilder;
use WooCommerce\PayPalCommerce\Settings\Data\SettingsProvider;
use WooCommerce\PayPalCommerce\TestCase;
use WooCommerce\PayPalCommerce\WcGateway\Shipping\ShippingCallbackUrlFactory;
use function Brain\Monkey\Functions\expect;
use function Brain\Monkey\Functions\when;
use Mockery;

class ExperienceContextBuilderTest extends TestCase
{
	private $settings;

	private $shipping_callback_url_factory;

	private $sut;

	public function setUp(): void
	{
		parent::setUp();

		$this->settings = Mockery::mock(SettingsProvider::class);
		$this->shipping_callback_url_factory = Mockery::mock(ShippingCallbackUrlFactory::class);

		$this->sut = new ExperienceContextBuilder($this->settings, $this->shipping_callback_url_factory);
	}

	public function tearDown(): void
	{
		\WC_Ajax::$home_path = '';
		parent::tearDown();
	}

	public function testOrderReturnUrls()
	{
		$wcOrder = Mockery::mock(\WC_Order::class);
		$wcOrder
			->expects('get_checkout_order_received_url')
			->andReturn('https://example.com');

		expect('add_query_arg')->andReturnUsing(function ($key, $value, $url) {
			return "{$url}?{$key}={$value}";
		});

		$result = $this->sut
			->with_order_return_urls($wcOrder)
			->build();

		self::assertEquals([
			'return_url' => 'https://example.com',
			'cancel_url' => 'https://example.com?cancelled=true',
		], $result->to_array());
	}

	public function testCurrentLocale()
	{
		expect('get_user_locale')->andReturn('de-DE-formal');

		$result = $this->sut
			->with_current_locale()
			->build();

		self::assertEquals([
			'locale' => 'de-DE',
		], $result->to_array());
	}

	/**
	 * @dataProvider brandNameDataProvider
	 */
	public function testCurrentBrandName($value, $expected)
	{

		$this->settings
			->expects('brand_name')
			->andReturn($value);

		$result = $this->sut
			->with_current_brand_name()
			->build();

		if ($expected === null) {
			$this->assertEmpty($result->to_array());
			return;
		}

		self::assertEquals([
			'brand_name' => $expected,
		], $result->to_array());
	}

	public function brandNameDataProvider()
	{
		yield [
			'',
			null,
		];
		yield [
			'company',
			'company',
		];
	}

	/**
	 * @dataProvider landingPageDataProvider
	 */
	public function testCurrentLandingPage($value, $expected)
	{
		$this->settings
			->expects('landing_page_enum')
			->andReturn($value);

		$result = $this->sut
			->with_current_landing_page()
			->build();

		self::assertEquals([
			'landing_page' => $expected,
		], $result->to_array());
	}

	public function landingPageDataProvider()
	{
		yield [
			'',
			ExperienceContext::LANDING_PAGE_NO_PREFERENCE,
		];
		yield [
			ExperienceContext::LANDING_PAGE_LOGIN,
			ExperienceContext::LANDING_PAGE_LOGIN,
		];
	}

	/**
	 * GIVEN a builder with no landing page set
	 * WHEN with_landing_page() is called with an explicit value
	 * THEN the resulting context carries that value, ignoring the merchant setting
	 */
	public function testLandingPageSetsExplicitValue()
	{
		$this->settings->shouldNotReceive('landing_page_enum');

		$result = $this->sut
			->with_landing_page(ExperienceContext::LANDING_PAGE_GUEST_CHECKOUT)
			->build();

		self::assertEquals([
			'landing_page' => ExperienceContext::LANDING_PAGE_GUEST_CHECKOUT,
		], $result->to_array());
	}

	/**
	 * GIVEN a builder that already applied the merchant's current landing page setting
	 * WHEN with_landing_page() is called afterwards with an explicit value
	 * THEN the explicit value overrides the merchant setting
	 */
	public function testLandingPageOverridesCurrentLandingPage()
	{
		$this->settings
			->expects('landing_page_enum')
			->andReturn(ExperienceContext::LANDING_PAGE_LOGIN);

		$result = $this->sut
			->with_current_landing_page()
			->with_landing_page(ExperienceContext::LANDING_PAGE_GUEST_CHECKOUT)
			->build();

		self::assertEquals([
			'landing_page' => ExperienceContext::LANDING_PAGE_GUEST_CHECKOUT,
		], $result->to_array());
	}

	/**
	 * @dataProvider paymentMethodPreferenceDataProvider
	 */
	public function testCurrentPaymentMethodPreference( $value, $expected)
	{
		$this->settings
			->expects('instant_payments_only')
			->andReturn($value);

		$result = $this->sut
			->with_current_payment_method_preference()
			->build();

		self::assertEquals([
			'payment_method_preference' => $expected,
		], $result->to_array());
	}

	public function paymentMethodPreferenceDataProvider()
	{
		yield [
			'',
			ExperienceContext::PAYMENT_METHOD_UNRESTRICTED,
		];
		yield [
			'yes',
			ExperienceContext::PAYMENT_METHOD_IMMEDIATE_PAYMENT_REQUIRED,
		];
	}

	/**
	 * @dataProvider contactPreferenceDataProvider
	 */
	public function testContactPreference($preference) {
		$result = $this->sut
			->with_contact_preference($preference)
			->build();

		self::assertEquals([
			'contact_preference' => $preference,
		], $result->to_array());
	}

	public function contactPreferenceDataProvider()
	{
		yield [
			ExperienceContext::CONTACT_PREFERENCE_NO_CONTACT_INFO,
		];
		yield [
			ExperienceContext::CONTACT_PREFERENCE_UPDATE_CONTACT_INFO,
		];
	}

	/**
	 * Builds an ExperienceContextBuilder wired with a ReturnUrlSecret double.
	 *
	 * @param \Mockery\MockInterface $return_url_secret Double for ApiClient\Helper\ReturnUrlSecret.
	 */
	private function create_sut_with_return_url_secret($return_url_secret): ExperienceContextBuilder
	{
		return new ExperienceContextBuilder(
			$this->settings,
			$this->shipping_callback_url_factory,
			$return_url_secret
		);
	}

	/**
	 * GIVEN a pending return-url secret issued by ReturnUrlSecret::issue_pending()
	 * WHEN with_endpoint_return_urls() builds the WC-AJAX return URL
	 * THEN the return URL carries a ppcp_return_nonce query argument
	 * AND its value is exactly the secret that was issued
	 *
	 * @scenario The return URL that PayPal redirects the buyer back to must carry
	 *           proof (a single-use secret) that the requester started the flow,
	 *           closing the token-replay gap described in
	 *           bug:wc-gateway:return-url-token-replay.
	 * @covers \WooCommerce\PayPalCommerce\ApiClient\Factory\ExperienceContextBuilder::with_endpoint_return_urls
	 */
	public function test_endpoint_return_url_carries_the_issued_pending_nonce(): void
	{
		// Arrange
		$issued_secret = 'pending-secret-2f9b6c1a';

		$return_url_secret = Mockery::mock( \WooCommerce\PayPalCommerce\ApiClient\Helper\ReturnUrlSecret::class );
		$return_url_secret->allows( 'issue_pending' )->andReturn( $issued_secret );

		expect( 'home_url' )->andReturn( 'https://example.com/wc-ajax/ppc-return-url' );
		expect( 'wc_get_checkout_url' )->andReturn( 'https://example.com/checkout' );
		expect( 'add_query_arg' )->andReturnUsing( function ( $key, $value, $url ) {
			$separator = strpos( $url, '?' ) === false ? '?' : '&';
			return $url . $separator . $key . '=' . $value;
		} );

		$sut = $this->create_sut_with_return_url_secret( $return_url_secret );

		// When
		$result = $sut->with_endpoint_return_urls()->build();
		$return_url = $result->to_array()['return_url'] ?? '';

		// Then
		$query = [];
		parse_str( (string) parse_url( $return_url, PHP_URL_QUERY ), $query );

		self::assertSame( $issued_secret, $query['ppcp_return_nonce'] ?? null );
	}

	/**
	 * GIVEN a builder that already issued a pending endpoint-return-url nonce
	 * WHEN with_custom_return_url() overrides the return URL later in the chain
	 * THEN the resulting ExperienceContext return_url is exactly the custom URL,
	 *      without a ppcp_return_nonce query argument
	 * AND the previously issued pending secret is retracted via discard_pending()
	 *
	 * @scenario A caller that starts building an endpoint return URL but then
	 *           overrides it with a custom return URL must not leave a pending
	 *           secret dangling; ReturnUrlSecret::bind() would otherwise persist an
	 *           orphaned nonce that no return URL ever carries.
	 * @covers \WooCommerce\PayPalCommerce\ApiClient\Factory\ExperienceContextBuilder::with_custom_return_url
	 */
	public function test_custom_return_url_retracts_the_pending_endpoint_nonce(): void
	{
		// Arrange
		$issued_secret = 'pending-secret-to-retract';

		$return_url_secret = Mockery::mock( \WooCommerce\PayPalCommerce\ApiClient\Helper\ReturnUrlSecret::class );
		$return_url_secret->allows( 'issue_pending' )->andReturn( $issued_secret );
		$return_url_secret->expects( 'discard_pending' )->once()->with( $issued_secret );

		expect( 'home_url' )->andReturn( 'https://example.com/wc-ajax/ppc-return-url' );
		expect( 'wc_get_checkout_url' )->andReturn( 'https://example.com/checkout' );
		expect( 'add_query_arg' )->andReturnUsing( function ( $key, $value, $url ) {
			$separator = strpos( $url, '?' ) === false ? '?' : '&';
			return $url . $separator . $key . '=' . $value;
		} );

		$sut = new ExperienceContextBuilder(
			$this->settings,
			$this->shipping_callback_url_factory,
			$return_url_secret
		);

		// When
		$result = $sut
			->with_endpoint_return_urls()
			->with_custom_return_url( 'https://example.com/custom' )
			->build();

		// Then
		self::assertSame( 'https://example.com/custom', $result->to_array()['return_url'] ?? null );
	}

	/**
	 * GIVEN the exact chain that CreateOrderEndpoint::create_paypal_order() builds,
	 *       where with_default_paypal_config() calls with_endpoint_return_urls()
	 *       internally and with_custom_return_url() comes two clones later
	 * WHEN the experience context is built
	 * THEN discard_pending() is called with the secret that was issued internally
	 * AND the return_url is the custom URL, carrying no ppcp_return_nonce
	 *
	 * @scenario This is the production call site of the discard branch. It is asserted
	 *           through the real chain, and not through a hand-built one, because the
	 *           pending secret is set inside with_default_paypal_config() and survives
	 *           the intervening clones.
	 * @covers \WooCommerce\PayPalCommerce\ApiClient\Factory\ExperienceContextBuilder::with_custom_return_url
	 */
	public function test_create_order_endpoint_chain_retracts_the_pending_endpoint_nonce(): void
	{
		// Arrange
		$issued_secret = 'pending-secret-from-default-config';

		$return_url_secret = Mockery::mock( \WooCommerce\PayPalCommerce\ApiClient\Helper\ReturnUrlSecret::class );
		$return_url_secret->allows( 'issue_pending' )->andReturn( $issued_secret );
		$return_url_secret->expects( 'discard_pending' )->once()->with( $issued_secret );

		$this->settings->allows( 'brand_name' )->andReturn( 'Shop' );
		$this->settings->allows( 'landing_page_enum' )->andReturn( '' );
		$this->settings->allows( 'instant_payments_only' )->andReturn( false );

		expect( 'get_user_locale' )->andReturn( 'de-DE' );
		expect( 'home_url' )->andReturn( 'https://example.com/wc-ajax/ppc-return-url' );
		expect( 'wc_get_checkout_url' )->andReturn( 'https://example.com/checkout' );
		expect( 'add_query_arg' )->andReturnUsing( function ( $key, $value, $url ) {
			$separator = strpos( $url, '?' ) === false ? '?' : '&';
			return $url . $separator . $key . '=' . $value;
		} );

		$sut = new ExperienceContextBuilder(
			$this->settings,
			$this->shipping_callback_url_factory,
			$return_url_secret
		);

		// When
		$result = $sut
			->with_default_paypal_config()
			->with_contact_preference( null )
			->with_custom_return_url( 'https://example.com/cart' )
			->build();

		// Then
		self::assertSame( 'https://example.com/cart', $result->to_array()['return_url'] ?? null );
	}

	/**
	 * GIVEN a site installed in a subdirectory, where WC's AJAX endpoint already includes "/shop"
	 * WHEN with_endpoint_return_urls() builds the return URL sent to PayPal
	 * THEN the subdirectory appears exactly once in the return URL
	 */
	public function test_endpoint_return_url_does_not_repeat_the_subdirectory_of_the_site(): void
	{
		\WC_Ajax::$home_path = '/shop';

		$return_url_secret = Mockery::mock( \WooCommerce\PayPalCommerce\ApiClient\Helper\ReturnUrlSecret::class );
		$return_url_secret->allows( 'issue_pending' )->andReturn( 'pending-secret' );

		when( 'home_url' )->justReturn( 'https://example.com/shop' );
		when( 'wc_get_checkout_url' )->justReturn( 'https://example.com/shop/checkout' );
		when( 'add_query_arg' )->alias( function ( $key, $value, $url ) {
			$separator = strpos( $url, '?' ) === false ? '?' : '&';
			return $url . $separator . $key . '=' . $value;
		} );

		$result = $this->create_sut_with_return_url_secret( $return_url_secret )
			->with_endpoint_return_urls()
			->build();

		$return_url = $result->to_array()['return_url'] ?? '';
		self::assertStringStartsWith( 'https://example.com/shop/?wc-ajax=ppc-return-url', $return_url );
		self::assertSame( 1, substr_count( $return_url, '/shop/?wc-ajax=' ) );
	}
}
