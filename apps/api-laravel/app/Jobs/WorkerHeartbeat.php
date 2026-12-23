<?php

namespace App\Jobs;

use App\Services\Readiness;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Queued every minute; writes the time it ran. The go-live checklist reads it to tell whether a queue worker is
 * running (Laravel's queue cannot list its workers, as BullMQ could). The cache store must be one that the web
 * and worker processes share (database, redis or file; not "array").
 */
class WorkerHeartbeat implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(): void
    {
        Cache::put(Readiness::HEARTBEAT_KEY, now()->getTimestamp(), 3600);
    }
}
