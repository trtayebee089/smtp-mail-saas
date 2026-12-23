<?php

namespace App\Jobs;

use App\Services\Sending;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * One delivery attempt for one message (the "send" queue job of the Node worker). The message row is claimed
 * atomically in Sending::processMessage(), so a duplicate job does nothing. A held or retried message gets a
 * new delayed job; the job itself is never retried by the queue.
 *
 * Never runs in Mailbox mode. Throughput is capped at SEND_RATE_PER_MINUTE across all workers.
 */
class SendMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 0;                                         // waiting for the rate limit does not use up the job

    public int $maxExceptions = 1;                                 // an error fails the job at once: no blind retry

    public function __construct(public readonly string $messageId) {}

    /** @return list<object> */
    public function middleware(): array
    {
        RateLimiter::for('send-messages', fn () => Limit::perMinute(max(1, (int) config('mailinfra.send.rate_per_minute'))));

        return [new RateLimited('send-messages')];
    }

    public function handle(): void
    {
        if (config('mailinfra.product_mode') !== 'full') {
            return;
        }
        $out = Sending::processMessage($this->messageId);
        // Held (limit/spacing/mailbox unavailable) and retry outcomes are rescheduled as new delayed jobs.
        if ($out['outcome'] === 'held' || $out['outcome'] === 'retry') {
            Sending::enqueueMessages([['id' => $this->messageId, 'attempt' => 0, 'at' => $out['until']]]);
        }
        if ($out['outcome'] !== 'skipped') {
            Log::info('send', ['messageId' => $this->messageId, 'outcome' => $out['outcome'], ...(isset($out['reason']) ? ['reason' => mb_substr($out['reason'], 0, 160)] : [])]);
        }
    }
}
