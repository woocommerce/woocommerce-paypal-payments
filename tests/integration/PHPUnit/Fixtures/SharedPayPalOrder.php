<?php
declare( strict_types=1 );

namespace WooCommerce\PayPalCommerce\Tests\Integration\Fixtures;

use Closure;
use Mockery;
use WooCommerce\PayPalCommerce\ApiClient\Endpoint\OrderEndpoint;
use WooCommerce\PayPalCommerce\ApiClient\Entity\Order;
use WooCommerce\PayPalCommerce\ApiClient\Entity\OrderStatus;
use WooCommerce\PayPalCommerce\ApiClient\Entity\PatchCollection;
use WooCommerce\PayPalCommerce\ApiClient\Exception\PayPalApiException;
use WooCommerce\PayPalCommerce\PPCP;

/**
 * One PayPal order as PayPal keeps it: an amount, and at most one capture.
 */
final class SharedPayPalOrder {

	private string $id;

	private string $status;

	private string $amount;

	private string $currency;

	private int $captures = 0;

	private string $captured_amount = '';

	private ?Closure $on_first_patch = null;

	private ?OrderEndpoint $endpoint = null;

	private bool $refuses_patch_when_completed = true;

	public function __construct( string $id, string $status, string $amount, string $currency ) {
		$this->id       = $id;
		$this->status   = $status;
		$this->amount   = $amount;
		$this->currency = $currency;

		if ( OrderStatus::COMPLETED === $status ) {
			$this->captured_amount = $amount;
			$this->captures        = 1;
		}
	}

	public function accept_patch_when_completed(): void {
		$this->refuses_patch_when_completed = false;
	}

	/**
	 * Captures the order without any WC order, as another request of the shop would.
	 */
	public function capture_by_other_request(): void {
		$this->capture( $this->order() );
	}

	/**
	 * The callback runs after the first patch is applied. It stands in for a second
	 * request that works on this PayPal order while the first request waits for PayPal.
	 */
	public function run_on_first_patch( Closure $callback ): void {
		$this->on_first_patch = $callback;
	}

	public function capture_count(): int {
		return $this->captures;
	}

	public function captured_amount(): string {
		return $this->captured_amount;
	}

	public function order(): Order {
		if ( OrderStatus::COMPLETED === $this->status ) {
			$data = PayPalOrderPresets::completedWithCapture( $this->id, '', $this->captured_amount, $this->currency );
		} else {
			$data = PayPalOrderPresets::order( $this->id, $this->status, '', $this->amount, $this->currency );
		}

		return PPCP::container()->get( 'api.factory.order' )->from_paypal_response(
			json_decode( (string) wp_json_encode( $data ) )
		);
	}

	public function endpoint(): OrderEndpoint {
		if ( null === $this->endpoint ) {
			$this->endpoint = $this->create_endpoint();
		}

		return $this->endpoint;
	}

	private function create_endpoint(): OrderEndpoint {
		$endpoint = Mockery::mock( OrderEndpoint::class );
		$endpoint->shouldReceive( 'order' )->andReturnUsing( fn(): Order => $this->order() );
		$endpoint->shouldReceive( 'patch_order_with' )->andReturnUsing(
			function ( Order $current, Order $updated ): Order {
				$this->apply_patch( $updated->purchase_units()[0]->amount()->value_str() );

				return $this->order();
			}
		);
		$endpoint->shouldReceive( 'patch' )->andReturnUsing(
			function ( string $order_id, PatchCollection $patches ): void {
				foreach ( $patches->patches() as $patch ) {
					if ( substr( $patch->path(), -7 ) === '/amount' ) {
						$this->apply_patch( (string) $patch->value()['value'] );
					}
				}
			}
		);
		$endpoint->shouldReceive( 'capture' )->andReturnUsing(
			fn( Order $order ): Order => $this->capture( $order )
		);

		return $endpoint;
	}

	private function apply_patch( string $amount ): void {
		if ( $this->refuses_patch_when_completed && OrderStatus::COMPLETED === $this->status ) {
			throw new PayPalApiException(
				(object) array(
					'name'    => 'UNPROCESSABLE_ENTITY',
					'message' => 'The requested action could not be performed.',
					'details' => array( (object) array( 'issue' => 'ORDER_ALREADY_COMPLETED' ) ),
				),
				422
			);
		}

		$this->amount = $amount;

		if ( null === $this->on_first_patch ) {
			return;
		}

		$callback             = $this->on_first_patch;
		$this->on_first_patch = null;
		$callback();
	}

	private function capture( Order $order ): Order {
		// As OrderEndpoint::capture() does.
		if ( $order->status()->is( OrderStatus::COMPLETED ) ) {
			return $order;
		}

		if ( OrderStatus::COMPLETED !== $this->status ) {
			$this->status          = OrderStatus::COMPLETED;
			$this->captured_amount = $this->amount;
			++$this->captures;
		}

		return $this->order();
	}
}
