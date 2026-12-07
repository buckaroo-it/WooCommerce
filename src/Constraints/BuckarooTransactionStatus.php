<?php

namespace Buckaroo\Woocommerce\Constraints;

use BuckarooDeps\Buckaroo\Resources\Constants\ResponseStatus;

class BuckarooTransactionStatus
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_ON_HOLD = 'on-hold';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_REFUNDED = 'refunded';

    public const STATUS_FAILED = 'failed';

    public const STATUS_REQUEST_ERROR = 'request-error';

    /**
     * Map Buckaroo transaction statuses to WooCommerce order statuses.
     *
     * @param  string|int  $status  Buckaroo transaction status code.
     * @return string WooCommerce order status.
     */
    public static function fromTransactionStatus($status): string
    {
        switch ($status) {
            case ResponseStatus::BUCKAROO_STATUSCODE_SUCCESS:
                return self::STATUS_COMPLETED;
            case ResponseStatus::BUCKAROO_STATUSCODE_WAITING_ON_USER_INPUT:
            case ResponseStatus::BUCKAROO_STATUSCODE_PENDING_PROCESSING:
            case ResponseStatus::BUCKAROO_STATUSCODE_WAITING_ON_CONSUMER:
            case ResponseStatus::BUCKAROO_STATUSCODE_PAYMENT_ON_HOLD:
                return self::STATUS_ON_HOLD;
            case ResponseStatus::BUCKAROO_STATUSCODE_CANCELLED_BY_USER:
            case ResponseStatus::BUCKAROO_STATUSCODE_CANCELLED_BY_MERCHANT:
                return self::STATUS_CANCELLED;
            default:
                return self::STATUS_FAILED;
        }
    }

    public static function getMessageFromCode($code): string
    {
        switch ($code) {
            case ResponseStatus::BUCKAROO_STATUSCODE_SUCCESS:
                /* translators: Status of a Buckaroo transaction. */
                return __('Success', 'wc-buckaroo-bpe-gateway');
            case ResponseStatus::BUCKAROO_STATUSCODE_FAILED:
                return __('Payment failed', 'wc-buckaroo-bpe-gateway');
            case ResponseStatus::BUCKAROO_STATUSCODE_VALIDATION_FAILURE:
                return __('Validation error', 'wc-buckaroo-bpe-gateway');
            case ResponseStatus::BUCKAROO_STATUSCODE_TECHNICAL_ERROR:
                return __('Technical error', 'wc-buckaroo-bpe-gateway');
            case ResponseStatus::BUCKAROO_STATUSCODE_REJECTED:
                return __('Payment rejected', 'wc-buckaroo-bpe-gateway');
            case ResponseStatus::BUCKAROO_STATUSCODE_WAITING_ON_USER_INPUT:
                return __('Waiting for customer input', 'wc-buckaroo-bpe-gateway');
            case ResponseStatus::BUCKAROO_STATUSCODE_PENDING_PROCESSING:
                return __('Waiting for the payment processor', 'wc-buckaroo-bpe-gateway');
            case ResponseStatus::BUCKAROO_STATUSCODE_WAITING_ON_CONSUMER:
                return __('Waiting for customer action', 'wc-buckaroo-bpe-gateway');
            case ResponseStatus::BUCKAROO_STATUSCODE_PAYMENT_ON_HOLD:
                return __('Payment on hold', 'wc-buckaroo-bpe-gateway');
            case ResponseStatus::BUCKAROO_STATUSCODE_PENDING_APPROVAL:
                return __('Pending approval', 'wc-buckaroo-bpe-gateway');
            case ResponseStatus::BUCKAROO_STATUSCODE_CANCELLED_BY_USER:
                return __('Canceled by customer', 'wc-buckaroo-bpe-gateway');
            case ResponseStatus::BUCKAROO_STATUSCODE_CANCELLED_BY_MERCHANT:
                return __('Canceled by merchant', 'wc-buckaroo-bpe-gateway');
            default:
                return __('Unknown status', 'wc-buckaroo-bpe-gateway');
        }
    }
}
