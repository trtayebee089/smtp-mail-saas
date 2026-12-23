<?php

namespace App\Services;

use App\Support\Rows;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Port of apps/api/src/services/analytics.ts.
 *
 * Every number here comes from real rows (mailboxes, smtp_tests, provisioning_jobs, email_events).
 * When there is no data (e.g. no sending yet), the API returns null/0 together with `hasData:false`
 * so the UI can say "no data yet" instead of inventing figures.
 */
final class Analytics
{
    /** The queue names of the Node worker (apps/api/src/queue/queues.ts), kept as the keys of `queues`. */
    public const QUEUE_NAMES = ['provisioning', 'mailbox-tests', 'dns-checks', 'send', 'bounce-poll', 'placement-check'];

    /** Same rounding as the Node API: a percentage with two decimals, or null without a denominator. */
    private static function pct(int $num, int $den): int|float|null
    {
        if ($den <= 0) {
            return null;
        }
        $v = round($num / $den * 10000) / 100;

        return $v == (int) $v ? (int) $v : $v;
    }

    private static function ts(CarbonInterface $d): string
    {
        return $d->copy()->utc()->format('Y-m-d H:i:s.u');
    }

    /** @return array{0: string, 1: list<mixed>} */
    private static function mailboxWhere(string $orgId, array $f): array
    {
        $sql = 'm.org_id = ?';
        $params = [$orgId];
        foreach (['domainId' => 'm.domain_id', 'providerId' => 'm.provider_id', 'mailboxStatus' => 'm.status'] as $key => $col) {
            if (! empty($f[$key])) {
                $sql .= " AND $col = ?";
                $params[] = $f[$key];
            }
        }

        return [$sql, $params];
    }

    /** @return array<string, int> */
    private static function ints(object $row): array
    {
        return array_map(fn ($v) => (int) $v, (array) $row);
    }

