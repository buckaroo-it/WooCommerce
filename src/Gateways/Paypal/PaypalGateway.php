<?php

namespace Buckaroo\Woocommerce\Gateways\Paypal;

use Buckaroo\Woocommerce\Gateways\AbstractPaymentGateway;
use Buckaroo\Woocommerce\Gateways\Express\ExpressSettings;
use Buckaroo\Woocommerce\Gateways\PaypalExpress\PaypalExpressController;
use Buckaroo\Woocommerce\Gateways\PaypalExpress\PaypalExpressOrder;
use Buckaroo\Woocommerce\Gateways\PaypalExpress\PaypalExpressShipping;
use WC_Order;

class PaypalGateway extends AbstractPaymentGateway
{
    use ExpressSettings;

    /**
     * Funding sources as the Buckaroo SDK sets them on the storefront, so the
     * preview draws the same buttons the customer gets.
     */
    public const PREVIEW_DISABLE_FUNDING = 'credit,card,bancontact,blik,eps,giropay,ideal,mercadopago,mybank,p24,sepa,sofort,venmo';

    public const PREVIEW_ENABLE_FUNDING = 'paylater';

    public const PAYMENT_CLASS = PaypalProcessor::class;

    protected const EXPRESS_REQUIRED_CREDENTIALS = ['express_merchant_id' => 'live'];

    public $sellerprotection;

    protected $express_order_id = null;

    protected array $supportedCurrencies = [
        'AUD',
        'BRL',
        'CAD',
        'CHF',
        'DKK',
        'EUR',
        'GBP',
        'HKD',
        'HUF',
        'ILS',
        'JPY',
        'MYR',
        'NOK',
        'NZD',
        'PHP',
        'PLN',
        'SEK',
        'SGD',
        'THB',
        'TRL',
        'TWD',
        'USD',
    ];

    public function __construct()
    {
        $this->id = 'buckaroo_paypal';
        $this->title = 'PayPal';
        $this->method_description = __('Global digital wallet with card and balance payments, plus Buyer Protection.', 'wc-buckaroo-bpe-gateway');
        $this->has_fields = false;
        $this->method_title = 'Buckaroo PayPal';
        $this->setIcon('svg/paypal.svg');

        parent::__construct();
        $this->addRefundSupport();
    }

    /**
     * Process payment
     *
     * @param  int  $order_id
     * @return callable fn_buckaroo_process_response()
     */
    public function process_payment($order_id)
    {
        $this->setOrderContribution(new WC_Order($order_id));

        return parent::process_payment($order_id);
    }

    private function setOrderContribution(WC_Order $order)
    {
        $prefix = (string) apply_filters(
            'wc_order_attribution_tracking_field_prefix',
            'wc_order_attribution_'
        );

        // Remove leading and trailing underscores.
        $prefix = trim($prefix, '_');

        // Ensure the prefix ends with _, and set the prefix.
        $prefix = "_{$prefix}_";

        // Only orders without attribution, such as PayPal Express orders,
        // are marked as direct. The checkout's own attribution is kept (BTI-1880).
        if ($order->get_meta($prefix . 'source_type') !== '') {
            return;
        }

        $order->update_meta_data($prefix . 'source_type', 'typein');
        $order->update_meta_data($prefix . 'utm_source', '(direct)');
        $order->save();
    }

    /**
     * Add fields to the form_fields() array, specific to this page.
     */
    public function init_form_fields()
    {
        parent::init_form_fields();

        $this->applyExpressSettings();
    }

