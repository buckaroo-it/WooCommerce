<?php

namespace Buckaroo\Woocommerce\Gateways\Afterpay;

use Buckaroo\Woocommerce\Gateways\AbstractPaymentGateway;
use Buckaroo\Woocommerce\Gateways\AbstractProcessor;
use Buckaroo\Woocommerce\Order\OrderMeta;
use Buckaroo\Woocommerce\Services\Helper;
use Buckaroo\Woocommerce\Traits\HasDateValidation;
use WC_Order;

class AfterpayOldGateway extends AbstractPaymentGateway
{
    use HasDateValidation;

    public const PAYMENT_CLASS = AfterpayOldProcessor::class;

    public const REFUND_CLASS = AbstractAfterpayRefundProcessor::class;

    protected array $supportedCountries = ['NL', 'BE', 'DE'];

    public $type;

    public $b2b;

    public $vattype;

    public $country;

    public $afterpaypayauthorize;

    public bool $capturable = true;

    public function __construct()
    {
        $this->id = 'buckaroo_afterpay';
        $this->title = 'Riverty';
        $this->method_description = __('Riverty via the older API integration, for merchants not yet migrated.', 'wc-buckaroo-bpe-gateway');
        $this->has_fields = false;
        /* translators: %s: Payment method name. Marks the older Riverty integration. */
        $this->method_title = sprintf(__('%s (Legacy Gateway)', 'wc-buckaroo-bpe-gateway'), 'Buckaroo Riverty');
        $this->setIcon('svg/afterpay.svg');
        $this->setCountry();

        parent::__construct();
        $this->addRefundSupport();
    }

    public function getServiceCode(?AbstractProcessor $processor = null)
    {
        return 'afterpaydigiaccept';
    }

    public function isLegacy(): bool
    {
        return true;
    }

    /**
     * Validate the payment fields against the order being paid.
     *
     * @return array<string>
     */
    public function getOrderValidationErrors(WC_Order $order): array
    {
        $errors = [];

        if ($this->isBlank($this->request->input('buckaroo-afterpay-accept'))) {
            $errors[] = __('Please accept the Riverty terms and conditions.', 'wc-buckaroo-bpe-gateway');
        }

        if ($this->isB2BCheckout()) {
            if ($this->isBlank($this->request->input('buckaroo-afterpay-company-coc-registration'))) {
                $errors[] = __('Chamber of Commerce (KvK) number is required', 'wc-buckaroo-bpe-gateway');
            }
            if ($this->isBlank($this->request->input('buckaroo-afterpay-company-name'))) {
                $errors[] = __('Company name is required', 'wc-buckaroo-bpe-gateway');
            }
        } elseif (! $this->validateBirthdate($this->request->input('buckaroo-afterpay-birthdate'))) {
            $errors[] = __('You must be at least 18 years old to use this payment method. Please enter your correct date of birth or choose another payment method to complete your order.', 'wc-buckaroo-bpe-gateway');
        }

        if ($this->getFieldOrFallback('buckaroo-afterpay-phone', $order->get_billing_phone()) === '') {
            $errors[] = __('Please enter your phone number.', 'wc-buckaroo-bpe-gateway');
        }

        if ($this->type == 'afterpayacceptgiro' && $this->isBlank($this->request->input('buckaroo-afterpay-company-coc-registration'))) {
            $errors[] = __('IBAN is required', 'wc-buckaroo-bpe-gateway');
        }

        return $errors;
    }

    /**
     * The company checkout is only offered when the merchant enabled B2B for
     * the digital invoice service; otherwise the posted option is ignored.
     */
    public function isB2BCheckout(): bool
    {
        if ($this->b2b !== 'enable' || $this->type !== 'afterpaydigiaccept') {
            return false;
        }

        // WooCommerce versions without checked_value support post the checkbox as "1".
        return in_array($this->request->input('buckaroo-afterpay-b2b'), ['ON', '1'], true);
    }

