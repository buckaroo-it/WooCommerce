<?php

namespace Buckaroo\Woocommerce\Gateways\PayByBank;

use Buckaroo\Woocommerce\Gateways\AbstractPaymentProcessor;

class PayByBankProcessor extends AbstractPaymentProcessor
{
    /**
     * The shopper picks a bank on the Buckaroo payment page, which lists the
     * banks of the country sent here.
     */
    protected function getMethodBody(): array
    {
        $body = [
            'continueOnIncomplete' => true,
        ];

        $countryCode = $this->getCountryCode();
        if ($countryCode !== '') {
            $body['countryCode'] = $countryCode;
        }

        return $body;
    }

    private function getCountryCode(): string
    {
        $country = $this->getAddress('billing', 'country');

        if (! is_string($country) || trim($country) === '') {
            $country = $this->getAddress('shipping', 'country');
        }

        return is_string($country) ? strtoupper(trim($country)) : '';
    }
}
