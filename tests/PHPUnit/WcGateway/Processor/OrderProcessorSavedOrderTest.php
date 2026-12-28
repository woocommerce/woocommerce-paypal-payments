<?php
declare( strict_types=1 );

namespace WooCommerce\PayPalCommerce\WcGateway\Processor;

use DomainException;
use Mockery;
use Psr\Log\LoggerInterface;
use WC_Order;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\OrderEndpoint;
use WooCommerce\PayPalCommerce\ApiClient\Entity\ExperienceContext;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Order;
use WooCommerce\PayPalCommerce\ApiClient\Entity\OrderStatus;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Payer;
use WooCommerce\PayPalCommerce\ApiClient\Entity\PaymentSource;
use WooCommerce\PayPalCommerce\ApiClient\Entity\PurchaseUnit;
use WooCommerce\PayPalCommerce\ApiClient\Exception\RuntimeException;
use WooCommerce\PayPalCommerce\ApiClient\Factory\ExperienceContextBuilder;
use WooCommerce\PayPalCommerce\ApiClient\Factory\OrderFactory;
use WooCommerce\PayPalCommerce\ApiClient\Factory\PayerFactory;
use WooCommerce\PayPalCommerce\ApiClient\Factory\PurchaseUnitFactory;
use WooCommerce\PayPalCommerce\ApiClient\Factory\ShippingPreferenceFactory;
use WooCommerce\PayPalCommerce\ApiClient\Helper\OrderHelper;
use WooCommerce\PayPalCommerce\ApiClient\Helper\PayPalOrderLock;
use WooCommerce\PayPalCommerce\Button\Helper\ThreeDSecure;
use WooCommerce\PayPalCommerce\Session\SessionHandler;
use WooCommerce\PayPalCommerce\Settings\Data\SettingsProvider;
use WooCommerce\PayPalCommerce\TestCase;
use WooCommerce\PayPalCommerce\WcGateway\Exception\PayPalOrderMissingException;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\CreditCardGateway;
use WooCommerce\PayPalCommerce\WcGateway\Gateway\PayPalGateway;
use WooCommerce\PayPalCommerce\WcGateway\Helper\Environment;
use WooCommerce\PayPalCommerce\WcSubscriptions\Helper\SubscriptionHelper;
use function Brain\Monkey\Functions\when;

/**
 * The PayPal order that OrderProcessor saves in the WC order before the buyer goes to PayPal.
 */
class OrderProcessorSavedOrderTest extends TestCase {

	private const PAYPAL_ID = 'PP-1';

	/**
	 * The meta data of the WC order, and what of it was saved.
	 *
	 * @var array<string, mixed>
	 */
	private array $meta  = array();
	private array $saved = array();

	private $order_endpoint;
	private $paypal_order_lock;
	private $session_handler;

	public function setUp(): void {
		parent::setUp();

		when( 'wc_get_is_paid_statuses' )->justReturn( array( 'processing', 'completed' ) );
		when( 'wc_clean' )->returnArg();

		$this->meta              = array();
		$this->saved             = array();
		$this->order_endpoint    = Mockery::mock( OrderEndpoint::class );
		$this->paypal_order_lock = Mockery::mock( PayPalOrderLock::class );
		$this->session_handler   = Mockery::mock( SessionHandler::class );
	}

	/**
	 * GIVEN a WC order without a PayPal order
	 * WHEN a PayPal order is created for it
	 * THEN the WC order is saved with the ID of the PayPal order
	 */
	public function test_create_order_saves_the_paypal_order_id_in_the_wc_order(): void {
		$paypal_order = $this->paypal_order( OrderStatus::PAYER_ACTION_REQUIRED, 'paypal' );
		$this->order_endpoint->expects( 'create' )->andReturn( $paypal_order );

		$created = $this->create_processor()->create_order( $this->wc_order() );

		$this->assertSame( $paypal_order, $created );
		$this->assertSame( self::PAYPAL_ID, $this->saved[ PayPalGateway::ORDER_ID_META_KEY ] ?? null );
	}