    /**
     * Process payment
     *
     * @param  int  $order_id
     * @return callable|void fn_buckaroo_process_response() or void
     */
    public function process_payment($order_id)
    {
        $processedPayment = parent::process_payment($order_id);

        if (isset($processedPayment['result']) && $processedPayment['result'] == 'success' && $this->afterpaypayauthorize == 'authorize') {
            OrderMeta::update($order_id, '_wc_order_authorized', 'yes');
            $this->set_order_capture($order_id, 'Afterpay');
        }

        return $processedPayment;
    }

    /**
     * Add fields to the form_fields() array, specific to this page.
     */
    public function init_form_fields()
    {
        parent::init_form_fields();

        $this->form_fields['service'] = [
            'title' => __('Select Riverty service', 'wc-buckaroo-bpe-gateway'),
            'type' => 'select',
            'description' => __('Please select the service', 'wc-buckaroo-bpe-gateway'),
            'options' => [
                'afterpayacceptgiro' => __('Let customers pay later by SEPA Direct Debit.', 'wc-buckaroo-bpe-gateway'),
                'afterpaydigiaccept' => __('Let customers pay later by digital invoice.', 'wc-buckaroo-bpe-gateway'),
            ],
            'default' => 'afterpaydigiaccept',
        ];

        $this->form_fields['enable_bb'] = [
            'title' => __('Enable B2B option for Riverty', 'wc-buckaroo-bpe-gateway'),
            'type' => 'select',
            'description' => __('Allow business customers to pay with their company details.', 'wc-buckaroo-bpe-gateway'),
            'options' => [
                'enable' => __('Enable', 'wc-buckaroo-bpe-gateway'),
                'disable' => __('Disable', 'wc-buckaroo-bpe-gateway'),
            ],
            'default' => 'disable',
        ];

        $this->form_fields['vattype'] = [
            'title' => __('Default product VAT type', 'wc-buckaroo-bpe-gateway'),
            'type' => 'select',
            'description' => __('Please select the default VAT type for your products', 'wc-buckaroo-bpe-gateway'),
            'options' => [
                '1' => __('1 = High rate', 'wc-buckaroo-bpe-gateway'),
                '2' => __('2 = Low rate', 'wc-buckaroo-bpe-gateway'),
                '3' => __('3 = Zero rate', 'wc-buckaroo-bpe-gateway'),
                /* translators: Riverty VAT category, separate from "3 = Zero rate". */
                '4' => __('4 = Null rate', 'wc-buckaroo-bpe-gateway'),
                '5' => __('5 = Middle rate', 'wc-buckaroo-bpe-gateway'),
            ],
            'default' => '1',
        ];

        $this->form_fields['afterpaypayauthorize'] = [
            'title' => __('Riverty payment flow', 'wc-buckaroo-bpe-gateway'),
            'type' => 'select',
            'description' => __('Choose whether payments are captured immediately (Pay) or authorized first and captured later (Authorize).', 'wc-buckaroo-bpe-gateway'),
            'options' => [
                'pay' => _x('Pay', 'payment flow option', 'wc-buckaroo-bpe-gateway'),
                'authorize' => _x('Authorize', 'payment flow option', 'wc-buckaroo-bpe-gateway'),
            ],
            'default' => 'pay',
        ];
    }

    /**  {@inheritDoc} */
    protected function setProperties()
    {
        parent::setProperties();
        $this->afterpaypayauthorize = $this->get_option('afterpaypayauthorize', 'Pay');
        $this->type = $this->get_option('service');
        $this->b2b = $this->get_option('enable_bb');
        $this->vattype = $this->get_option('vattype');
    }

    public function canShowCaptureForm($order): bool
    {
        $order = Helper::resolveOrder($order);

        if (! $order instanceof WC_Order) {
            return false;
        }

        return $this->afterpaypayauthorize == 'authorize' && OrderMeta::get($order, '_wc_order_authorized') == 'yes';
    }
}
