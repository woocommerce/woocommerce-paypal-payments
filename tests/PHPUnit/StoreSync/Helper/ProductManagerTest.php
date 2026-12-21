<?php
declare( strict_types = 1 );

namespace WooCommerce\PayPalCommerce\StoreSync\Helper;

use Mockery;
use WC_Product;
use WooCommerce\PayPalCommerce\StoreSync\Config\StoreCurrencyValue;
use WooCommerce\PayPalCommerce\TestCase;
use function Brain\Monkey\Filters\expectApplied;
use function Brain\Monkey\Functions\when;

/**
 * @covers \WooCommerce\PayPalCommerce\StoreSync\Helper\ProductManager
 */
class ProductManagerTest extends TestCase {

	private ProductManager $testee;

	private array $strip_tags_inputs = array();

	public function setUp(): void {
		parent::setUp();

		$this->strip_tags_inputs = array();
		when( 'wp_strip_all_tags' )->alias(
			function ( $text ): string {
				$this->strip_tags_inputs[] = $text;

				return strip_tags( $text );
			}
		);

		$this->testee = new ProductManager( Mockery::mock( StoreCurrencyValue::class ) );
	}

	private function create_product_with_description( string $description ): WC_Product {
		$product = Mockery::mock( WC_Product::class );
		$product->allows( 'get_description' )->andReturn( $description );

		return $product;
	}

	/**
	 * GIVEN a product whose description holds no visible text
	 * WHEN the description is prepared for ingestion
	 * THEN it is an empty string, so the product is treated as having no description
	 *
	 * @dataProvider invisible_description_provider
	 */
	public function test_get_product_description_returns_empty_string_when_description_has_no_visible_text( string $description ): void {
		$product = $this->create_product_with_description( $description );

		$this->assertSame( '', $this->testee->get_product_description( $product ) );
	}

	public function invisible_description_provider(): array {
		return array(
			'paragraph with only a non-breaking space' => array( '<p>&nbsp;</p>' ),
			'only an ideographic space (U+3000)'       => array( "\u{3000}" ),
			'only a byte order mark (U+FEFF)'          => array( "\u{FEFF}" ),
		);
	}

	/**
	 * GIVEN a product description and a list of fallback descriptions
	 * WHEN the description is prepared for ingestion
	 * THEN the first candidate with visible text is used
	 * AND candidates without visible text are skipped
	 * AND the result is empty when no candidate has visible text
	 *
	 * @dataProvider description_fallback_provider
	 */
	public function test_get_product_description_uses_first_candidate_with_visible_text( string $description, array $fallbacks, string $expected ): void {
		$product = $this->create_product_with_description( $description );

		$this->assertSame( $expected, $this->testee->get_product_description( $product, ...$fallbacks ) );
	}

	public function description_fallback_provider(): array {
		return array(
			'own description wins over fallbacks'      => array( 'Own text', array( 'Fallback text' ), 'Own text' ),
			'non-breaking space falls through'         => array( '&nbsp;', array( 'Fallback text' ), 'Fallback text' ),
			'empty paragraph falls through'            => array( '<p></p>', array( 'Fallback text' ), 'Fallback text' ),
			'first fallback with text wins'            => array( '', array( '', '<p>&nbsp;</p>', 'First text', 'Second text' ), 'First text' ),
			'markup in the winning fallback is removed' => array( '', array( '<p>Fallback <b>text</b></p>' ), 'Fallback text' ),
			'all candidates blank gives empty string'  => array( '&nbsp;', array( '<p></p>', '' ), '' ),
		);
	}

	/**
	 * GIVEN a product description with typographic characters
	 * WHEN the description is prepared for ingestion
	 * THEN the characters stay unchanged
	 */
	public function test_get_product_description_keeps_typographic_characters(): void {
		$description = 'Caf' . "\u{E9}" . ' ' . "\u{2014}" . ' ' . "\u{201C}" . 'fresh' . "\u{201D}";
		$product     = $this->create_product_with_description( $description );

		$this->assertSame( $description, $this->testee->get_product_description( $product ) );
	}

	/**
	 * GIVEN a filter that replaces the description with whitespace only
	 * WHEN the description is prepared for ingestion
	 * THEN it is an empty string
	 */
	public function test_get_product_description_returns_empty_string_when_filter_returns_only_whitespace(): void {
		$product = $this->create_product_with_description( 'Real description' );

		expectApplied( 'woocommerce_paypal_payments_store_sync_item_description' )
			->once()
			->andReturn( " \u{A0}\u{3000} \n" );

		$this->assertSame( '', $this->testee->get_product_description( $product ) );
	}

	private function create_product_with_id( int $id ): WC_Product {
		$product = Mockery::mock( WC_Product::class );
		$product->allows( 'get_id' )->andReturn( $id );

		return $product;
	}

	/**
	 * GIVEN a product assigned to categories rendered by WooCommerce as HTML links
	 * WHEN the product type is requested
	 * THEN it is the plain category text with entities decoded and whitespace collapsed
	 */
	public function test_get_product_type_returns_plain_text_of_category_list(): void {
		$product = $this->create_product_with_id( 42 );

		when( 'wc_get_product_category_list' )->justReturn(
			"  <a href=\"/c/a\" rel=\"tag\">Home &amp;\n  Garden</a>,\n\t<a href=\"/c/b\" rel=\"tag\">Tools</a>  "
		);

		$this->assertSame( 'Home & Garden, Tools', $this->testee->get_product_type( $product ) );
	}

	/**
	 * GIVEN WooCommerce cannot return a category list for the product
	 * WHEN the product type is requested
	 * THEN it is an empty string
	 * AND tag stripping only ever receives a string
	 *
	 * @dataProvider unusable_category_list_provider
	 *
	 * @param mixed $category_list
	 */
	public function test_get_product_type_returns_empty_string_when_category_list_is_not_a_string( $category_list ): void {
		$product = $this->create_product_with_id( 42 );

		when( 'wc_get_product_category_list' )->justReturn( $category_list );

		$this->assertSame( '', $this->testee->get_product_type( $product ) );
		$this->assertSame( array( '' ), $this->strip_tags_inputs );
	}

	public function unusable_category_list_provider(): array {
		return array(
			'product has no categories'     => array( false ),
			'category taxonomy is missing'  => array( new \WP_Error( 'invalid_taxonomy', 'Invalid taxonomy.' ) ),
		);
	}

	/**
	 * GIVEN a filter that overrides the product type
	 * WHEN the product type is requested
	 * THEN the filter receives the computed text and the product
	 * AND the filtered value is returned
	 */
	public function test_get_product_type_returns_value_from_filter(): void {
		$product = $this->create_product_with_id( 42 );

		when( 'wc_get_product_category_list' )->justReturn( '<a href="/c/a">Gadgets</a>' );

		expectApplied( 'woocommerce_paypal_payments_store_sync_item_product_type' )
			->once()
			->with( 'Gadgets', $product )
			->andReturn( 'Custom type' );

		$this->assertSame( 'Custom type', $this->testee->get_product_type( $product ) );
	}
}
