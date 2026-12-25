<?php

namespace App\Services;

use App\Support\Rows;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Port of apps/api/src/services/readiness.ts: the go-live checklist for the pilot. Every item is computed from
 * real records and configuration. Nothing here is assumed or sampled, and an item we cannot measure is reported
 * as such, never as passing.
 *
 * fail = the pilot cannot run or its results would be meaningless; warn = it can run but something important is
 * missing; pass = done. `ready` means no failing item.
 *
 * One thing is measured differently from the Node API. BullMQ could count the workers attached to the send
 * queue; Laravel's queue has no such list. Instead a small job (App\Jobs\WorkerHeartbeat) is queued every minute
 * and writes the time it ran. "A worker is running" means that job ran within the last 5 minutes.
 */
final class Readiness
{
    public const HEARTBEAT_KEY = 'mailinfra:worker-heartbeat';

    public const HEARTBEAT_MAX_AGE_SECONDS = 300;

    private static function defaultHttpStatus(string $url): int
    {
        return Http::timeout(6)->withoutRedirecting()->get($url)->status();
    }

    /** 1 when a queue worker ran the heartbeat job in the last 5 minutes, otherwise 0. Throws when the cache is unreachable. */
    public static function sendWorkers(): int
    {
        $at = Cache::get(self::HEARTBEAT_KEY);

        return is_numeric($at) && now()->getTimestamp() - (int) $at <= self::HEARTBEAT_MAX_AGE_SECONDS ? 1 : 0;
    }

    private static function pct(float $n): string
    {
        return number_format($n * 100, 0, '.', '').'%';
    }

    private static function isLocal(string $host): bool
    {
        return (bool) preg_match('/^(localhost|127\.|10\.|192\.168\.|\[::1\])/', $host) || str_ends_with($host, '.localhost') || str_ends_with($host, '.test');
    }

