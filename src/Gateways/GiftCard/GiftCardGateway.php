<?php

namespace Buckaroo\Woocommerce\Gateways\GiftCard;

use Buckaroo\Woocommerce\Gateways\AbstractPaymentGateway;

class GiftCardGateway extends AbstractPaymentGateway
{
    public const PAYMENT_CLASS = GiftCardProcessor::class;

    protected array $supportedCountries = ['NL'];

    public $giftcards;

    public function __construct()
    {
        $this->id = 'buckaroo_giftcard';
        $this->title = __('Gift cards', 'wc-buckaroo-bpe-gateway');
        $this->has_fields = false;
        $this->method_title = 'Buckaroo ' . __('Gift cards', 'wc-buckaroo-bpe-gateway');
        $this->setIcon('svg/giftcards.svg');

        parent::__construct();
        // disabled refunds by request see BP-1337
        // $this->addRefundSupport();
    }

    /**
     * Add fields to the form_fields() array, specific to this page.
     */
    public function init_form_fields()
    {
        parent::init_form_fields();

        $this->form_fields['giftcards'] = [
            'title' => __('Allowed gift cards', 'wc-buckaroo-bpe-gateway'),
            'type' => 'text',
            'description' => __('Separate gift cards with commas.', 'wc-buckaroo-bpe-gateway'),
            'default' => 'vvvgiftcard,boekenbon,ideal,bancontact,boekenvoordeel,fashioncheque,yourgift,webshopgiftcard',
        ];
    }

    /**  {@inheritDoc} */
    protected function setProperties()
    {
        parent::setProperties();
        $this->giftcards = $this->get_option('giftcards');
    }
}
