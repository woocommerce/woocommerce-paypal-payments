import { splitFullName, splitShippingName } from './name';

describe( 'splitFullName()', () => {
	test.each( [
		[ 'John Doe', [ 'John', 'Doe' ] ],
		[ 'Cher', [ 'Cher', '' ] ],
		[ '', [ '', '' ] ],
		[ '   ', [ '', '' ] ],
		[ ' John Doe ', [ 'John', 'Doe' ] ],
		[ 'John  Doe', [ 'John', 'Doe' ] ],
	] )( '%j splits into %j', ( fullName, expected ) => {
		expect( splitFullName( fullName ) ).toEqual( expected );
	} );

	test( 'a three-word name keeps the middle name with the given name and takes only the last word as the surname', () => {
		expect( splitFullName( 'John Fitzgerald Kennedy' ) ).toEqual( [
			'John Fitzgerald',
			'Kennedy',
		] );
	} );

	test( 'mixed and repeated whitespace collapses and the given name rejoins with single spaces', () => {
		expect( splitFullName( 'John\t Fitzgerald   Kennedy' ) ).toEqual( [
			'John Fitzgerald',
			'Kennedy',
		] );
	} );

	test.each( [ [ 'John\tDoe' ], [ 'John\nDoe' ] ] )(
		'a tab or newline (%j) separates names just like a space does',
		( fullName ) => {
			expect( splitFullName( fullName ) ).toEqual( [ 'John', 'Doe' ] );
		}
	);

	test.each( [
		[ 'Anne-Marie Dupont', [ 'Anne-Marie', 'Dupont' ] ],
		[ "Sinead O'Connor", [ 'Sinead', "O'Connor" ] ],
		[ "Marco D'Angelo", [ 'Marco', "D'Angelo" ] ],
		[ 'Björn Müller', [ 'Björn', 'Müller' ] ],
		[ 'José Silva', [ 'José', 'Silva' ] ],
	] )(
		'special characters inside a token survive untouched: %j splits into %j',
		( fullName, expected ) => {
			expect( splitFullName( fullName ) ).toEqual( expected );
		}
	);

	test( 'a non-breaking space (U+00A0) separates names just like a regular space does', () => {
		expect( splitFullName( 'John\u00A0Doe' ) ).toEqual( [ 'John', 'Doe' ] );
	} );

	describe( 'known limitation of the last-token rule', () => {
		// Multi-token surnames are misidentified because only the last word is
		// treated as the surname. This is the accepted trade-off of the rule,
		// documented here rather than treated as a bug to fix.
		test.each( [
			[ 'Jan van der Berg', [ 'Jan van der', 'Berg' ] ],
			[ 'José García Pérez', [ 'José García', 'Pérez' ] ],
			[ 'John Van Doe', [ 'John Van', 'Doe' ] ],
		] )( '%j splits into %j', ( fullName, expected ) => {
			expect( splitFullName( fullName ) ).toEqual( expected );
		} );
	} );

	test( 'throws when given a non-string argument', () => {
		// This is why both call sites guard non-string input before calling.
		expect( () => splitFullName( undefined ) ).toThrow();
	} );
} );

describe( 'splitShippingName()', () => {
	const payerName = { given_name: 'Mary Ann', surname: 'van der Berg' };

	test( 'returns the payer name parts when the recipient is the payer, even for a multi-word surname', () => {
		expect(
			splitShippingName( 'Mary Ann van der Berg', payerName )
		).toEqual( [ 'Mary Ann', 'van der Berg' ] );
	} );

	test.each( [
		[ 'upper case', 'MARY ANN VAN DER BERG' ],
		[ 'extra spaces', '  Mary   Ann  van der   Berg ' ],
		[ 'tabs', 'Mary\tAnn\tvan der Berg' ],
		[ 'non-breaking spaces', 'Mary Ann van der Berg' ],
	] )(
		'matches the payer ignoring differences in %s and keeps the payer spelling',
		( _label, fullName ) => {
			expect( splitShippingName( fullName, payerName ) ).toEqual( [
				'Mary Ann',
				'van der Berg',
			] );
		}
	);

	test( 'trims and collapses whitespace in the payer name parts it returns', () => {
		expect(
			splitShippingName( 'Mary Ann Smith', {
				given_name: ' Mary  Ann ',
				surname: 'Smith ',
			} )
		).toEqual( [ 'Mary Ann', 'Smith' ] );
	} );

	test( 'falls back to the last-word split when the recipient differs from the payer', () => {
		expect(
			splitShippingName( 'John Fitzgerald Kennedy', {
				given_name: 'Jane',
				surname: 'Doe',
			} )
		).toEqual( [ 'John Fitzgerald', 'Kennedy' ] );
	} );

	test.each( [ [ undefined ], [ null ] ] )(
		'falls back to the last-word split when the payer name is %s',
		( payer ) => {
			expect( splitShippingName( 'Jan van der Berg', payer ) ).toEqual( [
				'Jan van der',
				'Berg',
			] );
		}
	);

	test.each( [ [ '' ], [ '   ' ] ] )(
		'returns empty parts for the blank full name %j when the payer has empty names',
		( fullName ) => {
			expect(
				splitShippingName( fullName, { given_name: '', surname: '' } )
			).toEqual( [ '', '' ] );
		}
	);

	test( 'defaults a missing payer surname to an empty string', () => {
		expect( splitShippingName( 'Cher', { given_name: 'Cher' } ) ).toEqual( [
			'Cher',
			'',
		] );
	} );
} );
