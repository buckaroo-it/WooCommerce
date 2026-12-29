<?php

namespace Buckaroo\Woocommerce\Gateways\Bancontact;

use Buckaroo\Woocommerce\Gateways\AbstractPaymentProcessor;
use Exception;

class BancontactProcessor extends AbstractPaymentProcessor
{
    /** {@inheritDoc} */
    public function getAction(): string
    {
        return $this->usesHostedFields() ? 'payWithToken' : parent::getAction();
    }

    /** Whether the card details were entered in the checkout with Hosted Fields. */
    public function usesHostedFields(): bool
    {
        return $this->gateway instanceof BancontactGateway && $this->gateway->usesHostedFields();
    }

    /** {@inheritDoc} */
    protected function getMethodBody(): array
    {
        if (! $this->usesHostedFields()) {
            return parent::getMethodBody();
        }

        $sessionId = $this->gateway->getSubmittedSessionId();

        if ($sessionId === null) {
            throw new Exception(esc_html__('Please complete the card form before proceeding.', 'wc-buckaroo-bpe-gateway'));
        }

        return [
            'name' => 'bancontactmrcash',
            'sessionId' => $sessionId,
        ];
    }
}
