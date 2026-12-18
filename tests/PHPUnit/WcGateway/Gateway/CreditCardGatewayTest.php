<?php
declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\WcGateway\Gateway;

use Mockery;
use Psr\Log\LoggerInterface;
use WC_Order;
use WC_Payment_Token;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\OrderEndpoint;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\PaymentsEndpoint;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Order;
use WooCommerce\PayPalCommerce\ApiClient\Entity\OrderStatus;
use WooCommerce\PayPalCommerce\ApiClient\Entity\PurchaseUnit;
use WooCommerce\PayPalCommerce\WcGateway\Helper\Environment;
use WooCommerce\PayPalCommerce\Session\SessionHandler;
use WooCommerce\PayPalCommerce\TestCase;
use WooCommerce\PayPalCommerce\WcPaymentTokens\VaultCustomerOwnership;
use WooCommerce\PayPalCommerce\WcPaymentTokens\WooCommercePaymentTokens;
use WooCommerce\PayPalCommerce\Vendor\Psr\Container\ContainerInterface;
use WooCommerce\PayPalCommerce\WcGateway\Endpoint\CaptureCardPayment;
use WooCommerce\PayPalCommerce\WcGateway\Processor\OrderProcessor;
use WooCommerce\PayPalCommerce\WcGateway\Processor\RefundProcessor;
use WooCommerce\PayPalCommerce\WcGateway\Helper\CardPaymentsConfiguration;
use WooCommerce\PayPalCommerce\WcSubscriptions\Helper\SubscriptionHelper;
use function Brain\Monkey\Functions\when;

class CreditCardGatewayTest extends TestCase
{
	private $orderProcessor;
	private $config;
	private $dcc_configuration;
	private $creditCardIcons;
	private $moduleUrl;
	private $sessionHandler;
	private $refundProcessor;
	private $transactionUrlProvider;
	private $subscriptionHelper;
	private $captureCardPayment;
	private $wcPaymentTokens;
	private $vaultCustomerOwnership;
	private $logger;
	private $paymentsEndpoint;
	private $environment;
	private $orderEndpoint;
	private $testee;

	public function setUp(): void
	{
		parent::setUp();

		$this->orderProcessor = Mockery::mock(OrderProcessor::class);
		$this->config = Mockery::mock(ContainerInterface::class);
		$this->dcc_configuration = Mockery::mock(CardPaymentsConfiguration::class);
		$this->creditCardIcons = [];
		$this->sessionHandler = Mockery::mock(SessionHandler::class);
		$this->refundProcessor = Mockery::mock(RefundProcessor::class);
		$this->transactionUrlProvider = Mockery::mock(TransactionUrlProvider::class);
		$this->subscriptionHelper = Mockery::mock(SubscriptionHelper::class);
		$this->captureCardPayment = Mockery::mock(CaptureCardPayment::class);
		$this->wcPaymentTokens = Mockery::mock(WooCommercePaymentTokens::class);
		$this->vaultCustomerOwnership = Mockery::mock(VaultCustomerOwnership::class);
		$this->logger = Mockery::mock(LoggerInterface::class)->shouldIgnoreMissing();
		$this->paymentsEndpoint = Mockery::mock(PaymentsEndpoint::class);
		$this->environment = Mockery::mock(Environment::class);
		$this->orderEndpoint = Mockery::mock(OrderEndpoint::class);

		$this->config->shouldReceive('has')->andReturn(true);
		$this->config->shouldReceive('get')->andReturn('');

		$this->dcc_configuration->shouldReceive('is_enabled')->andReturn(true);
		$this->dcc_configuration->shouldReceive('gateway_title')->andReturn('');
		$this->dcc_configuration->shouldReceive('gateway_description')->andReturn('');

		when('wc_clean')->returnArg();

		$this->testee = new CreditCardGateway(
			$this->orderProcessor,
			$this->config,
			$this->dcc_configuration,
			$this->creditCardIcons,
			$this->sessionHandler,
			$this->refundProcessor,
			$this->transactionUrlProvider,
			$this->subscriptionHelper,
			$this->paymentsEndpoint,
			$this->environment,
			$this->orderEndpoint,
			$this->captureCardPayment,
			$this->wcPaymentTokens,
			$this->logger,
			$this->vaultCustomerOwnership
		);
	}

