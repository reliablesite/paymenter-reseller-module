<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Support;

use Exception;
use Throwable;

/**
 * The Brian AI service answered, but with an error.
 *
 * Carries the upstream HTTP status so callers can decide how to surface it —
 * the admin page prints the message as-is, while the public chat endpoint maps
 * the status onto a brand-neutral visitor-facing response.
 */
class BrianApiException extends Exception
{
    public function __construct(
        string $message,
        public readonly int $status = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
