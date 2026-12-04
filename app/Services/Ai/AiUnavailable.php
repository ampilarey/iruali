<?php

namespace App\Services\Ai;

use RuntimeException;

/**
 * The listing helper could not get an answer. The message is written for the person on the screen
 * (a shop or an admin) and says what to do. $retry: trying again later may work (busy, no answer).
 */
class AiUnavailable extends RuntimeException
{
    public function __construct(string $message, public readonly bool $retry = false)
    {
        parent::__construct($message);
    }
}
