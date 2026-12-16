<?php

namespace Buckaroo\Woocommerce\Gateways\Bancontact;

use Buckaroo\Woocommerce\Gateways\AbstractPaymentGateway;
use Buckaroo\Woocommerce\Gateways\AbstractProcessor;
use Buckaroo\Woocommerce\Gateways\CreditCard\HostedFieldsController;
use Buckaroo\Woocommerce\Gateways\CreditCard\HostedFieldsGateway;
use Buckaroo\Woocommerce\Gateways\CreditCard\HostedFieldsSettings;

class BancontactGateway extends AbstractPaymentGateway implements HostedFieldsGateway
{
    use HostedFieldsSettings;

    public const GATEWAY_ID = 'buckaroo_bancontactmrcash';

    public const PAYMENT_CLASS = BancontactProcessor::class;

    protected array $supportedCountries = ['BE'];

    public function __construct()
    {
        $this->id = self::GATEWAY_ID;
        $this->title = 'Bancontact';
        $this->method_description = __("Belgium's most popular payment method, linked directly to the customer's own bank.", 'wc-buckaroo-bpe-gateway');
        $this->method_title = 'Buckaroo Bancontact';
        $this->setIcon('svg/bancontact.svg');

        parent::__construct();

        $this->migrateOldSettings('woocommerce_buckaroo_mistercash_settings');
        $this->addRefundSupport();
        add_action('wp_enqueue_scripts', [$this, 'enqueue_scripts']);
        add_action('woocommerce_api_' . strtolower(HostedFieldsController::API_REQUEST), [HostedFieldsController::class, 'getToken']);
        apply_filters('buckaroo_init_payment_class', $this);
    }

    /**
     * Inline card entry needs the Hosted Fields method over https, outside the
     * "Pay for order" page, which has no card form; otherwise the customer pays
     * at Buckaroo.
     */
    public function usesHostedFields(): bool
    {
        return $this->get_option('bancontactmethod', 'redirect') === 'encrypt'
            && $this->isSecure()
            && ! is_wc_endpoint_url('order-pay');
    }

    /** Decided per request, as the "Pay for order" page has no card form. */
    public function has_fields()
    {
        return $this->usesHostedFields();
    }

    public function redirectsToPaymentPage()
    {
        return ! $this->usesHostedFields();
    }

    public function validate_fields()
    {
        parent::validate_fields();

        if (! $this->usesHostedFields()) {
            return;
        }

        if ($this->getSubmittedSessionId() === null) {
            wc_add_notice(__('Please complete the card form before proceeding.', 'wc-buckaroo-bpe-gateway'), 'error');
        } else {
            HostedFieldsController::forgetToken(self::GATEWAY_ID);
        }
    }

    /**
     * Buckaroo only takes a Hosted Fields session through the card service, so
     * that payment goes there with Bancontact as the card brand. Refunds stay
     * on the Bancontact service.
     */
    public function getServiceCode(?AbstractProcessor $processor = null)
    {
        if ($processor instanceof BancontactProcessor && $processor->usesHostedFields()) {
            return 'creditcard';
        }

        return parent::getServiceCode($processor);
    }

    public function init_form_fields()
    {
        parent::init_form_fields();

        $this->form_fields['bancontactmethod'] = $this->hostedFieldsMethodField(
            __('Bancontact method', 'wc-buckaroo-bpe-gateway'),
            __('Redirect customers to Buckaroo, or let them enter their Bancontact card details directly in the checkout. Entering card details in the checkout requires SSL.', 'wc-buckaroo-bpe-gateway')
        );
        $this->form_fields += $this->hostedFieldsCredentialFields();
    }

    public function enqueue_scripts()
    {
        if (class_exists('WC_Order') && is_checkout() && $this->enabled === 'yes' && $this->usesHostedFields()) {
            $this->enqueueHostedFieldsSdk();
        }
    }
}
