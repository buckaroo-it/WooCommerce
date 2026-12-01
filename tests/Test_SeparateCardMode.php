<?php

declare(strict_types=1);

use Buckaroo\Woocommerce\Gateways\CreditCard\Cards\VisaGateway;
use Buckaroo\Woocommerce\Gateways\CreditCard\CreditCardGateway;
use PHPUnit\Framework\TestCase;

/**
 * Transaction mode of the cards shown separately in the checkout (BTI-2232).
 */
class Test_SeparateCardMode extends TestCase
{
    private const GENERIC_OPTION = 'woocommerce_buckaroo_creditcard_settings';

    private const VISA_OPTION = 'woocommerce_buckaroo_creditcard_visa_settings';

    protected function tearDown(): void
    {
        delete_option(self::GENERIC_OPTION);
        delete_option(self::VISA_OPTION);
        delete_option('woocommerce_buckaroo_creditcard_mastercard_settings');
        // Gateway saves turn autoload off in the database only, so the
        // autoloaded copy of a deleted option would stay in the cache.
        wp_cache_flush();
        parent::tearDown();
    }

    public function test_card_added_under_a_live_generic_gateway_is_live(): void
    {
        $this->addVisaSeparately('live');

        $visa = new VisaGateway();
        $this->assertSame('live', get_option(self::VISA_OPTION)['mode']);
        $this->assertSame('live', $visa->getMode());
        $this->assertSame('', $visa->getTestModeLabel());
    }

    public function test_card_added_under_a_test_generic_gateway_is_in_test_mode(): void
    {
        $this->addVisaSeparately('test');

        $this->assertSame('test', get_option(self::VISA_OPTION)['mode']);
        $this->assertSame('Test mode', (new VisaGateway())->getTestModeLabel());
    }

    public function test_card_keeps_its_saved_mode_when_the_generic_gateway_differs(): void
    {
        update_option(self::VISA_OPTION, ['enabled' => 'no', 'mode' => 'test']);

        $this->addVisaSeparately('live');

        $this->assertSame('test', get_option(self::VISA_OPTION)['mode']);
        $this->assertSame('Test mode', (new VisaGateway())->getTestModeLabel());
    }

    public function test_generic_settings_page_warns_about_a_card_in_another_mode(): void
    {
        $this->saveGenericSettings('live', ['visa', 'mastercard']);
        update_option(self::VISA_OPTION, ['enabled' => 'yes', 'mode' => 'test']);
        update_option('woocommerce_buckaroo_creditcard_mastercard_settings', ['enabled' => 'yes', 'mode' => 'live']);

        $html = $this->settingsHeader(new CreditCardGateway());

        $this->assertStringContainsString('notice-warning', $html);
        $this->assertStringContainsString('section=buckaroo_creditcard_visa', $html);
        $this->assertStringContainsString('>Visa</a>', $html);
        $this->assertStringNotContainsString('buckaroo_creditcard_mastercard', $html);
    }

    public function test_generic_settings_page_warns_about_a_card_picked_in_this_save(): void
    {
        // The registry enables a picked card only on the next request, but
        // WooCommerce draws the page in the same request as the save.
        $this->saveGenericSettings('live', ['visa']);
        update_option(self::VISA_OPTION, ['enabled' => 'no', 'mode' => 'test']);

        $this->assertStringContainsString('section=buckaroo_creditcard_visa', $this->settingsHeader(new CreditCardGateway()));
    }

    public function test_generic_settings_page_has_no_warning_when_the_modes_match(): void
    {
        $this->saveGenericSettings('live', ['visa', 'mastercard']);
        update_option(self::VISA_OPTION, ['enabled' => 'yes', 'mode' => 'live']);
        update_option('woocommerce_buckaroo_creditcard_mastercard_settings', ['enabled' => 'yes', 'mode' => 'live']);

        $this->assertStringNotContainsString('notice-warning', $this->settingsHeader(new CreditCardGateway()));
    }

    public function test_generic_settings_page_has_no_warning_for_a_card_without_a_saved_mode(): void
    {
        $this->saveGenericSettings('live', ['visa']);
        update_option(self::VISA_OPTION, ['enabled' => 'yes']);

        $this->assertSame('live', (new VisaGateway())->getMode());
        $this->assertStringNotContainsString('notice-warning', $this->settingsHeader(new CreditCardGateway()));
    }

    public function test_generic_settings_page_has_no_warning_with_hosted_fields(): void
    {
        $this->saveGenericSettings('live', ['visa'], 'encrypt');
        update_option(self::VISA_OPTION, ['enabled' => 'yes', 'mode' => 'test']);

        $this->assertStringNotContainsString('notice-warning', $this->settingsHeader(new CreditCardGateway()));
    }

    public function test_card_settings_page_has_no_warning(): void
    {
        $this->saveGenericSettings('live', ['visa']);
        update_option(self::VISA_OPTION, ['enabled' => 'yes', 'mode' => 'test']);

        $this->assertStringNotContainsString('notice-warning', $this->settingsHeader(new VisaGateway()));
    }

    /**
     * @param  string[]  $separateCards
     */
    private function saveGenericSettings(string $mode, array $separateCards, string $cardMethod = 'redirect'): void
    {
        update_option(self::GENERIC_OPTION, [
            'enabled' => 'yes',
            'mode' => $mode,
            'creditcardmethod' => $cardMethod,
            'AllowedProvider' => ['visa', 'mastercard'],
            'show_in_checkout' => $separateCards,
        ]);
    }

    /**
     * Show Visa separately and enable its gateway the way
     * PaymentGatewayRegistry::enableCreditCardsInCheckout() does after the
     * generic card settings are saved.
     */
    private function addVisaSeparately(string $genericMode): void
    {
        $this->saveGenericSettings($genericMode, ['visa']);

        (new VisaGateway())->update_option('enabled', 'yes');
    }

    /** The header the gateway prints at the top of its own settings page. */
    private function settingsHeader(CreditCardGateway $gateway): string
    {
        $get = $_GET;
        $screen = get_current_screen();
        set_current_screen('woocommerce_page_wc-settings');
        $_GET['section'] = $gateway->id;
        ob_start();
        try {
            $gateway->generate_buckaroo_notice_html('buckaroo_notice', []);
        } finally {
            $html = (string) ob_get_clean();
            $_GET = $get;
            $GLOBALS['current_screen'] = $screen;
        }

        return $html;
    }
}
