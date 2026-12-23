<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * The periodic reputation sweep of the Node worker ("rep-sweep" in full mode, "ip-sweep" in Mailbox mode):
 *  - full mode: every domain and every registered IP is checked;
 *  - Mailbox mode: only the named sending IPs of our own mail servers (blocklists + PTR). Domain blocklist
 *    checks, which can pause mailboxes, stay a full-mode feature.
 */
class ReputationSweep implements ShouldQueue
{
    use Queueable;

    public function handle(): int
    {
        $queued = 0;
        $full = config('mailinfra.product_mode') === 'full';
        if ($full) {
            foreach (DB::table('domains')->get(['id', 'org_id']) as $d) {
                CheckReputation::dispatch($d->org_id, 'domain', $d->id);
                $queued++;
            }
        }
        $ips = DB::table('sending_ips')->when(! $full, fn ($q) => $q->whereNotNull('transport'))->get(['id', 'org_id']);
        foreach ($ips as $i) {
            CheckReputation::dispatch($i->org_id, 'ip', $i->id);
            $queued++;
        }

        return $queued;
    }
}
