<?php

declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\Button\Endpoint;

use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Psr\Log\LoggerInterface;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\BillingSubscriptions;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\OrderEndpoint;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Order;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Payer;
use WooCommerce\PayPalCommerce\ApiClient\Entity\PurchaseUnit;
use WooCommerce\PayPalCommerce\OrderEndpoints\Helper\PayNowOrderHandler;
use WooCommerce\PayPalCommerce\Session\SessionHandler;
use WooCommerce\PayPalCommerce\TestCase;
use WooCommerce\PayPalCommerce\WcSubscriptions\Helper\SubscriptionHelper;
use function Brain\Monkey\Functions\expect;
use function Brain\Monkey\Functions\when;
use WooCommerce\PayPalCommerce\OrderEndpoints\Endpoint\RequestData;

/**
 * @covers \WooCommerce\PayPalCommerce\Button\Endpoint\ApproveSubscriptionEndpoint
 */
class ApproveSubscriptionEndpointTest extends TestCase
{
	use MockeryPHPUnitIntegration;

	private RequestData $request_data;
	private OrderEndpoint $order_endpoint;
	private SessionHandler $session_handler;
	private PayNowOrderHandler $pay_now_order_handler;
	private BillingSubscriptions $billing_subscriptions;
	private LoggerInterface $logger;
	private SubscriptionHelper $subscription_helper;
	private ApproveSubscriptionEndpoint $sut;

	public function setUp(): void
	{
		parent::setUp();

		$this->request_data          = Mockery::mock( RequestData::class );
		$this->order_endpoint        = Mockery::mock( OrderEndpoint::class );
		$this->session_handler       = Mockery::mock( SessionHandler::class );
		$this->pay_now_order_handler = Mockery::mock( PayNowOrderHandler::class );
		$this->billing_subscriptions = Mockery::mock( BillingSubscriptions::class );
		$this->logger                = Mockery::mock( LoggerInterface::class );
		$this->subscription_helper   = Mockery::mock( SubscriptionHelper::class );
		$this->subscription_helper->shouldReceive( 'paypal_subscription_pays_for_plan' )->andReturn( true )->byDefault();

		$this->request_data->shouldReceive( 'with_checkout_form_post_data' )
            ->andReturnUsing(
                static function ( $data, $callback ) {
                    return $callback();
                }
            );

$this->sut = new ApproveSubscriptionEndpoint(
			$this->request_data,
			$this->order_endpoint,
			$this->session_handler,
			$this->pay_now_order_handler,
			$this->billing_subscriptions,
			$this->logger,
			$this->subscription_helper
		);
	}

	/**
	 * @scenario The shopper keeps their own valid subscription_id but swaps in an order_id
	 *           approved by a different payer. The order is rejected before replace_order().
	 */
	public function test_order_not_approved_by_subscriber_is_rejected(): void
	{
		$session_id   = 'shopper-session';
		$subscription = $this->subscription( $session_id, 'PAYER-A' );

		// The order is bound to this session (custom_id passes) but approved by a different payer.
		$order = $this->order_with_payer( 'PAYER-B', 'pcp_customer_' . $session_id );

		$this->request_data->shouldReceive( 'read_request' )
			->with( ApproveSubscriptionEndpoint::nonce() )
			->andReturn(
				array(
					'order_id'        => 'ORDER-OTHER',
					'subscription_id' => 'SUB-1',
				)
			);
		$this->billing_subscriptions->shouldReceive( 'subscription' )->with( 'SUB-1' )->andReturn( $subscription );
		$this->subscription_helper->shouldReceive( 'paypal_subscription_is_linked' )->with( 'SUB-1' )->andReturn( false );
		$this->subscription_helper->shouldReceive( 'paypal_plan_id_of_only_cart_item' )->andReturn( 'PLAN-1' );
		$this->order_endpoint->shouldReceive( 'order' )->with( 'ORDER-OTHER' )->andReturn( $order );
		$this->session_handler->shouldReceive( 'replace_order' )->never();
		$this->pay_now_order_handler->shouldReceive( 'pay' )->never();
		$this->logger->shouldReceive( 'error' )->once();

		$this->mock_wc_session( $session_id );
		expect( 'wp_send_json_error' )->once();

		$this->sut->handle_request();
	}

