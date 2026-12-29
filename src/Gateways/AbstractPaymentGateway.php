<?php

namespace Buckaroo\Woocommerce\Gateways;

use Buckaroo\Woocommerce\Services\PaymentFee;
use Buckaroo\Woocommerce\Gateways\Idin\IdinProcessor;
use Buckaroo\Woocommerce\Order\OrderArticles;
use Buckaroo\Woocommerce\Order\OrderDetails;
use Buckaroo\Woocommerce\Order\CaptureAllocation;
use Buckaroo\Woocommerce\Order\OrderMeta;
use Buckaroo\Woocommerce\PaymentProcessors\Actions\CaptureAction;
use Buckaroo\Woocommerce\PaymentProcessors\Actions\CaptureResult;
use Buckaroo\Woocommerce\PaymentProcessors\Actions\PayAction;
use Buckaroo\Woocommerce\PaymentProcessors\Actions\RefundAction;
use Buckaroo\Woocommerce\PaymentProcessors\ReturnProcessor;
use Buckaroo\Woocommerce\Services\BuckarooClient;
use Buckaroo\Woocommerce\Services\Helper;
use Buckaroo\Woocommerce\Services\Logger;
use Buckaroo\Woocommerce\Services\Request;
use Buckaroo\Woocommerce\Services\SessionHandler;
use Exception;
use WC_Admin_Settings;
use WC_Order;
use WC_Order_Refund;
use WC_Payment_Gateway;
use WC_Settings_API;
use WC_Tax;
use WP_Error;

class AbstractPaymentGateway extends WC_Payment_Gateway
{
    public const PAYMENT_CLASS = null;

    /** Required credential keys mapped to "always" or "live". */
    protected const REQUIRED_CREDENTIALS = [];

    /** Placeholder shown in an empty field when a credential is stored. */
    protected const CREDENTIAL_PLACEHOLDER = '******';

    /** ISO 3166-1 alpha-2 codes counted as European by getCountryLabel(). */
    private const EUROPEAN_COUNTRIES = ['AT', 'BE', 'BG', 'CH', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GB', 'GR', 'HR', 'HU', 'IE', 'IS', 'IT', 'LI', 'LT', 'LU', 'LV', 'MT', 'NL', 'NO', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK'];


    public const REFUND_CLASS = null;

    public $notify_url;

    public $minvalue;

    public $maxvalue;

    /** Set for merchant actions from the order screen; skips the shopper-facing amount rules. */
    protected bool $merchantInitiated = false;

    public $showpayproc = false;

    public $currency;

    public $mode;

    public $country;

    public $channel;

    protected Request $request;

    protected array $supportedCurrencies = ['EUR'];

    /** ISO 3166-1 alpha-2 country codes. Empty = worldwide / no restriction. */
    protected array $supportedCountries = [];

    public bool $capturable = false;

    public function __construct()
    {
        // Load the form fields
        $this->init_form_fields();
        // Load the settings.
        $this->init_settings();

        $this->setProperties();

        if (version_compare(WOOCOMMERCE_VERSION, '2.0.0', '>=')) {
            add_filter('woocommerce_order_button_html', [$this, 'replace_order_button_html']);
        }

        // [JM] Compatibility with WC3.6+
        add_action('woocommerce_checkout_process', [$this, 'action_woocommerce_checkout_process']);

        $this->addGatewayHooks('WC_Gateway_' . ucfirst($this->id));
        $this->request = new Request();
    }

    /**
     * Ensure the given options are NOT autoloaded.
     * Uses the WordPress Options API to set autoload to 'no'.
     *
     * @param  array  $optionNames
     * @return void
     */
    protected function ensureOptionsNotAutoloaded(array $optionNames): void
    {
        global $wpdb;

        if (! isset($wpdb)) {
            return;
        }

        foreach ($optionNames as $optionName) {
            if (! is_string($optionName) || $optionName === '') {
                continue;
            }

            $wpdb->update(
                $wpdb->options,
                ['autoload' => 'no'],
                ['option_name' => $optionName]
            );
        }
    }

