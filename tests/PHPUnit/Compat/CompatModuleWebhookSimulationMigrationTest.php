<?php

declare( strict_types = 1 );

namespace WooCommerce\PayPalCommerce\Compat;

use WooCommerce\PayPalCommerce\TestCase;
use function Brain\Monkey\Functions\expect;
use function Brain\Monkey\Functions\when;

/**
 * @covers \WooCommerce\PayPalCommerce\Compat\CompatModule::delete_webhook_simulation_data
 */
class CompatModuleWebhookSimulationMigrationTest extends TestCase {

	private const SIMULATION_OPTION = 'ppcp-webhook-simulation';

	private object $testee;

	public function setUp(): void {
		parent::setUp();

		$this->testee = new class extends CompatModule {
			public function run_migration(): void {
				$this->delete_webhook_simulation_data();
			}
		};
	}

	/**
	 * GIVEN a store that may still hold webhook simulation data
	 * WHEN the migrate-on-update callback runs
	 * THEN the stored simulation data is deleted
	 * AND no option is written
	 */
	public function test_simulation_data_is_deleted_without_writing_options_when_migrating_on_update(): void {
		$this->stub_add_action_autorun();

		expect( 'delete_option' )->once()->with( self::SIMULATION_OPTION );
		expect( 'update_option' )->never();

		$this->testee->run_migration();
		$this->addToAssertionCount( 1 );
	}

	private function stub_add_action_autorun(): void {
		when( 'add_action' )->alias(
			static function ( string $hook, callable $cb ): void {
				if ( $hook === 'woocommerce_paypal_payments_gateway_migrate_on_update' ) {
					$cb();
				}
			}
		);
	}
}
