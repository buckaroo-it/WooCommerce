<?php

namespace Buckaroo\Woocommerce\PaymentProcessors;

use Buckaroo\Woocommerce\ResponseParser\FormDataParser;
use Buckaroo\Woocommerce\ResponseParser\ResponseParser;
use Buckaroo\Woocommerce\Services\BuckarooClient;
use Buckaroo\Woocommerce\Services\Helper;
use Buckaroo\Woocommerce\Services\Logger;
use Throwable;

/**
 * Confirms a form push that reports a payment against the transaction status at Buckaroo.
 */
class PushStatusConfirmation
{
    private const STATUS_SUCCESS = 190;

    /**
     * Whether the push may be processed.
     *
     * Only form pushes that report a payment are looked up. Buckaroo must report the same
     * transaction as paid, for the same invoice, amount and currency. When the lookup fails
     * the push is refused, so Buckaroo sends it again later.
     */
    public static function confirms(BuckarooClient $client, ResponseParser $responseParser): bool
    {
        if (! $responseParser instanceof FormDataParser) {
            return true;
        }

        $statusCode = $responseParser->get('brq_statuscode', null, false);
        if ($statusCode === null) {
            return true;
        }

        if (! is_string($statusCode) || ! ctype_digit($statusCode)) {
            return false;
        }

        if (
            (int) $statusCode !== self::STATUS_SUCCESS ||
            (float) $responseParser->getAmount() <= 0 ||
            (float) $responseParser->getAmountCredit() > 0 ||
            $responseParser->getDataRequest() !== null ||
            $responseParser->getRefundParentKey() !== null
        ) {
            return true;
        }

        $transactionKey = (string) $responseParser->getTransactionKey();
        if ($transactionKey === '') {
            return false;
        }

        try {
            $status = $client->transactionStatus($transactionKey);

            return $status->getStatusCode() === self::STATUS_SUCCESS &&
                strcasecmp($status->getInvoice(), (string) $responseParser->getInvoice()) === 0 &&
                strcasecmp($status->getCurrency(), (string) $responseParser->getCurrency()) === 0 &&
                Helper::roundAmount($status->getAmount()) === Helper::roundAmount($responseParser->getAmount());
        } catch (Throwable $exception) {
            Logger::log(__METHOD__ . ' status lookup failed: ' . $exception->getMessage());

            return false;
        }
    }
}