	/**
	 * @scenario The shopper keeps their own valid subscription_id and a same-payer order_id, but
	 *           the order_id resolves to an order bound to a different session. The order is rejected before
	 *           replace_order().
	 */
	public function test_order_bound_to_other_session_is_rejected(): void
	{
		$session_id   = 'shopper-session';
		$subscription = $this->subscription( $session_id, 'PAYER-A' );

		// Same payer as the subscription, but the order belongs to a different session.
		$order = $this->order_with_payer( 'PAYER-A', 'pcp_customer_other-session' );

		$this->request_data->shouldReceive( 'read_request' )
			->with( ApproveSubscriptionEndpoint::nonce() )
			->andReturn(
				array(
					'order_id'        => 'ORDER-OTHER-SESSION',
					'subscription_id' => 'SUB-1',
				)
			);
		$this->billing_subscriptions->shouldReceive( 'subscription' )->with( 'SUB-1' )->andReturn( $subscription );
		$this->subscription_helper->shouldReceive( 'paypal_subscription_is_linked' )->with( 'SUB-1' )->andReturn( false );
		$this->subscription_helper->shouldReceive( 'paypal_plan_id_of_only_cart_item' )->andReturn( 'PLAN-1' );
		$this->order_endpoint->shouldReceive( 'order' )->with( 'ORDER-OTHER-SESSION' )->andReturn( $order );
		$this->session_handler->shouldReceive( 'replace_order' )->never();
		$this->pay_now_order_handler->shouldReceive( 'pay' )->never();
		$this->logger->shouldReceive( 'error' )->once();

		$this->mock_wc_session( $session_id );
		expect( 'wp_send_json_error' )->once();

		$this->sut->handle_request();
	}

	/**
	 * @scenario A PayPal subscription whose custom_id is bound to another session is rejected
	 *           before the order is even fetched or the session replaced.
	 */
	public function test_subscription_from_other_session_is_rejected_before_order_fetch(): void
	{
		$subscription = $this->subscription( 'other-session', 'PAYER-A' );

		$this->request_data->shouldReceive( 'read_request' )
			->with( ApproveSubscriptionEndpoint::nonce() )
			->andReturn(
				array(
					'order_id'        => 'ORDER-OTHER',
					'subscription_id' => 'SUB-OTHER',
				)
			);
		$this->billing_subscriptions->shouldReceive( 'subscription' )->with( 'SUB-OTHER' )->andReturn( $subscription );
		$this->order_endpoint->shouldReceive( 'order' )->never();
		$this->session_handler->shouldReceive( 'replace_order' )->never();
		$this->logger->shouldReceive( 'error' )->once();

		$this->mock_wc_session( 'current-session' );
		expect( 'wp_send_json_error' )->once();

		$this->sut->handle_request();
	}

	/**
	 * @scenario The shopper sends the approval to the URL of a product whose plan they subscribed
	 *           to, while the cart holds other products. Only the cart decides which plan is
	 *           expected, so it is rejected before the order is fetched or the session replaced.
	 */
	public function test_plan_of_current_page_product_is_not_accepted_for_the_cart(): void
	{
		$session_id   = 'shopper-session';
		$subscription = $this->subscription( $session_id, 'PAYER-A' );

		$this->request_data->shouldReceive( 'read_request' )
			->with( ApproveSubscriptionEndpoint::nonce() )
			->andReturn(
				array(
					'order_id'        => 'VALID-ORDER',
					'subscription_id' => 'SUB-1',
				)
			);
		$this->billing_subscriptions->shouldReceive( 'subscription' )->with( 'SUB-1' )->andReturn( $subscription );
		$this->subscription_helper->shouldReceive( 'paypal_subscription_is_linked' )->with( 'SUB-1' )->andReturn( false );
		$this->subscription_helper->shouldReceive( 'paypal_plan_id_of_only_cart_item' )->once()->andReturn( '' );
		$this->subscription_helper->shouldReceive( 'paypal_subscription_id' )->never();
		$this->order_endpoint->shouldReceive( 'order' )->never();
		$this->session_handler->shouldReceive( 'replace_order' )->never();
		$this->pay_now_order_handler->shouldReceive( 'pay' )->never();
		$this->logger->shouldReceive( 'error' )->once();

		$this->mock_wc_session( $session_id );
		expect( 'wp_send_json_error' )->once();

		$this->sut->handle_request();
	}

