<?php
declare( strict_types = 1 );

namespace WooCommerce\PayPalCommerce\OrderEndpoints\Helper;

use WooCommerce\PayPalCommerce\ApiClient\Entity\PayerName;
use WooCommerce\PayPalCommerce\TestCase;

/**
 * The split() cases match those in modules/ppcp-sdk-v6/resources/js/utils/name.test.js;
 * change both when the rule changes.
 */
class ShippingNameSplitterTest extends TestCase {

	/**
	 * GIVEN a shipping recipient name as PayPal returns it
	 * WHEN the name is split
	 * THEN the last word is the last name and the remaining words are the first name
	 * AND whitespace of any kind between words is collapsed to single spaces
	 * AND special characters inside a word are kept untouched
	 *
	 * @dataProvider split_provider
	 */
	public function test_split_separates_last_word_from_the_rest( string $full_name, array $expected ): void {
		$sut = new ShippingNameSplitter();

		$this->assertSame( $expected, $sut->split( $full_name ) );
	}

	public function split_provider(): array {
		return array(
			'two words'                                 => array( 'John Doe', array( 'John', 'Doe' ) ),
			'another two words'                         => array( 'Max Mustermann', array( 'Max', 'Mustermann' ) ),
			'a single word has no last name'            => array( 'Cher', array( 'Cher', '' ) ),
			'empty string'                              => array( '', array( '', '' ) ),
			'whitespace only'                           => array( '   ', array( '', '' ) ),
			'surrounding whitespace is trimmed'         => array( ' John Doe ', array( 'John', 'Doe' ) ),
			'repeated spaces collapse'                  => array( 'John  Doe', array( 'John', 'Doe' ) ),
			'middle name stays with the first name'     => array( 'John Fitzgerald Kennedy', array( 'John Fitzgerald', 'Kennedy' ) ),
			'mixed whitespace rejoins with one space'   => array( "John\t Fitzgerald   Kennedy", array( 'John Fitzgerald', 'Kennedy' ) ),
			'tab separates names'                       => array( "John\tDoe", array( 'John', 'Doe' ) ),
			'newline separates names'                   => array( "John\nDoe", array( 'John', 'Doe' ) ),
			'non-breaking space separates names'        => array( "John\u{00A0}Doe", array( 'John', 'Doe' ) ),
			'ideographic space separates names'         => array( "John\u{3000}Doe", array( 'John', 'Doe' ) ),
			'zero width no-break space separates names' => array( "John\u{FEFF}Doe", array( 'John', 'Doe' ) ),
			'hyphenated first name'                     => array( 'Anne-Marie Dupont', array( 'Anne-Marie', 'Dupont' ) ),
			'apostrophe in last name'                   => array( "Sinead O'Connor", array( 'Sinead', "O'Connor" ) ),
			'apostrophe in another last name'           => array( "Marco D'Angelo", array( 'Marco', "D'Angelo" ) ),
			'umlauts'                                   => array( 'Björn Müller', array( 'Björn', 'Müller' ) ),
			'accents'                                   => array( 'José Silva', array( 'José', 'Silva' ) ),
			'multi-word surname is split on the last word (known limitation)' => array( 'Jan van der Berg', array( 'Jan van der', 'Berg' ) ),
			'double surname is split on the last word (known limitation)'     => array( 'José García Pérez', array( 'José García', 'Pérez' ) ),
			'surname prefix is split on the last word (known limitation)'     => array( 'John Van Doe', array( 'John Van', 'Doe' ) ),
		);
	}

	/**
	 * GIVEN a PayPal payer with a name
	 * AND a shipping recipient name that is, or is not, the payer
	 * WHEN the name is split for the payer
	 * THEN the payer's own given name and surname are used when the recipient is the payer,
	 *      ignoring case and whitespace differences
	 * AND the plain split is used otherwise
	 *
	 * @dataProvider split_for_payer_provider
	 */
	public function test_split_for_payer_uses_payer_name_only_when_recipient_is_the_payer(
		string $full_name,
		?PayerName $payer_name,
		array $expected
	): void {
		$sut = new ShippingNameSplitter();

		$this->assertSame( $expected, $sut->split_for_payer( $full_name, $payer_name ) );
	}

	public function split_for_payer_provider(): array {
		$payer = new PayerName( 'Mary Ann', 'van der Berg' );

		return array(
			'recipient is the payer keeps the payer parts'    => array( 'Mary Ann van der Berg', $payer, array( 'Mary Ann', 'van der Berg' ) ),
			'case and whitespace differences still match'     => array( 'mary ann  VAN DER BERG', $payer, array( 'Mary Ann', 'van der Berg' ) ),
			'different recipient is split'                    => array( 'John Fitzgerald Kennedy', $payer, array( 'John Fitzgerald', 'Kennedy' ) ),
			'no payer name is split'                          => array( 'Mary Ann van der Berg', null, array( 'Mary Ann van der', 'Berg' ) ),
			'empty name does not match an empty payer'        => array( '', new PayerName( '', '' ), array( '', '' ) ),
		);
	}

	/**
	 * GIVEN a PayPal payer whose stored given name and surname carry extra whitespace
	 * AND a shipping recipient name that is the payer
	 * WHEN the name is split for the payer
	 * THEN the payer's given name and surname are returned trimmed
	 * AND whitespace runs inside them are collapsed to a single space
	 */
	public function test_split_for_payer_cleans_whitespace_in_the_payer_name_parts(): void {
		$sut   = new ShippingNameSplitter();
		$payer = new PayerName( ' Mary  Ann ', 'Smith ' );

		$this->assertSame( array( 'Mary Ann', 'Smith' ), $sut->split_for_payer( 'Mary Ann Smith', $payer ) );
	}
}
