<?php

namespace App\Jobs;

use App\Services\Sending;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Every 5 minutes in full mode: queues due messages that lost their job (the "send-sweep" of the Node worker). */
class SweepOrphanedMessages implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(): void
    {
        if (config('mailinfra.product_mode') === 'full') {
            Sending::sweepOrphanedMessages();
        }
    }
}
