<?php

namespace App\Services;

use App\Jobs\ProvisionMailbox;
use App\Jobs\TestMailbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Capacity and throughput figures for the Capacity card (capacityReport in apps/api/src/services/analytics.ts).
 * Every number is measured; nothing is estimated beyond the stated backlog arithmetic.
 */
final class Capacity
{
    /** Bytes the way PostgreSQL's pg_size_pretty wrote them ("8192 bytes", "12 MB"). */
    public static function prettySize(int $bytes): string
    {
        $n = $bytes;
        foreach (['bytes', 'kB', 'MB', 'GB'] as $unit) {
            if ($n < 10240) {
                return "$n $unit";
            }
            $n = intdiv($n + 512, 1024);
        }

        return "$n TB";
    }

    /** @return array<string, array<string, int>>|null jobs waiting per queue; null when the queue store cannot be read */
    private static function queueCounts(): ?array
    {
        try {
            $out = [];
            foreach ([ProvisionMailbox::QUEUE, TestMailbox::QUEUE, 'default'] as $name) {
                $out[$name] = ['waiting' => (int) Queue::size($name)];
            }

            return $out;
        } catch (Throwable) {
            return null;
        }
    }

    private static function redisMemory(): ?string
    {
        $queue = config('queue.default');
        $usesRedis = config("queue.connections.$queue.driver") === 'redis' || config('cache.stores.'.config('cache.default').'.driver') === 'redis';
        if (! $usesRedis) {
            return null;
        }
        try {
            $info = Redis::connection()->command('info', ['memory']);
            $info = is_array($info) ? ($info['Memory'] ?? $info) : [];

            return isset($info['used_memory_human']) ? (string) $info['used_memory_human'] : null;
        } catch (Throwable) {
            return null;                                           // Redis unavailable: reported as such
        }
    }

    /** @return array<string, mixed> */
    public static function capacityReport(string $orgId): array
    {
        $providers = DB::table('providers as p')->where('p.org_id', $orgId)->orderBy('p.created_at')->orderBy('p.id')
            ->selectRaw("p.id, p.name, p.kind, p.enabled, p.max_mailboxes_per_domain, p.default_daily_limit, p.domain_daily_limit,
                (SELECT count(*) FROM domains d WHERE d.provider_id = p.id) AS domains,
                (SELECT coalesce(sum(d.mailbox_capacity), 0) FROM domains d WHERE d.provider_id = p.id) AS domain_capacity,
                (SELECT count(*) FROM mailboxes m WHERE m.provider_id = p.id AND m.status <> 'disabled') AS mailboxes,
                (SELECT count(*) FROM mailboxes m WHERE m.provider_id = p.id AND m.status = 'active') AS active,
                (SELECT coalesce(sum(m.daily_limit), 0) FROM mailboxes m WHERE m.provider_id = p.id AND m.status = 'active') AS daily_send_capacity")
            ->get()->map(function ($p) {
                $p = (array) $p;
                $p['enabled'] = (bool) $p['enabled'];
                foreach (['max_mailboxes_per_domain', 'default_daily_limit', 'domains', 'domain_capacity', 'mailboxes', 'active', 'daily_send_capacity'] as $k) {
                    $p[$k] = (int) $p[$k];
                }
                $p['domain_daily_limit'] = $p['domain_daily_limit'] === null ? null : (int) $p['domain_daily_limit'];

                return $p;
            })->all();

        $totals = [
            'mailboxes' => DB::table('mailboxes')->where('org_id', $orgId)->where('status', '<>', 'disabled')->count(),
            'capacity' => (int) DB::table('domains')->where('org_id', $orgId)->where('status', '<>', 'suspended')->sum('mailbox_capacity'),
            'domains' => DB::table('domains')->where('org_id', $orgId)->count(),
        ];

        $fullDomains = DB::table('domains as d')
            ->leftJoin('mailboxes as m', fn ($j) => $j->on('m.domain_id', '=', 'd.id')->where('m.status', '<>', 'disabled'))
            ->where('d.org_id', $orgId)->groupBy('d.id', 'd.name', 'd.mailbox_capacity')->havingRaw('count(m.id) >= d.mailbox_capacity')
            ->orderBy('d.name')->limit(50)->selectRaw('d.name, d.mailbox_capacity, count(m.id) AS used')->get()
            ->map(fn ($d) => ['name' => $d->name, 'mailbox_capacity' => (int) $d->mailbox_capacity, 'used' => (int) $d->used])->all();

        $hourAgo = now()->subHour();
        $dayAgo = now()->subDay();
        $t = DB::table('provisioning_jobs')->where('org_id', $orgId)
            ->selectRaw("coalesce(sum(finished_at > ?), 0) AS finished_1h, coalesce(sum(finished_at > ?), 0) AS finished_24h,
                round(avg(CASE WHEN status = 'succeeded' AND finished_at > ? THEN TIMESTAMPDIFF(MICROSECOND, started_at, finished_at) / 1000000 END)) AS avg_job_seconds,
                coalesce(sum(status IN ('queued', 'running', 'waiting_provider')), 0) AS backlog", [$hourAgo, $dayAgo, $dayAgo])
            ->first();
        $throughput = [
            'finished_1h' => (int) $t->finished_1h, 'finished_24h' => (int) $t->finished_24h,
            'avg_job_seconds' => $t->avg_job_seconds === null ? null : (int) $t->avg_job_seconds, 'backlog' => (int) $t->backlog,
        ];

        $bytes = (int) DB::table('information_schema.tables')->whereRaw('table_schema = DATABASE()')->selectRaw('coalesce(sum(data_length + index_length), 0) AS n')->value('n');
        $connections = (int) (((array) (DB::select("SHOW STATUS LIKE 'Threads_connected'")[0] ?? []))['Value'] ?? 0);

        $recommendations = [];
        $free = $totals['capacity'] - $totals['mailboxes'];
        if ($totals['domains'] === 0) {
            $recommendations[] = 'No domains in inventory yet. Import domains first.';
        } elseif ($free <= max(5, $totals['capacity'] * 0.1)) {
            $recommendations[] = "Only $free mailbox slots left across all domains. Add domains before the next batch.";
        }
        $perHour = $throughput['finished_1h'];
        $backlog = $throughput['backlog'];
        if ($backlog > 0 && $perHour > 0) {
            $hours = $backlog / $perHour;
            $recommendations[] = "Backlog of $backlog jobs clears in about ".number_format($hours, 1, '.', '')."h at the measured $perHour jobs/h."
                .($hours > 4 ? ' Raise PROVISIONING_CONCURRENCY only if provider limits allow it.' : '');
        } elseif ($backlog > 0) {
            $recommendations[] = "Backlog of $backlog jobs with no completions in the last hour. Check that the worker is running.";
        }
        if (! $recommendations) {
            $recommendations[] = 'No capacity pressure detected from current measurements.';
        }

        return [
            'totals' => [...$totals, 'available' => $free],
            'providers' => $providers, 'fullDomains' => $fullDomains, 'throughput' => $throughput,
            'queues' => self::queueCounts(),
            'settings' => ['concurrency' => (int) config('mailinfra.provisioning.concurrency'), 'ratePerMinute' => (int) config('mailinfra.provisioning.rate_per_minute')],
            'resources' => [
                'database' => ['size' => self::prettySize($bytes), 'connections' => $connections],
                'redisMemory' => self::redisMemory(),
                'apiProcess' => ['rssMb' => (int) round(memory_get_usage(true) / 1048576), 'heapUsedMb' => (int) round(memory_get_usage() / 1048576)],
            ],
            'recommendations' => $recommendations,
        ];
    }
}
