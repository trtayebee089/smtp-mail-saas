<?php

namespace App\Jobs;

use App\Services\Mailboxes;
use App\Support\Actor;
use App\Support\ApiError;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * SMTP connection and sign-in test for one mailbox, queued by the bulk "test" action (the "mailbox-tests" queue of
 * the Node worker). One attempt; at most 60 tests start per minute across all workers. Concurrency is the number of
 * workers on this queue (run SMTP_TEST_CONCURRENCY of them): php artisan queue:work --queue=mailbox-tests
 */
class TestMailbox implements ShouldQueue
{
    use Queueable;

    public const QUEUE = 'mailbox-tests';

    /** Releases for the rate limit are counted by Laravel as attempts, so no limit here; a failed test is never retried. */
    public int $tries = 0;

    public int $maxExceptions = 1;

    public int $timeout = 150;

    public function __construct(public readonly string $orgId, public readonly string $mailboxId)
    {
        $this->onQueue(self::QUEUE);
    }

    public function handle(): void
    {
        $sync = $this->job === null || $this->job instanceof SyncJob;
        if (! $sync) {
            if (RateLimiter::tooManyAttempts('queue:mailbox-tests', 60)) {
                $this->release(max(1, RateLimiter::availableIn('queue:mailbox-tests')));

                return;
            }
            RateLimiter::hit('queue:mailbox-tests', 60);
        }
        try {
            Mailboxes::testMailbox(Actor::system($this->orgId), $this->mailboxId);
        } catch (ApiError) {
            // The mailbox was deleted, lost its credential or has no usable SMTP settings: nothing to test.
        } catch (Throwable $e) {
            if (! $sync) {
                throw $e;
            }
            report($e);                                            // run inline: never fail the request that queued it
        }
    }
}
