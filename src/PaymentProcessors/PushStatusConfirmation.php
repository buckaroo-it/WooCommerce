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

    public const CONFIRMED = 'confirmed';

    public const NOT_CONFIRMED = 'not_confirmed';

    public const LOOKUP_FAILED = 'lookup_failed';

    /**
     * Whether the push may be processed.
     *
     * Only form pushes that report a payment are looked up. Buckaroo must report the same
     * transaction as paid, for the same invoice, amount and currency. When the lookup fails
     * the push is refused, so Buckaroo sends it again later.
     */
    public static function confirms(BuckarooClient $client, ResponseParser $responseParser): bool
    {
        return self::check($client, $responseParser) === self::CONFIRMED;
    }

    /**
     * The result of the check: confirmed, not confirmed, or the lookup at Buckaroo failed.
     */
    public static function check(BuckarooClient $client, ResponseParser $responseParser): string
    {
        if (! $responseParser instanceof FormDataParser) {
            return self::CONFIRMED;
        }

        $statusCode = $responseParser->get('brq_statuscode', null, false);
        if ($statusCode === null) {
            return self::CONFIRMED;
        }

        if (! is_string($statusCode) || ! ctype_digit($statusCode)) {
            return self::NOT_CONFIRMED;
        }

        if (
            (int) $statusCode !== self::STATUS_SUCCESS ||
            (float) $responseParser->getAmount() <= 0 ||
            (float) $responseParser->getAmountCredit() > 0 ||
            $responseParser->getDataRequest() !== null ||
            $responseParser->getRefundParentKey() !== null
        ) {
            return self::CONFIRMED;
        }

        // A push can name several transactions (e.g. a PayPerEmail payment); the last one is the payment.
        $transactionKeys = array_reverse(array_values(array_filter(
            array_map('trim', explode(',', (string) $responseParser->getTransactionKey())),
            static function (string $key): bool {
                return $key !== '';
            }
        )));
        if ($transactionKeys === []) {
            return self::NOT_CONFIRMED;
        }

        $lookupFailed = false;
        foreach ($transactionKeys as $transactionKey) {
            $result = self::checkTransaction($client, $responseParser, $transactionKey);
            if ($result === self::CONFIRMED) {
                return self::CONFIRMED;
            }

            $lookupFailed = $lookupFailed || $result === self::LOOKUP_FAILED;
        }

        return $lookupFailed ? self::LOOKUP_FAILED : self::NOT_CONFIRMED;
    }

    /**
     * Whether Buckaroo reports this one transaction as paid, for the invoice, amount and currency of the push.
     */
    private static function checkTransaction(BuckarooClient $client, ResponseParser $responseParser, string $transactionKey): string
    {
        try {
            $status = $client->transactionStatus($transactionKey);
        } catch (Throwable $exception) {
            Logger::log(__METHOD__ . ' status lookup failed: ' . $exception->getMessage());

            return self::LOOKUP_FAILED;
        }

        try {
            $matches = $status->getStatusCode() === self::STATUS_SUCCESS &&
                strcasecmp($status->getInvoice(), (string) $responseParser->getInvoice()) === 0 &&
                strcasecmp($status->getCurrency(), (string) $responseParser->getCurrency()) === 0 &&
                Helper::roundAmount($status->getAmount()) === Helper::roundAmount($responseParser->getAmount());
        } catch (Throwable $exception) {
            Logger::log(__METHOD__ . ' incomplete status answer: ' . $exception->getMessage());
            $matches = false;
        }

        return $matches ? self::CONFIRMED : self::NOT_CONFIRMED;
    }
}