    /**
     * Initialize Gateway Settings Form Fields
     */
    public function init_form_fields()
    {
        $charset = strtolower(ini_get('default_charset'));
        $addDescription = '';
        if ($charset != 'utf-8') {
            $addDescription = '<fieldset style="border: 1px solid #ffac0e; padding: 10px;"><legend><b style="color: #ffac0e">' . __('Warning!', 'wc-buckaroo-bpe-gateway') . '</b></legend>' . __('The PHP setting default_charset is not set to UTF-8. This can cause problems when receiving Buckaroo pushes. Set default_charset="UTF-8" in php.ini and add AddDefaultCharset UTF-8 to your .htaccess file.', 'wc-buckaroo-bpe-gateway') . '</fieldset>';
        }

        $this->title = (! isset($this->title) ? '' : $this->title);
        $this->id = (! isset($this->id) ? '' : $this->id);
        $this->form_fields = [
            'buckaroo_notice' => [
                'type' => 'buckaroo_notice',
            ],
            'enabled' => [
                'title' => __('Enable/Disable', 'wc-buckaroo-bpe-gateway'),
                /* translators: %s: Payment method title. */
                'label' => sprintf(__('Enable %s payment method', 'wc-buckaroo-bpe-gateway'), (isset($this->method_title) ? $this->method_title : '')),
                'type' => 'checkbox',
                'description' => $addDescription,
                'default' => 'no',
            ],
            'mode' => [
                'title' => __('Transaction mode', 'wc-buckaroo-bpe-gateway'),
                'type' => 'select',
                'description' => __('Transaction mode used for processing orders', 'wc-buckaroo-bpe-gateway'),
                'options' => [
                    /* translators: Transaction mode option: real payments are processed. */
                    'live' => __('Live', 'wc-buckaroo-bpe-gateway'),
                    /* translators: Transaction mode option: payments are processed in the Buckaroo test environment. */
                    'test' => __('Test', 'wc-buckaroo-bpe-gateway'),
                ],
                'default' => 'test',
            ],
            'title' => [
                'title' => __('Title', 'wc-buckaroo-bpe-gateway'),
                'type' => 'text',
                'description' => __(
                    'Determines how the payment method is named in the checkout.',
                    'wc-buckaroo-bpe-gateway'
                ),
                'default' => $this->title,
            ],
            'description' => [
                'title' => __('Description', 'wc-buckaroo-bpe-gateway'),
                'type' => 'textarea',
                'description' => __(
                    'Payment method description that the customer will see on your checkout.',
                    'wc-buckaroo-bpe-gateway'
                ),
                'default' => $this->getPaymentDescription(),
            ],
            'extrachargeamount' => [
                'title' => __('Payment fee', 'wc-buckaroo-bpe-gateway'),
                'type' => 'text',
                /* translators: The % signs are literal percentages, not placeholders. Keep the examples exactly as written: dot decimals, no space before %. */
                'description' => __('Specify a fixed amount (e.g. 1.50), percentage (e.g. 1%), or both (e.g. 0.25 + 1.5%, or 1.5% + 0.25). Combined fees are applied from left to right, starting with the product total after discounts, excluding shipping. Fee amounts and the percentage base follow the WooCommerce "Prices entered with tax" setting. Use a dot (.) for decimals.', 'wc-buckaroo-bpe-gateway'),
                'default' => '0',
            ],
            'minvalue' => [
                'title' => __('Minimum order amount allowed', 'wc-buckaroo-bpe-gateway'),
                'type' => 'number',
                'custom_attributes' => ['step' => '0.01'],
                'description' => __('Show this payment method only for orders of at least this amount. Leave empty or enter 0 for no minimum.', 'wc-buckaroo-bpe-gateway'),
                'default' => '0',
            ],
            'maxvalue' => [
                'title' => __('Maximum order amount allowed', 'wc-buckaroo-bpe-gateway'),
                'type' => 'number',
                'custom_attributes' => ['step' => '0.01'],
                'description' => __('Show this payment method only for orders up to this amount. Leave empty or enter 0 for no maximum.', 'wc-buckaroo-bpe-gateway'),
                'default' => '0',
            ],
        ];
    }

    /**
     * Get checkout payment description field
     *
     * @return string
     */
    public function getPaymentDescription()
    {
        $desc = $this->get_option('description', '');
        if (strlen($desc) === 0) {
            /* translators: %s: Payment method title. Do not change an existing translation, or saved default descriptions are no longer recognised. */
            $desc = sprintf(__('Pay with %s', 'wc-buckaroo-bpe-gateway'), $this->title);
        }

        return $desc;
    }

    /**
     * Whether the customer is sent to an external page to complete the payment.
     *
     * Overridden by the methods that collect everything inside the checkout.
     *
     * @return bool
     */
    public function redirectsToPaymentPage()
    {
        return true;
    }

    /**
     * Checkout subtext for methods that send the customer away, empty otherwise.
     *
     * A <span> with a CSS-attached icon, not an inline <svg>: the classic
     * checkout renders this through wp_kses_post(), which strips <svg>.
     *
     * @return string
     */
    public function getRedirectNoticeHtml()
    {
        if (! $this->redirectsToPaymentPage() || $this->get_option('show_redirect_notice', 'yes') !== 'yes') {
            return '';
        }

        $text = apply_filters(
            'buckaroo_checkout_redirect_notice_text',
            __('After submission, you will be redirected to securely complete your payment.', 'wc-buckaroo-bpe-gateway'),
            $this
        );

        if (! is_string($text) || trim($text) === '') {
            return '';
        }

        return '<span class="buckaroo-redirect-notice">' . esc_html($text) . '</span>';
    }

    public function isInTestMode(): bool
    {
        return $this->getMode() === 'test';
    }

    /**
     * Badge text for a method in test mode, empty when it is live.
     *
     * Translated here rather than in JS so both checkouts share one string.
     *
     * @return string
     */
    public function getTestModeLabel(): string
    {
        return $this->isInTestMode() ? __('Test mode', 'wc-buckaroo-bpe-gateway') : '';
    }

    /**
     * The same badge as markup, for the classic checkout where the filter can only
     * return a string.
     *
     * @return string
     */
    public function getTestModeBadgeHtml(): string
    {
        $label = $this->getTestModeLabel();

        if ($label === '') {
            return '';
        }

        return '<span class="buckaroo-testmode-badge">' . esc_html($label) . '</span>';
    }