	/**
	 * GIVEN a subscription approved by the shopper
	 * WHEN the cart holds other items or more than one unit, so it has no single-unit plan
	 * THEN the approval is rejected before the order is fetched or the session replaced
	 */
	public function test_subscription_for_cart_with_other_items_is_rejected(): void
	{
		$session_id   = 'shopper-session';
		$subscription = $this->subscription( $session_id, 'PAYER-A' );

		$this->request_data->shouldReceive( 'read_request' )
			->with( ApproveSubscriptionEndpoint::nonce() )
			->andReturn(
				array(
					'order_id'        => 'VALID-ORDER',
					'subscription_id' => 'SUB-1',
				)
			);
		$this->billing_subscriptions->shouldReceive( 'subscription' )->with( 'SUB-1' )->andReturn( $subscription );
		$this->subscription_helper->shouldReceive( 'paypal_subscription_is_linked' )->with( 'SUB-1' )->andReturn( false );
		$this->subscription_helper->shouldReceive( 'paypal_plan_id_of_only_cart_item' )->once()->andReturn( '' );
		$this->order_endpoint->shouldReceive( 'order' )->never();
		$this->session_handler->shouldReceive( 'replace_order' )->never();
		$this->pay_now_order_handler->shouldReceive( 'pay' )->never();
		$this->logger->shouldReceive( 'error' )->once();

		$this->mock_wc_session( $session_id );
		expect( 'wp_send_json_error' )->once();

		$this->sut->handle_request();
	}

	/**
	 * GIVEN a PayPal subscription bound to the current session and created for the cart's plan
	 * AND the subscription helper refuses it because it does not pay for its plan
	 * WHEN the approval request is handled
	 * THEN the approval is rejected with an error response
	 * AND the PayPal order is not fetched, the session order is not replaced and nothing is paid
	 */
	public function test_subscription_refused_by_the_helper_is_rejected_without_storing_or_paying(): void
	{
		$session_id   = 'shopper-session';
		$subscription = $this->subscription( $session_id, 'PAYER-A' );

		$this->request_data->shouldReceive( 'read_request' )
			->with( ApproveSubscriptionEndpoint::nonce() )
			->andReturn(
				array(
					'order_id'        => 'VALID-ORDER',
					'subscription_id' => 'SUB-1',
				)
			);
		$this->billing_subscriptions->shouldReceive( 'subscription' )->with( 'SUB-1' )->andReturn( $subscription );
		$this->subscription_helper->shouldReceive( 'paypal_subscription_pays_for_plan' )->once()->with( $subscription )->andReturn( false );
		$this->order_endpoint->shouldReceive( 'order' )->never();
		$this->session_handler->shouldReceive( 'replace_order' )->never();
		$this->pay_now_order_handler->shouldReceive( 'pay' )->never();
		$this->logger->allows( 'error' );

		$this->mock_wc_session( $session_id );
		expect( 'wp_send_json_error' )->once();

		$this->sut->handle_request();
	}

	/**
	 * @scenario A subscription and order created and approved by the current shopper pass
	 *           validation and proceed through replace_order().
	 */
	public function test_valid_session_proceeds_to_replace_order(): void
	{
		$session_id   = 'shopper-session';
		$subscription = $this->subscription( $session_id, 'PAYER-A' );

		$order = $this->order_with_payer( 'PAYER-A', 'pcp_customer_' . $session_id );

		$this->request_data->shouldReceive( 'read_request' )
			->with( ApproveSubscriptionEndpoint::nonce() )
			->andReturn(
				array(
					'order_id'        => 'VALID-ORDER',
					'subscription_id' => 'SUB-1',
				)
			);
		$this->billing_subscriptions->shouldReceive( 'subscription' )->with( 'SUB-1' )->andReturn( $subscription );
		$this->subscription_helper->shouldReceive( 'paypal_subscription_is_linked' )->with( 'SUB-1' )->andReturn( false );
		$this->subscription_helper->shouldReceive( 'paypal_plan_id_of_only_cart_item' )->andReturn( 'PLAN-1' );
		$this->order_endpoint->shouldReceive( 'order' )->with( 'VALID-ORDER' )->andReturn( $order );
		$this->session_handler->shouldReceive( 'replace_order' )->once()->with( $order );
		$this->pay_now_order_handler->shouldReceive( 'applies' )->andReturn( false );

		$this->mock_wc_session( $session_id );
		expect( 'wp_send_json_success' )->once();

		$this->sut->handle_request();
	}

