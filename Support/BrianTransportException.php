<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Support;

use Exception;
use Throwable;

/**
 * The Brian AI service could not be reached at all — DNS failure, connection
 * refused, or (most often) the 60-second request timeout expiring.
 *
 * Distinct from {@see BrianApiException} because it is usually transient: the
 * public chat endpoint answers these with 504 and the caller can simply retry.
 */
class BrianTransportException extends Exception
{
    public function __construct(string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