	public function testProcessPayment()
	{
		$wc_order = Mockery::mock(WC_Order::class);
		$wc_order->shouldReceive('get_meta')->andReturn('');
		when('wc_get_order')->justReturn($wc_order);

		$woocommerce = Mockery::mock(\WooCommerce::class);
		$session = Mockery::mock(\WC_Session::class);
		when('WC')->justReturn($woocommerce);
		$woocommerce->session = $session;
		$session->shouldReceive('set')->andReturn([]);
		$session->shouldReceive('get')->andReturn('');

		$this->orderProcessor->shouldReceive('process')
			->with($wc_order)
			->andReturn(true);
		$this->subscriptionHelper->shouldReceive('has_subscription')
			->andReturn(false);
		$this->sessionHandler->shouldReceive('destroy_session_data')->once();

		$result = $this->testee->process_payment(1);
		$this->assertEquals('success', $result['result']);
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @scenario Current user changes their subscription payment to a token they own.
	 * The token is attached to the order and the change succeeds.
	 */
	public function testProcessPaymentAttachesTokenWhenOwnershipCheckPasses()
	{
		$this->enterSubscriptionChangePaymentContext('99');

		$token = Mockery::mock('alias:WC_Payment_Tokens');
		$payment_token = Mockery::mock(WC_Payment_Token::class);
		$payment_token->shouldReceive('get_user_id')->andReturn(1);
		$token->shouldReceive('get')->with(99)->andReturn($payment_token);

		when('get_current_user_id')->justReturn(1);

		$wc_order = $this->subscriptionChangeOrder();
		$wc_order->shouldReceive('add_payment_token')->once()->with($payment_token);
		$wc_order->shouldReceive('save')->once();
		$this->sessionHandler->shouldReceive('destroy_session_data')->once();

		$result = $this->subscriptionChangeGateway()->process_payment(1);

		$this->assertEquals('success', $result['result']);
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @scenario Current user supplies a token id belonging to a different user while
	 * changing their subscription payment. The token must not be attached and the
	 * change must fail.
	 */
	public function testProcessPaymentRejectsTokenOwnedByDifferentUser()
	{
		$this->enterSubscriptionChangePaymentContext('99');

		$token = Mockery::mock('alias:WC_Payment_Tokens');
		$payment_token = Mockery::mock(WC_Payment_Token::class);
		$payment_token->shouldReceive('get_user_id')->andReturn(2);
		$token->shouldReceive('get')->with(99)->andReturn($payment_token);

		when('get_current_user_id')->justReturn(1);
		when('wc_add_notice')->justReturn(null);
		when('wc_get_checkout_url')->justReturn('http://example.test/checkout');

		$wc_order = $this->subscriptionChangeOrder();
		$wc_order->shouldNotReceive('add_payment_token');
		$wc_order->shouldNotReceive('save');
		$this->sessionHandler->shouldNotReceive('destroy_session_data');

		$result = $this->subscriptionChangeGateway()->process_payment(1);

		$this->assertEquals('failure', $result['result']);
	}

	/**
	 * GIVEN a guest free-trial marker staged in the session
	 * WHEN process_payment() runs for an order whose total is not zero
	 * THEN the order is not marked paid
	 * AND normal order processing runs instead of the free-trial shortcut
	 */
	public function testProcessPaymentDoesNotMarkPaidWhenGuestMarkerStagedButOrderIsNotFreeTrial()
	{
		$wc_order = Mockery::mock(WC_Order::class);
		$wc_order->shouldReceive('get_total')->with('numeric')->andReturn(19.99);
		$wc_order->shouldReceive('get_meta')->andReturn('');
		$wc_order->shouldNotReceive('payment_complete');
		when('wc_get_order')->justReturn($wc_order);

		when('wcs_get_subscriptions_for_order')->justReturn([(object) []]);

		$store = [
			'ppcp_guest_payment_for_free_trial' => (object) [
				'customer'       => (object) ['id' => 'CUST-1'],
				'payment_source' => (object) ['card' => (object) []],
			],
		];
		$this->stubStatefulSession($store);

		$this->orderProcessor->shouldReceive('process')->with($wc_order)->once()->andReturn(true);
		$this->sessionHandler->shouldReceive('destroy_session_data')->once();

		$result = $this->freeTrialGateway()->process_payment(1);

		$this->assertEquals('success', $result['result']);
	}

	/**
	 * GIVEN a guest free-trial marker staged in the session
	 * WHEN process_payment() runs for a zero-total free-trial order
	 * THEN the order is marked paid
	 * AND the marker is consumed, so a second order in the same session is not marked paid
	 */
	public function testProcessPaymentMarksPaidAndConsumesGuestMarkerForFreeTrialOrder()
	{
		$order1 = Mockery::mock(WC_Order::class);
		$order1->shouldReceive('get_total')->with('numeric')->andReturn(0.0);
		$order1->shouldReceive('get_customer_id')->andReturn(5);
		$order1->shouldReceive('payment_complete')->once();

		$order2 = Mockery::mock(WC_Order::class);
		$order2->shouldReceive('get_total')->with('numeric')->andReturn(0.0);
		$order2->shouldReceive('get_meta')->andReturn('');
		$order2->shouldNotReceive('payment_complete');

		$orders = [$order1, $order2];
		when('wc_get_order')->alias(function () use (&$orders) {
			return array_shift($orders);
		});

		when('wcs_get_subscriptions_for_order')->justReturn([(object) []]);

		$store = [
			'ppcp_guest_payment_for_free_trial' => (object) [
				'customer'       => (object) ['id' => 'CUST-1'],
				'payment_source' => (object) ['card' => (object) []],
			],
		];
		$this->stubStatefulSession($store);

		$this->vaultCustomerOwnership->allows('assign_for_order')->with($order1, 'CUST-1');
		$this->wcPaymentTokens->shouldReceive('create_payment_token_card')->once();
		$this->orderProcessor->shouldReceive('process')->with($order2)->once()->andReturn(true);
		$this->sessionHandler->shouldReceive('destroy_session_data')->twice();

		$gateway = $this->freeTrialGateway();

		$result1 = $gateway->process_payment(1);
		$result2 = $gateway->process_payment(2);

		$this->assertEquals('success', $result1['result']);
		$this->assertEquals('success', $result2['result']);
		$this->assertNull($store['ppcp_guest_payment_for_free_trial']);
	}

	/**
	 * GIVEN a guest free-trial card marker whose vault customer cannot be saved for the order's customer
	 * WHEN process_payment() runs for a zero-total free-trial order
	 * THEN the payment fails and the order is marked failed
	 * AND no card token is saved and the order is not marked paid
	 * AND the marker is consumed
	 */
	public function testProcessPaymentFailsAndSavesNoCardTokenWhenVaultCustomerIsRefused()
	{
		$wc_order = Mockery::mock(WC_Order::class);
		$wc_order->shouldReceive('get_total')->with('numeric')->andReturn(0.0);
		$wc_order->shouldReceive('get_meta')->andReturn('');
		$wc_order->shouldNotReceive('payment_complete');
		$wc_order->shouldReceive('update_status')->with('failed', Mockery::any())->once();
		when('wc_get_order')->justReturn($wc_order);

		when('wcs_get_subscriptions_for_order')->justReturn([(object) []]);
		when('is_checkout_pay_page')->justReturn(false);
		when('wc_add_notice')->justReturn(null);
		when('wc_get_checkout_url')->justReturn('http://example.test/checkout');

		$store = [
			'ppcp_guest_payment_for_free_trial' => (object) [
				'customer'       => (object) ['id' => 'CUST-OTHER'],
				'payment_source' => (object) ['card' => (object) []],
			],
		];
		$this->stubStatefulSession($store);

		$this->vaultCustomerOwnership->allows('assign_for_order')
			->with($wc_order, 'CUST-OTHER')
			->andThrow(new \RuntimeException('refused'));
		$this->wcPaymentTokens->shouldNotReceive('create_payment_token_card');
		$this->orderProcessor->shouldNotReceive('process');
		$this->sessionHandler->shouldReceive('destroy_session_data');

		$result = $this->freeTrialGateway()->process_payment(1);

		$this->assertSame('failure', $result['result']);
		$this->assertNull($store['ppcp_guest_payment_for_free_trial']);
	}

	/**
	 * GIVEN an authenticated free-trial marker staged in the session
	 * WHEN process_payment() runs for an order whose total is not zero
	 * THEN the order is not marked paid
	 */
	public function testProcessPaymentDoesNotMarkPaidWhenAuthenticatedMarkerStagedButOrderIsNotFreeTrial()
	{
		$wc_order = Mockery::mock(WC_Order::class);
		$wc_order->shouldReceive('get_total')->with('numeric')->andReturn(19.99);
		$wc_order->shouldReceive('get_meta')->andReturn('');
		$wc_order->shouldNotReceive('payment_complete');
		$wc_order->shouldNotReceive('add_payment_token');
		when('wc_get_order')->justReturn($wc_order);

		when('wcs_get_subscriptions_for_order')->justReturn([(object) []]);
		when('get_current_user_id')->justReturn(1);

		$store = ['ppcp_card_payment_token_for_free_trial' => 42];
		$this->stubStatefulSession($store);

		$this->orderProcessor->shouldReceive('process')->with($wc_order)->once()->andReturn(true);
		$this->sessionHandler->shouldReceive('destroy_session_data')->once();

		$result = $this->freeTrialGateway()->process_payment(1);

		$this->assertEquals('success', $result['result']);
	}

	/**
	 * GIVEN a card-token free-trial marker staged in the session
	 * WHEN process_payment() runs for a zero-total free-trial order
	 * THEN the order is marked paid using the matching saved token
	 * AND the marker is consumed, so a second order in the same session is not marked paid
	 */
	public function testProcessPaymentMarksPaidAndConsumesTokenMarkerForFreeTrialOrder()
	{
		$token = Mockery::mock(WC_Payment_Token::class);
		$token->shouldReceive('get_id')->andReturn(42);
		$token_class = Mockery::mock('alias:WC_Payment_Tokens');
		$token_class->shouldReceive('get_customer_tokens')->andReturn([$token]);

		$order1 = Mockery::mock(WC_Order::class);
		$order1->shouldReceive('get_total')->with('numeric')->andReturn(0.0);
		$order1->shouldReceive('get_meta')->andReturn('');
		$order1->shouldReceive('payment_complete')->once();
		$order1->shouldReceive('add_payment_token')->once()->with($token);

		$order2 = Mockery::mock(WC_Order::class);
		$order2->shouldReceive('get_total')->with('numeric')->andReturn(0.0);
		$order2->shouldReceive('get_meta')->andReturn('');
		$order2->shouldNotReceive('payment_complete');
		$order2->shouldNotReceive('add_payment_token');

		$orders = [$order1, $order2];
		when('wc_get_order')->alias(function () use (&$orders) {
			return array_shift($orders);
		});

		when('wcs_get_subscriptions_for_order')->justReturn([(object) []]);
		when('get_current_user_id')->justReturn(1);

		$store = ['ppcp_card_payment_token_for_free_trial' => 42];
		$this->stubStatefulSession($store);

		$this->orderProcessor->shouldReceive('process')->with($order2)->once()->andReturn(true);
		$this->sessionHandler->shouldReceive('destroy_session_data')->twice();

		$gateway = $this->freeTrialGateway();

		$result1 = $gateway->process_payment(1);
		$result2 = $gateway->process_payment(2);

		$this->assertEquals('success', $result1['result']);
		$this->assertEquals('success', $result2['result']);
		$this->assertNull($store['ppcp_card_payment_token_for_free_trial']);
	}

	/**
	 * GIVEN a guest free-trial marker left over from an earlier checkout attempt
	 * WHEN process_payment() runs for an order whose total is not zero
	 * THEN the marker is consumed even though this order is not a free trial
	 * AND a later free-trial order in the same session cannot reuse the stale marker
	 */
	public function testProcessPaymentConsumesGuestMarkerEvenWhenOrderIsNotFreeTrial()
	{
		$order1 = Mockery::mock(WC_Order::class);
		$order1->shouldReceive('get_total')->with('numeric')->andReturn(19.99);
		$order1->shouldReceive('get_meta')->andReturn('');
		$order1->shouldNotReceive('payment_complete');

		$order2 = Mockery::mock(WC_Order::class);
		$order2->shouldReceive('get_total')->with('numeric')->andReturn(0.0);
		$order2->shouldReceive('get_meta')->andReturn('');
		$order2->shouldNotReceive('payment_complete');

		$orders = [$order1, $order2];
		when('wc_get_order')->alias(function () use (&$orders) {
			return array_shift($orders);
		});

		when('wcs_get_subscriptions_for_order')->justReturn([(object) []]);

		$store = [
			'ppcp_guest_payment_for_free_trial' => (object) [
				'customer'       => (object) ['id' => 'CUST-1'],
				'payment_source' => (object) ['card' => (object) []],
			],
		];
		$this->stubStatefulSession($store);

		$this->orderProcessor->shouldReceive('process')->with($order1)->once()->andReturn(true);
		$this->orderProcessor->shouldReceive('process')->with($order2)->once()->andReturn(true);
		$this->sessionHandler->shouldReceive('destroy_session_data')->twice();

		$gateway = $this->freeTrialGateway();

		$result1 = $gateway->process_payment(1);
		$this->assertNull($store['ppcp_guest_payment_for_free_trial']);

		$result2 = $gateway->process_payment(2);

		$this->assertEquals('success', $result1['result']);
		$this->assertEquals('success', $result2['result']);
	}

	/**
	 * GIVEN a card-token free-trial marker left over from an earlier checkout attempt
	 * WHEN process_payment() runs for an order whose total is not zero
	 * THEN the marker is consumed even though this order is not a free trial
	 * AND a later free-trial order in the same session cannot reuse the stale marker
	 */
	public function testProcessPaymentConsumesTokenMarkerEvenWhenOrderIsNotFreeTrial()
	{
		$order1 = Mockery::mock(WC_Order::class);
		$order1->shouldReceive('get_total')->with('numeric')->andReturn(19.99);
		$order1->shouldReceive('get_meta')->andReturn('');
		$order1->shouldNotReceive('payment_complete');
		$order1->shouldNotReceive('add_payment_token');

		$order2 = Mockery::mock(WC_Order::class);
		$order2->shouldReceive('get_total')->with('numeric')->andReturn(0.0);
		$order2->shouldReceive('get_meta')->andReturn('');
		$order2->shouldNotReceive('payment_complete');
		$order2->shouldNotReceive('add_payment_token');

		$orders = [$order1, $order2];
		when('wc_get_order')->alias(function () use (&$orders) {
			return array_shift($orders);
		});

		when('wcs_get_subscriptions_for_order')->justReturn([(object) []]);
		when('get_current_user_id')->justReturn(1);

		$store = ['ppcp_card_payment_token_for_free_trial' => 42];
		$this->stubStatefulSession($store);

		$this->orderProcessor->shouldReceive('process')->with($order1)->once()->andReturn(true);
		$this->orderProcessor->shouldReceive('process')->with($order2)->once()->andReturn(true);
		$this->sessionHandler->shouldReceive('destroy_session_data')->twice();

		$gateway = $this->freeTrialGateway();

		$result1 = $gateway->process_payment(1);
		$this->assertNull($store['ppcp_card_payment_token_for_free_trial']);

		$result2 = $gateway->process_payment(2);

		$this->assertEquals('success', $result1['result']);
		$this->assertEquals('success', $result2['result']);
	}

	/**
	 * GIVEN a saved-card order whose 3D Secure challenge was started for its current PayPal order
	 * WHEN the buyer returns with the matching resume nonce
	 * THEN the PayPal order is captured and the payment succeeds
	 * AND both resume markers are removed from the order
	 */
	public function testProcessPaymentResumesThreeDsChallengeForTheChallengedPayPalOrder()
	{
		$wc_order = $this->threeDsResumeOrder('PP-1', 'PP-1');
		$wc_order->shouldReceive('has_status')->andReturn(true);
		$wc_order->shouldNotReceive('update_status');
		$this->expectResumeMetaDeleted($wc_order);

		$paypal_order = $this->paypalOrderWithCustomId('7');
		$this->orderEndpoint->shouldReceive('order')->with('PP-1')->once()->andReturn($paypal_order);
		$this->orderProcessor->shouldReceive('verify_paid_amount')->with($wc_order, $paypal_order)->once();
		$this->orderEndpoint->shouldReceive('capture')->with($paypal_order)->once()->andReturn($paypal_order);

		$result = $this->subscriptionChangeGateway()->process_payment(7);

		$this->assertSame('success', $result['result']);
	}

	/**
	 * GIVEN a saved-card order whose resume nonce is not bound to its current PayPal order
	 * WHEN the buyer returns with the matching nonce
	 * THEN the payment is refused without fetching or finalizing any PayPal order
	 * AND the WC order status is left alone
	 * AND both resume markers are removed from the order
	 *
	 * @dataProvider unbound_resume_provider
	 */
	public function testProcessPaymentRefusesThreeDsResumeWhenChallengedOrderIsNotTheCurrentOne(string $challenged, string $current)
	{
		$wc_order = $this->threeDsResumeOrder($challenged, $current);
		$this->expectResumeMetaDeleted($wc_order);
		$this->orderEndpoint->shouldNotReceive('order');
		$this->orderEndpoint->shouldNotReceive('capture');
		$this->orderEndpoint->shouldNotReceive('authorize');

		$result = $this->subscriptionChangeGateway()->process_payment(7);

		$this->assertSame('failure', $result['result']);
	}

	public function unbound_resume_provider(): array
	{
		return [
			'challenged order was replaced by a newer attempt' => ['PP-OLD', 'PP-NEW'],
			'nonce is bound to no PayPal order'                => ['', 'PP-NEW'],
			'neither side names a PayPal order'                => ['', ''],
		];
	}

	/**
	 * GIVEN a saved-card order whose challenged PayPal order is its current one
	 * WHEN the buyer returns and the PayPal order does not belong to this WC order
	 * THEN the payment is refused without capturing or authorizing
	 * AND the WC order status is left alone
	 *
	 * @dataProvider foreign_paypal_order_provider
	 */
	public function testProcessPaymentRefusesThreeDsResumeWhenPayPalOrderBelongsToAnotherWcOrder(array $custom_ids)
	{
		$purchase_units = array_map([$this, 'purchaseUnitWithCustomId'], $custom_ids);
		$wc_order = $this->threeDsResumeOrder('PP-1', 'PP-1');
		$this->expectResumeMetaDeleted($wc_order);

		$paypal_order = Mockery::mock(Order::class);
		$paypal_order->shouldReceive('purchase_units')->andReturn($purchase_units);
		$this->orderEndpoint->shouldReceive('order')->with('PP-1')->once()->andReturn($paypal_order);
		$this->orderEndpoint->shouldNotReceive('capture');
		$this->orderEndpoint->shouldNotReceive('authorize');

		$result = $this->subscriptionChangeGateway()->process_payment(7);

		$this->assertSame('failure', $result['result']);
	}

	public function foreign_paypal_order_provider(): array
	{
		return [
			'custom id names another WC order'   => [['8']],
			'custom id is empty'                 => [['']],
			'PayPal order has no purchase units' => [[]],
		];
	}

	private function threeDsResumeOrder(string $challenged_order_id, string $current_order_id)
	{
		$_GET['ppcp_resume_nonce'] = 'nonce-123';

		$metas = [
			CreditCardGateway::THREE_DS_RESUME_META       => 'nonce-123',
			CreditCardGateway::THREE_DS_RESUME_ORDER_META => $challenged_order_id,
			PayPalGateway::ORDER_ID_META_KEY              => $current_order_id,
		];

		$wc_order = Mockery::mock(WC_Order::class);
		$wc_order->shouldReceive('get_id')->andReturn(7);
		$wc_order->shouldReceive('get_meta')->andReturnUsing(static function ($key) use ($metas) {
			return $metas[$key] ?? '';
		});
		$wc_order->shouldReceive('save');
		$wc_order->shouldReceive('get_total')->andReturn(10);
		$wc_order->shouldNotReceive('payment_complete');
		when('wc_get_order')->justReturn($wc_order);

		$woocommerce = Mockery::mock(\WooCommerce::class);
		$session = Mockery::mock(\WC_Session::class)->shouldIgnoreMissing();
		$woocommerce->session = $session;
		when('WC')->justReturn($woocommerce);
		when('wc_add_notice')->justReturn(null);
		when('wc_get_checkout_url')->justReturn('http://example.test/checkout');

		$this->subscriptionHelper->shouldReceive('has_subscription')->andReturn(false);
		$this->subscriptionHelper->shouldReceive('is_subscription_change_payment')->andReturn(false);
		$this->sessionHandler->shouldReceive('destroy_session_data');

		return $wc_order;
	}

	private function expectResumeMetaDeleted($wc_order): void
	{
		$wc_order->shouldReceive('delete_meta_data')->with(CreditCardGateway::THREE_DS_RESUME_META)->once();
		$wc_order->shouldReceive('delete_meta_data')->with(CreditCardGateway::THREE_DS_RESUME_ORDER_META)->once();
	}

	private function purchaseUnitWithCustomId(string $custom_id)
	{
		$unit = Mockery::mock(PurchaseUnit::class);
		$unit->shouldReceive('custom_id')->andReturn($custom_id);
		$unit->shouldReceive('payments')->andReturn(null);

		return $unit;
	}

	private function paypalOrderWithCustomId(string $custom_id)
	{
		$order = Mockery::mock(Order::class);
		$order->shouldReceive('purchase_units')->andReturn([$this->purchaseUnitWithCustomId($custom_id)]);
		$order->shouldReceive('intent')->andReturn('CAPTURE');
		$order->shouldReceive('status')->andReturn(new OrderStatus(OrderStatus::CREATED));
		$order->shouldReceive('id')->andReturn('PP-1');

		return $order;
	}

	public function tearDown(): void
	{
		unset($_GET['ppcp_resume_nonce']);
		unset($_POST['woocommerce_change_payment'], $_POST['wc-ppcp-credit-card-gateway-payment-token']);
		parent::tearDown();
	}

	/**
	 * Stubs WC()->session with a get()/set() pair backed by the given array,
	 * so a marker written by set() is visible to a later get() in the same test.
	 */
	private function stubStatefulSession(array &$store): void
	{
		$woocommerce = Mockery::mock(\WooCommerce::class);
		$session = Mockery::mock(\WC_Session::class);
		when('WC')->justReturn($woocommerce);
		$woocommerce->session = $session;

		$session->shouldReceive('get')->andReturnUsing(static function (string $key) use (&$store) {
			return $store[$key] ?? null;
		});
		$session->shouldReceive('set')->andReturnUsing(static function (string $key, $value) use (&$store) {
			$store[$key] = $value;
		});
	}

	/**
	 * Builds a CreditCardGateway whose is_free_trial_order() check treats
	 * WooCommerce Subscriptions as active, regardless of whether the real
	 * WC_Subscriptions class is loaded in the test environment.
	 */
	private function freeTrialGateway(): CreditCardGateway
	{
		return new CreditCardGatewayFreeTrialStub(
			$this->orderProcessor,
			$this->config,
			$this->dcc_configuration,
			$this->creditCardIcons,
			$this->sessionHandler,
			$this->refundProcessor,
			$this->transactionUrlProvider,
			$this->subscriptionHelper,
			$this->paymentsEndpoint,
			$this->environment,
			$this->orderEndpoint,
			$this->captureCardPayment,
			$this->wcPaymentTokens,
			$this->logger,
			$this->vaultCustomerOwnership
		);
	}

	/**
	 * Sets up the request/session state required to reach the subscription
	 * change-payment branch of process_payment().
	 */
	private function enterSubscriptionChangePaymentContext(string $token_id): void
	{
		$_POST['woocommerce_change_payment'] = '1';
		$_POST['wc-ppcp-credit-card-gateway-payment-token'] = $token_id;

		$woocommerce = Mockery::mock(\WooCommerce::class);
		$session = Mockery::mock(\WC_Session::class);
		when('WC')->justReturn($woocommerce);
		$woocommerce->session = $session;
		$session->shouldReceive('set')->andReturn([]);
		$session->shouldReceive('get')->andReturn('');

		$this->subscriptionHelper->shouldReceive('has_subscription')->andReturn(true);
		$this->subscriptionHelper->shouldReceive('is_subscription_change_payment')->andReturn(true);
	}

	/**
	 * Builds a CreditCardGateway whose get_return_url() returns a string. The
	 * shared WC_Payment_Gateway stub returns the order object, which would
	 * violate add_payment_token_to_order()'s string type hint.
	 */
	private function subscriptionChangeGateway(): CreditCardGateway
	{
		return new CreditCardGatewayReturnUrlStub(
			$this->orderProcessor,
			$this->config,
			$this->dcc_configuration,
			$this->creditCardIcons,
			$this->sessionHandler,
			$this->refundProcessor,
			$this->transactionUrlProvider,
			$this->subscriptionHelper,
			$this->paymentsEndpoint,
			$this->environment,
			$this->orderEndpoint,
			$this->captureCardPayment,
			$this->wcPaymentTokens,
			$this->logger,
			$this->vaultCustomerOwnership
		);
	}

	/**
	 * Builds the WC_Order mock used in the subscription change-payment tests and
	 * wires it to wc_get_order().
	 */
	private function subscriptionChangeOrder()
	{
		$wc_order = Mockery::mock(WC_Order::class);
		$wc_order->shouldReceive('get_id')->andReturn(1);
		$wc_order->shouldReceive('get_meta')->andReturn('');
		$wc_order->shouldReceive('get_total')->andReturn(10);
		when('wc_get_order')->justReturn($wc_order);

		return $wc_order;
	}

}

/**
 * Test double that returns a string return URL. The shared WC_Payment_Gateway
 * stub returns the order object, which would violate the string type hint of
 * CreditCardGateway::add_payment_token_to_order().
 */
class CreditCardGatewayReturnUrlStub extends CreditCardGateway
{
	protected function get_return_url( $order = null ) {
		return 'http://example.test/return';
	}
}

/**
 * Test double that treats WooCommerce Subscriptions as active, so
 * is_free_trial_order() is driven purely by the order total and the
 * staged subscriptions rather than by the real WC_Subscriptions class.
 */
class CreditCardGatewayFreeTrialStub extends CreditCardGateway
{
	protected function is_wcs_plugin_active(): bool {
		return true;
	}
}
