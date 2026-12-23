<?php

namespace App\Services;

use App\Support\Actor;
use App\Support\ApiError;
use App\Support\Rows;
use Illuminate\Support\Facades\DB;

/**
 * Port of apps/api/src/services/warmup.ts: the volume ramp ("warm-up") for new mailboxes and new infrastructure.
 *
 * This only raises a mailbox's own daily_limit step by step. It sends nothing and fakes no engagement.
 * A step is taken only when the mailbox is healthy on measured data:
 *  - status active and not paused;
 *  - hard-bounce and complaint rates over the last 7 days within the pilot thresholds (once there is a sample);
 *  - the mailbox actually used at least half of its current limit on some day since the last step, so the
 *    limit never runs far ahead of real, consented volume.
 * Otherwise the mailbox is HELD at its current limit with the reason recorded. The ramp never lowers a limit on
 * its own; campaign guards and reputation monitoring already pause sending when things go wrong.
 */
final class Warmup
{
    private const MIN_SAMPLE = 20;

    private static function isInt(mixed $v): bool
    {
        return is_int($v) || (is_float($v) && floor($v) === $v);
    }

    /**
     * @param  array{mailboxIds: list<string>, startLimit: int, increment: int, target: int, everyDays?: int}  $input
     * @return array{updated: int, skipped: int}
     */
    public static function startWarmup(Actor $actor, array $input): array
    {
        $ids = $input['mailboxIds'] ?? [];
        $startLimit = $input['startLimit'] ?? null;
        $increment = $input['increment'] ?? null;
        $target = $input['target'] ?? null;
        $everyDays = $input['everyDays'] ?? 1;
        if (! $ids) {
            throw ApiError::badRequest('Select at least one mailbox');
        }
        if (count($ids) > 5000) {
            throw ApiError::badRequest('At most 5000 mailboxes at a time');
        }
        if (! (self::isInt($startLimit) && $startLimit >= 1)) {
            throw ApiError::badRequest('Start limit must be at least 1');
        }
        if (! (self::isInt($increment) && $increment >= 1)) {
            throw ApiError::badRequest('Increment must be at least 1');
        }
        if (! (self::isInt($target) && $target >= $startLimit && $target <= 2000)) {
            throw ApiError::badRequest('Target must be between the start limit and 2000');
        }
        if (! (self::isInt($everyDays) && $everyDays >= 1 && $everyDays <= 30)) {
            throw ApiError::badRequest('Step interval must be 1–30 days');
        }

        $changed = [];
        $out = DB::transaction(function () use ($actor, $ids, $startLimit, $increment, $target, $everyDays, &$changed) {
            $rows = [];
            foreach (array_chunk($ids, 1000) as $chunk) {
                $found = DB::table('mailboxes')->where('org_id', $actor->orgId)->whereIn('id', $chunk)->where('status', '<>', 'disabled')->lockForUpdate()->pluck('id')->all();
                if ($found) {
                    DB::table('mailboxes')->whereIn('id', $found)->update([
                        'daily_limit' => (int) $startLimit, 'warmup_status' => 'ramping', 'warmup_increment' => (int) $increment, 'warmup_target' => (int) $target,
                        'warmup_every_days' => (int) $everyDays, 'warmup_started_at' => DB::raw('UTC_TIMESTAMP(6)'), 'warmup_last_step_date' => DB::raw('UTC_DATE()'),
                        'warmup_note' => "Started at $startLimit/day", 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
                    ]);
                }
                array_push($rows, ...$found);
            }
            Audit::log($actor, 'warmup.start', ['type' => 'mailbox', 'id' => null],
                ['mailboxes' => count($rows), 'startLimit' => $startLimit, 'increment' => $increment, 'target' => $target, 'everyDays' => $everyDays]);

            $changed = $rows;

            return ['updated' => count($rows), 'skipped' => count($ids) - count($rows)];
        });
        // The mail server enforces the limit itself. One that cannot be reached keeps its old limit; limits:sync repairs it.
        $pushed = ServerLimits::pushDailyLimits($actor->orgId, $changed);

        return $pushed['failed'] ? $out + ['serverLimitFailed' => $pushed['failed']] : $out;
    }