    /**
     * PayPal is also a regular payment method, so it keeps Title and Description
     * and has no "list as payment method" switch: Enable/Disable governs that.
     */
    protected function expressSettingsSpec(): array
    {
        return [
            'credentials' => [
                'express_merchant_id' => [
                    'title' => __('Merchant ID', 'wc-buckaroo-bpe-gateway'),
                    'type' => 'text',
                    'description' => wp_kses(
                        sprintf(
                            /* translators: 1: Opening link tag, 2: Closing link tag. */
                            __('Found in PayPal → %1$sBusiness information%2$s. Required for PayPal Express in live mode.', 'wc-buckaroo-bpe-gateway'),
                            '<a href="https://www.paypal.com/businessmanage/account/aboutBusiness" target="_blank" rel="noopener">',
                            '</a>'
                        ),
                        ['a' => ['href' => [], 'target' => [], 'rel' => []]]
                    ),
                ],
            ],
            'secondary_credentials' => [
                'sandbox_credentials_title' => [
                    'title' => __('Sandbox credentials', 'wc-buckaroo-bpe-gateway'),
                    'type' => 'title',
                    'description' => __('Used only when "Transaction mode" is set to "Test". The PayPal sandbox client IDs are managed by the Buckaroo plugin. The sandbox merchant ID is optional.', 'wc-buckaroo-bpe-gateway'),
                ],
                'express_sandbox_merchant_id' => [
                    'title' => __('Sandbox merchant ID', 'wc-buckaroo-bpe-gateway'),
                    'type' => 'text',
                    'description' => wp_kses(
                        sprintf(
                            /* translators: 1: Opening link tag, 2: Closing link tag. */
                            __('Used in test mode. Found in PayPal sandbox → %1$sBusiness information%2$s.', 'wc-buckaroo-bpe-gateway'),
                            '<a href="https://www.sandbox.paypal.com/businessmanage/account/aboutBusiness" target="_blank" rel="noopener">',
                            '</a>'
                        ),
                        ['a' => ['href' => [], 'target' => [], 'rel' => []]]
                    ),
                ],
            ],
            'placements' => ['product', 'cart', 'checkout'],
            'list_as_payment_method' => false,
            'graphical' => [
                'button_style' => [
                    'title' => __('Button style', 'wc-buckaroo-bpe-gateway'),
                    'type' => 'select',
                    'description' => __('Color of the express button as the customer sees it.', 'wc-buckaroo-bpe-gateway'),
                    'options' => [
                        'gold' => __('Gold (default)', 'wc-buckaroo-bpe-gateway'),
                        'blue' => __('Blue', 'wc-buckaroo-bpe-gateway'),
                        'silver' => __('Silver', 'wc-buckaroo-bpe-gateway'),
                        'white' => __('White', 'wc-buckaroo-bpe-gateway'),
                        'black' => __('Black', 'wc-buckaroo-bpe-gateway'),
                    ],
                    'default' => 'gold',
                ],
                'button_type' => [
                    'title' => __('Button type', 'wc-buckaroo-bpe-gateway'),
                    'type' => 'select',
                    'description' => __('Wording PayPal shows on the button, next to the PayPal mark.', 'wc-buckaroo-bpe-gateway'),
                    'options' => [
                        /* translators: Wallet button type: button shows only the logo, no text. */
                        'paypal' => __('Plain', 'wc-buckaroo-bpe-gateway'),
                        /* translators: PayPal button type; PayPal's own "Checkout" button wording. */
                        'checkout' => __('Checkout', 'wc-buckaroo-bpe-gateway'),
                        'buynow' => __('Buy now', 'wc-buckaroo-bpe-gateway'),
                        /* translators: Wallet button type; text shown before the Google Pay/PayPal logo. */
                        'pay' => __('Pay with', 'wc-buckaroo-bpe-gateway'),
                    ],
                    'default' => 'paypal',
                ],
                'button_rounded' => [
                    'title' => __('Rounded button shape', 'wc-buckaroo-bpe-gateway'),
                    'type' => 'select',
                    'description' => __('Show the express button with fully rounded corners.', 'wc-buckaroo-bpe-gateway'),
                    'options' => [
                        'TRUE' => __('Yes', 'wc-buckaroo-bpe-gateway'),
                        'FALSE' => __('No', 'wc-buckaroo-bpe-gateway'),
                    ],
                    'default' => 'FALSE',
                ],
                'button_preview' => [
                    'title' => __('Button preview', 'wc-buckaroo-bpe-gateway'),
                    'type' => 'express_button_preview',
                    'description' => __('Updates as you change the settings above.', 'wc-buckaroo-bpe-gateway'),
                ],
            ],
            'behaviour' => [
                'sellerprotection' => [
                    'title' => __('PayPal Seller Protection', 'wc-buckaroo-bpe-gateway'),
                    'type' => 'select',
                    'description' => __('Sends the customer\'s address to PayPal, needed for PayPal Seller Protection.', 'wc-buckaroo-bpe-gateway'),
                    'options' => [
                        'TRUE' => __('Yes', 'wc-buckaroo-bpe-gateway'),
                        'FALSE' => __('No', 'wc-buckaroo-bpe-gateway'),
                    ],
                    'default' => 'TRUE',
                ],
            ],
        ];
    }