	public function unapproved_order_provider(): array {
		return array(
			'waits for the payer'    => array( OrderStatus::PAYER_ACTION_REQUIRED, 'paypal' ),
			'created by the buttons' => array( OrderStatus::CREATED, null ),
		);
	}

	/**
	 * GIVEN a WC order with the ID of a PayPal order that the buyer left without approving
	 * AND no PayPal order in the session
	 * WHEN the buyer pays the WC order again
	 * THEN the PayPal order counts as missing, so that the gateway creates a new one
	 *
	 * @dataProvider unapproved_order_provider
	 */
	public function test_saved_order_that_nobody_approved_counts_as_missing( string $status, ?string $source ): void {
		$this->meta[ PayPalGateway::ORDER_ID_META_KEY ] = self::PAYPAL_ID;
		$this->order_endpoint->allows( 'order' )->andReturn( $this->paypal_order( $status, $source ) );
		$this->paypal_order_lock->allows( 'acquire' )->andReturnTrue();
		$this->paypal_order_lock->expects( 'release' )->with( self::PAYPAL_ID );
		$this->session_handler->allows( 'forget_order' );

		$this->expectException( PayPalOrderMissingException::class );

		$this->create_processor()->process( $this->wc_order() );
	}

	/**
	 * GIVEN a PayPal order in the session that the buyer left without approving, for example from the cart page
	 * WHEN the buyer places a WC order with PayPal
	 * THEN the PayPal order counts as missing, so that the gateway creates a new one
	 * AND the session forgets it
	 * AND the WC order does not get its ID
	 *
	 * @dataProvider unapproved_order_provider
	 */
	public function test_session_order_that_nobody_approved_counts_as_missing( string $status, ?string $source ): void {
		$paypal_order = $this->paypal_order( $status, $source );
		$this->session_handler->allows( 'order' )->andReturn( $paypal_order );
		$this->session_handler->expects( 'forget_order' );
		$this->order_endpoint->allows( 'order' )->andReturn( $paypal_order );
		$this->paypal_order_lock->allows( 'acquire' )->andReturnTrue();
		$this->paypal_order_lock->expects( 'release' )->with( self::PAYPAL_ID );

		try {
			$this->create_processor()->process( $this->wc_order() );
			$this->fail( 'The payment was processed.' );
		} catch ( PayPalOrderMissingException $exception ) {
			$this->assertArrayNotHasKey( PayPalGateway::ORDER_ID_META_KEY, $this->meta );
		}
	}

	/**
	 * GIVEN a WC order with the ID of a PayPal order that PayPal does not know any more
	 * WHEN the buyer pays the WC order again
	 * THEN the PayPal order counts as missing, so that the gateway creates a new one
	 */
	public function test_saved_order_that_expired_counts_as_missing(): void {
		$this->meta[ PayPalGateway::ORDER_ID_META_KEY ] = self::PAYPAL_ID;
		$this->order_endpoint->allows( 'order' )->andThrow( new RuntimeException( 'Could not retrieve order.', 404 ) );

		$this->expectException( PayPalOrderMissingException::class );

		$this->create_processor()->process( $this->wc_order() );
	}

	/**
	 * GIVEN a WC order with the ID of a PayPal order
	 * AND PayPal does not answer
	 * WHEN the buyer pays the WC order again
	 * THEN no new PayPal order is created, because the buyer may have approved the saved one
	 */
	public function test_saved_order_that_cannot_be_read_does_not_count_as_missing(): void {
		$this->meta[ PayPalGateway::ORDER_ID_META_KEY ] = self::PAYPAL_ID;
		$this->order_endpoint->allows( 'order' )->andThrow( new RuntimeException( 'Could not retrieve order.' ) );

		try {
			$this->create_processor()->process( $this->wc_order() );
			$this->fail( 'The payment was processed.' );
		} catch ( \Exception $exception ) {
			$this->assertNotInstanceOf( PayPalOrderMissingException::class, $exception );
			$this->assertSame( 'Could not retrieve PayPal order.', $exception->getMessage() );
		}
	}

