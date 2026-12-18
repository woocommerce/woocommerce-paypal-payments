<?php
declare(strict_types=1);

namespace WooCommerce\PayPalCommerce\OrderEndpoints\Endpoint;

use RuntimeException;
use WooCommerce\PayPalCommerce\TestCase;

/**
 * @covers \WooCommerce\PayPalCommerce\OrderEndpoints\Endpoint\RequestData
 */
class RequestDataTest extends TestCase {

    private RequestData $sut;

    protected function setUp(): void {
        parent::setUp();

        $this->sut = new RequestData();
        unset($_POST['post_data']);
    }

    protected function tearDown(): void {
        unset($_POST['post_data']);

        parent::tearDown();
    }

    public function test_with_checkout_form_post_data_exposes_form_encoded_during_callback(): void {
        $seen = null;

        $result = $this->sut->with_checkout_form_post_data(
            ['form_encoded' => 'billing_email=test%40example.com&gift_wrap=1'],
            static function () use (&$seen) {
                $seen = $_POST['post_data'] ?? null;

                return 'done';
            }
        );

        $this->assertSame('billing_email=test%40example.com&gift_wrap=1', $seen);
        $this->assertSame('done', $result);
        $this->assertArrayNotHasKey('post_data', $_POST);
    }

    public function test_with_checkout_form_post_data_leaves_existing_post_data_untouched(): void {
        $_POST['post_data'] = 'existing=1';
        $seen               = null;

        $this->sut->with_checkout_form_post_data(
            ['form_encoded' => 'gift_wrap=1'],
            static function () use (&$seen): void {
                $seen = $_POST['post_data'] ?? null;
            }
        );

        $this->assertSame('existing=1', $seen);
        $this->assertSame('existing=1', $_POST['post_data']);
    }

    public function test_with_checkout_form_post_data_removes_post_data_when_callback_throws(): void {
        try {
            $this->sut->with_checkout_form_post_data(
                ['form_encoded' => 'gift_wrap=1'],
                static function (): void {
                    throw new RuntimeException('Callback failed.');
                }
            );

            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Callback failed.', $exception->getMessage());
        }

        $this->assertArrayNotHasKey('post_data', $_POST);
    }
}