    /**
     * PayPal keeps its placements in the "express" array rather than the
     * button_{location} keys the other express methods use.
     *
     * @param  array  $stored
     * @return array<string>
     */
    protected function readExpressPlacements(array $stored): array
    {
        $express = $stored['express'] ?? [];

        if (! is_array($express)) {
            return [];
        }

        return array_values(
            array_intersect(static::$expressLocations, $express)
        );
    }

    /**
     * An empty selection is stored as the LOCATION_NONE sentinel, because
     * PaypalExpressController::is_active() treats exactly that value as "off"
     * and would otherwise read an empty array as active.
     *
     * @param  array  $settings
     * @param  array<string>  $selected
     * @return array
     */
    protected function writeExpressPlacements(array $settings, array $selected): array
    {
        $selected = array_values(
            array_intersect(static::$expressLocations, $selected)
        );

        $settings['express'] = $selected === []
            ? [PaypalExpressController::LOCATION_NONE]
            : $selected;

        return $settings;
    }

    protected function expressPreviewConfig(): array
    {
        return [
            'method' => 'paypal',
            'fields' => ['color' => 'button_style', 'shape' => 'button_rounded', 'type' => 'button_type'],
            // Buckaroo's standard PayPal client id; the SDK does not load without one.
            'clientId' => 'ATv1oKfBmc76Zzl8rAMai_OwpXIp9CsDTMzEceayY7X2Sy8t6bQT2rm7DIC7LYbfkch9m9S3R3amkeyU',
            'sdkParams' => [
                'currency' => get_woocommerce_currency(),
                'disable-funding' => self::PREVIEW_DISABLE_FUNDING,
                'enable-funding' => self::PREVIEW_ENABLE_FUNDING,
            ],
        ];
    }

    public function get_express_order_id()
    {
        return $this->express_order_id;
    }

    /**
     * Set paypal express id
     *
     * @param  string  $express_order_id
     * @return void
     */
    public function set_express_order_id($express_order_id)
    {
        $this->express_order_id = $express_order_id;
    }

    /**
     * Init class fields from settings
     *
     * @return void
     */
    protected function setProperties()
    {
        parent::setProperties();
        $this->sellerprotection = $this->get_option('sellerprotection', 'TRUE');
    }

    public function handleHooks()
    {
        new PaypalExpressController(
            new PaypalExpressShipping(),
            new PaypalExpressOrder()
        );
    }

    /**
     * Check the PayPal Express credentials for the selected transaction mode.
     * Only the Express buttons use the merchant ID; the regular PayPal payment
     * does not, so it has no required credentials.
     */
    public static function hasExpressCredentials(array $settings): bool
    {
        return static::getMissingRequiredCredentials($settings, self::EXPRESS_REQUIRED_CREDENTIALS) === [];
    }

    /**
     * Placements are read from storage: WooCommerce saves the filtered
     * settings but leaves $this->settings unfiltered.
     */
    public function process_admin_options()
    {
        parent::process_admin_options();

        if ($this->get_option('enabled') === 'yes' && $this->expressPlacements() !== []) {
            $this->addMissingCredentialErrors(
                self::EXPRESS_REQUIRED_CREDENTIALS,
                /* translators: %s: Name of the required setting. */
                __('%s is required to show the PayPal Express buttons in the selected transaction mode.', 'wc-buckaroo-bpe-gateway')
            );
        }
    }
}
