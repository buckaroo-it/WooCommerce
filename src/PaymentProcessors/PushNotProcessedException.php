<?php

namespace Buckaroo\Woocommerce\PaymentProcessors;

use RuntimeException;

/**
 * A push that is not processed now. The push endpoint answers with the HTTP status of the
 * exception, so Buckaroo sends the push again later.
 */
class PushNotProcessedException extends RuntimeException
{
    public const NOT_CONFIRMED = 400;

    public const TRY_LATER = 503;

    /** @var int */
    private $httpStatus;

    public function __construct(string $message, int $httpStatus)
    {
        parent::__construct($message);
        $this->httpStatus = $httpStatus;
    }

    /**
     * Buckaroo does not report the payment the same way; the push is answered with 400.
     */
    public static function notConfirmed(string $message): self
    {
        return new self($message, self::NOT_CONFIRMED);
    }

    /**
     * The push cannot be handled right now; the push is answered with 503.
     */
    public static function tryLater(string $message): self
    {
        return new self($message, self::TRY_LATER);
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }
}