	/**
	 * GIVEN a WC order with the ID of a completed PayPal order that was created for another WC order,
	 * as WooCommerce Subscriptions copies it into a renewal
	 * WHEN the buyer pays the WC order
	 * THEN the PayPal order counts as missing, so that the WC order is not shown as paid
	 */
	public function test_saved_order_of_another_wc_order_counts_as_missing(): void {
		$this->meta[ PayPalGateway::ORDER_ID_META_KEY ] = self::PAYPAL_ID;
		$this->order_endpoint->allows( 'order' )->andReturn( $this->paypal_order( OrderStatus::COMPLETED, 'paypal', '6' ) );

		$this->expectException( PayPalOrderMissingException::class );

		$this->create_processor()->process( $this->wc_order() );
	}

	public function usable_order_provider(): array {
		return array(
			'approved by the buyer'              => array( PayPalGateway::ID, OrderStatus::APPROVED, 'paypal' ),
			'card order on card gateway'         => array( CreditCardGateway::ID, OrderStatus::CREATED, null ),
			'card order on other gateway'        => array( PayPalGateway::ID, OrderStatus::CREATED, 'card' ),
			'wallet order'                       => array( 'ppcp-googlepay', OrderStatus::PAYER_ACTION_REQUIRED, 'google_pay' ),
			'wallet order that is not confirmed' => array( 'ppcp-googlepay', OrderStatus::CREATED, null ),
			'local method, waits for the bank'   => array( PayPalGateway::ID, OrderStatus::PAYER_ACTION_REQUIRED, 'p24' ),
		);
	}

	/**
	 * GIVEN a WC order with the ID of a PayPal order that needs no approval any more
	 * AND no PayPal order in the session
	 * WHEN the WC order is processed, for example by the approval webhook
	 * THEN the saved PayPal order is used
	 *
	 * @dataProvider usable_order_provider
	 */
	public function test_saved_order_that_needs_no_approval_is_used( string $gateway, string $status, ?string $source ): void {
		$paypal_order = $this->paypal_order( $status, $source );
		// The first use of the PayPal order after the checks ends the test.
		$paypal_order->expects( 'intent' )->andThrow( new DomainException( 'The PayPal order is used.' ) );

		$this->meta[ PayPalGateway::ORDER_ID_META_KEY ] = self::PAYPAL_ID;
		$this->order_endpoint->allows( 'order' )->andReturn( $paypal_order );
		$this->paypal_order_lock->allows( 'acquire' )->andReturnTrue();
		$this->paypal_order_lock->allows( 'release' );

		$this->expectException( DomainException::class );

		$this->create_processor()->process( $this->wc_order( $gateway ) );
	}

	/**
	 * GIVEN a WC order for which the buyer left PayPal without approving
	 * AND a PayPal order that the buyer has just approved, posted by the page and not in the session, as Apple Pay does it
	 * WHEN the buyer pays the WC order with it
	 * THEN the posted PayPal order is used, not the saved one
	 */
	public function test_posted_order_of_this_session_goes_before_the_saved_one(): void {
		$left_order = $this->paypal_order( OrderStatus::PAYER_ACTION_REQUIRED, 'paypal' );
		$new_order  = $this->paypal_order( OrderStatus::APPROVED, 'apple_pay', 'pcp_customer_1', 'APPROVED-NOW' );
		$new_order->expects( 'intent' )->andThrow( new DomainException( 'The PayPal order is used.' ) );

		$this->order_endpoint->allows( 'create' )->andReturn( $left_order );
		$this->order_endpoint->allows( 'order' )->with( self::PAYPAL_ID )->andReturn( $left_order );
		$this->order_endpoint->allows( 'order' )->with( 'APPROVED-NOW' )->andReturn( $new_order );
		$this->paypal_order_lock->allows( 'acquire' )->andReturnTrue();
		$this->paypal_order_lock->allows( 'release' );
		$this->session_handler->allows( 'forget_order' );
		$this->session_handler->allows( 'is_created_order' )->with( 'APPROVED-NOW' )->andReturnTrue();

		$processor = $this->create_processor();
		$processor->create_order( $this->wc_order() );

		$this->expectException( DomainException::class );

		$_POST['paypal_order_id'] = 'APPROVED-NOW';
		try {
			$processor->process( $this->wc_order() );
		} finally {
			unset( $_POST['paypal_order_id'] );
		}
	}

