<?php

declare(strict_types=1);

use Buckaroo\Woocommerce\Admin\GeneralSettings;
use Buckaroo\Woocommerce\Admin\PaymentMethodSettings;
use Buckaroo\Woocommerce\Core\PaymentGatewayRegistry;
use Buckaroo\Woocommerce\Gateways\AbstractPaymentGateway;
use Buckaroo\Woocommerce\Gateways\Afterpay\AfterpayNewGateway;
use Buckaroo\Woocommerce\Gateways\Afterpay\AfterpayOldGateway;
use Buckaroo\Woocommerce\Gateways\Ideal\IdealGateway;

/**
 * The old Riverty integration is listed as a legacy method. The main
 * settings grid shows it only while it is enabled; the Payment Methods page shows
 * it only in its own "Legacy payment methods" section, in every mode.
 */
class Test_LegacyPaymentMethods extends WP_UnitTestCase
{
    private const LEGACY_TITLE = 'Riverty (Legacy Gateway)';

    private AbstractPaymentGateway $legacy;

    private array $originalGateways;

    private $previousSection;

    protected function setUp(): void
    {
        parent::setUp();

        global $current_section;
        $this->previousSection = $current_section;

        // The admin lists read WooCommerce's gateway list; give it a known set.
        $this->legacy = new AfterpayOldGateway();
        $this->originalGateways = WC()->payment_gateways()->payment_gateways;
        WC()->payment_gateways()->payment_gateways = [
            'buckaroo_afterpay' => $this->legacy,
            'buckaroo_afterpaynew' => new AfterpayNewGateway(),
            'buckaroo_ideal' => new IdealGateway(),
        ];
    }

    protected function tearDown(): void
    {
        global $current_section;
        $current_section = $this->previousSection;

        WC()->payment_gateways()->payment_gateways = $this->originalGateways;

        parent::tearDown();
    }

    public function test_only_the_old_riverty_gateway_is_legacy_and_it_is_renamed(): void
    {
        $this->assertSame('Buckaroo ' . self::LEGACY_TITLE, $this->legacy->get_method_title());

        $registered = new ReflectionProperty(PaymentGatewayRegistry::class, 'gateways');
        $registered->setAccessible(true);

        $legacyClasses = [];
        foreach ($registered->getValue(new PaymentGatewayRegistry()) as $method) {
            $gateway = new $method['gateway_class']();
            if ($gateway->isLegacy()) {
                $legacyClasses[] = $method['gateway_class'];
            }
        }

        $this->assertSame([AfterpayOldGateway::class], $legacyClasses);
    }

    public function test_main_grid_hides_the_legacy_method_while_it_is_inactive(): void
    {
        $this->setLegacyState('no', 'test');

        $html = $this->renderMainGrid();

        $this->assertStringNotContainsString(self::LEGACY_TITLE, $html);
        $this->assertSame(
            1,
            substr_count($html, '<div class="buckaroo-payment-card-title">Riverty'),
            'Only the current Riverty method is listed, under any name'
        );
        $this->assertSame(1, $this->countCardsTitled($html, 'Riverty'));
    }

    /** @dataProvider enabledModes */
    public function test_main_grid_shows_the_legacy_method_while_it_is_enabled(string $mode, string $pillClass): void
    {
        $this->setLegacyState('yes', $mode);

        $card = $this->cardTitled($this->renderMainGrid(), self::LEGACY_TITLE);

        $this->assertNotNull($card, 'The enabled legacy method is listed on the main grid');
        $this->assertStringContainsString('class="bk-status-pill ' . $pillClass . '"', $card);
        $this->assertSame(1, $this->countCardsTitled($this->renderMainGrid(), 'Riverty'), 'The current Riverty method is still listed');
    }

    public static function enabledModes(): array
    {
        return [
            'test' => ['test', 'bk-status--test'],
            'live' => ['live', 'bk-status--live'],
        ];
    }

    /** @dataProvider allStates */
    public function test_payment_methods_page_lists_the_legacy_method_only_in_its_own_section(string $enabled, string $mode, string $pillClass): void
    {
        $this->setLegacyState($enabled, $mode);

        $html = $this->renderPaymentMethodsPage();
        $heading = '<h2>Legacy payment methods</h2>';

        $this->assertSame(1, substr_count($html, $heading));
        [$regular, $legacy] = explode($heading, $html);

        $this->assertStringNotContainsString('data-gateway_id="buckaroo_afterpay"', $regular);
        $this->assertStringNotContainsString(self::LEGACY_TITLE, $regular);
        $this->assertStringContainsString('data-gateway_id="buckaroo_afterpaynew"', $regular);

        $card = $this->cardTitled($legacy, self::LEGACY_TITLE);
        $this->assertNotNull($card, 'The legacy section lists the legacy method');
        $this->assertStringContainsString('data-gateway_id="buckaroo_afterpay"', $card);
        $this->assertStringContainsString('class="bk-status-pill ' . $pillClass . '"', $card);
        $this->assertStringContainsString('wc-payment-gateway-method-toggle-enabled', $card, 'The enable toggle is shown');
        $this->assertStringContainsString('section=buckaroo_afterpay', $card, 'The settings link opens the legacy method');
        $this->assertSame(1, substr_count($legacy, 'buckaroo-gateway-list__card'), 'Only legacy methods are in the legacy section');
    }

    public static function allStates(): array
    {
        return [
            'inactive' => ['no', 'test', 'bk-status--disabled'],
            'test' => ['yes', 'test', 'bk-status--test'],
            'live' => ['yes', 'live', 'bk-status--live'],
        ];
    }

    private function setLegacyState(string $enabled, string $mode): void
    {
        $this->legacy->enabled = $enabled;
        $this->legacy->mode = $mode;
    }

    private function renderMainGrid(): string
    {
        ob_start();
        (new GeneralSettings(new PaymentMethodSettings()))->render_payment_list();

        return (string) ob_get_clean();
    }

    private function renderPaymentMethodsPage(): string
    {
        global $current_section;
        $current_section = 'methods';

        ob_start();
        (new GeneralSettings(new PaymentMethodSettings()))->output();

        return (string) ob_get_clean();
    }

    /** @return string[] The HTML of each card on the page. */
    private function cards(string $html): array
    {
        return array_slice(preg_split('/<div class="buckaroo-payment-card[ "]/', $html), 1);
    }

    private function cardTitled(string $html, string $title): ?string
    {
        foreach ($this->cards($html) as $card) {
            if (strpos($card, '<div class="buckaroo-payment-card-title">' . $title . '</div>') !== false) {
                return $card;
            }
        }

        return null;
    }

    private function countCardsTitled(string $html, string $title): int
    {
        return count(array_filter(
            $this->cards($html),
            fn (string $card) => strpos($card, '<div class="buckaroo-payment-card-title">' . $title . '</div>') !== false
        ));
    }
}
