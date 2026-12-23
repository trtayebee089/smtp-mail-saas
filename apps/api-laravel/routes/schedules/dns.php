<?php

use App\Jobs\DnsSweep;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

/*
 * The "dns-sweep" of the Node worker (apps/api/src/queue/worker.ts): every DNS_CHECK_INTERVAL_MINUTES, queue a
 * read-only DNS check for every domain that is not suspended. Runs in both product modes.
 * The scheduler ticks every minute; the cache entry spaces the sweeps, so any interval works (not only cron-shaped ones).
 */
Schedule::call(function () {
    $minutes = max(1, (int) config('mailinfra.dns.interval_minutes'));
    if (Cache::add('schedule:dns-sweep', 1, $minutes * 60 - 5)) {
        DnsSweep::dispatch();
    }
})->everyMinute()->name('dns-sweep')->withoutOverlapping();