    /**
     * @param  array{httpStatus?: callable(string): int, sendWorkers?: callable(): int, publicBaseUrl?: string}  $deps
     *                                                                                                                  httpStatus: HTTP GET used for the public-endpoint probes (returns the status code, or throws);
     *                                                                                                                  sendWorkers: whether a queue worker is running (tests); publicBaseUrl: overrides PUBLIC_BASE_URL (tests).
     * @return array{ready: bool, counts: array{pass: int, warn: int, fail: int}, groups: list<array<string, mixed>>, checkedAt: string}
     */
    public static function goLiveReadiness(string $orgId, array $deps = []): array
    {
        $httpStatus = $deps['httpStatus'] ?? self::defaultHttpStatus(...);
        $sendWorkers = $deps['sendWorkers'] ?? self::sendWorkers(...);
        $groups = [];
        $sum = fn (array $cs, string $k) => array_sum(array_column($cs, $k));

        // ---------- Public endpoints (unsubscribe links in every message point here) ----------
        $items = [];
        $publicUrl = (string) ($deps['publicBaseUrl'] ?? config('mailinfra.public_base_url'));
        $u = parse_url($publicUrl) ?: [];
        $host = strtolower((string) ($u['host'] ?? ''));
        if (($u['scheme'] ?? '') !== 'https' || $host === '' || self::isLocal($host)) {
            $items[] = ['id' => 'public_url', 'label' => 'Public HTTPS base URL', 'status' => 'fail',
                'detail' => "PUBLIC_BASE_URL is $publicUrl. Unsubscribe links in real mail would not work for recipients. Deploy the public host (docs/DEPLOY_PANEL.md) and set an https URL."];
        } else {
            $origin = "https://$host".(isset($u['port']) ? ":{$u['port']}" : '');
            $live = null;
            $admin = null;
            $err = '';
            try {
                $live = $httpStatus("$origin/health/live");
            } catch (Throwable $e) {
                $err = $e->getMessage();
            }
            try {
                $admin = $httpStatus("$origin/api/auth/me");
            } catch (Throwable) { /* unreachable is fine for the admin probe */
            }
            $items[] = ['id' => 'public_url', 'label' => 'Public HTTPS base URL', 'status' => $live === 200 ? 'pass' : 'fail',
                'detail' => $live === 200 ? "$publicUrl answers over HTTPS." : "$publicUrl/health/live did not answer 200 (".($live ?? $err).'). Unsubscribe links would fail.'];
            $exposed = $admin === 401 || $admin === 403;
            $items[] = ['id' => 'public_admin_hidden', 'label' => 'Admin API not exposed on the public host', 'status' => $exposed ? 'warn' : 'pass',
                'detail' => $exposed ? 'The panel API answers on the public unsubscribe host. Restrict that host to /u/* and /health/* (see the Caddyfile).' : 'Only public routes answer on the unsubscribe host.'];
        }
        $secretOk = strlen((string) config('mailinfra.unsubscribe_secret')) >= 32;
        $items[] = ['id' => 'unsub_secret', 'label' => 'Unsubscribe token secret', 'status' => $secretOk ? 'pass' : 'fail',
            'detail' => $secretOk ? 'Set (tokens are HMAC-signed).' : 'UNSUBSCRIBE_SECRET is missing or shorter than 32 characters.'];
        $groups[] = ['id' => 'public', 'label' => 'Public endpoints', 'items' => $items];

        // ---------- Mailboxes and cohorts ----------
        $cohorts = array_map(function ($r) {
            $c = Rows::normalize($r, ['server_check' => null]);
            foreach (['total', 'active', 'auth_ok', 'auth_tested', 'warming'] as $k) {
                $c[$k] = (int) $c[$k];
            }

            return $c;
        }, DB::select(
            "SELECT p.id, p.name, p.kind, p.enabled, p.server_check, p.server_checked_at,
               COALESCE(SUM(m.status <> 'disabled'), 0) AS total,
               COALESCE(SUM(m.status = 'active'), 0) AS active,
               COALESCE(SUM(m.status <> 'disabled' AND m.auth_status = 'ok'), 0) AS auth_ok,
               COALESCE(SUM(m.status <> 'disabled' AND m.auth_status <> 'unknown'), 0) AS auth_tested,
               COALESCE(SUM(m.status = 'active' AND m.warmup_status IN ('ramping','held','complete')), 0) AS warming
             FROM providers p LEFT JOIN mailboxes m ON m.provider_id = p.id WHERE p.org_id = ?
             GROUP BY p.id ORDER BY p.created_at", [$orgId]));
        $existing = array_values(array_filter($cohorts, fn ($c) => in_array($c['kind'], ['maildoso', 'manual'], true)));
        $own = array_values(array_filter($cohorts, fn ($c) => $c['kind'] === 'dovecot_sql'));
        $names = fn (array $cs) => implode(', ', array_column($cs, 'name'));

        $items = [];
        $min = (int) config('mailinfra.pilot.min_auth_sample');
        $minAuth = (float) config('mailinfra.pilot.min_auth_success');
        $ex = $sum($existing, 'active');
        $items[] = ['id' => 'cohort_existing', 'label' => 'Existing (Maildoso) cohort imported and active', 'status' => $ex >= $min ? 'pass' : ($sum($existing, 'total') ? 'warn' : 'fail'),
            'detail' => $existing ? "$ex active of {$sum($existing, 'total')} mailboxes in {$names($existing)} (pilot minimum $min)." : 'No Maildoso or manual provider yet. Import the existing mailboxes with their credentials.',
            'action' => ['label' => 'Import mailboxes', 'href' => '/mailboxes']];
        $ow = $sum($own, 'active');
        $items[] = ['id' => 'cohort_own', 'label' => 'Own-infrastructure cohort provisioned and active', 'status' => $ow >= $min ? 'pass' : ($own ? 'warn' : 'fail'),
            'detail' => $own ? "$ow active of {$sum($own, 'total')} mailboxes on {$names($own)} (pilot minimum $min)." : 'No self-hosted provider yet. The pilot compares Maildoso against our own mail server.',
            'action' => ['label' => $own ? 'Provision' : 'Add provider', 'href' => $own ? '/provisioning' : '/providers']];
        $tested = $sum($cohorts, 'auth_tested');
        $ok = $sum($cohorts, 'auth_ok');
        $items[] = ['id' => 'auth', 'label' => 'SMTP login verified', 'status' => ! $tested ? 'fail' : ($ok / $tested >= $minAuth ? 'pass' : 'warn'),
            'detail' => $tested ? "$ok of $tested tested mailboxes log in (".self::pct($ok / $tested).'; target '.self::pct($minAuth).').' : 'No mailbox has been tested yet.',
            'action' => ['label' => 'Mailboxes', 'href' => '/mailboxes']];
        if ($own) {
            $w = $sum($own, 'warming');
            $items[] = ['id' => 'warmup', 'label' => 'Warm-up ramp on new mailboxes', 'status' => $ow && $w >= $ow ? 'pass' : 'warn',
                'detail' => $ow ? "$w of $ow active own-infrastructure mailboxes have a ramp. New mailboxes and new IPs should start low and rise with measured health." : 'No active own-infrastructure mailboxes yet.',
                'action' => ['label' => 'Warm-up', 'href' => '/golive#warmup']];
        }
        $groups[] = ['id' => 'cohorts', 'label' => 'Mailboxes and cohorts', 'items' => $items];

        // ---------- Own mail server ----------
        if ($own) {
            $items = [];
            foreach ($own as $p) {
                $r = is_array($p['server_check']) ? $p['server_check'] : null;
                $ageDays = $p['server_checked_at'] ? (Carbon::now('UTC')->getTimestampMs() - Carbon::parse($p['server_checked_at'], 'UTC')->getTimestampMs()) / 86400000 : null;
                $failing = $r ? array_map(fn ($c) => $c['label'] ?? '', array_values(array_filter($r['checks'] ?? [], fn ($c) => ($c['status'] ?? null) === 'fail'))) : [];
                $ready = $r && ! empty($r['ready']);
                $old = $ageDays !== null && $ageDays > 7;
                $items[] = ['id' => "mta_{$p['id']}", 'label' => "Server check: {$p['name']}",
                    'status' => ! $ready ? 'fail' : ($old ? 'warn' : 'pass'),
                    'detail' => ! $r ? 'Never run. It confirms the server is not an open relay and that TLS and reverse DNS are right.'
                        : (! $ready ? 'Not ready: '.implode('; ', $failing).'.' : ($old ? 'Passed '.floor($ageDays).' days ago; re-run after any change.' : 'Passed in the last 7 days.')),
                    'action' => ['label' => 'Providers', 'href' => '/providers']];
            }
            $ips = DB::table('sending_ips')->where('org_id', $orgId)->get(['ip', 'fcrdns_ok'])->all();
            $allOk = $ips && ! array_filter($ips, fn ($i) => $i->fcrdns_ok === null || ! $i->fcrdns_ok);
            $items[] = ['id' => 'ptr', 'label' => 'Sending IPs have forward-confirmed reverse DNS',
                'status' => $allOk ? 'pass' : 'fail',
                'detail' => ! $ips ? 'No sending IP recorded. Add the mail server IP(s) so PTR and blocklists are monitored.'
                    : implode(' · ', array_map(fn ($i) => "{$i->ip}: ".($i->fcrdns_ok === null ? 'not checked' : ($i->fcrdns_ok ? 'ok' : 'failing')), $ips)),
                'action' => ['label' => 'Reputation', 'href' => '/reputation']];
            $groups[] = ['id' => 'mta', 'label' => 'Own mail server', 'items' => $items];
        }

        // ---------- DNS and reputation ----------
        $items = [];
        $minReadiness = config('mailinfra.pilot.min_readiness');
        $d = DB::selectOne(
            "SELECT count(*) AS n, COALESCE(SUM(d.status = 'active'), 0) AS ready, ROUND(AVG(d.readiness_score)) AS score
             FROM domains d WHERE d.org_id = ? AND EXISTS (SELECT 1 FROM mailboxes m WHERE m.domain_id = d.id AND m.status <> 'disabled')", [$orgId]);
        $dn = (int) $d->n;
        $dReady = (int) $d->ready;
        $score = $d->score === null ? null : (int) $d->score;
        $items[] = ['id' => 'dns', 'label' => 'Sending domains pass DNS checks', 'status' => ! $dn ? 'fail' : ($dReady === $dn ? 'pass' : (($score ?? 0) >= $minReadiness ? 'warn' : 'fail')),
            'detail' => $dn ? "$dReady of $dn domains with mailboxes are ready; average readiness ".($score ?? '—')."/100 (minimum $minReadiness)." : 'No domains with mailboxes yet.',
            'action' => ['label' => 'Domains', 'href' => '/domains']];
        $rep = DB::selectOne(
            "SELECT COALESCE(SUM(status = 'listed' AND list NOT IN ('dnsbl-2.uceprotect.net', 'dnsbl-3.uceprotect.net')), 0) AS listed, COALESCE(SUM(status = 'error' AND LOWER(list) LIKE '%spamhaus%'), 0) AS sh_err, count(*) AS n
             FROM reputation_checks WHERE org_id = ?", [$orgId]);
        $listed = (int) $rep->listed;
        $items[] = ['id' => 'blocklists', 'label' => 'Not on any blocklist', 'status' => ! (int) $rep->n ? 'warn' : ($listed ? 'fail' : 'pass'),
            'detail' => ! (int) $rep->n ? 'Blocklist checks have not run yet.' : ($listed ? "$listed active listing(s). Fix and request delisting before sending." : 'No listings on the lists that answered.'),
            'action' => ['label' => 'Reputation', 'href' => '/reputation']];
        $dqs = (string) config('mailinfra.reputation.spamhaus_dqs_key');
        $resolvers = (array) config('mailinfra.reputation.dnsbl_resolvers');
        $shErr = (int) $rep->sh_err > 0;
        $items[] = ['id' => 'spamhaus', 'label' => 'Spamhaus results are trustworthy', 'status' => $dqs !== '' || $resolvers ? ($shErr ? 'warn' : 'pass') : 'warn',
            'detail' => $dqs !== '' ? 'Using a Spamhaus DQS key.' : ($resolvers ? 'Using DNSBL_RESOLVERS '.implode(', ', $resolvers).($shErr ? ', but Spamhaus did not answer from it' : '').'.'
                : 'Public resolvers are refused by Spamhaus, so its lists report "error". Set SPAMHAUS_DQS_KEY (free) or DNSBL_RESOLVERS.')];
        $groups[] = ['id' => 'dns', 'label' => 'DNS and reputation', 'items' => $items];

        // ---------- Measurement ----------
        $items = [];
        $seeds = DB::table('seed_inboxes')->where('org_id', $orgId)->where('enabled', true)->get(['provider_label', 'last_checked_at', 'last_error'])->all();
        $healthy = array_values(array_filter($seeds, fn ($s) => $s->last_checked_at && ! $s->last_error));
        $labels = array_values(array_unique(array_map(fn ($s) => $s->provider_label, $healthy)));
        $items[] = ['id' => 'seeds', 'label' => 'Seed inboxes across major providers', 'status' => count($healthy) >= 3 && count($labels) >= 2 ? 'pass' : ($healthy ? 'warn' : 'fail'),
            'detail' => $seeds ? count($healthy).' of '.count($seeds).' seeds connected, covering '.(implode(', ', $labels) ?: 'none').'. Aim for at least Gmail and Outlook, several each.'
                : 'No seed inboxes. Placement (inbox vs spam) cannot be measured without them.',
            'action' => ['label' => 'Pilot', 'href' => '/pilot']];
        $ib = DB::table('inbound_reports')->where('org_id', $orgId)->count();
        $polling = (bool) config('mailinfra.bounce.polling_enabled');
        $items[] = ['id' => 'bounces', 'label' => 'Bounce and complaint processing', 'status' => $polling || $ib ? 'pass' : 'warn',
            'detail' => $polling ? 'IMAP bounce polling every '.config('mailinfra.bounce.poll_minutes').' min'.($ib ? "; $ib reports processed" : '').'.'
                : ($ib ? "$ib reports ingested via the API." : 'BOUNCE_POLLING_ENABLED is off and no reports have been ingested, so bounce rates would read as zero.')];
        $sup = DB::table('suppressions')->where('org_id', $orgId)->count();
        $items[] = ['id' => 'suppressions', 'label' => 'Existing opt-outs imported', 'status' => $sup ? 'pass' : 'warn',
            'detail' => $sup ? "$sup suppressed addresses." : 'The suppression list is empty. Import unsubscribes and bounces from the current sequencer before the first send.',
            'action' => ['label' => 'Suppressions', 'href' => '/suppressions']];
        $groups[] = ['id' => 'measurement', 'label' => 'Measurement', 'items' => $items];

        // ---------- Operations ----------
        $items = [];
        $workers = null;
        try {
            $workers = (int) $sendWorkers();
        } catch (Throwable) { /* cache or queue backend down */
        }
        $items[] = ['id' => 'worker', 'label' => 'Background worker running', 'status' => $workers ? 'pass' : 'fail',
            'detail' => $workers === null ? 'Could not read the worker heartbeat.'
                : ($workers ? 'A queue worker ran a job in the last 5 minutes.'
                    : 'No queue worker has run a job in the last 5 minutes: nothing will be sent, tested or checked. Start `php artisan queue:work` and `php artisan schedule:work`.')];
        $recipients = count((array) config('mailinfra.authorized_test_recipients'));
        $items[] = ['id' => 'test_recipients', 'label' => 'Authorized test recipients', 'status' => $recipients ? 'pass' : 'warn',
            'detail' => $recipients ? "$recipients address(es) may receive test sends." : 'AUTHORIZED_TEST_RECIPIENTS is empty, so test sends are refused.'];
        $prod = app()->environment('production');
        $items[] = ['id' => 'prod_mode', 'label' => 'Production mode', 'status' => $prod ? 'pass' : 'warn',
            'detail' => $prod ? 'APP_ENV=production (strict TLS, https-only links).' : 'Running in development mode. Production enforces https links and refuses invalid certificates.'];
        $groups[] = ['id' => 'ops', 'label' => 'Operations', 'items' => $items];

        $all = array_merge(...array_column($groups, 'items'));
        $count = fn (string $s) => count(array_filter($all, fn ($i) => $i['status'] === $s));

        return [
            'ready' => $count('fail') === 0,
            'counts' => ['pass' => $count('pass'), 'warn' => $count('warn'), 'fail' => $count('fail')],
            'groups' => $groups, 'checkedAt' => Rows::iso(Carbon::now('UTC')),
        ];
    }
}
