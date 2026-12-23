<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * The "bounce-sweep" of the Node worker: queues one inbox poll for every mailbox that has IMAP settings, a
 * stored password and mail sent in the last 30 days. Scheduled only in full mode with BOUNCE_POLLING_ENABLED=true.
 */
class SweepBouncePolls implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(): void
    {
        if (config('mailinfra.product_mode') !== 'full' || ! config('mailinfra.bounce.polling_enabled')) {
            return;
        }
        $ids = DB::table('mailboxes')->whereNotNull('imap_host')->whereNotNull('credential_id')->where('status', '<>', 'disabled')
            ->whereIn('id', fn ($q) => $q->select('mailbox_id')->from('messages')->whereRaw('sent_at > UTC_TIMESTAMP(6) - INTERVAL 30 DAY'))
            ->pluck('id');
        foreach ($ids as $id) {
            PollMailboxBounces::dispatch($id)->onQueue(PollMailboxBounces::QUEUE);
        }
    }
}
