<?php

namespace Buckaroo\Woocommerce\Gateways\PayByBank;

use Buckaroo\Woocommerce\Gateways\AbstractPaymentGateway;

class PayByBankGateway extends AbstractPaymentGateway
{
    public const PAYMENT_CLASS = PayByBankProcessor::class;

    protected array $supportedCountries = ['NL', 'BE', 'DE', 'GB'];

    public function __construct()
    {
        $this->id = 'buckaroo_paybybank';
        $this->title = 'PayByBank';
        $this->has_fields = true;
        $this->method_title = 'Buckaroo PayByBank';
        $this->setIcon('svg/paybybank.svg');

        parent::__construct();
        $this->addRefundSupport();
        apply_filters('buckaroo_init_payment_class', $this);
    }

    public function init_form_fields()
    {
        parent::init_form_fields();

        unset($this->form_fields['extrachargeamount']); // no fee for this payment method
    }
}
