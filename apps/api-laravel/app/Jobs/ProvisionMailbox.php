<?php

namespace App\Jobs;

use App\Services\Provisioning;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Runs one provisioning job (the "provisioning" queue of the Node worker, apps/api/src/queue/worker.ts).
 *
 *  - Idempotent: the database claim in Provisioning::runProvisioningJob makes a duplicate delivery a no-op.
 *  - Attempts: PROVISIONING_MAX_ATTEMPTS in all, with exponential backoff from 30 seconds (30s, 60s, 120s, ...).
 *    The attempt number travels in the job itself, so waiting for the rate limit or for a provider never uses one up.
 *  - Rate: at most PROVISIONING_RATE_PER_MINUTE jobs start per minute, across all workers (shared cache).
 *  - A provider that sets mailboxes up asynchronously is polled: the job goes back on the queue with a delay.
 *  - Concurrency is the number of workers on this queue (run PROVISIONING_CONCURRENCY of them):
 *    php artisan queue:work --queue=provisioning
 *
 * With QUEUE_CONNECTION=sync there is no queue to wait on: the rate limit is not applied, retries run at once and a
 * job waiting for its provider is left as "waiting_provider" for `php artisan provisioning:recover` to pick up.
 */
class ProvisionMailbox implements ShouldQueue
{
    use Queueable;

    public const QUEUE = 'provisioning';

    private const BACKOFF_SECONDS = 30;

    /** Laravel's own counter also counts releases for the rate limit, so it is not used; see $attempt. */
    public int $tries = 0;

    public int $maxExceptions = 3;

    public int $backoff = 30;

    /** Seconds one run may take (the Node worker held its lock for 120 seconds). */
    public int $timeout = 120;

    public function __construct(public readonly string $jobId, public readonly int $generation = 1, public readonly int $attempt = 1)
    {
        $this->onQueue(self::QUEUE);
    }

    private function isSync(): bool
    {
        return $this->job === null || $this->job instanceof SyncJob;
    }

    public function handle(): void
    {
        $sync = $this->isSync();
        if (! $sync) {
            $perMinute = max(1, (int) config('mailinfra.provisioning.rate_per_minute'));
            if (RateLimiter::tooManyAttempts('queue:provisioning', $perMinute)) {
                $this->release(max(1, RateLimiter::availableIn('queue:provisioning')));

                return;
            }
            RateLimiter::hit('queue:provisioning', 60);
        }

        $maxAttempts = max(1, (int) config('mailinfra.provisioning.max_attempts'));
        $out = Provisioning::runProvisioningJob($this->jobId, ['finalAttempt' => $this->attempt >= $maxAttempts]);
        Log::info('provisioning job', ['jobId' => $this->jobId, 'outcome' => $out['outcome'], 'attempt' => $this->attempt]);

        if ($out['outcome'] === 'waiting' && ! $sync) {
            self::dispatch($this->jobId, $this->generation, $this->attempt)->delay(now()->addMilliseconds($out['delayMs']));
        }
        if ($out['outcome'] === 'retry') {
            $next = self::dispatch($this->jobId, $this->generation, $this->attempt + 1);
            if (! $sync) {
                $next->delay(now()->addSeconds(self::BACKOFF_SECONDS * 2 ** ($this->attempt - 1)));
            }
        }
    }
}
