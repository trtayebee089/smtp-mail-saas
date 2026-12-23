<?php

use App\Jobs\SweepBouncePolls;
use App\Jobs\SweepOrphanedMessages;
use App\Services\Sending;
use Illuminate\Support\Facades\Schedule;

/*
 * Sending schedules (apps/api/src/queue/worker.ts, main()). Full mode only: in Mailbox mode nothing is sent
 * and no inbox is polled.
 */
if (config('mailinfra.product_mode') === 'full') {
    // Re-queues due messages that lost their job. Does nothing while the send queue has work.
    Schedule::job(new SweepOrphanedMessages, Sending::QUEUE)->everyFiveMinutes()->name('send-sweep')->withoutOverlapping();

    if (config('mailinfra.bounce.polling_enabled')) {
        $minutes = max(1, (int) config('mailinfra.bounce.poll_minutes'));
        // Cron fields cannot say "every N minutes" for N above 59 or not dividing the hour, so run each minute
        // and let the minute of the day decide.
        Schedule::job(new SweepBouncePolls, 'bounce-poll')->everyMinute()->name('bounce-sweep')->withoutOverlapping()
            ->when(fn () => (intdiv(now('UTC')->secondsSinceMidnight(), 60) % $minutes) === 0);
    }
}