	/**
	 * GIVEN a valid subscription whose subscriber has a resolved payer id
	 * WHEN the order fetched for the same order_id has no resolved payer id yet
	 * THEN the order is still approved, because an absent payer id on the order cannot
	 *      be compared and the subscription is already bound to this session
	 */
	public function test_order_with_empty_payer_id_is_still_approved(): void
	{
		$session_id   = 'shopper-session';
		$subscription = $this->subscription( $session_id, 'PAYER-A' );

		// The order's payer id is not resolved yet, but the order is bound to this session.
		$order = $this->order_with_payer( '', 'pcp_customer_' . $session_id );

		$this->request_data->shouldReceive( 'read_request' )
			->with( ApproveSubscriptionEndpoint::nonce() )
			->andReturn(
				array(
					'order_id'        => 'VALID-ORDER',
					'subscription_id' => 'SUB-1',
				)
			);
		$this->billing_subscriptions->shouldReceive( 'subscription' )->with( 'SUB-1' )->andReturn( $subscription );
		$this->subscription_helper->shouldReceive( 'paypal_subscription_is_linked' )->with( 'SUB-1' )->andReturn( false );
		$this->subscription_helper->shouldReceive( 'paypal_plan_id_of_only_cart_item' )->andReturn( 'PLAN-1' );
		$this->order_endpoint->shouldReceive( 'order' )->with( 'VALID-ORDER' )->andReturn( $order );
		$this->session_handler->shouldReceive( 'replace_order' )->once()->with( $order );
		$this->pay_now_order_handler->shouldReceive( 'applies' )->andReturn( false );

		$this->mock_wc_session( $session_id );
		expect( 'wp_send_json_success' )->once();
		expect( 'wp_send_json_error' )->never();

		$this->sut->handle_request();
	}

	/**
	 * GIVEN a valid subscription approved by the shopper
	 * WHEN the approval request is handled
	 * THEN the cart totals are calculated before the cart hash is stored,
	 *      so the hash matches the one Pay Now builds from recalculated totals
	 */
	public function test_cart_totals_are_calculated_before_the_cart_hash_is_stored(): void
	{
		$session_id   = 'shopper-session';
		$subscription = $this->subscription( $session_id, 'PAYER-A' );
		$order        = $this->order_with_payer( 'PAYER-A', 'pcp_customer_' . $session_id );

		$cart = Mockery::mock();
		$cart->shouldReceive( 'calculate_totals' )->once()->globally()->ordered();
		$cart->shouldReceive( 'get_cart_hash' )->once()->globally()->ordered()->andReturn( 'cart-hash' );

		$this->request_data->shouldReceive( 'read_request' )
			->andReturn( array( 'order_id' => 'VALID-ORDER', 'subscription_id' => 'SUB-1' ) );
		$this->billing_subscriptions->shouldReceive( 'subscription' )->with( 'SUB-1' )->andReturn( $subscription );
		$this->subscription_helper->shouldReceive( 'paypal_subscription_is_linked' )->with( 'SUB-1' )->andReturn( false );
		$this->subscription_helper->shouldReceive( 'paypal_plan_id_of_only_cart_item' )->andReturn( 'PLAN-1' );
		$this->order_endpoint->shouldReceive( 'order' )->with( 'VALID-ORDER' )->andReturn( $order );
		$this->session_handler->shouldReceive( 'replace_order' );
		$this->pay_now_order_handler->shouldReceive( 'applies' )->andReturn( false );

		$this->mock_wc_session( $session_id, $cart );
		expect( 'wp_send_json_success' )->once();

		$this->sut->handle_request();
	}

	/**
	 * GIVEN a subscription approval to which the Pay Now handler applies
	 * AND the Pay Now handler returns a URL for the buyer
	 * WHEN the approval request is handled
	 * THEN the response carries exactly the URL the handler returned
	 */
	public function test_pay_now_responds_with_the_url_returned_by_the_handler(): void
	{
		$redirect  = 'https://shop.example/checkout/order-received/55/?key=wc_order_abc';
		$responses = $this->handle_approval( true, $redirect );

		$this->assertSame( array( 'order_received_url' => $redirect ), $responses[0] );
	}

