<?php

namespace App\Domain\Google;

use RuntimeException;
use Throwable;

/**
 * Google refused a request. Its code is the HTTP status (404: it isn't there any more; 0: not connected), as Gmail's
 * failures always were, so callers that test for a status keep working. reason is Google's own word for why
 * (error.errors[0].reason or error.status: "rateLimitExceeded", "notFound", "invalid_grant"); rateLimited is true when
 * Google said "too many" and the waits didn't help: a later try may work.
 */
final class GoogleError extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 0, public readonly ?string $reason = null, public readonly bool $rateLimited = false, ?Throwable $previous = null)
    {
        parent::__construct($message, $status, $previous);
    }
}