    /**
     * Whether the merchant replaced the stock "Pay with X" text with their own.
     *
     * WooCommerce stores a field's default on the first settings save, so a
     * filled-in description does not mean the merchant typed it. Matching is
     * exact so "Pay with iDEAL, no extra fees" still counts as theirs. Two
     * labels because $this->title carries the payment-fee suffix and the stored
     * default does not; two templates because the default keeps the locale it
     * was saved under.
     *
     * @return bool
     */
    protected function hasCustomPaymentDescription()
    {
        $description = trim((string) $this->get_option('description', ''));

        if ($description === '') {
            return false;
        }

        $labels = array_unique(array_filter([
            (string) ($this->title ?? ''),
            (string) $this->get_option('title', ''),
        ], 'strlen'));

        /* translators: %s: Payment method title. Do not change an existing translation, or saved default descriptions are no longer recognised. */
        $templates = array_unique([__('Pay with %s', 'wc-buckaroo-bpe-gateway'), 'Pay with %s']);

        foreach ($templates as $template) {
            foreach ($labels as $label) {
                if ($description === sprintf($template, $label)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Whether the checkout still shows the configured description.
     *
     * The redirect notice replaces the stock "Pay with X" text, but never a
     * description the merchant wrote themselves.
     *
     * @return bool
     */
    public function shouldShowPaymentDescription()
    {
        return ! $this->redirectsToPaymentPage() || $this->hasCustomPaymentDescription();
    }

    public function init_settings()
    {
        parent::init_settings();

        // merge with master settings
        $options = get_option('woocommerce_buckaroo_mastersettings_settings', null);
        if (is_array($options)) {
            unset(
                $options['enabled'],
                $options['title'],
                $options['mode'],
                $options['description'],
            );
            $this->settings = array_replace($this->settings, $options);
        }
    }

    /**
     * {@inheritDoc}
     *
     * WooCommerce aims its back arrow at WooCommerce > Payments, with no filter for the
     * URL, and echoes the method description above the form, which the summary card
     * already shows. So WC_Payment_Gateway::admin_options() is skipped: the header here
     * returns to the Buckaroo menu these pages open from, and the form comes from
     * WC_Settings_API. WooCommerce versions without wc_back_header() keep their own header.
     */
    public function admin_options()
    {
        if (! function_exists('wc_back_header')) {
            add_filter('woocommerce_gateway_method_description', '__return_empty_string');
            parent::admin_options();
            remove_filter('woocommerce_gateway_method_description', '__return_empty_string');

            return;
        }

        wc_back_header(
            $this->get_method_title(),
            __('Back to Buckaroo settings', 'wc-buckaroo-bpe-gateway'),
            admin_url('admin.php?page=wc-settings&tab=buckaroo_settings')
        );
        WC_Settings_API::admin_options();
    }

    /** Keep configured credentials when their fields are left blank. */
    public function validate_password_field($key, $value)
    {
        $value = parent::validate_password_field($key, $value);

        return $value === '' ? $this->get_option($key, '') : $value;
    }

    /** Render credentials without exposing their stored values. */
    public function generate_password_html($key, $data)
    {
        $configured = $this->get_option($key, '') !== '';
        $data['type'] = 'password';
        $data['custom_attributes'] = array_merge($data['custom_attributes'] ?? [], [
            'autocomplete' => 'new-password',
            'data-1p-ignore' => 'true',
            'data-lpignore' => 'true',
            'data-bwignore' => 'true',
        ]);
        if ($configured) {
            $data['placeholder'] = static::CREDENTIAL_PLACEHOLDER;
            $data['description'] = trim(__('Saved. Enter a new value only to replace it.', 'wc-buckaroo-bpe-gateway') . ' ' . ($data['description'] ?? ''));
            unset($data['custom_attributes']['required']);
        }

        // Render with a separate settings copy so payment credentials stay available.
        $renderer = clone $this;
        $renderer->settings[$key] = '';

        return $renderer->generate_text_html($key, $data);
    }

    /** {@inheritDoc} */
    public function process_admin_options()
    {
        parent::process_admin_options();

        if ($this->get_option('enabled') === 'yes') {
            $this->addMissingCredentialErrors(
                static::REQUIRED_CREDENTIALS,
                /* translators: %s: Name of the required setting. */
                __('%s is required to enable this payment method in the selected transaction mode.', 'wc-buckaroo-bpe-gateway')
            );
        }

        $optionKey = $this->plugin_id . $this->id . '_settings';
        $this->ensureOptionsNotAutoloaded([
            $optionKey,
            'woocommerce_buckaroo_mastersettings_settings',
        ]);
    }

    /**
     * Add a settings error, built from $format and the field title, for each
     * credential in $required that is empty. WooCommerce shows payment gateway
     * setting errors only through WC_Admin_Settings.
     */
    protected function addMissingCredentialErrors(array $required, string $format): void
    {
        foreach (static::getMissingRequiredCredentials($this->settings, $required) as $key) {
            $error = sprintf($format, $this->form_fields[$key]['title']);
            $this->add_error($error);
            if (class_exists('WC_Admin_Settings')) {
                \WC_Admin_Settings::add_error($error);
            }
        }
    }

    /** Check method-specific credentials for the selected transaction mode. */
    public static function hasRequiredCredentials(array $settings): bool
    {
        return static::getMissingRequiredCredentials($settings) === [];
    }

    /**
     * Keys from $required (REQUIRED_CREDENTIALS by default) that are empty in
     * the selected transaction mode.
     */
    protected static function getMissingRequiredCredentials(array $settings, ?array $required = null): array
    {
        $missing = [];
        $mode = strtolower((string) ($settings['mode'] ?? 'test'));
        foreach ($required ?? static::REQUIRED_CREDENTIALS as $key => $requiredIn) {
            if ($requiredIn === 'live' && $mode === 'test') {
                continue;
            }

            $value = $settings[$key] ?? '';
            if (! is_scalar($value) || trim((string) $value) === '' || trim((string) $value) === '0') {
                $missing[] = $key;
            }
        }

        return $missing;
    }

    public function is_available()
    {
        return parent::is_available() && static::hasRequiredCredentials($this->settings);
    }

    /** Missing credentials make WooCommerce's enable toggle open the settings page instead. */
    public function needs_setup()
    {
        return ! static::hasRequiredCredentials($this->settings);
    }

    /**
     * Init class fields from settings
     *
     * @return void
     */
    protected function setProperties()
    {
        $GLOBALS['plugin_id'] = $this->plugin_id . $this->id . '_settings';
        $this->setTitle();
        $this->description = $this->getPaymentDescription();
        $this->currency = get_woocommerce_currency();
        $this->mode = $this->get_option('mode');
        $this->minvalue = $this->get_option('minvalue', 0);
        $this->maxvalue = $this->get_option('maxvalue', 0);
    }

    /**
     * Set title with fee
     *
     * @return void
     */
    public function setTitle()
    {
        $parts = [];
        $fee = PaymentFee::parse($this->get_option('extrachargeamount', 0));
        if ($fee !== null) {
            if ($fee->fixed > 0) {
                $parts[] = wc_price($fee->fixed + $this->getPaymentFeeVat($fee->fixed));
            }
            if ($fee->percentage > 0) {
                $parts[] = str_replace('&nbsp;', '', wc_price($fee->percentage, ['currency' => 'null'])) . '%';
            }
            if ($fee->percentageFirst) {
                $parts = array_reverse($parts);
            }
        }

        $feeText = $parts ? ' (+ ' . implode(' + ', $parts) . ')' : '';
        $this->title = wp_strip_all_tags($this->get_option('title', $this->title ?? '') . $feeText);
    }

    /**
     * Get Payment fee VAT
     */
    public function getPaymentFeeVat($amount)
    {
        // Allow this to run only on checkout page
        if (! is_checkout() || wc_prices_include_tax()) {
            return 0;
        }

        // Get selected tax rate
        $taxRate = $this->get_option('feetax', '');

        $vatIncluded = $this->get_option('paymentfeevat', 'on');

        $location = [
            'country' => WC()->customer->get_shipping_country() ? WC()->customer->get_shipping_country() : WC()->customer->get_billing_country(),
            'state' => WC()->customer->get_shipping_state() ? WC()->customer->get_shipping_state() : WC()->customer->get_billing_state(),
            'city' => WC()->customer->get_shipping_city() ? WC()->customer->get_shipping_city() : WC()->customer->get_billing_city(),
            'postcode' => WC()->customer->get_shipping_postcode() ? WC()->customer->get_shipping_postcode() : WC()->customer->get_billing_postcode(),
        ];

        // Loop through tax classes
        foreach (wc_get_product_tax_class_options() as $tax_class => $tax_class_label) {
            $tax_rates = WC_Tax::find_rates(array_merge($location, ['tax_class' => $tax_class]));

            if (! empty($tax_rates) && $tax_class == $taxRate && $vatIncluded == 'off') {
                return WC_Tax::get_tax_total(WC_Tax::calc_exclusive_tax($amount, $tax_rates));
            }
        }

        return 0;
    }

    /**
     * Resolve the configured Payment fee tax class (`feetax`)
     *
     * Returns 0.0 when no `feetax` is configured or no matching rate exists.
     *
     * @return float
     */
    public function getPaymentFeeVatPercentage(?WC_Order $order = null): float
    {
        $taxClass = $this->get_option('feetax', '');
        $taxClass = is_scalar($taxClass) ? (string) $taxClass : '';

        $location = $this->resolvePaymentFeeTaxLocation($order);

        $rates = WC_Tax::find_rates(array_merge($location, ['tax_class' => $taxClass]));
        if (empty($rates)) {
            return 0.0;
        }

        $rate = reset($rates);
        if (! is_array($rate) || ! isset($rate['rate'])) {
            return 0.0;
        }

        return (float) Helper::roundAmount($rate['rate']);
    }

    /**
     * Build the location array used by `WC_Tax::find_rates()` for the
     * Payment fee VAT lookup.
     */
    protected function resolvePaymentFeeTaxLocation(?WC_Order $order): array
    {
        if ($order instanceof WC_Order) {
            return [
                'country' => $order->get_shipping_country() ?: $order->get_billing_country(),
                'state' => $order->get_shipping_state() ?: $order->get_billing_state(),
                'city' => $order->get_shipping_city() ?: $order->get_billing_city(),
                'postcode' => $order->get_shipping_postcode() ?: $order->get_billing_postcode(),
            ];
        }

        $customer = function_exists('WC') && WC() ? WC()->customer : null;
        if (! $customer) {
            return [
                'country' => '',
                'state' => '',
                'city' => '',
                'postcode' => '',
            ];
        }

        return [
            'country' => $customer->get_shipping_country() ?: $customer->get_billing_country(),
            'state' => $customer->get_shipping_state() ?: $customer->get_billing_state(),
            'city' => $customer->get_shipping_city() ?: $customer->get_billing_city(),
            'postcode' => $customer->get_shipping_postcode() ?: $customer->get_billing_postcode(),
        ];
    }

    /**
     * Add the gateway hooks
     *
     * @param  string  $class  Gateway Class name
     * @return void
     */
    protected function addGatewayHooks($class)
    {
        $this->showpayproc = isset($this->settings['showpayproc']) && $this->settings['showpayproc'] == 'TRUE';

        $this->notify_url = home_url('/');
        if (version_compare(WOOCOMMERCE_VERSION, '2.0.0', '>=')) {
            $saveHook = 'woocommerce_update_options_payment_gateways_' . $this->id;
            // The plugin registry and WooCommerce both create this gateway; save once.
            if (! has_action($saveHook)) {
                add_action($saveHook, [$this, 'process_admin_options']);
            }

            add_action(
                'woocommerce_api_' . strtolower(wc_clean($class)),
                [$this, 'response_handler']
            );

            if ($this->showpayproc) {
                add_action(
                    'woocommerce_thankyou_' . $this->id,
                    [$this, 'thankyou_description']
                );
            }

            $this->notify_url = add_query_arg('wc-api', $class, $this->notify_url);
        }
    }

    /**
     * Get gateway icon
     *
     * @return string
     */
    public function getIcon()
    {
        return $this->icon;
    }

    public function thankyou_description()
    {
        // not implemented
    }

    public function replace_order_button_html($button)
    {
        if (! IdinProcessor::checkCurrentUserIsVerified()) {
            return '';
        }

        return $button;
    }

    public function action_woocommerce_checkout_process()
    {
        if (version_compare(WC()->version, '3.6', '>=')) {
            Helper::resetOrder();
        }
    }

    public function generate_buckaroo_notice_html($key, $data)
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only compares the settings section being viewed.
        if (! isset($_GET['section']) || ! is_string($_GET['section']) || $this->id !== sanitize_text_field(wp_unslash($_GET['section'])) || ! is_admin()) {
            return;
        }

        $method_title  = $this->get_method_title() ?: $this->get_title();
        $display_title = str_replace('Buckaroo ', '', $method_title);
        $currencies    = $this->getSupportedCurrencies();
        $countries     = $this->getSupportedCountries();
        $is_enabled    = $this->enabled === 'yes';
        $mode          = strtolower((string) $this->get_option('mode'));

        if (! static::hasRequiredCredentials($this->settings)) {
            $status_class = 'bk-status--disabled';
            $status_label = __('Not configured', 'wc-buckaroo-bpe-gateway');
        } elseif ($is_enabled) {
            if ($mode !== 'test') {
                $status_class = 'bk-status--live';
                /* translators: Status of a payment method in the list: enabled in live mode. */
                $status_label = __('Active', 'wc-buckaroo-bpe-gateway');
            } else {
                $status_class = 'bk-status--test';
                /* translators: Status of a payment method in the list: enabled in test mode. */
                $status_label = __('Test', 'wc-buckaroo-bpe-gateway');
            }
        } else {
            $status_class = 'bk-status--disabled';
            /* translators: Status of a payment method in the list: disabled. */
            $status_label = __('Inactive', 'wc-buckaroo-bpe-gateway');
        }

        // Not get_method_description(): the fallback path blanks it while rendering.
        $description = $this->method_description;

        echo '<div class="bk-gateway-summary-card">';

        echo '<div class="bk-gateway-summary-card__icon">';
        if (! empty($this->icon)) {
            echo '<img src="' . esc_url($this->icon) . '" alt="' . esc_attr($display_title) . '" />';
        } else {
            echo '<span class="bk-gateway-summary-card__icon-placeholder">' . esc_html(strtoupper(substr($display_title, 0, 2))) . '</span>';
        }
        echo '</div>';

        echo '<div class="bk-gateway-summary-card__info">';
        echo '<div class="bk-gateway-summary-card__title">' . esc_html($display_title) . '</div>';
        if ($description !== '') {
            echo '<div class="bk-gateway-summary-card__desc">' . esc_html($description) . '</div>';
        }
        $country_label  = $this->getCountryLabel() ?? implode(' · ', $countries);
        $currency_label = $this->getCurrencyLabel() ?? implode(' · ', $currencies);

        echo '<div class="bk-gateway-summary-card__tags">';
        echo '<span class="bk-tag">' . esc_html($country_label) . '</span>';
        echo '<span class="bk-tag">' . esc_html($currency_label) . '</span>';
        echo '</div>';
        echo '</div>';

        echo '<div class="bk-gateway-summary-card__status">';
        echo '<span class="bk-status-pill ' . esc_attr($status_class) . '"><span class="bk-status-pill-dot"></span>' . esc_html($status_label) . '</span>';
        echo '</div>';

        echo '</div>';

        if (! $this->checkCurrencySupported()) {
            printf(
                '<div class="error notice"><p>%s</p></div>',
                esc_html(
                    sprintf(
                        /* translators: %s: Currency code, e.g. EUR. */
                        __('This payment method is not supported for the selected currency (%s).', 'wc-buckaroo-bpe-gateway'),
                        get_woocommerce_currency()
                    )
                )
            );
        }

        $warning = $this->getSettingsWarning();
        if ($warning !== '') {
            echo '<div class="notice notice-warning inline"><p>' . wp_kses($warning, ['a' => ['href' => []]]) . '</p></div>';
        }
    }

    /**
     * Warning shown at the top of this method's settings page, as HTML that
     * may contain links. Empty when there is none.
     */
    protected function getSettingsWarning(): string
    {
        return '';
    }

    /**
     * Check response data
     */
    public function response_handler()
    {
        $GLOBALS['plugin_id'] = $this->plugin_id . $this->id . '_settings';
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- Buckaroo return, verified by its signature in ReturnProcessor.
        $result = (new ReturnProcessor(stripslashes_deep($_POST ?? $_GET)))->handle($this);

        if (! is_null($result)) {
            wp_safe_redirect($result['redirect']);
        } else {
            wp_safe_redirect($this->get_failed_url());
        }
        exit;
    }

    public function get_failed_url()
    {
        $thanks_page_id = wc_get_page_id('checkout');
        if ($thanks_page_id) {
            $return_url = get_permalink($thanks_page_id);
        } else {
            $return_url = home_url();
        }
        if (is_ssl() || get_option('woocommerce_force_ssl_checkout') == 'yes') {
            $return_url = str_replace('http:', 'https:', $return_url);
        }

        return apply_filters('woocommerce_get_return_url', $return_url);
    }

    /**
     * Payment form on checkout page
     *
     * @return void
     */
    public function payment_fields()
    {
        $this->renderTemplate();
    }

    /**
     * Render the gateway template
     *
     * @return void
     */
    protected function renderTemplate($id = null)
    {
        if (is_null($id)) {
            $id = $this->id;
        }

        $name = str_replace('buckaroo_', '', $id);

        do_action('buckaroo_before_render_gateway_template_' . $name, $this);

        // Scopes the plugin's checkout CSS; the fields themselves carry WooCommerce's markup.
        echo '<div class="buckaroo-checkout-fields">';
        $this->getPaymentTemplate('global');
        $this->getPaymentTemplate($name);
        echo '</div>';

        do_action('buckaroo_after_render_gateway_template_' . $name, $this);
    }

    /**
     * Get the template for the payment gateway if exists
     *
     * @param  string  $name  Template name / payment id.
     * @return void
     */
    protected function getPaymentTemplate($name)
    {
        $location = dirname(BK_PLUGIN_FILE) . '/templates/gateways/';
        $file = $location . $name . '.php';

        if (file_exists($file)) {
            include $file;
        }
    }

    /**
     * @param  string  $key
     * @return bool
     */
    public function validate_number_field($key, $text)
    {
        if (in_array($key, ['minvalue', 'maxvalue'])) {
            // [9Yrds][2017-05-03][JW] WooCommerce 2.2 & 2.3 compatability
            $field = $this->plugin_id . $this->id . '_' . $key;

            // phpcs:disable WordPress.Security.NonceVerification.Missing -- Saved through the WooCommerce settings form, which verifies its nonce.
            if (isset($_POST[$field])) {
                $text = is_string($_POST[$field]) ? sanitize_text_field(wp_unslash($_POST[$field])) : '';
                if (! is_numeric($text)) {
                    $this->errors[] = __('Please enter a valid order amount.', 'wc-buckaroo-bpe-gateway');

                    return false;
                }
            }
            // phpcs:enable WordPress.Security.NonceVerification.Missing
        }

        return parent::validate_text_field($key, $text);
    }

    /** Validate the payment fee before WooCommerce saves the settings. */
    public function validate_extrachargeamount_field($key, $value)
    {
        $value = $value ?? '';
        if (! is_scalar($value) || (trim((string) $value) !== '' && PaymentFee::parse($value) === null)) {
            /* translators: The values in brackets are examples of what the merchant types. Keep them exactly as written: dot decimals, no space before %. */
            $message = __('Invalid payment fee. Use a fixed amount (0.25), percentage (1.5%), or both (0.25 + 1.5%) with dot decimals.', 'wc-buckaroo-bpe-gateway');
            WC_Admin_Settings::add_error($message);
            throw new Exception(esc_html($message));
        }

        return parent::validate_text_field($key, $value);
    }

    /**
     * Validate fields
     *
     * @return void;
     */
    public function validate_fields()
    {
        if (version_compare(WC()->version, '3.6', '<')) {
            Helper::resetOrder();
        }
    }

    /**
     * Return properly filter if exists or null
     *
     * @param  mixed  ...$args
     * @return array | null
     */
    public function apply_filters_or_error($tag, $value, ...$args)
    {
        if (! has_filter($tag)) {
            return null;
        }
        $response = apply_filters($tag, $value, ...$args);

        return (isset($response['result']) && $response['result'] === 'no_subscription') ? null : $response;
    }

    /**
     * Return properly filter if exists or null
     *
     * @param  string  $message
     * @return array | null
     */
    public function apply_filter_or_error($tag, $value)
    {
        if (has_filter($tag)) {
            return apply_filters($tag, $value);
        }

        return null;
    }

    /**
     * Process payment
     *
     * @param  int  $order_id
     * @return callable fn_buckaroo_process_response()
     */
    public function process_payment($order_id)
    {
        $rejected = $this->rejectIneligibleOrder($order_id);
        if ($rejected !== null) {
            return $rejected;
        }

        return (new PayAction($this->newPaymentProcessorInstance($order_id), $order_id))->process();
    }

    /**
     * Re-check the amount and currency rules against the order being paid, so a
     * path that bypassed the available-gateways filter cannot start a payment
     * with an ineligible method. Returns the failure response, or null to proceed.
     *
     * @param  int|string  $order_id
     */
    protected function rejectIneligibleOrder($order_id): ?array
    {
        if ($this->merchantInitiated) {
            return null;
        }

        $order = $order_id ? wc_get_order($order_id) : null;
        if (! $order instanceof WC_Order) {
            return null;
        }

        if (! $this->isAllowedForOrder($order)) {
            Logger::log(__METHOD__ . '|rejected|', [$this->id, $order->get_id()]);
            wc_add_notice(
                __('This payment method is not available for this order. Please choose another payment method.', 'wc-buckaroo-bpe-gateway'),
                'error'
            );

            return ['result' => 'failure'];
        }

        $errors = $this->getOrderValidationErrors($order);
        if ($errors === []) {
            return null;
        }

        Logger::log(__METHOD__ . '|invalid customer data|', [$this->id, $order->get_id()]);
        foreach ($errors as $error) {
            wc_add_notice($error, 'error');
        }

        return ['result' => 'failure'];
    }

    /**
     * Validate the customer data of the order being paid, before the payment
     * request is sent. Billing details are read from the order, so classic
     * checkout, Blocks checkout and order-pay are checked the same way.
     *
     * @return array<string> Customer-facing error messages, empty when valid
     */
    public function getOrderValidationErrors(WC_Order $order): array
    {
        return [];
    }

    /**
     * A required text value is missing when it is not set, not a string or
     * number, or contains only whitespace. "0" is a value.
     *
     * @param  mixed  $value
     */
    protected function isBlank($value): bool
    {
        return ! is_scalar($value) || is_bool($value) || trim((string) $value) === '';
    }

    /**
     * Value of a payment method field when it is filled in, otherwise the
     * fallback (e.g. the matching billing detail of the order).
     */
    protected function getFieldOrFallback(string $field, string $fallback): string
    {
        $value = $this->request->input($field);

        return $this->isBlank($value) ? trim($fallback) : trim((string) $value);
    }

    /**
     * Process capture
     *
     * @param  int  $order_id
     * @return array|array[]|false|WP_Error
     *
     * @throws Exception
     */
    public function process_capture($order_id)
    {
        if (! $this->capturable || ! $this->canShowCaptureForm($order_id)) {
            return $this->create_capture_error(__('This order cannot be captured', 'wc-buckaroo-bpe-gateway'));
        }

        if ($order_id === null || ! is_numeric($order_id)) {
            return $this->create_capture_error(__('A valid order number is required', 'wc-buckaroo-bpe-gateway'));
        }

        $capture_amount = $this->request->input('capture_amount');
        if ($capture_amount === null || ! is_scalar($capture_amount)) {
            return $this->create_capture_error(__('A valid capture amount is required', 'wc-buckaroo-bpe-gateway'));
        }

        $order = Helper::findOrder($order_id);
        if (! $order instanceof WC_Order) {
            return $this->create_capture_error(__('A valid order number is required', 'wc-buckaroo-bpe-gateway'));
        }

        $allocation = CaptureAllocation::fromJson(
            $this->request->input('line_item_qtys'),
            $this->request->input('line_item_totals'),
            $this->request->input('line_item_tax_totals')
        );

        $result = $this->executeCapture($order, $capture_amount, $allocation);
        if (in_array($result->getStatus(), [CaptureResult::FAILED, CaptureResult::UNKNOWN], true)) {
            $order->add_order_note(
                sprintf(
                    /* translators: 1: Buckaroo transaction ID, 2: Error message. */
                    __('Capture failed for transaction ID %1$s: %2$s', 'wc-buckaroo-bpe-gateway'),
                    $order->get_transaction_id(),
                    $result->getMessage()
                )
            );
        }

        $this->setCaptureNotice($order, $capture_amount, $result);

        return $result->toAjaxResponse();
    }

    /**
     * Shown on the order page that reloads after a successful capture.
     */
    private function setCaptureNotice(WC_Order $order, $amount, CaptureResult $result): void
    {
        $formattedAmount = wp_strip_all_tags(wc_price((float) $amount, ['currency' => $order->get_currency()]));

        if ($result->isSuccess()) {
            $message = sprintf(
                /* translators: 1: Captured amount with currency, 2: Order number. */
                __('Captured %1$s for order #%2$s.', 'wc-buckaroo-bpe-gateway'),
                $formattedAmount,
                $order->get_order_number()
            );
            $type = 'success';
        } elseif ($result->getStatus() === CaptureResult::PENDING) {
            $message = sprintf(
                /* translators: 1: Capture amount with currency, 2: Order number. */
                __('Capture of %1$s for order #%2$s was requested and is awaiting confirmation from Buckaroo.', 'wc-buckaroo-bpe-gateway'),
                $formattedAmount,
                $order->get_order_number()
            );
            $type = 'info';
        } else {
            return;
        }

        set_transient(get_current_user_id() . 'buckarooAdminNotice', ['type' => $type, 'message' => $message]);
    }

    protected function executeCapture(
        WC_Order $order,
        $amount,
        CaptureAllocation $allocation,
        ?BuckarooClient $buckarooClient = null
    ): CaptureResult {
        return (new CaptureAction(
            $this->newPaymentProcessorInstance($order),
            $order,
            $amount,
            $allocation,
            $this->getCapturePayload($order, $amount, $allocation),
            $buckarooClient
        ))->process();
    }

    /**
     * Capture request fields, merged over the processor body. The allocation
     * holds the order lines, quantities and totals being captured.
     */
    protected function getCapturePayload(WC_Order $order, $amount, CaptureAllocation $allocation): array
    {
        return [
            'amountDebit' => number_format((float) $amount, 2, '.', ''),
            'originalTransactionKey' => $order->get_transaction_id(),
        ];
    }

    /**
     * Can the order be refunded
     *
     * @param  int  $order_id
     * @param  int  $amount  defaults to null
     * @param  string  $reason
     * @return callable|string function or error
     */
    public function process_refund($order_id, $amount = null, $reason = '', $transactionId = null)
    {
        return (new RefundAction($this->newRefundProcessorInstance($order_id, $amount, $reason), $order_id, $transactionId))->process();
    }

    public function getServiceCode(?AbstractProcessor $processor = null)
    {
        return str_replace('buckaroo_', '', $this->id);
    }

    /**
     * Set gateway icon
     *
     * @param  string  $path  New image path
     */
    protected function setIcon($path): void
    {
        $this->icon = apply_filters(
            'woocommerce_' . $this->id . '_icon',
            $this->getIconPath($path)
        );
    }

    public function getIconPath($path): string
    {
        return plugins_url('library/buckaroo_images/' . $path, dirname(__DIR__));
    }

    /**
     * Set country field
     */
    protected function setCountry(): void
    {
        global $woocommerce;

        $country = null;
        if (! empty($woocommerce->customer)) {
            $country = get_user_meta($woocommerce->customer->get_id(), 'shipping_country', true);
        }
        $this->country = $country;
    }

    /**
     * Add refund support
     *
     * @return void
     */
    protected function addRefundSupport()
    {
        $this->supports = [
            'products',
            'refunds',
        ];
    }

    /**
     * Migrate old named setting to new name
     *
     * @param  string  $oldKey  Old settings key
     * @return void
     */
    protected function migrateOldSettings($oldKey)
    {
        if (
            ! get_option('woocommerce_' . $this->id . '_settings') &&
            ($oldSettings = get_option($oldKey))
        ) {
            add_option('woocommerce_' . $this->id . '_settings', $oldSettings, '', 'no');
            delete_option($oldKey); // clean the table
        }
    }

    /** {@inheritDoc} */
    public function update_option($key, $value = '')
    {
        $result = parent::update_option($key, $value);

        $optionKey = $this->plugin_id . $this->id . '_settings';
        $this->ensureOptionsNotAutoloaded([$optionKey]);

        return $result;
    }

    /**
     * Return properly formated capture error
     *
     * @param  string  $message
     * @return array
     */
    protected function create_capture_error($message)
    {
        return [
            'errors' => [
                'error_capture' => [
                    [$message],
                ],
            ],
        ];
    }

    /**
     * Get checkout field values
     *
     * @param  string  $key  Input name
     * @return mixed
     */
    protected function getScalarCheckoutField($key)
    {
        $value = '';
        $post_data = [];
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- Read during the WooCommerce checkout refresh, which verifies its own nonce.
        if (! empty($_POST['post_data']) && is_string($_POST['post_data'])) {
            parse_str(
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Query string; the field read from it is sanitized below.
                wp_unslash($_POST['post_data']),
                $post_data
            );
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        if (isset($post_data[$key]) && is_scalar($post_data[$key])) {
            $value = $post_data[$key];
        }

        return sanitize_text_field($value);
    }

    /**
     * Billing country the payment fields are shown for: the checkout form's,
     * then the order's on the order-pay page, which posts no form data, then
     * the customer's. The order validation reads the order's country, so on
     * order-pay the fields it asks for must follow the order too (BTI-1880).
     */
    protected function getCheckoutCountry(): string
    {
        $country = $this->getScalarCheckoutField('billing_country');
        if ($country !== '') {
            return $country;
        }

        $orderId = absint(get_query_var('order-pay'));
        $order = $orderId > 0 ? wc_get_order($orderId) : null;
        if ($order instanceof WC_Order && $order->get_billing_country() !== '') {
            return $order->get_billing_country();
        }

        $country = $this->country ?? '';

        return is_string($country) ? $country : '';
    }

    /**
     * Set order capture
     *
     * @param  int  $order_id  Order id
     * @param  string  $paymentName  Payment name
     * @param  string|null  $paymentType  Payment type
     * @return void
     */
    protected function set_order_capture($order_id, $paymentName, $paymentType = null)
    {
        OrderMeta::update($order_id, '_wc_order_selected_payment_method', $paymentName);
        OrderMeta::update($order_id, '_wc_order_payment_issuer', $paymentType);
    }

    public function getMode()
    {
        return $this->get_option('mode');
    }

    /**
     * Get payment class
     *
     * @param  WC_Order  $order
     * @param  bool  $isRefund
     * @return string
     */
    protected function get_payment_class($order, $isRefund = false)
    {
        return static::PAYMENT_CLASS ?: AbstractPaymentProcessor::class;
    }

    public function newPaymentProcessorInstance($order)
    {
        if (is_scalar($order)) {
            $order = Helper::findOrder($order);
        }

        $processorClass = $this->get_payment_class($order);
        Logger::log(__METHOD__ . '|1|', $processorClass);

        return new $processorClass(
            $this,
            $order_details = new OrderDetails($order),
            new OrderArticles($order_details, $this)
        );
    }

    public function newRefundProcessorInstance($order, $amount, $reason)
    {
        if (is_scalar($order)) {
            $order = Helper::findOrder($order);
        }

        $processorClass = static::REFUND_CLASS ?: AbstractRefundProcessor::class;

        $line_items = $this->getRefundedLineItemsFromOrder($order, $amount);

        return new $processorClass(
            $this,
            new OrderDetails($order),
            $amount,
            $reason,
            $line_items
        );
    }

    // Match the refund just created by wc_create_refund (WC admin UI + REST API both
    // create the refund before invoking process_refund). Selecting by amount avoids
    // picking up unrelated prior refunds in flows where process_refund runs first
    // (e.g. bl_refund_capture). HPOS does not guarantee get_refunds() ordering, so the
    // newest matching refund is identified by max ID rather than reset().
    protected function getRefundedLineItemsFromOrder(WC_Order $order, $amount): array
    {
        $target = (float) $amount;
        if ($target <= 0) {
            return [];
        }

        $match = null;
        foreach ($order->get_refunds() as $refund) {
            if (!$refund instanceof WC_Order_Refund) {
                continue;
            }

            $refund_amount = abs((float) $refund->get_amount());
            if (abs($refund_amount - $target) > 0.01) {
                continue;
            }

            if ($match === null || $refund->get_id() > $match->get_id()) {
                $match = $refund;
            }
        }

        if ($match === null) {
            return [];
        }

        // Fee and shipping are part of the refund amount, so return them too.
        $line_items = [];
        foreach ($match->get_items(['line_item', 'fee', 'shipping']) as $refund_item) {
            $refunded_item_id = (int) $refund_item->get_meta('_refunded_item_id');
            if ($refunded_item_id <= 0) {
                continue;
            }

            $type = $refund_item->get_type();
            $total = abs((float) $refund_item->get_total());
            $total_tax = abs((float) $refund_item->get_total_tax());

            if ($type === 'line_item') {
                $qty = abs((int) $refund_item->get_quantity());
            } else {
                // No quantity on fee and shipping lines: count once if refunded.
                $qty = round($total + $total_tax, 2) > 0 ? 1 : 0;
            }

            if ($qty <= 0) {
                continue;
            }

            $line_items[] = [
                'item_id' => $refunded_item_id,
                'qty' => $qty,
                'total' => $total,
                'total_tax' => $total_tax,
                'type' => $type,
            ];
        }

        return $line_items;
    }

    public function checkCurrencySupported(): bool
    {
        return (bool) in_array(get_woocommerce_currency(), $this->supportedCurrencies);
    }

    public function getSupportedCurrencies(): array
    {
        return $this->supportedCurrencies;
    }

    public function getSupportedCountries(): array
    {
        return $this->supportedCountries;
    }

    /**
     * Summary label for the countries this method covers, or null when the codes
     * themselves should be listed. Callers supply their own markup.
     */
    public function getCountryLabel(): ?string
    {
        $countries = $this->getSupportedCountries();

        if (empty($countries)) {
            /* translators: Region label: the payment method works in all countries. */
            return __('Global', 'wc-buckaroo-bpe-gateway');
        }

        if (count($countries) >= 5 && count(array_diff($countries, self::EUROPEAN_COUNTRIES)) === 0) {
            return __('Europe', 'wc-buckaroo-bpe-gateway');
        }

        return null;
    }

    /**
     * A legacy method stays available for merchants who still use it, but the
     * admin lists it apart: in its own section on the Payment Methods page, and
     * elsewhere only while it is enabled.
     */
    public function isLegacy(): bool
    {
        return false;
    }

    /** As getCountryLabel(), for currencies. */
    public function getCurrencyLabel(): ?string
    {
        return count($this->getSupportedCurrencies()) >= 6
            /* translators: Label: the payment method supports many currencies. */
            ? __('Multi-currency', 'wc-buckaroo-bpe-gateway')
            : null;
    }

    public function canShowCaptureForm($order): bool
    {
        return false;
    }

    public function isVisibleInCheckout(): bool
    {
        return $this->enabled == 'yes' && $this->checkCurrencySupported()
            && static::hasRequiredCredentials($this->settings);
    }

    /**
     * Amount and currency rules: supported currency, merchant min/max and any
     * method-specific isAvailable() range. A zero amount skips the amount checks.
     */
    public function isAllowedFor(float $amount, string $currency): bool
    {
        if (! in_array($currency, $this->supportedCurrencies, true)) {
            return false;
        }

        if ($amount <= 0) {
            return true;
        }

        if (! empty($this->maxvalue) && $amount > (float) $this->maxvalue) {
            return false;
        }

        if (! empty($this->minvalue) && $amount < (float) $this->minvalue) {
            return false;
        }

        return ! method_exists($this, 'isAvailable') || $this->isAvailable($amount);
    }

    public function isAllowedForOrder(WC_Order $order): bool
    {
        return $this->isAllowedFor((float) $order->get_total('edit'), (string) $order->get_currency('edit'));
    }
}
