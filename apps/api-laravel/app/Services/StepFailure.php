<?php

namespace App\Services;

use RuntimeException;

/** One provisioning step failed. `permanent` failures are not retried; `mailboxStatus` is what the mailbox becomes. */
final class StepFailure extends RuntimeException
{
    /** @param 'failed'|'warning' $mailboxStatus */
    public function __construct(public readonly string $step, string $message, public readonly bool $permanent, public readonly string $mailboxStatus = 'failed')
    {
        parent::__construct($message);
    }
}
