<?php

namespace App\Services;

use App\Providers\Mail\Registry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Our own mail server enforces each mailbox's daily limit at submission (infra/mailserver/daily-limit-policy).
 * It reads the limit from its own database, so every change of mailboxes.daily_limit has to be written there
 * too. Only providers whose adapter can do that are touched (today: dovecot_sql); other mailboxes are skipped.
 * Same behaviour as apps/api/src/services/serverLimits.ts.
 */
final class ServerLimits
{
    /**
     * strict = a failure throws (the caller's transaction rolls back, so panel and server never disagree).
     * Otherwise failures are counted and returned; `php artisan limits:sync` repairs them later.
     *
     * @param  list<string>|null  $mailboxIds  null = every mailbox
     * @return array{pushed: int, failed: int}
     */
    public static function pushDailyLimits(?string $orgId, ?array $mailboxIds, bool $strict = false): array
    {
        if ($mailboxIds !== null && ! $mailboxIds) {
            return ['pushed' => 0, 'failed' => 0];
        }
        $rows = DB::table('mailboxes as m')->join('providers as p', 'p.id', '=', 'm.provider_id')
            ->where('p.kind', 'dovecot_sql')
            ->when($orgId, fn ($q) => $q->where('m.org_id', $orgId))
            ->when($mailboxIds !== null, fn ($q) => $q->whereIn('m.id', $mailboxIds))
            ->orderBy('m.provider_id')
            ->get(['m.email', 'm.daily_limit', 'm.provider_id']);
        $pushed = 0;
        $failed = 0;
        foreach ($rows->groupBy('provider_id') as $providerId => $group) {
            $provider = DB::table('providers')->where('id', $providerId)->first();
            if (! $provider) {
                continue;
            }
            $adapter = Registry::adapterFor(Registry::normalize($provider));
            if (! method_exists($adapter, 'setMailboxDailyLimit')) {
                continue;
            }
            foreach ($group as $r) {
                try {
                    $adapter->setMailboxDailyLimit($r->email, (int) $r->daily_limit);
                    $pushed++;
                } catch (Throwable $e) {
                    if ($strict) {
                        throw $e;
                    }
                    $failed++;
                    Log::warning('Daily limit was not written to the mail server', ['mailbox' => $r->email, 'error' => $e->getMessage()]);
                }
            }
        }

        return ['pushed' => $pushed, 'failed' => $failed];
    }
}