    /**
     * @param  list<string>  $mailboxIds
     * @return array{updated: int}
     */
    public static function stopWarmup(Actor $actor, array $mailboxIds): array
    {
        $updated = DB::transaction(function () use ($actor, $mailboxIds) {
            $n = 0;
            foreach (array_chunk($mailboxIds, 1000) as $chunk) {
                $found = DB::table('mailboxes')->where('org_id', $actor->orgId)->whereIn('id', $chunk)->whereIn('warmup_status', ['ramping', 'held'])->lockForUpdate()->pluck('id')->all();
                if ($found) {
                    DB::table('mailboxes')->whereIn('id', $found)->update([
                        'warmup_status' => 'stopped', 'warmup_note' => DB::raw("CONCAT('Stopped by operator; limit kept at ', daily_limit, '/day')"), 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
                    ]);
                }
                $n += count($found);
            }

            return $n;
        });
        Audit::log($actor, 'warmup.stop', ['type' => 'mailbox', 'id' => null], ['mailboxes' => $updated]);

        return ['updated' => $updated];
    }

    /** @return array{accepted: int, hard: int, complaints: int, peakDay: int} */
    private static function health(string $mailboxId, ?string $sinceDate): array
    {
        $r = DB::selectOne(
            "SELECT COALESCE(SUM(type = 'accepted' AND occurred_at > UTC_TIMESTAMP(6) - INTERVAL 7 DAY), 0) AS accepted,
                    COALESCE(SUM(type = 'hard_bounce' AND occurred_at > UTC_TIMESTAMP(6) - INTERVAL 7 DAY), 0) AS hard,
                    COALESCE(SUM(type = 'complaint' AND occurred_at > UTC_TIMESTAMP(6) - INTERVAL 7 DAY), 0) AS complaints
             FROM email_events WHERE mailbox_id = ?", [$mailboxId]);
        $peak = DB::selectOne(
            "SELECT COALESCE(MAX(n), 0) AS peak_day FROM (
                SELECT count(*) AS n FROM email_events
                WHERE mailbox_id = ? AND type = 'accepted' AND DATE(occurred_at) >= COALESCE(?, UTC_DATE() - INTERVAL 7 DAY)
                GROUP BY DATE(occurred_at)) d", [$mailboxId, $sinceDate]);

        return ['accepted' => (int) $r->accepted, 'hard' => (int) $r->hard, 'complaints' => (int) $r->complaints, 'peakDay' => (int) $peak->peak_day];
    }

    /**
     * Decides one step. Pure, so the rules are unit-testable.
     *
     * @param  array{status: string, sending_status: ?string, daily_limit: int, warmup_increment: int, warmup_target: int}  $m
     * @param  array{accepted: int, hard: int, complaints: int, peakDay: int}  $h
     * @return array{action: 'hold'|'step'|'complete', note: string, next?: int}
     */
    public static function decideStep(object|array $m, array $h): array
    {
        $m = (array) $m;
        $limit = (int) $m['daily_limit'];
        if ($m['status'] !== 'active') {
            return ['action' => 'hold', 'note' => "Held: mailbox is {$m['status']}"];
        }
        if (($m['sending_status'] ?? null) === 'paused') {
            return ['action' => 'hold', 'note' => 'Held: sending is paused'];
        }
        if ($h['accepted'] >= self::MIN_SAMPLE) {
            $maxBounce = (float) config('mailinfra.pilot.max_hard_bounce');
            $maxComplaint = (float) config('mailinfra.pilot.max_complaint');
            $bounce = $h['hard'] / $h['accepted'];
            $complaint = $h['complaints'] / $h['accepted'];
            if ($bounce > $maxBounce) {
                return ['action' => 'hold', 'note' => sprintf('Held: hard bounces %s%% over 7 days (limit %s%%)', number_format($bounce * 100, 1, '.', ''), number_format($maxBounce * 100, 1, '.', ''))];
            }
            if ($complaint > $maxComplaint) {
                return ['action' => 'hold', 'note' => sprintf('Held: complaints %s%% over 7 days (limit %s%%)', number_format($complaint * 100, 2, '.', ''), number_format($maxComplaint * 100, 2, '.', ''))];
            }
        }
        if ($h['peakDay'] < (int) ceil($limit / 2)) {
            return ['action' => 'hold', 'note' => "Held: busiest day since last step was {$h['peakDay']}, under half of the $limit/day limit"];
        }
        $target = (int) $m['warmup_target'];
        $next = min($target, $limit + (int) $m['warmup_increment']);

        return [
            'action' => $next >= $target ? 'complete' : 'step', 'next' => $next,
            'note' => "Raised $limit → $next/day (7d: {$h['accepted']} accepted, {$h['hard']} hard bounces, {$h['complaints']} complaints)",
        ];
    }

    /**
     * Runs from the scheduler (hourly). Idempotent per UTC day: each mailbox is evaluated at most once per interval.
     *
     * @return array{stepped: int, completed: int, held: int}
     */
    public static function runWarmupSweep(): array
    {
        $due = DB::select(
            "SELECT id, org_id, status, sending_status, daily_limit, warmup_increment, warmup_target, DATE_FORMAT(warmup_last_step_date, '%Y-%m-%d') AS last
             FROM mailboxes WHERE warmup_status IN ('ramping','held')
               AND (warmup_last_step_date IS NULL OR warmup_last_step_date <= UTC_DATE() - INTERVAL warmup_every_days DAY)");
        $counts = ['stepped' => 0, 'completed' => 0, 'held' => 0];
        foreach ($due as $m) {
            $d = self::decideStep($m, self::health($m->id, $m->last));
            // Conditional update on the date we read, so two workers can never step the same mailbox twice.
            $set = [
                'warmup_status' => $d['action'] === 'complete' ? 'complete' : ($d['action'] === 'step' ? 'ramping' : 'held'),
                'warmup_last_step_date' => DB::raw('UTC_DATE()'), 'warmup_note' => $d['note'], 'updated_at' => DB::raw('UTC_TIMESTAMP(6)'),
            ];
            if ($d['action'] !== 'hold') {
                $set['daily_limit'] = $d['next'];
            }
            $ok = DB::table('mailboxes')->where('id', $m->id)->whereRaw('warmup_last_step_date <=> ?', [$m->last])->update($set);
            if (! $ok) {
                continue;
            }
            if ($d['action'] === 'hold') {
                $counts['held']++;
            } elseif ($d['action'] === 'complete') {
                $counts['completed']++;
            } else {
                $counts['stepped']++;
            }
            if ($d['action'] !== 'hold') {
                Audit::log(Actor::system($m->org_id), 'warmup.step', ['type' => 'mailbox', 'id' => $m->id], ['to' => $d['next'], 'note' => $d['note']]);
                ServerLimits::pushDailyLimits($m->org_id, [$m->id]);
            }
        }

        return $counts;
    }

    /** @return array{counts: object, mailboxes: list<array<string, mixed>>} */
    public static function warmupOverview(string $orgId): array
    {
        $counts = DB::table('mailboxes')->where('org_id', $orgId)->where('status', '<>', 'disabled')->groupBy('warmup_status')
            ->selectRaw('warmup_status AS status, count(*) AS n')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();
        $rows = DB::table('mailboxes as m')->join('providers as p', 'p.id', '=', 'm.provider_id')
            ->where('m.org_id', $orgId)->whereIn('m.warmup_status', ['ramping', 'held', 'complete'])
            ->orderByRaw("(m.warmup_status = 'held') DESC, m.warmup_started_at DESC, m.email")->limit(500)
            ->get(['m.id', 'm.email', 'm.status', 'm.daily_limit', 'm.warmup_status', 'm.warmup_target', 'm.warmup_increment', 'm.warmup_every_days',
                'm.warmup_started_at', 'm.warmup_last_step_date', 'm.warmup_note', 'p.name as provider'])
            ->map(fn ($r) => Rows::normalize($r, [], [], ['warmup_started_at', 'warmup_last_step_date']))->all();

        return ['counts' => (object) $counts, 'mailboxes' => $rows];
    }
}
