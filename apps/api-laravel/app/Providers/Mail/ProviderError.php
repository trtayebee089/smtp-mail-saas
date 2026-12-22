<?php

namespace App\Providers\Mail;

use RuntimeException;

/**
 * Error raised by provider adapters (port of ProviderError in apps/api/src/lib/errors.ts).
 * `permanent` errors are not retried by the queue. Rendered as { error: "provider_error", message }
 * with 422 (permanent) or 502 (temporary) by the handler in bootstrap/app.php.
 */
class ProviderError extends RuntimeException
{
    public function __construct(string $message, public readonly bool $permanent = false, public readonly ?int $httpStatus = null)
    {
        parent::__construct($message);
    }
}
