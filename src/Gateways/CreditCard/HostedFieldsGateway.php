<?php

namespace Buckaroo\Woocommerce\Gateways\CreditCard;

/**
 * A gateway whose card details can be entered inline with Buckaroo Hosted Fields.
 */
interface HostedFieldsGateway
{
    /** Whether card details are entered in the checkout instead of at Buckaroo. */
    public function usesHostedFields(): bool;

    /** The Hosted Fields session submitted with the checkout, if any. */
    public function getSubmittedSessionId(): ?string;

    /**
     * @param  string  $key
     * @param  mixed  $empty_value
     * @return mixed
     */
    public function get_option($key, $empty_value = null);
}
