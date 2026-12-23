<?php

use App\Jobs\WarmupSweep;
use App\Jobs\WorkerHeartbeat;
use Illuminate\Support\Facades\Schedule;

/*
 * Insights schedules. Both are full mode only, like the Node worker: in Mailbox mode the warm-up sweep is removed
 * (apps/api/src/queue/worker.ts), and the worker heartbeat is read only by the go-live checklist, a full-mode page.
 */
if (config('mailinfra.product_mode') === 'full') {
    // Warm-up steps are idempotent per UTC day, so an hourly sweep picks up new days promptly and safely.
    Schedule::job(new WarmupSweep)->hourly()->name('warmup-sweep');
    Schedule::job(new WorkerHeartbeat)->everyMinute()->name('worker-heartbeat');
}
