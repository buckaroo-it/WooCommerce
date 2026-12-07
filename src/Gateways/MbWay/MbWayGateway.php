<?php

namespace Buckaroo\Woocommerce\Gateways\MbWay;

use Buckaroo\Woocommerce\Gateways\AbstractPaymentGateway;

class MbWayGateway extends AbstractPaymentGateway
{
    protected array $supportedCountries = ['PT'];

    public function __construct()
    {
        $this->id = 'buckaroo_mbway';
        $this->title = 'MB WAY';
        $this->has_fields = false;
        $this->method_title = 'Buckaroo MB WAY';
        $this->setIcon('svg/mbway.svg');

        parent::__construct();
        $this->addRefundSupport();
    }
}
