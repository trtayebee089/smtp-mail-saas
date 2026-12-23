<?php

namespace App\Jobs;

use App\Services\Warmup;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The hourly warm-up sweep (the "warmup" job of the Node worker, full mode only). Steps are idempotent per UTC
 * day, so an hourly run picks up new days promptly and safely. It only raises daily limits; it sends nothing.
 */
class WarmupSweep implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(): void
    {
        Warmup::runWarmupSweep();
    }
}
