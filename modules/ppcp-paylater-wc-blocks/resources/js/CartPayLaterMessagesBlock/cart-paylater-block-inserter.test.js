const mockWp = () => ( {
	blocks: { createBlock: jest.fn() },
	data: {
		select: jest.fn( () => ( { getBlocks: () => [] } ) ),
		dispatch: jest.fn(),
		subscribe: jest.fn(),
	},
	hooks: { addFilter: jest.fn() },
} );

const loadInserter = ( { placementEnabled } = {} ) => {
	window.wp = mockWp();
	if ( placementEnabled === undefined ) {
		delete window.PcpCartPayLaterBlockInserter;
	} else {
		window.PcpCartPayLaterBlockInserter = { placementEnabled };
	}

	jest.isolateModules( () => {
		require( './cart-paylater-block-inserter' );
	} );

	return window.wp;
};

describe( 'cart-paylater-block-inserter', () => {
	let originalWp;

	beforeEach( () => {
		originalWp = window.wp;
	} );

	afterEach( () => {
		window.wp = originalWp;
		delete window.PcpCartPayLaterBlockInserter;
	} );

	test.each( [
		[ 'enabled ("1")', '1' ],
		[ 'disabled ("")', '' ],
	] )(
		'loads without a lodash global when the placement setting is %s',
		( _label, placementEnabled ) => {
			delete window.lodash;

			expect( () => loadInserter( { placementEnabled } ) ).not.toThrow();
		}
	);
} );
