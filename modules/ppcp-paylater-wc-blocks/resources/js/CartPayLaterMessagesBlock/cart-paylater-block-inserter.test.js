const CART_BLOCK = 'woocommerce-paypal-payments/cart-paylater-messages';
const FILTER_NAMESPACE =
	'woocommerce-paypal-payments/modify-cart-paylater-messages';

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

const getRegisteredFilter = ( wp ) => {
	const call = wp.hooks.addFilter.mock.calls.find(
		( [ hook, namespace ] ) =>
			hook === 'blocks.registerBlockType' &&
			namespace === FILTER_NAMESPACE
	);
	return call?.[ 2 ];
};

const baseSettings = () => ( {
	title: 'Cart messages',
	attributes: {
		ppcpId: { type: 'string' },
		lock: {
			type: 'object',
			default: { move: false, remove: true },
		},
	},
} );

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

	describe( 'blocks.registerBlockType filter', () => {
		test.each( [
			[ 'enabled ("1")', '1' ],
			[ 'disabled ("")', '' ],
			[ 'undefined', undefined ],
		] )(
			'is added when the localized placement setting is %s',
			( _label, placementEnabled ) => {
				const wp = loadInserter( { placementEnabled } );

				expect( getRegisteredFilter( wp ) ).toEqual(
					expect.any( Function )
				);
			}
		);

		test( 'makes the cart pay later block removable', () => {
			const filter = getRegisteredFilter( loadInserter() );

			const result = filter( baseSettings(), CART_BLOCK );

			expect( result.attributes.lock.default.remove ).toBe( false );
		} );
	} );
} );
