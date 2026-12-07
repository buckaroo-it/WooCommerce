<?php

namespace Buckaroo\Woocommerce\Admin;

use Buckaroo\Woocommerce\Gateways\AbstractPaymentGateway;
use Buckaroo\Woocommerce\Services\LoggerStorage;
use WC_Tax;

class PaymentMethodSettings extends AbstractPaymentGateway
{
    public function __construct()
    {
        $this->id = 'buckaroo_mastersettings';
        $this->title = __('General settings', 'wc-buckaroo-bpe-gateway');
        $this->has_fields = false;
        $this->method_title = __(
            'Buckaroo general settings',
            'wc-buckaroo-bpe-gateway'
        );
        parent::__construct();
    }

    /**
     * Custom validation for textarea fields to prevent HTML entity encoding
     *
     * @param string $key
     * @param string $value
     * @return string
     */
    public function validate_textarea_field($key, $value)
    {
        if (in_array($key, ['transactiondescription', 'refund_description'])) {
            return is_null($value) ? '' : wp_unslash(trim($value));
        }

        return parent::validate_textarea_field($key, $value);
    }

    /**
        public
     */
    public function init_form_fields()
    {
        $this->id = (! isset($this->id) ? '' : $this->id);

        // Start Certificate fields
        $this->form_fields['merchantkey'] = [
            'title' => __('Store key', 'wc-buckaroo-bpe-gateway'),
            'type' => 'password',
            'placeholder' => __('Enter your Store key', 'wc-buckaroo-bpe-gateway'),
            'description' => sprintf(
                /* translators: 1: opening link tag to the API keys page in Buckaroo Plaza, 2: closing link tag. */
                __('Find this in Buckaroo Plaza under Settings → API Keys → %1$sStore Key%2$s.', 'wc-buckaroo-bpe-gateway'),
                '<a href="' . esc_url('https://plaza.buckaroo.nl/Configuration/Merchant/ApiKeys') . '" target="_blank" rel="noopener">',
                '</a>'
            ),
            'default' => '',
            'custom_attributes' => [
                'required' => 'required',
            ],
        ];
        $this->form_fields['secretkey'] = [
            'title' => __('Secret key', 'wc-buckaroo-bpe-gateway'),
            'type' => 'password',
            'placeholder' => __('Enter your Secret key', 'wc-buckaroo-bpe-gateway'),
            'description' => sprintf(
                /* translators: 1: opening link tag to the API keys page in Buckaroo Plaza, 2: closing link tag. */
                __('Find this in Buckaroo Plaza under Settings → API Keys → %1$sSecret Key%2$s.', 'wc-buckaroo-bpe-gateway'),
                '<a href="' . esc_url('https://plaza.buckaroo.nl/Configuration/Merchant/ApiKeys') . '" target="_blank" rel="noopener">',
                '</a>'
            ),
            'default' => '',
            'custom_attributes' => [
                'required' => 'required',
            ],
        ];
        $this->form_fields['test_credentials'] = [
            'title' => __('Check credentials', 'wc-buckaroo-bpe-gateway'),
            'type' => 'button',
            'description' => __('Check that the Store key and Secret key above are valid.', 'wc-buckaroo-bpe-gateway'),
            'custom_attributes' => [
                'title' => __('Check credentials', 'wc-buckaroo-bpe-gateway'),
            ],
            'default' => '',
        ];

        $this->form_fields['auto_configure'] = [
            'title' => __('Auto-configure', 'wc-buckaroo-bpe-gateway'),
            'type' => 'button',
            'description' => __('With the auto-configure button you can automatically configure all the payment methods based on your active Buckaroo Plaza subscriptions. Methods are enabled in live mode and will accept real payments.', 'wc-buckaroo-bpe-gateway'),
            'custom_attributes' => [
                'title' => __('Auto-configure', 'wc-buckaroo-bpe-gateway'),
            ],
            'value' => __('Auto-configure', 'wc-buckaroo-bpe-gateway'),
            'default' => '',
        ];

        $taxes = $this->getTaxClasses();
        $this->form_fields['feetax'] = [
            'title' => __('Payment fee tax class', 'wc-buckaroo-bpe-gateway'),
            'type' => 'select',
            'options' => $taxes,
            'description' => __('Select the tax class for the payment fee.', 'wc-buckaroo-bpe-gateway'),
            'default' => '',
        ];
        $this->form_fields['paymentfeevat'] = [
            'title' => __('Payment fee display', 'wc-buckaroo-bpe-gateway'),
            'type' => 'select',
            'options' => [
                'off' => __('Excluding tax', 'wc-buckaroo-bpe-gateway'),
                'on' => __('Including tax', 'wc-buckaroo-bpe-gateway'),
            ],
            'description' => __('Choose whether the payment fee is shown including or excluding tax.', 'wc-buckaroo-bpe-gateway'),
            'default' => 'off',
        ];
        $this->form_fields['culture'] = [
            'title' => __('Payment page language', 'wc-buckaroo-bpe-gateway'),
            'type' => 'select',
            'description' => __('Select the Buckaroo payment page language. “Dynamic language” uses the customer’s browser language, with English as fallback.', 'wc-buckaroo-bpe-gateway'),
            'options' => [
                'dynamic' => __('Dynamic language (based on the web browser language)', 'wc-buckaroo-bpe-gateway'),
                'en-US' => __('English', 'wc-buckaroo-bpe-gateway'),
                'nl-NL' => __('Dutch', 'wc-buckaroo-bpe-gateway'),
                'fr-FR' => __('French', 'wc-buckaroo-bpe-gateway'),
                'de-DE' => __('German', 'wc-buckaroo-bpe-gateway'),
            ],
            'default' => 'dynamic',
            'id' => 'woocommerce_buckaroo_mastersettings_culture',
        ];

        $this->form_fields['show_redirect_notice'] = [
            'title' => __('Show redirect notice on checkout', 'wc-buckaroo-bpe-gateway'),
            'type' => 'checkbox',
            'label' => __('Show a notice when customers are redirected to complete payment.', 'wc-buckaroo-bpe-gateway'),
            'default' => 'yes',
        ];

        $this->form_fields['debugmode'] = [
            'title' => __('Debug mode', 'wc-buckaroo-bpe-gateway'),
            'type' => 'select',
            'description' => __('Enable debug mode', 'wc-buckaroo-bpe-gateway'),
            'options' => [
                'on' => _x('On', 'Debug mode option', 'wc-buckaroo-bpe-gateway'),
                'off' => _x('Off', 'Debug mode option', 'wc-buckaroo-bpe-gateway'),
            ],
            'default' => 'off',
        ];

        $this->form_fields['logstorage'] = [
            'title' => __('Debug data storage', 'wc-buckaroo-bpe-gateway'),
            'type' => 'select',
            'description' => __('Select where to store debug data', 'wc-buckaroo-bpe-gateway'),
            'options' => [
                LoggerStorage::STORAGE_ALL => _x('Both', 'Debug data storage option', 'wc-buckaroo-bpe-gateway'),
                /* translators: Debug data storage option: store in a log file. */
                LoggerStorage::STORAGE_FILE => __('File', 'wc-buckaroo-bpe-gateway'),
                LoggerStorage::STORAGE_DB => __('Database', 'wc-buckaroo-bpe-gateway'),
            ],
            'default' => LoggerStorage::STORAGE_ALL,
        ];

        $this->form_fields['transactiondescription'] = [
            'title'    => __('Transaction description', 'wc-buckaroo-bpe-gateway'),
            'type'     => 'textarea',
            /* translators: Do not translate the tags in curly braces. */
            'desc_tip' => __('Available tags: {order_number}, {shop_name}, {product_name} (first product).', 'wc-buckaroo-bpe-gateway'),
            'default'  => '',
        ];

        $this->form_fields['refund_description'] = [
            'title'    => __('Refund description', 'wc-buckaroo-bpe-gateway'),
            'type'     => 'textarea',
            /* translators: Do not translate the tags in curly braces. */
            'desc_tip' => __('Available tags: {order_number}, {shop_name}, {product_name} (first product).', 'wc-buckaroo-bpe-gateway'),
            'default'  => '',
        ];

        $this->apply_filter_or_error('append_subscription_configurationCode_in_setting_field', $this);

        $this->form_fields['useidin'] = [
            'title' => __('iDIN mode', 'wc-buckaroo-bpe-gateway'),
            'type' => 'select',
            'description' => __('Turn on age verification with iDIN.', 'wc-buckaroo-bpe-gateway'),
            'options' => [
                '0' => _x('Off', 'iDIN mode option', 'wc-buckaroo-bpe-gateway'),
                'live' => _x('Live', 'iDIN mode option', 'wc-buckaroo-bpe-gateway'),
                'test' => _x('Test', 'iDIN mode option', 'wc-buckaroo-bpe-gateway'),
            ],
            'default' => '0',
        ];

        $idinCategories = [];
        if (
            $categories = get_terms(
                [
                'taxonomy' => 'product_cat',
                'hide_empty' => false,
                ]
            )
        ) {
            foreach ($categories as $category) {
                $idinCategories[$category->term_id] = $category->name;
            }
        }
        $this->form_fields['idincategories'] = [
            'title' => __('Product categories that require iDIN', 'wc-buckaroo-bpe-gateway'),
            'type' => 'multiselect',
            'options' => $idinCategories,
            'description' => __('Select the product categories that require iDIN verification. Leave empty to require it for all products.', 'wc-buckaroo-bpe-gateway'),
            'default' => [],
        ];
    }

    protected function getTaxClasses()
    {
        $allTaxRates = [];
        $taxClasses = WC_Tax::get_tax_classes(); // Retrieve all tax classes.
        if (! in_array('', $taxClasses)) {
            // Make sure "Standard rate" (empty class name) is present.
            array_unshift($taxClasses, '');
        }
        foreach ($taxClasses as $taxClass) {
            // For each tax class, get all rates.
            $taxes = WC_Tax::get_rates_for_tax_class($taxClass);
            foreach ($taxes as $tax) {
                $allTaxRates[$tax->{'tax_rate_class'}] = $tax->{'tax_rate_name'};
                if (empty($allTaxRates[$tax->{'tax_rate_class'}])) {
                    $allTaxRates[$tax->{'tax_rate_class'}] = __('Standard rate', 'wc-buckaroo-bpe-gateway');
                }
            }
        }

        return $allTaxRates;
    }
}
