<?php

declare(strict_types=1);

use Buckaroo\Woocommerce\Gateways\Bancontact\BancontactGateway;
use Buckaroo\Woocommerce\Services\BuckarooClient;
use BuckarooDeps\Buckaroo\Transaction\Client;
use BuckarooDeps\Buckaroo\Transaction\Request\HttpClient\HttpClientInterface;

/**
 * Bancontact can redirect to Buckaroo (default) or take the card details in the
 * checkout with Hosted Fields, which Buckaroo processes as a card payment.
 */
class Test_BancontactHostedFields extends WP_UnitTestCase
{
    private const OPTION = 'woocommerce_buckaroo_bancontactmrcash_settings';

    /** @var array<string, mixed> */
    private $server = [];

    /** @var WC_Order|null */
    private $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->server = $_SERVER;
        $_SERVER['HTTPS'] = 'on';
        update_option('woocommerce_buckaroo_mastersettings_settings', ['culture' => 'en-US']);
    }

    protected function tearDown(): void
    {
        global $wp;
        unset($wp->query_vars['order-pay']);
        $_POST = [];
        $_SERVER = $this->server;
        if ($this->order instanceof WC_Order) {
            $this->order->delete(true);
        }
        delete_option(self::OPTION);
        delete_option('woocommerce_buckaroo_mastersettings_settings');
        wc_clear_notices();

        parent::tearDown();
    }

    public function test_redirect_is_the_default_method(): void
    {
        $gateway = new BancontactGateway();
        $field = $gateway->form_fields['bancontactmethod'];

        $this->assertSame('select', $field['type']);
        $this->assertSame('redirect', $field['default']);
        $this->assertSame(['redirect', 'encrypt'], array_keys($field['options']));
        $this->assertFalse($gateway->usesHostedFields());
        $this->assertTrue($gateway->redirectsToPaymentPage());
        $this->assertFalse($gateway->has_fields());
    }

    public function test_bancontact_has_its_own_hosted_fields_credentials(): void
    {
        $fields = (new BancontactGateway())->form_fields;

        $this->assertSame('password', $fields['hosted_fields_client_id']['type']);
        $this->assertSame('password', $fields['hosted_fields_client_secret']['type']);
    }

    public function test_inline_method_uses_hosted_fields_over_https(): void
    {
        $gateway = $this->gateway('encrypt');

        $this->assertTrue($gateway->usesHostedFields());
        $this->assertFalse($gateway->redirectsToPaymentPage());
        $this->assertTrue($gateway->has_fields());
        $this->assertSame('', $gateway->getRedirectNoticeHtml());
    }

    public function test_inline_method_falls_back_to_redirect_without_https(): void
    {
        unset($_SERVER['HTTPS']);
        $_SERVER['SERVER_PORT'] = 80;

        $this->assertFalse($this->gateway('encrypt')->usesHostedFields());
    }

    public function test_redirect_method_sends_a_bancontact_pay(): void
    {
        $_POST = wp_slash(['buckaroo_bancontactmrcash-encrypted-data' => 'session-123']);

        $service = $this->sentService($this->gateway('redirect'));

        $this->assertSame('bancontactmrcash', $service['name']);
        $this->assertSame('Pay', $service['action']);
        $this->assertSame([], $service['parameters'] ?? []);
    }

    public function test_inline_method_pays_with_the_hosted_fields_session(): void
    {
        $_POST = wp_slash(['buckaroo_bancontactmrcash-encrypted-data' => 'session-123']);

        $service = $this->sentService($this->gateway('encrypt'));

        $this->assertSame('bancontactmrcash', $service['name']);
        $this->assertSame('PayWithToken', $service['action']);
        $this->assertSame(
            [['Name' => 'SessionId', 'Value' => 'session-123']],
            $this->parameters($service)
        );
    }

    public function test_inline_method_without_a_session_is_not_sent(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Please complete the card form before proceeding.');

        $this->gateway('encrypt')->newPaymentProcessorInstance($this->order())->getBody();
    }

    public function test_refunds_stay_on_the_bancontact_service(): void
    {
        $gateway = $this->gateway('encrypt');
        $order = $this->order();
        $order->set_transaction_id('F1A2B3C4D5E6F7A8B9C0D1E2F3A4B5C6');
        $order->save();

        $service = $this->send($gateway->newRefundProcessorInstance($order, 10.00, 'Test'));

        $this->assertSame('bancontactmrcash', $service['name']);
        $this->assertSame('Refund', $service['action']);
    }

    public function test_checkout_requires_the_card_form_in_inline_method(): void
    {
        $this->gateway('encrypt')->validate_fields();

        $this->assertSame(1, wc_notice_count('error'));
    }

    public function test_checkout_accepts_a_submitted_card_form(): void
    {
        $_POST = wp_slash(['buckaroo_bancontactmrcash-encrypted-data' => 'session-123']);

        $this->gateway('encrypt')->validate_fields();

        $this->assertSame(0, wc_notice_count('error'));
    }

    public function test_checkout_needs_no_card_form_in_redirect_method(): void
    {
        $this->gateway('redirect')->validate_fields();

        $this->assertSame(0, wc_notice_count('error'));
    }

    public function test_inline_checkout_form_has_name_number_and_expiry_but_no_cvc(): void
    {
        $html = $this->paymentFields($this->gateway('encrypt'));

        foreach (['name', 'number', 'expiry'] as $field) {
            $this->assertStringContainsString('id="buckaroo_bancontactmrcash-' . $field . '-wrapper"', $html);
            $this->assertStringContainsString('id="buckaroo_bancontactmrcash-' . $field . '-error"', $html);
        }
        $this->assertStringNotContainsString('cvc', $html);
        $this->assertStringContainsString('name="buckaroo_bancontactmrcash-encrypted-data"', $html);
    }

    public function test_redirect_checkout_shows_no_card_form(): void
    {
        $html = $this->paymentFields($this->gateway('redirect'));

        $this->assertStringNotContainsString('-wrapper', $html);
        $this->assertStringNotContainsString('encrypted-data', $html);
    }

    public function test_pay_for_order_page_falls_back_to_redirect(): void
    {
        $this->onPayForOrderPage();
        $gateway = $this->gateway('encrypt');

        $this->assertFalse($gateway->usesHostedFields());
        $this->assertFalse($gateway->has_fields());
        $this->assertStringNotContainsString('encrypted-data', $this->paymentFields($gateway));
    }

    public function test_pay_for_order_page_accepts_the_payment_without_a_card_form(): void
    {
        $this->onPayForOrderPage();

        $this->gateway('encrypt')->validate_fields();

        $this->assertSame(0, wc_notice_count('error'));
    }

    public function test_pay_for_order_page_sends_a_bancontact_pay(): void
    {
        $this->onPayForOrderPage();

        $service = $this->sentService($this->gateway('encrypt'));

        $this->assertSame('bancontactmrcash', $service['name']);
        $this->assertSame('Pay', $service['action']);
    }

    private function onPayForOrderPage(): void
    {
        global $wp;
        $wp->query_vars['order-pay'] = 123;
    }

    private function gateway(string $method): BancontactGateway
    {
        update_option(self::OPTION, [
            'enabled' => 'yes',
            'mode' => 'test',
            'bancontactmethod' => $method,
        ]);

        return new BancontactGateway();
    }

    private function order(): WC_Order
    {
        $this->order = wc_create_order();
        $this->order->set_address([
            'first_name' => 'Jan',
            'last_name' => 'Peeters',
            'address_1' => 'Grote Markt 1',
            'city' => 'Brussel',
            'postcode' => '1000',
            'country' => 'BE',
            'email' => 'test@email.com',
        ], 'billing');
        $this->order->set_total('10.00');
        $this->order->save();

        return $this->order;
    }

    private function paymentFields(BancontactGateway $gateway): string
    {
        ob_start();
        $gateway->payment_fields();

        return (string) ob_get_clean();
    }

    /** The service the SDK sends to Buckaroo for a payment of a new order. */
    private function sentService(BancontactGateway $gateway): array
    {
        return $this->send($gateway->newPaymentProcessorInstance($this->order()));
    }

    /**
     * Process through the real client with a stubbed HTTP client, and return
     * the first service in the request.
     */
    private function send($processor): array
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

        $client->process($processor);

        $data = json_decode((string) $http->sent, true);

        return $data['Services']['ServiceList'][0];
    }

    /** @return array<int, array<string, mixed>> */
    private function parameters(array $service): array
    {
        return array_map(
            static function (array $parameter): array {
                return ['Name' => $parameter['Name'], 'Value' => $parameter['Value']];
            },
            $service['parameters'] ?? []
        );
    }
}
