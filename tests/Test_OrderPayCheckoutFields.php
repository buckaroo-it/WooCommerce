<?php

declare(strict_types=1);

use Buckaroo\Woocommerce\Gateways\Afterpay\AfterpayNewGateway;
use Buckaroo\Woocommerce\Gateways\In3\In3Gateway;

/**
 * On the order-pay page there is no checkout form data, so the payment fields
 * follow the billing country of the order being paid: the fields the order
 * validation asks for are shown (BTI-1880).
 */
class Test_OrderPayCheckoutFields extends WP_UnitTestCase
{
    /** @var WC_Order|null */
    private $order;

    protected function setUp(): void
    {
        parent::setUp();

        wp_set_current_user(0);
        update_option('woocommerce_buckaroo_mastersettings_settings', ['culture' => 'en-US']);
        $_POST = [];
    }

    protected function tearDown(): void
    {
        $_POST = [];
        set_query_var('order-pay', '');
        if ($this->order instanceof WC_Order) {
            $this->order->delete(true);
        }
        delete_option('woocommerce_buckaroo_mastersettings_settings');

        parent::tearDown();
    }

    public function test_riverty_shows_the_identification_number_for_a_finnish_order(): void
    {
        $this->payOrder('FI');

        $this->assertStringContainsString('buckaroo-afterpaynew-identification-number', $this->fields(new AfterpayNewGateway()));
    }

    public function test_riverty_shows_the_birthdate_for_a_dutch_order(): void
    {
        $this->payOrder('NL');

        $fields = $this->fields(new AfterpayNewGateway());

        $this->assertStringContainsString('buckaroo-afterpaynew-birthdate', $fields);
        $this->assertStringNotContainsString('buckaroo-afterpaynew-identification-number', $fields);
    }

    public function test_in3_shows_the_birthdate_for_a_dutch_order(): void
    {
        $this->payOrder('NL');

        $this->assertStringContainsString('buckaroo-in3-birthdate', $this->fields(new In3Gateway()));
    }

    public function test_the_checkout_form_country_comes_first(): void
    {
        $_POST = ['post_data' => http_build_query(['billing_country' => 'FI'])];

        $this->assertStringContainsString('buckaroo-afterpaynew-identification-number', $this->fields(new AfterpayNewGateway()));
    }

    private function payOrder(string $country): void
    {
        $this->order = wc_create_order();
        $this->order->set_billing_country($country);
        $this->order->set_billing_phone('0612345678');
        $this->order->save();

        set_query_var('order-pay', (string) $this->order->get_id());
    }

    private function fields($gateway): string
    {
        ob_start();
        $gateway->payment_fields();

        return (string) ob_get_clean();
    }
}
