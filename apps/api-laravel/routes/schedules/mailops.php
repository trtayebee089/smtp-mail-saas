<?php

use App\Jobs\ReputationSweep;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

/*
 * Reputation sweep every REPUTATION_CHECK_INTERVAL_MINUTES (the Node worker's "reputation-sweep" / "ip-sweep").
 * It runs in both modes; the job itself checks domains only in full mode and, in Mailbox mode, only the named
 * sending IPs of our own mail servers (App\Jobs\ReputationSweep).
 * The interval can be any number of minutes, so the scheduler looks every minute and a cache stamp says when
 * the last sweep was started.
 */
Schedule::job(new ReputationSweep)->everyMinute()->name('mailops:reputation-sweep')
    ->when(function () {
        $every = max(15, (int) config('mailinfra.reputation.check_interval_minutes', 360)) * 60;
        $last = (int) Cache::get('mailops:reputation-sweep:last', 0);
        if (time() - $last < $every - 5) {
            return false;
        }
        Cache::forever('mailops:reputation-sweep:last', time());

        return true;
    });
