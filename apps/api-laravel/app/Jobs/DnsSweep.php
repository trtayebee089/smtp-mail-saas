<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Queues the read-only DNS check for every domain that is not suspended (the "sweep" job of the Node worker's
 * dns queue). Nothing here writes DNS.
 */
class DnsSweep implements ShouldQueue
{
    use Queueable;

    public function handle(): int
    {
        $rows = DB::table('domains')->where('status', '<>', 'suspended')->get(['id', 'org_id']);
        foreach ($rows as $r) {
            CheckDomainDns::dispatch($r->org_id, $r->id);
        }

        return $rows->count();
    }
}