    /**
     * @param  array{from: CarbonInterface, to: CarbonInterface, domainId?: ?string, providerId?: ?string, mailboxStatus?: ?string}  $f
     * @return array<string, mixed>
     */
    public static function dashboard(string $orgId, array $f): array
    {
        $from = self::ts($f['from']);
        $to = self::ts($f['to']);
        [$mw, $mp] = self::mailboxWhere($orgId, $f);

        $inv = self::ints(DB::selectOne(
            "SELECT count(*) AS total,
               COALESCE(SUM(m.status = 'active'), 0) AS active,
               COALESCE(SUM(m.status = 'failed'), 0) AS failed,
               COALESCE(SUM(m.status = 'warning'), 0) AS warning,
               COALESCE(SUM(m.status IN ('pending','provisioning','testing')), 0) AS awaiting,
               COALESCE(SUM(m.status = 'paused'), 0) AS paused,
               COALESCE(SUM(m.status = 'disabled'), 0) AS disabled,
               COALESCE(SUM(m.auth_status = 'ok'), 0) AS auth_ok,
               COALESCE(SUM(m.auth_status = 'failed'), 0) AS auth_failed
             FROM mailboxes m WHERE $mw", $mp));

        $dw = 'd.org_id = ?';
        $dp = [$orgId];
        if (! empty($f['domainId'])) {
            $dw .= ' AND d.id = ?';
            $dp[] = $f['domainId'];
        }
        if (! empty($f['providerId'])) {
            $dw .= ' AND d.provider_id = ?';
            $dp[] = $f['providerId'];
        }
        $authCols = '';
        foreach (['mx', 'spf', 'dkim', 'dmarc'] as $k) {
            $authCols .= ", COALESCE(SUM(d.{$k}_status = 'pass'), 0) AS {$k}_pass, COALESCE(SUM(d.{$k}_status = 'warn'), 0) AS {$k}_warn,
                COALESCE(SUM(d.{$k}_status = 'fail'), 0) AS {$k}_fail, COALESCE(SUM(d.{$k}_status IN ('unknown','pending')), 0) AS {$k}_other";
        }
        $dr = DB::selectOne(
            "SELECT count(*) AS total,
               COALESCE(SUM(d.status = 'active'), 0) AS active,
               COALESCE(SUM(d.status IN ('warning','failed')), 0) AS unhealthy,
               COALESCE(SUM(d.dns_checked_at IS NULL), 0) AS never_checked,
               ROUND(AVG(d.readiness_score)) AS avg_readiness $authCols
             FROM domains d WHERE $dw", $dp);
        $auth = [];
        foreach (['mx', 'spf', 'dkim', 'dmarc'] as $k) {
            foreach (['pass', 'warn', 'fail', 'other'] as $s) {
                $auth[$k][$s] = (int) $dr->{"{$k}_{$s}"};
            }
        }
        $domains = [
            'total' => (int) $dr->total, 'active' => (int) $dr->active, 'unhealthy' => (int) $dr->unhealthy, 'never_checked' => (int) $dr->never_checked,
            'avg_readiness' => $dr->avg_readiness === null ? null : (int) $dr->avg_readiness, 'auth' => $auth,
        ];

        // SMTP tests in range
        $tp = [...$mp, $from, $to];
        $range = 't.created_at >= ? AND t.created_at < ?';
        $tr = DB::selectOne(
            "SELECT count(*) AS total,
               COALESCE(SUM(t.connected), 0) AS connected,
               COALESCE(SUM(t.tls IN ('implicit_ok','starttls_ok')), 0) AS tls_ok,
               COALESCE(SUM(t.auth <> 'not_attempted'), 0) AS auth_attempted,
               COALESCE(SUM(t.auth = 'ok'), 0) AS auth_ok,
               COALESCE(SUM(t.kind = 'send'), 0) AS sends,
               COALESCE(SUM(t.kind = 'send' AND t.message_accepted), 0) AS sends_accepted,
               ROUND(AVG(t.duration_ms)) AS avg_ms
             FROM smtp_tests t JOIN mailboxes m ON m.id = t.mailbox_id WHERE $mw AND $range", $tp);
        $avgMs = $tr->avg_ms;
        $tests = self::ints($tr);
        $tests['avg_ms'] = $avgMs === null ? null : (int) $avgMs;
        $testsByDay = array_map(fn ($r) => ['day' => $r->day, 'ok' => (int) $r->ok, 'failed' => (int) $r->failed], DB::select(
            "SELECT DATE_FORMAT(t.created_at, '%Y-%m-%d') AS day,
               COALESCE(SUM(t.auth = 'ok'), 0) AS ok, COALESCE(SUM(t.auth <> 'ok'), 0) AS failed
             FROM smtp_tests t JOIN mailboxes m ON m.id = t.mailbox_id WHERE $mw AND $range GROUP BY day ORDER BY day", $tp));

        // Provisioning in range
        $jobs = self::ints(DB::selectOne(
            "SELECT COALESCE(SUM(j.status = 'succeeded'), 0) AS succeeded, COALESCE(SUM(j.status = 'failed'), 0) AS failed,
                    COALESCE(SUM(j.status IN ('queued','running','waiting_provider')), 0) AS in_flight
             FROM provisioning_jobs j JOIN mailboxes m ON m.id = j.mailbox_id WHERE $mw AND j.created_at >= ? AND j.created_at < ?", $tp));

        // Sending events in range (populated once the sending engine runs)
        $ew = 'e.org_id = ? AND e.occurred_at >= ? AND e.occurred_at < ?';
        $ep = [$orgId, $from, $to];
        if (! empty($f['domainId'])) {
            $ew .= ' AND e.domain_id = ?';
            $ep[] = $f['domainId'];
        }
        if (! empty($f['providerId'])) {
            $ew .= ' AND e.mailbox_id IN (SELECT id FROM mailboxes WHERE provider_id = ?)';
            $ep[] = $f['providerId'];
        }
        $ev = self::ints(DB::selectOne(
            "SELECT COALESCE(SUM(e.type IN ('accepted','rejected','deferred','queued')), 0) AS sent,
               COALESCE(SUM(e.type = 'accepted'), 0) AS accepted, COALESCE(SUM(e.type = 'delivered'), 0) AS delivered,
               COALESCE(SUM(e.type = 'hard_bounce'), 0) AS hard_bounces, COALESCE(SUM(e.type = 'soft_bounce'), 0) AS soft_bounces,
               COALESCE(SUM(e.type = 'complaint'), 0) AS complaints, COALESCE(SUM(e.type = 'unsubscribe'), 0) AS unsubscribes,
               COALESCE(SUM(e.type = 'rejected'), 0) AS rejected, COALESCE(SUM(e.type = 'deferred'), 0) AS deferred
             FROM email_events e WHERE $ew", $ep));
        $volumeByDomain = array_map(fn ($r) => ['domain' => $r->domain, 'accepted' => (int) $r->accepted], DB::select(
            "SELECT d.name AS domain, count(*) AS accepted FROM email_events e JOIN domains d ON d.id = e.domain_id
             WHERE $ew AND e.type = 'accepted' GROUP BY d.name ORDER BY accepted DESC, d.name LIMIT 15", $ep));
        $volumeByMailbox = array_map(fn ($r) => ['email' => $r->email, 'accepted' => (int) $r->accepted], DB::select(
            "SELECT m.email, count(*) AS accepted FROM email_events e JOIN mailboxes m ON m.id = e.mailbox_id
             WHERE $ew AND e.type = 'accepted' GROUP BY m.email ORDER BY accepted DESC, m.email LIMIT 15", $ep));

        $errors = array_map(fn ($r) => Rows::normalize($r, [], [], ['at']), DB::select(
            "(SELECT 'smtp_test' AS source, m.email AS subject, t.error AS message, t.stage_failed AS detail, t.created_at AS at
                FROM smtp_tests t JOIN mailboxes m ON m.id = t.mailbox_id WHERE $mw AND $range AND t.error IS NOT NULL)
             UNION ALL
             (SELECT 'provisioning', m.email, j.last_error, j.step, j.updated_at FROM provisioning_jobs j JOIN mailboxes m ON m.id = j.mailbox_id
                WHERE $mw AND j.status = 'failed' AND j.updated_at >= ? AND j.updated_at < ?)
             ORDER BY at DESC LIMIT 25", [...$tp, ...$tp]));

        return [
            'range' => ['from' => Rows::iso($f['from']), 'to' => Rows::iso($f['to'])],
            'inventory' => ['domains' => $domains, 'mailboxes' => $inv],
            'smtp' => [
                ...$tests,
                'connectRate' => self::pct($tests['connected'], $tests['total']),
                'tlsRate' => self::pct($tests['tls_ok'], $tests['connected']),
                'authSuccessRate' => self::pct($tests['auth_ok'], $tests['auth_attempted']),
                'byDay' => $testsByDay,
                'note' => 'SMTP connectivity and authentication only. Not delivery, not inbox placement.',
            ],
            'provisioning' => [...$jobs, 'successRate' => self::pct($jobs['succeeded'], $jobs['succeeded'] + $jobs['failed'])],
            'sending' => [
                'hasData' => $ev['sent'] + $ev['hard_bounces'] + $ev['complaints'] > 0,
                ...$ev,
                'hardBounceRate' => self::pct($ev['hard_bounces'], $ev['accepted']),
                'complaintRate' => self::pct($ev['complaints'], $ev['accepted']),
                'volumeByDomain' => $volumeByDomain, 'volumeByMailbox' => $volumeByMailbox,
                'note' => '"Accepted" means the SMTP server accepted the message; it is not proof of delivery.',
            ],
            'errors' => $errors,
        ];
    }

    /**
     * Job counts per queue, from Laravel's own queue (config queue.default). Keys as in the Node API; a count
     * Laravel does not keep is null, never a made-up number:
     *   waiting = pending jobs, active = reserved jobs, delayed = delayed jobs, failed = rows of the failed-jobs
     *   table for that queue, completed = null (finished jobs are not kept), prioritized = null (no such state).
     * Laravel jobs that name no queue run on "default", so that queue is reported next to the Node queue names.
     *
     * @return array<string, array<string, int|null>>
     */
    public static function queueCounts(): array
    {
        $conn = Queue::connection();
        $failedTable = config('queue.failed.table', 'failed_jobs');
        $failedDb = config('queue.failed.database');
        $hasFailed = in_array(config('queue.failed.driver'), ['database', 'database-uuids'], true) && Schema::connection($failedDb)->hasTable($failedTable);
        $out = [];
        foreach ([...self::QUEUE_NAMES, 'default'] as $name) {
            $out[$name] = [
                'waiting' => (int) $conn->pendingSize($name),
                'active' => (int) $conn->reservedSize($name),
                'delayed' => (int) $conn->delayedSize($name),
                'failed' => $hasFailed ? DB::connection($failedDb)->table($failedTable)->where('queue', $name)->count() : null,
                'completed' => null,
                'prioritized' => null,
            ];
        }

        return $out;
    }

    /** pg_size_pretty() for a byte count, so `resources.database.size` reads as before ("9545 kB", "12 MB"). */
    private static function sizePretty(int $bytes): string
    {
        if ($bytes < 10240) {
            return "$bytes bytes";
        }
        $v = $bytes;
        foreach (['kB', 'MB', 'GB'] as $unit) {
            $v = (int) round($v / 1024);
            if ($v < 10240) {
                return "$v $unit";
            }
        }

        return ((int) round($v / 1024)).' TB';
    }

    /** @return array<string, mixed> */
    public static function capacityReport(string $orgId): array
    {
        $providers = array_map(function ($r) {
            $p = Rows::normalize($r, [], ['enabled']);
            foreach (['domains', 'domain_capacity', 'mailboxes', 'active', 'daily_send_capacity'] as $k) {
                $p[$k] = (int) $p[$k];
            }

            return $p;
        }, DB::select(
            "SELECT p.id, p.name, p.kind, p.enabled, p.max_mailboxes_per_domain, p.default_daily_limit, p.domain_daily_limit,
               (SELECT count(*) FROM domains d WHERE d.provider_id = p.id) AS domains,
               (SELECT COALESCE(SUM(d.mailbox_capacity), 0) FROM domains d WHERE d.provider_id = p.id) AS domain_capacity,
               (SELECT count(*) FROM mailboxes m WHERE m.provider_id = p.id AND m.status <> 'disabled') AS mailboxes,
               (SELECT count(*) FROM mailboxes m WHERE m.provider_id = p.id AND m.status = 'active') AS active,
               (SELECT COALESCE(SUM(m.daily_limit), 0) FROM mailboxes m WHERE m.provider_id = p.id AND m.status = 'active') AS daily_send_capacity
             FROM providers p WHERE p.org_id = ? ORDER BY p.created_at", [$orgId]));
        $totals = self::ints(DB::selectOne(
            "SELECT (SELECT count(*) FROM mailboxes WHERE org_id = ? AND status <> 'disabled') AS mailboxes,
                    (SELECT COALESCE(SUM(mailbox_capacity), 0) FROM domains WHERE org_id = ? AND status <> 'suspended') AS capacity,
                    (SELECT count(*) FROM domains WHERE org_id = ?) AS domains", [$orgId, $orgId, $orgId]));
        $fullDomains = array_map(fn ($r) => ['name' => $r->name, 'mailbox_capacity' => (int) $r->mailbox_capacity, 'used' => (int) $r->used], DB::select(
            "SELECT d.name, d.mailbox_capacity, count(m.id) AS used FROM domains d LEFT JOIN mailboxes m ON m.domain_id = d.id AND m.status <> 'disabled'
             WHERE d.org_id = ? GROUP BY d.id HAVING count(m.id) >= d.mailbox_capacity ORDER BY d.name LIMIT 50", [$orgId]));
        $tr = DB::selectOne(
            "SELECT COALESCE(SUM(finished_at > UTC_TIMESTAMP(6) - INTERVAL 1 HOUR), 0) AS finished_1h,
               COALESCE(SUM(finished_at > UTC_TIMESTAMP(6) - INTERVAL 24 HOUR), 0) AS finished_24h,
               ROUND(AVG(CASE WHEN status = 'succeeded' AND finished_at > UTC_TIMESTAMP(6) - INTERVAL 24 HOUR
                              THEN TIMESTAMPDIFF(MICROSECOND, started_at, finished_at) / 1000000 END)) AS avg_job_seconds,
               COALESCE(SUM(status IN ('queued','running','waiting_provider')), 0) AS backlog
             FROM provisioning_jobs WHERE org_id = ?", [$orgId]);
        $throughput = [
            'finished_1h' => (int) $tr->finished_1h, 'finished_24h' => (int) $tr->finished_24h,
            'avg_job_seconds' => $tr->avg_job_seconds === null ? null : (int) $tr->avg_job_seconds, 'backlog' => (int) $tr->backlog,
        ];

        $queues = null;
        try {
            $queues = self::queueCounts();
        } catch (Throwable) { /* queue backend unavailable: report as such */
        }
        // Only a Redis-backed queue has a Redis memory figure; any other queue driver has no such number.
        $redisMemory = null;
        if (config('queue.connections.'.config('queue.default').'.driver') === 'redis') {
            try {
                $info = Redis::connection(config('queue.connections.'.config('queue.default').'.connection', 'default'))->command('info', ['memory']);
                $flat = [];
                array_walk_recursive($info, function ($v, $k) use (&$flat) {
                    $flat[strtolower((string) $k)] = $v;
                });
                $redisMemory = isset($flat['used_memory_human']) ? (string) $flat['used_memory_human'] : null;
            } catch (Throwable) { /* Redis unavailable: report as such */
            }
        }
        $size = DB::selectOne('SELECT COALESCE(SUM(data_length + index_length), 0) AS bytes FROM information_schema.tables WHERE table_schema = DATABASE()');
        $connections = DB::selectOne('SELECT count(*) AS n FROM information_schema.processlist WHERE db = DATABASE()');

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
            'queues' => $queues,
            'settings' => ['concurrency' => config('mailinfra.provisioning.concurrency'), 'ratePerMinute' => config('mailinfra.provisioning.rate_per_minute')],
            'resources' => [
                'database' => ['size' => self::sizePretty((int) $size->bytes), 'connections' => (int) $connections->n],
                'redisMemory' => $redisMemory,
                // PHP has no V8 heap: rssMb is the memory the PHP process holds from the system, heapUsedMb what the script uses of it.
                'apiProcess' => ['rssMb' => (int) round(memory_get_usage(true) / 1048576), 'heapUsedMb' => (int) round(memory_get_usage(false) / 1048576)],
            ],
            'recommendations' => $recommendations,
        ];
    }

    /** Per-domain health report (DNS + mailbox auth + recent failures). Ported with the domains module. */
    public static function domainHealthReport(string $orgId, string $domainId): mixed
    {
        return Domains::healthReport($orgId, $domainId);
    }
}
