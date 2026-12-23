<?php

namespace App\Services;

use App\Support\Csv;
use App\Support\Rows;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Pilot report (Phase 5): compares provider cohorts (e.g. Maildoso vs our own MTA) on measured data only.
 * Every go/no-go check states its threshold, the measured value and the sample it is based on; below the
 * minimum sample the verdict is "insufficient_data", never a guess. Port of apps/api/src/services/pilot.ts.
 */
final class Pilot
{
    private static function pct(int|float $n, int|float $d): ?float
    {
        return $d > 0 ? $n / $d : null;
    }

    /** JavaScript's toFixed. */
    private static function fixed(int|float $v, int $digits): string
    {
        return number_format($v, $digits, '.', '');
    }

    private static function fmtPct(int|float|null $v, int $digits = 2): string
    {
        return $v === null ? '—' : self::fixed($v * 100, $digits).'%';
    }

    /** A whole float as an integer, so JSON and text show 5 and not 5.0 (as JavaScript numbers do). */
    private static function num(int|float|null $v): int|float|null
    {
        return is_float($v) && floor($v) === $v && abs($v) < 1e15 ? (int) $v : $v;
    }

    private static function cfg(string $key): int|float
    {
        return self::num(config("mailinfra.pilot.$key"));
    }

    private static function sqlTime(DateTimeInterface $d): string
    {
        return Carbon::instance($d)->utc()->format('Y-m-d H:i:s.u');
    }

    /** @return 'pass'|'fail'|'insufficient_data' */
    public static function evaluate(string $kind, int|float|null $value, int|float $threshold, int $sample, int $minSample): string
    {
        if ($value === null || $sample < $minSample) {
            return 'insufficient_data';
        }

        return ($kind === 'min' ? $value >= $threshold : $value <= $threshold) ? 'pass' : 'fail';
    }

    /**
     * @param  array{authAttempted: int, authOk: int, accepted: int, hardBounces: int, complaints: int, rejected: int,
     *     placementResolved: int, inbox: int, found: int, dmarcPass: int, readiness: ?int, domains: int}  $c
     * @return array{checks: list<array<string, mixed>>, verdict: 'go'|'no_go'|'insufficient_data'}
     */
    public static function cohortChecks(array $c): array
    {
        $authRate = self::pct($c['authOk'], $c['authAttempted']);
        $hb = self::pct($c['hardBounces'], $c['accepted']);
        $cr = self::pct($c['complaints'], $c['accepted']);
        $rj = self::pct($c['rejected'], $c['accepted'] + $c['rejected']);
        $inbox = self::pct($c['inbox'], $c['placementResolved']);
        $dmarc = self::pct($c['dmarcPass'], $c['found']);
        $minSent = (int) self::cfg('min_sent_sample');
        $minPlacement = (int) self::cfg('min_placement_sample');
        $minAuth = (int) self::cfg('min_auth_sample');
        $check = fn (string $key, string $label, string $kind, string $sign, string $thresholdText, int|float|null $value, string $display, int|float $threshold, int $sample, int $minSample) => [
            'key' => $key, 'label' => $label, 'threshold' => "$sign $thresholdText", 'value' => self::num($value), 'display' => $display,
            'sample' => $sample, 'minSample' => $minSample, 'status' => self::evaluate($kind, $value, $threshold, $sample, $minSample),
        ];
        $readiness = $c['readiness'];
        $checks = [
            $check('auth', 'SMTP authentication success', 'min', '≥', self::fmtPct(self::cfg('min_auth_success'), 0), $authRate, self::fmtPct($authRate, 1), self::cfg('min_auth_success'), $c['authAttempted'], $minAuth),
            $check('hard_bounce', 'Hard-bounce rate', 'max', '≤', self::fmtPct(self::cfg('max_hard_bounce'), 1), $hb, self::fmtPct($hb), self::cfg('max_hard_bounce'), $c['accepted'], $minSent),
            $check('complaint', 'Complaint rate', 'max', '≤', self::fmtPct(self::cfg('max_complaint'), 2), $cr, self::fmtPct($cr, 3), self::cfg('max_complaint'), $c['accepted'], $minSent),
            $check('rejection', 'SMTP rejection rate', 'max', '≤', self::fmtPct(self::cfg('max_rejection'), 1), $rj, self::fmtPct($rj), self::cfg('max_rejection'), $c['accepted'] + $c['rejected'], $minSent),
            $check('inbox', 'Seed inbox placement', 'min', '≥', self::fmtPct(self::cfg('min_inbox'), 0), $inbox, self::fmtPct($inbox, 1), self::cfg('min_inbox'), $c['placementResolved'], $minPlacement),
            $check('dmarc', 'DMARC pass at receivers', 'min', '≥', self::fmtPct(self::cfg('min_dmarc_pass'), 0), $dmarc, self::fmtPct($dmarc, 1), self::cfg('min_dmarc_pass'), $c['found'], $minPlacement),
            $check('readiness', 'Average DNS readiness', 'min', '≥', self::cfg('min_readiness').'/100', $readiness, $readiness === null ? '—' : "$readiness/100", self::cfg('min_readiness'), $c['domains'], 1),
        ];
        $statuses = array_column($checks, 'status');
        $verdict = in_array('fail', $statuses, true) ? 'no_go' : (in_array('insufficient_data', $statuses, true) ? 'insufficient_data' : 'go');

        return ['checks' => $checks, 'verdict' => $verdict];
    }

