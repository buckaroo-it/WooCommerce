<?php

declare(strict_types=1);

use Buckaroo\Woocommerce\Admin\GeneralSettings;
use Buckaroo\Woocommerce\Admin\PaymentMethodSettings;
use Buckaroo\Woocommerce\Gateways\Alipay\AlipayGateway;
use Buckaroo\Woocommerce\Gateways\Applepay\ApplepayGateway;

/**
 * The "Enabled" toggle on the Payment Methods page switches a method through
 * WooCommerce's own gateway toggle action. The page is not WooCommerce's gateway
 * table, so admin-settings.js does the request; these tests cover what it needs.
 */
class Test_PaymentMethodsToggle extends WP_Ajax_UnitTestCase
{
    private array $originalGateways;

    private $previousSection;

    protected function setUp(): void
    {
        parent::setUp();

        global $current_section;
        $this->previousSection = $current_section;

        $this->originalGateways = WC()->payment_gateways()->payment_gateways;
    }

    protected function tearDown(): void
    {
        global $current_section;
        $current_section = $this->previousSection;

        WC()->payment_gateways()->payment_gateways = $this->originalGateways;

        parent::tearDown();
    }

    /** @dataProvider cardStates */
    public function test_payment_methods_card_carries_both_toggle_states(string $enabled, string $mode, string $pillClass, string $pillLabel, string $enabledClass, string $enabledLabel): void
    {
        $this->useGateways(['enabled' => $enabled, 'mode' => $mode]);

        $card = $this->renderPaymentMethodsPage();

        $this->assertStringContainsString('data-gateway_id="buckaroo_alipay"', $card);
        $this->assertStringContainsString('class="bk-status-pill ' . $pillClass . '"', $card);
        $this->assertStringContainsString('<span class="bk-status-pill-label">' . $pillLabel . '</span>', $card);
        $this->assertStringContainsString('data-enabled-class="' . $enabledClass . '"', $card);
        $this->assertStringContainsString('data-enabled-label="' . $enabledLabel . '"', $card);
        $this->assertStringContainsString('data-disabled-label="Inactive"', $card);
        $this->assertStringContainsString('data-enabled-label="The &quot;Buckaroo Alipay&quot; payment method is currently enabled"', $card);
        $this->assertStringContainsString('data-disabled-label="The &quot;Buckaroo Alipay&quot; payment method is currently disabled"', $card);
        $state = $enabled === 'yes' ? 'enabled' : 'disabled';
        $this->assertMatchesRegularExpression('/<a class="wc-payment-gateway-method-toggle-enabled"[^>]* aria-label="The &quot;Buckaroo Alipay&quot; payment method is currently ' . $state . '"/', $card, 'The link carries the label');
        $this->assertDoesNotMatchRegularExpression('/<span class="woocommerce-input-toggle[^>]* aria-label=/', $card, 'The toggle span has no label of its own');
        $this->assertStringContainsString('data-enabled-text="Yes" data-disabled-text="No">' . ($enabled === 'yes' ? 'Yes' : 'No') . '</span>', $card);
    }

    public static function cardStates(): array
    {
        return [
            'inactive in test' => ['no', 'test', 'bk-status--disabled', 'Inactive', 'bk-status--test', 'Test'],
            'inactive in live' => ['no', 'live', 'bk-status--disabled', 'Inactive', 'bk-status--live', 'Active'],
            'test' => ['yes', 'test', 'bk-status--test', 'Test', 'bk-status--test', 'Test'],
            'live' => ['yes', 'live', 'bk-status--live', 'Active', 'bk-status--live', 'Active'],
        ];
    }

    public function test_main_grid_cards_have_no_toggle(): void
    {
        $this->useGateways(['enabled' => 'yes', 'mode' => 'live']);

        ob_start();
        (new GeneralSettings(new PaymentMethodSettings()))->render_payment_list();
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('<span class="bk-status-pill-label">Active</span>', $html);
        $this->assertStringNotContainsString('wc-payment-gateway-method-toggle-enabled', $html);
    }

    public function test_woocommerce_toggle_switches_a_method_off_and_on(): void
    {
        $this->_setRole('administrator');
        $this->useGateways(['enabled' => 'yes', 'mode' => 'test']);

        $this->assertSame(['success' => true, 'data' => false], $this->toggle('buckaroo_alipay'));
        $this->assertSame('no', get_option('woocommerce_buckaroo_alipay_settings')['enabled']);

        $this->assertSame(['success' => true, 'data' => true], $this->toggle('buckaroo_alipay'));
        $this->assertSame('yes', get_option('woocommerce_buckaroo_alipay_settings')['enabled']);
    }

    public function test_woocommerce_toggle_sends_a_method_without_its_credentials_to_setup(): void
    {
        $this->_setRole('administrator');
        update_option('woocommerce_buckaroo_applepay_settings', ['enabled' => 'no', 'mode' => 'test', 'merchant_guid' => '']);
        WC()->payment_gateways()->payment_gateways = ['buckaroo_applepay' => new ApplepayGateway()];

        $this->assertSame(['success' => false, 'data' => 'needs_setup'], $this->toggle('buckaroo_applepay'));
        $this->assertSame('no', get_option('woocommerce_buckaroo_applepay_settings')['enabled']);
    }

    /** @dataProvider credentialStates */
    public function test_gateway_needs_setup_only_without_its_credentials(array $settings, bool $needsSetup): void
    {
        update_option('woocommerce_buckaroo_applepay_settings', $settings);

        $this->assertSame($needsSetup, (new ApplepayGateway())->needs_setup());
    }

    public static function credentialStates(): array
    {
        return [
            'missing merchant GUID' => [['mode' => 'test', 'merchant_guid' => ''], true],
            'merchant GUID set' => [['mode' => 'test', 'merchant_guid' => 'merchant-guid'], false],
        ];
    }

    public function test_gateway_without_required_credentials_never_needs_setup(): void
    {
        update_option('woocommerce_buckaroo_alipay_settings', ['mode' => 'live']);

        $this->assertFalse((new AlipayGateway())->needs_setup());
    }

    private function useGateways(array $alipaySettings): void
    {
        update_option('woocommerce_buckaroo_alipay_settings', $alipaySettings);
        WC()->payment_gateways()->payment_gateways = ['buckaroo_alipay' => new AlipayGateway()];
    }

    private function renderPaymentMethodsPage(): string
    {
        global $current_section;
        $current_section = 'methods';

        ob_start();
        (new GeneralSettings(new PaymentMethodSettings()))->output();

        return (string) ob_get_clean();
    }

    /** Run WooCommerce's gateway toggle action the way admin-settings.js calls it. */
    private function toggle(string $gatewayId): array
    {
        $this->_last_response = '';
        $_POST = [
            'security' => wp_create_nonce('woocommerce-toggle-payment-gateway-enabled'),
            'gateway_id' => $gatewayId,
        ];

        try {
            $this->_handleAjax('woocommerce_toggle_gateway_enabled');
        } catch (WPAjaxDieContinueException $e) {
            // wp_send_json ends the request
        }

        return json_decode($this->_last_response, true);
    }
}
