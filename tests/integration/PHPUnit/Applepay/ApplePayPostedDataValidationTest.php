<?php
declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\Tests\Integration\Applepay;

use Mockery;
use ReflectionMethod;
use WP_Error;
use WooCommerce\PayPalCommerce\Applepay\Assets\ApplePayButton;
use WooCommerce\PayPalCommerce\Applepay\Assets\ApplePayDataObjectHttp;
use WooCommerce\PayPalCommerce\Tests\Integration\IntegrationMockedTestCase;
use WooCommerce\PayPalCommerce\Tests\Integration\Traits\CreatesUsShippingZone;

class ApplePayPostedDataValidationTest extends IntegrationMockedTestCase
{
	use CreatesUsShippingZone;

	/** @var array<string, mixed> */
	private $original_post = array();

	public function setUp(): void
	{
		parent::setUp();

		$this->original_post = $_POST;
		$_POST = array();

		$this->bootstrapModule();
		$this->create_us_shipping_zone();

		$this->cart()->empty_cart();
		$this->cart()->add_to_cart( wc_get_product_id_by_sku( 'DUMMY_SIMPLE_SKU_01' ), 1 );
	}

	public function tearDown(): void
	{
		$this->cart()->empty_cart();
		$this->remove_us_shipping_zone();
		$_POST = $this->original_post;

		parent::tearDown();
	}

	/**
	 * GIVEN a shippable cart and an Apple Pay request whose shipping contact has the unknown country code "USA"
	 * WHEN WooCommerce builds and validates the checkout data with the Apple Pay filter applied
	 * THEN the shipping country is rejected as not a valid country code
	 */
	public function test_unknown_shipping_country_is_rejected_when_shipping_method_is_posted(): void
	{
		$this->register_apple_pay_filter(
			$this->us_contact(),
			$this->us_contact( array( 'country' => 'USA' ) ),
			array( 'identifier' => 'flat_rate:1' )
		);

		$data   = $this->checkout_data();
		$errors = $this->validate_posted_data( $data );

		$this->assertContains(
			"'USA' is not a valid country code.",
			$errors->get_error_messages( 'shipping_country_validation' )
		);
	}

	/**
	 * GIVEN a shippable cart and an Apple Pay request with a valid US shipping contact
	 * WHEN WooCommerce builds and validates the checkout data with the Apple Pay filter applied
	 * THEN there are no validation errors
	 * AND the shipping country is US
	 */
	public function test_valid_shipping_contact_passes_validation_when_shipping_method_is_posted(): void
	{
		$this->register_apple_pay_filter(
			$this->us_contact(),
			$this->us_contact( array( 'city' => 'Austin', 'state' => 'TX', 'postcode' => '73301' ) ),
			array( 'identifier' => 'flat_rate:1' )
		);

		$data   = $this->checkout_data();
		$errors = $this->validate_posted_data( $data );

		$this->assertSame( array(), $errors->get_error_messages() );
		$this->assertSame( 'US', $data['shipping_country'] );
		$this->assertSame( 'Austin', $data['shipping_city'] );
	}

	/**
	 * GIVEN a shippable cart, a raw posted Toronto billing address without province and a valid Apple Pay billing contact
	 * WHEN no shipping method is posted and WooCommerce builds and validates the checkout data
	 * THEN the shipping fields equal the validated Apple Pay billing contact, not the raw posted address
	 * AND the shipping fieldset is not flagged as separate
	 */
	public function test_shipping_fields_mirror_apple_pay_billing_contact_when_no_shipping_method_is_posted(): void
	{
		$_POST = array(
			'billing_country'  => 'CA',
			'billing_city'     => 'Toronto',
			'billing_state'    => '',
			'billing_address_1' => '1 Queen St',
			'billing_postcode' => 'M5H 2N2',
		);

		$this->register_apple_pay_filter(
			$this->us_contact(),
			$this->us_contact( array( 'country' => 'USA' ) ),
			array()
		);

		$data   = $this->checkout_data();
		$errors = $this->validate_posted_data( $data );

		$this->assertSame( array(), $errors->get_error_messages() );
		$this->assertFalse( $data['ship_to_different_address'] );
		$this->assertSame( 'US', $data['shipping_country'] );
		$this->assertSame( 'Los Angeles', $data['shipping_city'] );
		$this->assertSame( 'CA', $data['shipping_state'] );
		$this->assertSame( '90001', $data['shipping_postcode'] );
		$this->assertSame( '1 Main St', $data['shipping_address_1'] );
	}

	/**
	 * @param array<string, string> $overrides
	 * @return array<string, string>
	 */
	private function us_contact( array $overrides = array() ): array
	{
		return array_merge(
			array(
				'first_name' => 'Jane',
				'last_name'  => 'Doe',
				'company'    => '',
				'country'    => 'US',
				'address_1'  => '1 Main St',
				'address_2'  => '',
				'city'       => 'Los Angeles',
				'state'      => 'CA',
				'postcode'   => '90001',
				'email'      => 'jane@example.com',
				'phone'      => '5551234567',
			),
			$overrides
		);
	}

	/**
	 * @param array<string, string> $billing
	 * @param array<string, string> $shipping
	 * @param array<string, string> $shipping_method
	 */
	private function register_apple_pay_filter( array $billing, array $shipping, array $shipping_method ): void
	{
		$request = Mockery::mock( ApplePayDataObjectHttp::class );
		$request->allows( 'billing_address' )->andReturn( $billing );
		$request->allows( 'shipping_address' )->andReturn( $shipping );
		$request->allows( 'shipping_method' )->andReturn( $shipping_method );

		$button = $this->getContainer()->get( 'applepay.button' );
		$this->assertInstanceOf( ApplePayButton::class, $button );

		$method = new ReflectionMethod( ApplePayButton::class, 'update_posted_data' );
		$method->setAccessible( true );
		$method->invoke( $button, $request );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function checkout_data(): array
	{
		return WC()->checkout()->get_posted_data();
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function validate_posted_data( array &$data ): WP_Error
	{
		$errors = new WP_Error();

		$method = new ReflectionMethod( WC()->checkout(), 'validate_posted_data' );
		$method->setAccessible( true );
		$method->invokeArgs( WC()->checkout(), array( &$data, &$errors ) );

		return $errors;
	}
}
