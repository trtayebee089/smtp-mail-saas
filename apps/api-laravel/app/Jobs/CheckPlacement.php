<?php

namespace App\Jobs;

use App\Services\Placement;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Reads the seed inboxes of one placement test (the "placement-check" queue job of the Node worker) and
 * queues itself again every 2 minutes until every probe is resolved or the test timed out.
 */
class CheckPlacement implements ShouldQueue
{
    use Queueable;

    public const RECHECK_MS = 2 * 60_000;

    public int $tries = 1;

    public function __construct(public readonly string $testId) {}

    public function handle(): void
    {
        $r = Placement::checkPlacement($this->testId);
        // The "sync" queue runs a job at once and ignores the delay, so a re-check there would loop without
        // waiting. With it, the next read is the operator's "Check now" (POST …/placement-tests/{id}/check).
        if (! $r['done'] && $this->job?->getConnectionName() !== 'sync' && config('queue.default') !== 'sync') {
            Placement::enqueuePlacementCheck($this->testId, self::RECHECK_MS);
        }
    }
}
