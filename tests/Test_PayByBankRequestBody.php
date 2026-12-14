<?php

declare(strict_types=1);

use Buckaroo\Woocommerce\Gateways\PayByBank\PayByBankGateway;
use Buckaroo\Woocommerce\Services\BuckarooClient;
use BuckarooDeps\Buckaroo\Transaction\Client;
use BuckarooDeps\Buckaroo\Transaction\Request\HttpClient\HttpClientInterface;

/**
 * PayByBank sends the shopper's country instead of a bank, so Buckaroo can
 * list that country's banks on its payment page.
 */
class Test_PayByBankRequestBody extends WP_UnitTestCase
{
    /** @var WC_Order|null */
    private $order;

    protected function setUp(): void
    {
        parent::setUp();

        update_option('woocommerce_buckaroo_mastersettings_settings', ['culture' => 'en-US']);
    }

    protected function tearDown(): void
    {
        $_POST = [];
        if ($this->order instanceof WC_Order) {
            $this->order->delete(true);
        }
        delete_option('woocommerce_buckaroo_mastersettings_settings');

        parent::tearDown();
    }

    /**
     * @dataProvider countries
     */
    public function test_the_request_sends_the_billing_country_code(string $country): void
    {
        $parameters = $this->sentParameters($this->order($country, $country));

        $this->assertSame([['Name' => 'CountryCode', 'Value' => $country]], $parameters);
    }

    public static function countries(): array
    {
        return [
            'Netherlands' => ['NL'],
            'Belgium' => ['BE'],
            'Germany' => ['DE'],
        ];
    }

    public function test_the_billing_country_wins_over_the_shipping_country(): void
    {
        $body = $this->body($this->order('BE', 'DE'));

        $this->assertSame('BE', $body['countryCode']);
    }

    public function test_the_shipping_country_is_used_without_a_billing_country(): void
    {
        $body = $this->body($this->order('', 'DE'));

        $this->assertSame('DE', $body['countryCode']);
    }

    public function test_no_country_code_is_sent_without_a_country(): void
    {
        $body = $this->body($this->order('', ''));

        $this->assertArrayNotHasKey('countryCode', $body);
    }

    public function test_no_bank_is_sent_even_when_one_is_posted(): void
    {
        $_POST = wp_slash(['buckaroo-paybybank-issuer' => 'INGBNL2A']);

        $body = $this->body($this->order('NL', 'NL'));

        $this->assertArrayNotHasKey('issuer', $body);
        $this->assertTrue($body['continueOnIncomplete']);
    }

    public function test_the_bank_selection_display_setting_is_removed(): void
    {
        $gateway = new PayByBankGateway();

        $this->assertArrayNotHasKey('displaymode', $gateway->form_fields);
    }

    public function test_the_checkout_shows_no_bank_selection(): void
    {
        ob_start();
        (new PayByBankGateway())->payment_fields();
        $html = (string) ob_get_clean();

        $this->assertStringNotContainsString('buckaroo-paybybank-issuer', $html);
        $this->assertStringNotContainsString('bk-paybybank', $html);
    }

    public function test_checkout_passes_without_a_selected_bank(): void
    {
        wc_clear_notices();

        (new PayByBankGateway())->validate_fields();

        $this->assertSame(0, wc_notice_count('error'));
    }

    private function order(string $billingCountry, string $shippingCountry): WC_Order
    {
        $address = [
            'first_name' => 'Jan',
            'last_name' => 'Jansen',
            'address_1' => 'Kerkstraat 1',
            'city' => 'Heerenveen',
            'postcode' => '8441ER',
            'email' => 'test@email.com',
        ];

        $this->order = wc_create_order();
        $this->order->set_address($address + ['country' => $billingCountry], 'billing');
        $this->order->set_address($address + ['country' => $shippingCountry], 'shipping');
        $this->order->set_total('10.00');
        $this->order->save();

        return $this->order;
    }

    private function body(WC_Order $order): array
    {
        return (new PayByBankGateway())->newPaymentProcessorInstance($order)->getBody();
    }

    /**
     * The PayByBank service parameters the SDK puts in the request to Buckaroo.
     *
     * @return array<int, array<string, mixed>>
     */
    private function sentParameters(WC_Order $order): array
    {
        $client = new BuckarooClient('test', 'website-key', 'secret-key');
        $http = new class implements HttpClientInterface {
            /** @var string|null */
            public $sent;

            public function call(string $url, array $headers, string $method, ?string $data = null)
            {
                $this->sent = $data;

                return [null, ['Key' => 'TRANSACTION', 'Status' => ['Code' => ['Code' => 790]]]];
            }
        };
        $property = new ReflectionProperty(Client::class, 'httpClient');
        $property->setAccessible(true);
        $property->setValue($client->client(), $http);

        $gateway = new PayByBankGateway();
        $client->process($gateway->newPaymentProcessorInstance($order));

        $data = json_decode((string) $http->sent, true);
        $service = $data['Services']['ServiceList'][0];

        // Lets Buckaroo show its bank selection, as no bank is sent.
        $this->assertSame('1', $data['ContinueOnIncomplete']);
        $this->assertSame('PayByBank', $service['name']);
        $this->assertSame('Pay', $service['action']);

        return array_map(
            static function (array $parameter): array {
                return ['Name' => $parameter['Name'], 'Value' => $parameter['Value']];
            },
            $service['parameters'] ?? []
        );
    }
}
