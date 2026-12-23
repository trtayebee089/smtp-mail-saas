<?php

namespace App\Console\Commands;

use App\Jobs\ProvisionMailbox;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Puts live provisioning jobs back on the queue (recoverLiveJobs in apps/api/src/queue/worker.ts): jobs that are
 * queued, waiting for their provider or running in the database but may have been lost from the queue, for example
 * after the queue store was emptied. Harmless when the job is still queued: the job claims itself in the database,
 * so the second delivery is skipped.
 */
class ProvisioningRecover extends Command
{
    protected $signature = 'provisioning:recover {--stale=0 : Only jobs not touched for this many minutes}';

    protected $description = 'Re-queue provisioning jobs that are live in the database';

    public function handle(): int
    {
        $stale = max(0, (int) $this->option('stale'));
        $rows = DB::table('provisioning_jobs')->whereIn('status', ['queued', 'waiting_provider', 'running'])
            ->when($stale > 0, fn ($q) => $q->where('updated_at', '<', now()->subMinutes($stale)))
            ->get(['id', 'run_generation']);
        foreach ($rows as $r) {
            ProvisionMailbox::dispatch($r->id, (int) $r->run_generation);
        }
        $this->info("re-enqueued live provisioning jobs: {$rows->count()}");

        return self::SUCCESS;
    }
}