    /**
     * @param  array{from: DateTimeInterface, to: DateTimeInterface}  $range
     * @return array<string, mixed>
     */
    public static function pilotReport(string $orgId, array $range): array
    {
        $from = self::sqlTime($range['from']);
        $to = self::sqlTime($range['to']);

        $mb = DB::table('mailboxes')->where('org_id', $orgId)->groupBy('provider_id')
            ->selectRaw("provider_id, SUM(status <> 'disabled') AS mailboxes, SUM(status = 'active') AS active,
                COALESCE(SUM(CASE WHEN status = 'active' THEN daily_limit END), 0) AS daily_capacity")->get()->keyBy('provider_id');
        $events = [];
        foreach (DB::select(
            'SELECT m.provider_id, e.type, COUNT(*) AS n FROM email_events e JOIN mailboxes m ON m.id = e.mailbox_id AND m.org_id = ?
             WHERE e.org_id = ? AND e.occurred_at >= ? AND e.occurred_at < ? GROUP BY m.provider_id, e.type', [$orgId, $orgId, $from, $to]) as $r) {
            $events[$r->provider_id][$r->type] = (int) $r->n;
        }
        $tests = collect(DB::select(
            "SELECT m.provider_id, COALESCE(SUM(s.auth <> 'not_attempted'), 0) AS attempted, COALESCE(SUM(s.auth = 'ok'), 0) AS ok
             FROM smtp_tests s JOIN mailboxes m ON m.id = s.mailbox_id AND m.org_id = ?
             WHERE s.created_at >= ? AND s.created_at < ? GROUP BY m.provider_id", [$orgId, $from, $to]))->keyBy('provider_id');
        $placement = collect(DB::select(
            "SELECT m.provider_id, SUM(r.placement IN ('inbox','spam','missing')) AS resolved, SUM(r.placement = 'inbox') AS inbox,
               SUM(r.placement = 'spam') AS spam, SUM(r.placement = 'missing') AS missing, SUM(r.placement IN ('inbox','spam')) AS found,
               COALESCE(SUM(r.auth_dmarc = 'pass'), 0) AS dmarc_pass, COALESCE(SUM(r.auth_spf = 'pass'), 0) AS spf_pass,
               COALESCE(SUM(r.auth_dkim = 'pass'), 0) AS dkim_pass
             FROM placement_results r JOIN placement_tests pt ON pt.id = r.test_id JOIN mailboxes m ON m.id = r.mailbox_id AND m.org_id = ?
             WHERE pt.org_id = ? AND pt.created_at >= ? AND pt.created_at < ? GROUP BY m.provider_id", [$orgId, $orgId, $from, $to]))->keyBy('provider_id');
        $dns = DB::table('domains')->where('org_id', $orgId)->whereNotNull('provider_id')->groupBy('provider_id')
            ->selectRaw('provider_id, ROUND(AVG(readiness_score)) AS readiness, COUNT(*) AS domains')->get()->keyBy('provider_id');
        $providers = DB::table('providers')->where('org_id', $orgId)->orderBy('created_at')->get(['id', 'name', 'kind']);

        $enriched = [];
        foreach ($providers as $p) {
            $e = $events[$p->id] ?? [];
            $t = $tests[$p->id] ?? null;
            $pl = $placement[$p->id] ?? null;
            $d = $dns[$p->id] ?? null;
            $n = fn (?object $row, string $col) => (int) ($row->$col ?? 0);
            $accepted = $e['accepted'] ?? 0;
            $readiness = $d && $d->readiness !== null ? (int) $d->readiness : null;
            $domains = $n($d, 'domains');
            $resolved = $n($pl, 'resolved');
            $inbox = $n($pl, 'inbox');
            $found = $n($pl, 'found');
            ['checks' => $checks, 'verdict' => $verdict] = self::cohortChecks([
                'authAttempted' => $n($t, 'attempted'), 'authOk' => $n($t, 'ok'), 'accepted' => $accepted, 'hardBounces' => $e['hard_bounce'] ?? 0,
                'complaints' => $e['complaint'] ?? 0, 'rejected' => $e['rejected'] ?? 0, 'placementResolved' => $resolved, 'inbox' => $inbox,
                'found' => $found, 'dmarcPass' => $n($pl, 'dmarc_pass'), 'readiness' => $readiness, 'domains' => $domains,
            ]);
            $enriched[] = [
                'id' => $p->id, 'name' => $p->name, 'kind' => $p->kind, 'mailboxes' => $n($mb[$p->id] ?? null, 'mailboxes'),
                'active' => $n($mb[$p->id] ?? null, 'active'), 'dailyCapacity' => $n($mb[$p->id] ?? null, 'daily_capacity'), 'domains' => $domains,
                'sending' => [
                    'accepted' => $accepted, 'deferred' => $e['deferred'] ?? 0, 'hardBounces' => $e['hard_bounce'] ?? 0, 'softBounces' => $e['soft_bounce'] ?? 0,
                    'complaints' => $e['complaint'] ?? 0, 'unsubscribes' => $e['unsubscribe'] ?? 0, 'rejected' => $e['rejected'] ?? 0,
                ],
                'placement' => [
                    'resolved' => $resolved, 'inbox' => $inbox, 'spam' => $n($pl, 'spam'), 'missing' => $n($pl, 'missing'),
                    'inboxRate' => self::num(self::pct($inbox, $resolved)),
                    'authAtReceivers' => [
                        'found' => $found, 'spfPass' => self::num(self::pct($n($pl, 'spf_pass'), $found)),
                        'dkimPass' => self::num(self::pct($n($pl, 'dkim_pass'), $found)), 'dmarcPass' => self::num(self::pct($n($pl, 'dmarc_pass'), $found)),
                    ],
                ],
                'readiness' => $readiness, 'checks' => $checks, 'verdict' => $verdict,
            ];
        }

        $placementByLabel = array_map(
            fn ($r) => ['provider' => $r->provider, 'seed' => $r->seed, 'inbox' => (int) $r->inbox, 'spam' => (int) $r->spam, 'missing' => (int) $r->missing],
            DB::select(
                "SELECT p.name AS provider, s.provider_label AS seed, COALESCE(SUM(r.placement = 'inbox'), 0) AS inbox,
                   COALESCE(SUM(r.placement = 'spam'), 0) AS spam, COALESCE(SUM(r.placement = 'missing'), 0) AS missing
                 FROM placement_results r JOIN placement_tests pt ON pt.id = r.test_id JOIN mailboxes m ON m.id = r.mailbox_id
                 JOIN providers p ON p.id = m.provider_id JOIN seed_inboxes s ON s.id = r.seed_id
                 WHERE pt.org_id = ? AND pt.created_at >= ? AND pt.created_at < ? GROUP BY p.name, s.provider_label ORDER BY p.name, s.provider_label",
                [$orgId, $from, $to]));

        // Cohort comparison: only between cohorts with enough placement data.
        $minPlacement = (int) self::cfg('min_placement_sample');
        $parity = self::cfg('parity_points');
        $comparable = array_values(array_filter($enriched, fn ($c) => $c['placement']['resolved'] >= $minPlacement && $c['placement']['inboxRate'] !== null));
        if (count($comparable) < 2) {
            $comparison = ['status' => 'insufficient_data', 'note' => "Needs at least two cohorts with ≥ $minPlacement resolved placement probes each.", 'cohorts' => []];
        } else {
            $best = max(array_map(fn ($c) => $c['placement']['inboxRate'], $comparable));
            $comparison = [
                'status' => 'ok', 'note' => "Parity = within $parity points of the best cohort's inbox rate.",
                'cohorts' => array_map(function ($c) use ($best, $parity) {
                    $gap = self::num(round(($best - $c['placement']['inboxRate']) * 1000) / 10);

                    return ['name' => $c['name'], 'inboxRate' => $c['placement']['inboxRate'], 'gapPoints' => $gap, 'parity' => $gap <= $parity];
                }, $comparable),
            ];
        }

        return [
            'range' => ['from' => Rows::iso($range['from']), 'to' => Rows::iso($range['to'])],
            'thresholds' => self::thresholds(),
            'cohorts' => $enriched,
            'placementByLabel' => $placementByLabel,
            'comparison' => $comparison,
            'scaling' => self::scalingProjection($orgId, $range, $enriched),
        ];
    }

    /** @return array<string, int|float> */
    private static function thresholds(): array
    {
        return [
            'minAuthSuccess' => self::cfg('min_auth_success'), 'maxHardBounce' => self::cfg('max_hard_bounce'), 'maxComplaint' => self::cfg('max_complaint'),
            'maxRejection' => self::cfg('max_rejection'), 'minInbox' => self::cfg('min_inbox'), 'minDmarcPass' => self::cfg('min_dmarc_pass'),
            'minReadiness' => self::cfg('min_readiness'), 'minSentSample' => self::cfg('min_sent_sample'),
            'minPlacementSample' => self::cfg('min_placement_sample'), 'parityPoints' => self::cfg('parity_points'),
        ];
    }

    /**
     * @param  array{from: DateTimeInterface, to: DateTimeInterface}  $range
     * @param  list<array{name: string, verdict: string, checks: list<array<string, mixed>>}>  $cohorts
     * @return array<string, mixed>
     */
    public static function scalingProjection(string $orgId, array $range, array $cohorts): array
    {
        $from = self::sqlTime($range['from']);
        $to = self::sqlTime($range['to']);
        $int = fn (mixed $v) => $v === null ? null : (int) round((float) $v);

        $p = DB::selectOne(
            "SELECT COUNT(*) AS finished, MAX(per_hour) AS peak_per_hour, ROUND(AVG(secs)) AS avg_job_seconds FROM (
               SELECT COUNT(*) OVER (PARTITION BY DATE_FORMAT(finished_at, '%Y-%m-%d %H')) AS per_hour,
                      TIMESTAMPDIFF(MICROSECOND, started_at, finished_at) / 1000000 AS secs
               FROM provisioning_jobs WHERE org_id = ? AND status = 'succeeded' AND finished_at >= ? AND finished_at < ?) x", [$orgId, $from, $to]);
        $prov = ['finished' => (int) $p->finished, 'peak_per_hour' => $int($p->peak_per_hour), 'avg_job_seconds' => $int($p->avg_job_seconds)];

        $s = DB::selectOne(
            "SELECT COALESCE(MAX(n), 0) AS peak_per_hour, COALESCE(ROUND(AVG(n)), 0) AS avg_per_active_hour, COUNT(*) AS active_hours FROM (
               SELECT DATE_FORMAT(occurred_at, '%Y-%m-%d %H') AS h, COUNT(*) AS n FROM email_events
               WHERE org_id = ? AND type = 'accepted' AND occurred_at >= ? AND occurred_at < ? GROUP BY h) x", [$orgId, $from, $to]);
        $send = ['peak_per_hour' => (int) $s->peak_per_hour, 'avg_per_active_hour' => (int) $s->avg_per_active_hour, 'active_hours' => (int) $s->active_hours];

        $i = DB::selectOne(
            "SELECT (SELECT COUNT(*) FROM mailboxes WHERE org_id = ? AND status <> 'disabled') AS mailboxes,
                    (SELECT COUNT(*) FROM mailboxes WHERE org_id = ? AND status = 'active') AS active,
                    (SELECT COALESCE(SUM(daily_limit), 0) FROM mailboxes WHERE org_id = ? AND status = 'active') AS daily_capacity,
                    (SELECT COALESCE(SUM(mailbox_capacity), 0) FROM domains WHERE org_id = ? AND status <> 'suspended') AS slots,
                    (SELECT COALESCE(ROUND(AVG(max_mailboxes_per_domain)), 10) FROM providers WHERE org_id = ?) AS per_domain",
            [$orgId, $orgId, $orgId, $orgId, $orgId]);
        $inv = ['mailboxes' => (int) $i->mailboxes, 'active' => (int) $i->active, 'daily_capacity' => (int) $i->daily_capacity, 'slots' => (int) $i->slots, 'per_domain' => (int) $i->per_domain];

        $fromMs = Carbon::instance($range['from'])->getTimestampMs();
        $toMs = Carbon::instance($range['to'])->getTimestampMs();
        $days = max(1, ($toMs - $fromMs) / 86400_000);
        $acceptedTotal = DB::table('email_events')->where('org_id', $orgId)->where('type', 'accepted')
            ->where('occurred_at', '>=', $from)->where('occurred_at', '<', $to)->count();
        $avgPerDay = self::num(round(($acceptedTotal / $days) * 10) / 10);
        $targets = array_map(function (int $target) use ($inv, $prov) {
            $more = max(0, $target - $inv['mailboxes']);

            return [
                'target' => $target, 'additionalMailboxes' => $more,
                'additionalDomains' => max(0, (int) ceil(($target - $inv['slots']) / $inv['per_domain'])),
                'provisioningHours' => $prov['peak_per_hour'] ? self::num(round(($more / $prov['peak_per_hour']) * 10) / 10) : null,
            ];
        }, [300, 1000, 2000]);

        $recs = [];
        $pick = fn (string $verdict) => array_values(array_filter($cohorts, fn ($c) => $c['verdict'] === $verdict));
        foreach ($pick('no_go') as $c) {
            $failed = array_map(fn ($k) => "{$k['label']} {$k['display']} (target {$k['threshold']})", array_filter($c['checks'], fn ($k) => $k['status'] === 'fail'));
            $recs[] = "Do not scale {$c['name']}: ".implode('; ', $failed).'. Fix these first.';
        }
        foreach ($pick('insufficient_data') as $c) {
            $need = implode('; ', array_map(fn ($k) => "{$k['label']}: {$k['sample']}/{$k['minSample']}", array_filter($c['checks'], fn ($k) => $k['status'] === 'insufficient_data')));
            $recs[] = "{$c['name']}: not enough data for a decision ($need). Keep the pilot running before scaling.";
        }
        if ($go = $pick('go')) {
            $recs[] = implode(', ', array_column($go, 'name')).' meets every threshold. Scale in steps (e.g. ×2 mailboxes), re-running placement tests after each step, rather than jumping straight to the target.';
        }
        if ($inv['daily_capacity'] > 0) {
            $util = $avgPerDay / $inv['daily_capacity'];
            $tail = $util < 0.5 ? ' Volume, not mailbox count, is the constraint right now.'
                : ($util > 0.85 ? ' Capacity is close to saturation: add mailboxes before raising per-mailbox limits.' : '');
            $recs[] = "Measured volume: $acceptedTotal accepted over ".(int) round($days)." days (≈ $avgPerDay/day) against {$inv['daily_capacity']}/day of configured capacity (".self::fixed($util * 100, 0)."% used).$tail";
        }
        if ($prov['peak_per_hour']) {
            $recs[] = "Measured provisioning throughput peaks at {$prov['peak_per_hour']} mailboxes/hour; reaching 2,000 mailboxes needs about {$targets[2]['provisioningHours']}h of provisioning plus {$targets[2]['additionalDomains']} more domains at {$inv['per_domain']}/domain.";
        } else {
            $recs[] = 'No provisioning runs in this range, so provisioning throughput is not yet measured.';
        }
        if (! $send['active_hours']) {
            $recs[] = 'No accepted sends in this range, so sending throughput is not yet measured.';
        }

        return [
            'inventory' => $inv, 'provisioning' => $prov,
            'sending' => [...$send, 'acceptedTotal' => $acceptedTotal, 'avgPerDay' => $avgPerDay],
            'targets' => $targets, 'recommendations' => $recs,
        ];
    }

    // ---------------- Exports ----------------

    private const MAILBOX_COUNTS = ['daily_limit', 'accepted', 'deferred', 'hard_bounces', 'complaints', 'rejected', 'unsubscribes', 'seed_inbox', 'seed_spam', 'seed_missing'];

    private const DOMAIN_COUNTS = ['active_mailboxes', 'accepted', 'hard_bounces', 'complaints', 'rejected'];

    /**
     * @param  array{from: DateTimeInterface, to: DateTimeInterface}  $range
     * @return list<array<string, mixed>>
     */
    public static function mailboxRows(string $orgId, array $range): array
    {
        $from = self::sqlTime($range['from']);
        $to = self::sqlTime($range['to']);
        $seed = fn (string $placement, string $as) => "(SELECT COUNT(*) FROM placement_results r JOIN placement_tests t ON t.id = r.test_id
            WHERE r.mailbox_id = m.id AND r.placement = '$placement' AND t.created_at >= ? AND t.created_at < ?) AS $as";
        $rows = DB::select(
            "SELECT m.email, p.name AS provider, d.name AS domain, m.status, m.auth_status, m.daily_limit,
               COALESCE(SUM(e.type = 'accepted'), 0) AS accepted, COALESCE(SUM(e.type = 'deferred'), 0) AS deferred,
               COALESCE(SUM(e.type = 'hard_bounce'), 0) AS hard_bounces, COALESCE(SUM(e.type = 'complaint'), 0) AS complaints,
               COALESCE(SUM(e.type = 'rejected'), 0) AS rejected, COALESCE(SUM(e.type = 'unsubscribe'), 0) AS unsubscribes,
               {$seed('inbox', 'seed_inbox')}, {$seed('spam', 'seed_spam')}, {$seed('missing', 'seed_missing')}
             FROM mailboxes m JOIN providers p ON p.id = m.provider_id JOIN domains d ON d.id = m.domain_id
             LEFT JOIN email_events e ON e.mailbox_id = m.id AND e.occurred_at >= ? AND e.occurred_at < ?
             WHERE m.org_id = ? GROUP BY m.id, m.email, m.status, m.auth_status, m.daily_limit, p.name, d.name ORDER BY p.name, d.name, m.email",
            [$from, $to, $from, $to, $from, $to, $from, $to, $orgId]);

        return self::ints($rows, self::MAILBOX_COUNTS);
    }

    /**
     * @param  array{from: DateTimeInterface, to: DateTimeInterface}  $range
     * @return list<array<string, mixed>>
     */
    public static function domainRows(string $orgId, array $range): array
    {
        $rows = DB::select(
            "SELECT d.name AS domain, p.name AS provider, d.status, d.readiness_score, d.mx_status, d.spf_status, d.dkim_status, d.dmarc_status,
               (SELECT COUNT(*) FROM mailboxes m WHERE m.domain_id = d.id AND m.status = 'active') AS active_mailboxes,
               COALESCE(SUM(e.type = 'accepted'), 0) AS accepted, COALESCE(SUM(e.type = 'hard_bounce'), 0) AS hard_bounces,
               COALESCE(SUM(e.type = 'complaint'), 0) AS complaints, COALESCE(SUM(e.type = 'rejected'), 0) AS rejected
             FROM domains d LEFT JOIN providers p ON p.id = d.provider_id
             LEFT JOIN email_events e ON e.domain_id = d.id AND e.occurred_at >= ? AND e.occurred_at < ?
             WHERE d.org_id = ? GROUP BY d.id, d.name, d.status, d.readiness_score, d.mx_status, d.spf_status, d.dkim_status, d.dmarc_status, p.name ORDER BY d.name",
            [self::sqlTime($range['from']), self::sqlTime($range['to']), $orgId]);

        return self::ints($rows, self::DOMAIN_COUNTS);
    }

    /**
     * @param  list<object>  $rows
     * @param  list<string>  $cols
     * @return list<array<string, mixed>>
     */
    private static function ints(array $rows, array $cols): array
    {
        return array_map(function ($row) use ($cols) {
            $r = (array) $row;
            foreach ($cols as $c) {
                $r[$c] = (int) $r[$c];
            }

            return $r;
        }, $rows);
    }

    /** @param list<array<string, mixed>> $rows */
    public static function toCsv(array $rows): string
    {
        return Csv::stringify($rows, $rows ? array_keys($rows[0]) : ['empty']);
    }

    /** @param array<string, mixed> $r the result of pilotReport() */
    public static function reportMarkdown(array $r): string
    {
        $lines = [
            '# Pilot report', '', 'Range: '.substr($r['range']['from'], 0, 10).' → '.substr($r['range']['to'], 0, 10).' · generated '.Rows::iso(now()), '',
            '> Every figure is computed from recorded events, SMTP tests and seed-inbox checks. "Accepted" means accepted by the sending server; inbox placement comes only from our own seed inboxes.', '',
            '## Cohorts', '', '| Cohort | Active / total | Accepted | Hard bounce | Complaints | Rejected | Seed inbox | Verdict |', '|---|---|---|---|---|---|---|---|',
        ];
        $once = fn (string $s) => preg_replace('/_/', ' ', $s, 1);     // JavaScript's replace('_', ' ') changes the first one only
        foreach ($r['cohorts'] as $c) {
            $rate = $c['placement']['inboxRate'] === null ? '—' : self::fixed($c['placement']['inboxRate'] * 100, 1).'%';
            $lines[] = "| {$c['name']} ({$c['kind']}) | {$c['active']} / {$c['mailboxes']} | {$c['sending']['accepted']} | {$c['sending']['hardBounces']} | {$c['sending']['complaints']} | {$c['sending']['rejected']} | $rate ({$c['placement']['resolved']}) | **{$once($c['verdict'])}** |";
        }
        array_push($lines, '', '## Go / no-go checks', '');
        foreach ($r['cohorts'] as $c) {
            array_push($lines, "### {$c['name']}", '', '| Check | Target | Measured | Sample | Result |', '|---|---|---|---|---|');
            foreach ($c['checks'] as $k) {
                $lines[] = "| {$k['label']} | {$k['threshold']} | {$k['display']} | {$k['sample']} (min {$k['minSample']}) | {$once($k['status'])} |";
            }
            $lines[] = '';
        }
        array_push($lines, '## Cohort comparison', '', $r['comparison']['note'], '');
        foreach ($r['comparison']['cohorts'] as $c) {
            $lines[] = "- {$c['name']}: inbox ".self::fixed($c['inboxRate'] * 100, 1)."%, gap {$c['gapPoints']} pts → ".($c['parity'] ? 'parity' : 'behind');
        }
        array_push($lines, '', '## Scaling', '');
        foreach ($r['scaling']['recommendations'] as $x) {
            $lines[] = "- $x";
        }
        array_push($lines, '', '| Target | More mailboxes | More domains | Provisioning time (measured rate) |', '|---|---|---|---|');
        foreach ($r['scaling']['targets'] as $t) {
            $lines[] = "| {$t['target']} | {$t['additionalMailboxes']} | {$t['additionalDomains']} | ".($t['provisioningHours'] === null ? 'not measured' : $t['provisioningHours'].' h').' |';
        }

        return implode("\n", $lines)."\n";
    }
}