	/**
	 * GIVEN a subscription approval to which the Pay Now handler does not apply
	 * WHEN the approval request is handled
	 * THEN the order is not paid and the response carries no URL
	 */
	public function test_approval_does_not_pay_when_pay_now_does_not_apply(): void
	{
		$responses = $this->handle_approval( false );

		$this->assertSame( array( null ), $responses );
	}

	/**
	 * GIVEN a subscription approval to which the Pay Now handler applies
	 * AND the cart contains shippable products
	 * WHEN the approval request is handled
	 * THEN the order is not paid and the response carries no URL
	 * AND the client can fall back to the checkout, where shipping is chosen
	 */
	public function test_approval_does_not_pay_when_cart_needs_shipping(): void
	{
		$responses = $this->handle_approval( true, '', true );

		$this->assertSame( array( null ), $responses );
	}

	/**
	 * GIVEN a subscription approval to which the Pay Now handler applies
	 * AND the cart contains no shippable products
	 * WHEN the approval request is handled
	 * THEN the order is paid and the response carries the URL returned by the handler
	 */
	public function test_approval_pays_when_cart_does_not_need_shipping(): void
	{
		$redirect  = 'https://shop.example/checkout/order-received/56/?key=wc_order_def';
		$responses = $this->handle_approval( true, $redirect );

		$this->assertSame( array( 'order_received_url' => $redirect ), $responses[0] );
	}

	/**
	 * Runs an approval for which the handler applies or not, and returns the given URL when it pays.
	 *
	 * @return array The payloads sent with wp_send_json_success().
	 */
	private function handle_approval(
		bool $applies,
		string $redirect = '',
		bool $needs_shipping = false
	): array {
		$order = Mockery::mock( Order::class );
		$order->shouldReceive( 'purchase_units' )->andReturn( array() );

		$this->request_data->shouldReceive( 'read_request' )
			->andReturn( array( 'order_id' => 'ORDER-1', 'should_create_wc_order' => true ) );
		$this->order_endpoint->shouldReceive( 'order' )->with( 'ORDER-1' )->andReturn( $order );
		$this->session_handler->shouldReceive( 'replace_order' );
		$this->pay_now_order_handler->shouldReceive( 'applies' )->andReturn( $applies );
		if ( $applies && ! $needs_shipping ) {
			$this->pay_now_order_handler->shouldReceive( 'pay' )
				->with( $order )
				->andReturn( $redirect );
		} else {
			$this->pay_now_order_handler->shouldReceive( 'pay' )->never();
		}

		$this->mock_wc_session( 'shopper-session', $this->wc_cart( $needs_shipping ) );

		$responses = array();
		when( 'wp_send_json_success' )->alias(
			static function ( $data = null ) use ( &$responses ): void {
				$responses[] = $data;
			}
		);

		$this->sut->handle_request();

		return $responses;
	}

	private function cart(): \Mockery\MockInterface
	{
		$cart = Mockery::mock();
		$cart->shouldReceive( 'calculate_totals' );
		$cart->shouldReceive( 'get_cart_hash' )->andReturn( 'cart-hash' );

		return $cart;
	}

	private function wc_cart( bool $needs_shipping ): \Mockery\MockInterface
	{
		$cart = Mockery::mock( \WC_Cart::class );
		$cart->shouldReceive( 'get_cart_hash' )->andReturn( 'cart-hash' );
		$cart->shouldReceive( 'needs_shipping' )->andReturn( $needs_shipping );

		return $cart;
	}

	/**
	 * GIVEN a PayPal subscription bound to the current session that is already linked to a WC subscription
	 * WHEN the shopper re-sends its approval
	 * THEN the approval is rejected because the subscription was already used
	 * AND the PayPal order is not fetched and the session order is not replaced
	 */
	public function test_subscription_already_linked_to_wc_subscription_is_rejected(): void
	{
		$session_id   = 'shopper-session';
		$subscription = $this->subscription( $session_id, 'PAYER-A' );

		$this->request_data->shouldReceive( 'read_request' )
			->with( ApproveSubscriptionEndpoint::nonce() )
			->andReturn(
				array(
					'order_id'        => 'VALID-ORDER',
					'subscription_id' => 'SUB-1',
				)
			);
		$this->billing_subscriptions->shouldReceive( 'subscription' )->with( 'SUB-1' )->andReturn( $subscription );
		$this->subscription_helper->shouldReceive( 'paypal_subscription_is_linked' )->once()->with( 'SUB-1' )->andReturn( true );
		$this->subscription_helper->shouldReceive( 'paypal_plan_id_of_only_cart_item' )->andReturn( 'PLAN-1' );
		$this->order_endpoint->shouldReceive( 'order' )->never();
		$this->session_handler->shouldReceive( 'replace_order' )->never();
		$this->pay_now_order_handler->shouldReceive( 'pay' )->never();
		$this->logger->shouldReceive( 'error' )->once();

		$this->mock_wc_session( $session_id );
		expect( 'wp_send_json_error' )->once()->with(
			Mockery::subset( array( 'message' => 'Subscription was already used for an order' ) )
		);

		$this->sut->handle_request();
	}