	private function create_processor(): OrderProcessor {
		$this->session_handler->allows( 'order' )->andReturnNull()->byDefault();
		$this->session_handler->allows( 'is_created_order' )->andReturnFalse()->byDefault();

		$processing_lock = Mockery::mock( OrderProcessingLock::class );
		$processing_lock->allows( 'acquire' )->andReturnTrue();
		$processing_lock->allows( 'release' );

		$purchase_unit_factory = Mockery::mock( PurchaseUnitFactory::class );
		$purchase_unit_factory->allows( 'from_wc_order' )->andReturn( $this->purchase_unit( '7' ) );

		$shipping_preference_factory = Mockery::mock( ShippingPreferenceFactory::class );
		$shipping_preference_factory->allows( 'from_state' )->andReturn( ExperienceContext::SHIPPING_PREFERENCE_NO_SHIPPING );

		$payer_factory = Mockery::mock( PayerFactory::class );
		$payer_factory->allows( 'from_wc_order' )->andReturn( Mockery::mock( Payer::class ) );

		$experience_context_builder = Mockery::mock( ExperienceContextBuilder::class );
		$experience_context_builder->allows( 'with_default_paypal_config' )->andReturnSelf();
		$experience_context_builder->allows( 'build' )->andReturn( new ExperienceContext() );

		return new OrderProcessor(
			$this->session_handler,
			$this->order_endpoint,
			Mockery::mock( OrderFactory::class ),
			Mockery::mock( ThreeDSecure::class ),
			Mockery::mock( AuthorizedPaymentsProcessor::class ),
			Mockery::mock( SettingsProvider::class ),
			Mockery::mock( LoggerInterface::class )->shouldIgnoreMissing(),
			Mockery::mock( Environment::class ),
			Mockery::mock( SubscriptionHelper::class ),
			Mockery::mock( OrderHelper::class ),
			$purchase_unit_factory,
			$payer_factory,
			$shipping_preference_factory,
			$experience_context_builder,
			$processing_lock,
			$this->paypal_order_lock
		);
	}

	private function purchase_unit( string $custom_id ): PurchaseUnit {
		$purchase_unit = Mockery::mock( PurchaseUnit::class );
		$purchase_unit->allows( 'custom_id' )->andReturn( $custom_id );

		return $purchase_unit;
	}

	private function paypal_order( string $status, ?string $source, string $custom_id = '7', string $id = self::PAYPAL_ID ): Order {
		$order = Mockery::mock( Order::class );
		$order->allows( 'purchase_units' )->andReturn( array( $this->purchase_unit( $custom_id ) ) );
		$order->allows( 'id' )->andReturn( $id );
		$order->allows( 'status' )->andReturn( new OrderStatus( $status ) );
		$order->allows( 'payment_source' )->andReturn( $source ? new PaymentSource( $source, (object) array() ) : null );

		return $order;
	}

	private function wc_order( string $gateway = PayPalGateway::ID ): WC_Order {
		$wc_order = Mockery::mock( WC_Order::class );
		$wc_order->allows( 'get_id' )->andReturn( 7 );
		$wc_order->allows( 'get_transaction_id' )->andReturn( '' );
		$wc_order->allows( 'get_payment_method' )->andReturn( $gateway );
		$wc_order->allows( 'get_meta' )->andReturnUsing( fn ( string $key ) => $this->meta[ $key ] ?? '' );
		$wc_order->allows( 'update_meta_data' )->andReturnUsing(
			function ( string $key, $value ): void {
				$this->meta[ $key ] = $value;
			}
		);
		$wc_order->allows( 'save' )->andReturnUsing(
			function (): int {
				$this->saved = $this->meta;

				return 7;
			}
		);

		return $wc_order;
	}
}
