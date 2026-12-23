<?php

namespace App\Jobs;

use App\Services\ImapPoller;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Reads one sending mailbox's INBOX for bounce and complaint reports (the "bounce-poll" queue job of the Node worker). */
class PollMailboxBounces implements ShouldQueue
{
    use Queueable;

    public const QUEUE = 'bounce-poll';

    public int $tries = 1;

    public function __construct(public readonly string $mailboxId) {}

    public function handle(): void
    {
        if (config('mailinfra.product_mode') === 'full') {
            ImapPoller::pollMailboxForReports($this->mailboxId);
        }
    }
}
