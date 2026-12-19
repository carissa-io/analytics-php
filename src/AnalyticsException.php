<?php

declare(strict_types=1);

namespace Carissa\Analytics;

/** Thrown only when the client was created with `throw: true`. `$status` is the HTTP status (0 = no answer) and `$errorCode` Carissa's code, e.g. `analytics_no_credits`. */
class AnalyticsException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 0, public readonly ?string $errorCode = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, $status, $previous);
    }
}
