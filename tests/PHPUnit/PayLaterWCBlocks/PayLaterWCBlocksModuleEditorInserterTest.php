<?php
declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\PayLaterWCBlocks;

use Mockery;
use WooCommerce\PayPalCommerce\Assets\AssetGetter;
use WooCommerce\PayPalCommerce\Blocks\HookedBlocksRegistrar;
use WooCommerce\PayPalCommerce\Button\Helper\MessagesApply;
use WooCommerce\PayPalCommerce\TestCase;
use WooCommerce\PayPalCommerce\Vendor\Psr\Container\ContainerInterface;
use WooCommerce\PayPalCommerce\WcGateway\Helper\SettingsStatus;

use function Brain\Monkey\Actions\expectAdded;
use function Brain\Monkey\Filters\expectApplied;
use function Brain\Monkey\Functions\when;

class PayLaterWCBlocksModuleEditorInserterTest extends TestCase
{
	private const HANDLE = 'ppcp-checkout-paylater-block-editor-inserter';

	private array $registered_dependencies = [];
	private array $localized = [];
	private array $enqueued = [];

	public function setUp(): void
	{
		parent::setUp();

		$this->registered_dependencies = [];
		$this->localized = [];
		$this->enqueued = [];

		when('get_current_screen')->justReturn(null);
		when('wp_register_script')->alias(function (string $handle, string $src, array $deps = []): void {
			$this->registered_dependencies[$handle] = $deps;
		});
		when('wp_localize_script')->alias(function (string $handle, string $object_name, array $data): void {
			$this->localized[$handle][$object_name] = $data;
		});
		when('wp_enqueue_script')->alias(function (string $handle): void {
			$this->enqueued[] = $handle;
		});
	}

	private function run_editor_assets_callback(bool $cart_messaging_enabled): void
	{
		expectApplied('woocommerce.feature-flags.woocommerce_paypal_payments.paylater_wc_blocks_enabled')
			->andReturn(true);

		$callback = null;
		expectAdded('enqueue_block_editor_assets')
			->whenHappen(static function ($registered_callback) use (&$callback): void {
				$callback = $registered_callback;
			});

		$messages_apply = Mockery::mock(MessagesApply::class);
		$messages_apply->allows('for_country')->andReturn(true);

		$settings_status = Mockery::mock(SettingsStatus::class);
		$settings_status->allows('is_pay_later_messaging_enabled_for_location')
			->with('cart')
			->andReturn($cart_messaging_enabled);

		$asset_getter = Mockery::mock(AssetGetter::class);
		$asset_getter->allows('get_asset_url')->andReturn('https://example.com/inserter.js');

		$registrar = Mockery::mock(HookedBlocksRegistrar::class)->shouldIgnoreMissing();

		$services = [
			'button.helper.messages-apply' => $messages_apply,
			'wcgateway.settings.status' => $settings_status,
			'paylater-wc-blocks.asset_getter' => $asset_getter,
			'paylater-wc-blocks.hooked-blocks-registrar' => $registrar,
			'ppcp.asset-version' => '1.0.0',
		];
		$container = Mockery::mock(ContainerInterface::class);
		$container->allows('get')->andReturnUsing(static fn (string $id) => $services[$id]);

		(new PayLaterWCBlocksModule())->run($container);

		$callback();
	}

	/**
	 * GIVEN the cart Pay Later messaging is enabled
	 * WHEN the block editor assets are enqueued in the post editor
	 * THEN the cart block inserter script is registered with wp-hooks among its dependencies
	 * AND it is enqueued
	 */
	public function test_inserter_script_depends_on_wp_hooks_when_enqueued_in_post_editor(): void
	{
		$this->run_editor_assets_callback(true);

		$this->assertContains('wp-hooks', $this->registered_dependencies[self::HANDLE]);
		$this->assertSame([self::HANDLE], $this->enqueued);
	}

	/**
	 * GIVEN the cart Pay Later messaging placement is <state>
	 * WHEN the block editor assets are enqueued in the post editor
	 * THEN the inserter script is told whether the placement is enabled
	 *
	 * @dataProvider cart_placement_provider
	 */
	public function test_inserter_script_receives_cart_placement_setting(bool $cart_messaging_enabled): void
	{
		$this->run_editor_assets_callback($cart_messaging_enabled);

		$this->assertSame(
			['placementEnabled' => $cart_messaging_enabled],
			$this->localized[self::HANDLE]['PcpCartPayLaterBlockInserter']
		);
	}

	public function cart_placement_provider(): array
	{
		return [
			'cart placement enabled' => [true],
			'cart placement disabled' => [false],
		];
	}
}
