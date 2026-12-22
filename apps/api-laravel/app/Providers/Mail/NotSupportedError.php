<?php

namespace App\Providers\Mail;

/** The operation is not supported or not enabled for this provider. Never retried. */
class NotSupportedError extends ProviderError
{
    public function __construct(string $message)
    {
        parent::__construct($message, true);
    }
}
