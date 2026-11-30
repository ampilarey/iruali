<?php

namespace App\Services\Esim;

use RuntimeException;

/**
 * eSIM Access refused a request or could not be reached. $errorCode is its own code (for example
 * 200007 not enough balance, 200010 the eSIM is still being prepared), or null for a network failure.
 */
class EsimAccessException extends RuntimeException
{
    public const INSUFFICIENT_BALANCE = '200007';

    public const PRICE_CHANGED = ['200005', '200006'];

    public const NOT_READY = '200010';

    public const OUT_OF_PROFILES = '200011';

    public function __construct(string $message, public ?string $errorCode = null)
    {
        parent::__construct($message);
    }

    public function is(string ...$codes): bool
    {
        return $this->errorCode !== null && in_array($this->errorCode, $codes, true);
    }
}