	/**
	 * GIVEN a PayPal subscription bound to the current session
	 * WHEN the shopper sends a subscription_id that resolves to it but is not the ID PayPal reports
	 * THEN the approval is rejected because the ID does not match the PayPal subscription
	 * AND the linked-subscription lookup is skipped, and the PayPal order is not fetched
	 */
	public function test_subscription_id_differing_from_paypal_subscription_is_rejected(): void
	{
		$session_id   = 'shopper-session';
		$subscription = $this->subscription( $session_id, 'PAYER-A' );

		$this->request_data->shouldReceive( 'read_request' )
			->with( ApproveSubscriptionEndpoint::nonce() )
			->andReturn(
				array(
					'order_id'        => 'VALID-ORDER',
					'subscription_id' => 'SUB-1?foo=bar',
				)
			);
		$this->billing_subscriptions->shouldReceive( 'subscription' )->with( 'SUB-1?foo=bar' )->andReturn( $subscription );
		$this->subscription_helper->shouldReceive( 'paypal_subscription_is_linked' )->never();
		$this->subscription_helper->shouldReceive( 'paypal_plan_id_of_only_cart_item' )->andReturn( 'PLAN-1' );
		$this->order_endpoint->shouldReceive( 'order' )->never();
		$this->session_handler->shouldReceive( 'replace_order' )->never();
		$this->pay_now_order_handler->shouldReceive( 'pay' )->never();
		$this->logger->shouldReceive( 'error' )->once();

		$this->mock_wc_session( $session_id );
		expect( 'wp_send_json_error' )->once()->with(
			Mockery::subset( array( 'message' => 'Subscription ID does not match the PayPal subscription' ) )
		);

		$this->sut->handle_request();
	}

	/**
	 * Builds a PayPal subscription stdClass bound to the given session and subscriber.
	 */
	private function subscription( string $session_id, string $payer_id ): \stdClass
	{
		return (object) array(
			'id'         => 'SUB-1',
			'status'     => 'ACTIVE',
			'custom_id'  => 'pcp_customer_' . $session_id,
			'plan_id'    => 'PLAN-1',
			'subscriber' => (object) array( 'payer_id' => $payer_id ),
		);
	}

	/**
	 * Builds a PayPal order mock whose payer carries the given payer id and whose first
	 * purchase unit carries the given custom_id.
	 */
	private function order_with_payer( string $payer_id, string $custom_id = '' ): Order
	{
		$payer = Mockery::mock( Payer::class );
		$payer->shouldReceive( 'payer_id' )->andReturn( $payer_id );

		$purchase_unit = Mockery::mock( PurchaseUnit::class );
		$purchase_unit->shouldReceive( 'custom_id' )->andReturn( $custom_id );

		$order = Mockery::mock( Order::class );
		$order->shouldReceive( 'payer' )->andReturn( $payer );
		$order->shouldReceive( 'purchase_units' )->andReturn( array( $purchase_unit ) );

		return $order;
	}

	/**
	 * Mocks WC()->session with the given customer unique id.
	 */
	private function mock_wc_session( string $session_id, ?\Mockery\MockInterface $cart = null ): \WC_Session_Handler
	{
		$wc_session = Mockery::mock( \WC_Session_Handler::class );
		$wc_session->shouldReceive( 'get_customer_unique_id' )->andReturn( $session_id );
		$wc_session->shouldReceive( 'set' );

		$wc          = Mockery::mock();
		$wc->session = $wc_session;
		$wc->cart    = $cart ?? $this->cart();
		when( 'WC' )->justReturn( $wc );

		return $wc_session;
	}
}
