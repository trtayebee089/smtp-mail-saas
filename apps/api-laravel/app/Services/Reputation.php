<?php

namespace App\Services;

use App\Support\Actor;
use App\Support\ApiError;
use App\Support\Dns\ReputationLookup;
use App\Support\Dns\SystemReputationLookup;
use App\Support\Rows;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;
use WeakMap;

/**
 * Reputation monitoring: DNS blocklists (IP + domain) and PTR / forward-confirmed reverse DNS for sending IPs.
 * Port of apps/api/src/services/reputation.ts.
 *
 * Read-only DNS lookups. Return codes are interpreted per list; "refused" answers (e.g. Spamhaus via a
 * public resolver) are reported as errors, never as clean or listed.
 * A NEW domain listing can auto-pause that domain's mailboxes, and a NEW listing of a named sending IP pauses
 * that IP on the mail server (REPUTATION_AUTO_PAUSE); delisting never auto-resumes: an operator decides.
 */
final class Reputation
{
    private const HEALTH_TTL_SECONDS = 600;

    private static ?ReputationLookup $shared = null;

    /** @var WeakMap<ReputationLookup, array<string, array{ok: bool, detail: string, at: float}>>|null */
    private static ?WeakMap $health = null;

    /** The resolver to ask. Tests bind 'reputation.lookup' to a fake so nothing leaves the machine. */
    public static function systemLookup(): ReputationLookup
    {
        if (app()->bound('reputation.lookup')) {
            return app('reputation.lookup');
        }

        return self::$shared ??= SystemReputationLookup::fromConfig();
    }

    private static function spamhausError(string $a): ?string
    {
        return str_starts_with($a, '127.255.255.') ? "Spamhaus refused the query ($a): use your own resolver or set SPAMHAUS_DQS_KEY" : null;
    }

    private static function dqsKey(): string
    {
        return (string) config('mailinfra.reputation.spamhaus_dqs_key');
    }

    /**
     * IP blocklists that are recorded but never acted on: a listing does not pause the sending IP, does not block
     * a resume and does not fail the go-live check. UCEPROTECT levels 2 and 3 list whole networks and providers,
     * not one sender (decision of 2026-12-25).
     */
    public const LOG_ONLY_IP_LISTS = ['dnsbl-2.uceprotect.net', 'dnsbl-3.uceprotect.net'];

    /**
     * IP blocklists that only raise an alert: a new listing is recorded and sent to the alert address, but it does
     * not pause the sending IP and does not block a resume. It still counts as "listed" on the Reputation page and
     * in the go-live check (decision of 2026-12-28: Barracuda pauses, SpamCop and PSBL only alert).
     */
    public const ALERT_ONLY_IP_LISTS = ['bl.spamcop.net', 'psbl.surriel.com'];

    /** Every list whose listing never pauses an IP and never blocks a resume. */
    public const NON_PAUSING_IP_LISTS = [...self::LOG_ONLY_IP_LISTS, ...self::ALERT_ONLY_IP_LISTS];

    /**
     * The blocklists for sending IPs. `test` is the list's always-listed entry, used to prove the list really
     * answers this resolver.
     *
     * @return list<array{name: string, test: string, zone: string}>
     */
    public static function ipLists(): array
    {
        $key = self::dqsKey();

        return [
            ['name' => 'zen.spamhaus.org', 'test' => '2.0.0.127', 'zone' => $key !== '' ? "$key.zen.dq.spamhaus.net" : 'zen.spamhaus.org'],
            // Alert only (ALERT_ONLY_IP_LISTS): SpamCop and PSBL. A listing sends an alert and never pauses the IP.
            ['name' => 'bl.spamcop.net', 'test' => '2.0.0.127', 'zone' => 'bl.spamcop.net'],
            ['name' => 'b.barracudacentral.org', 'test' => '2.0.0.127', 'zone' => 'b.barracudacentral.org'],
            ['name' => 'psbl.surriel.com', 'test' => '2.0.0.127', 'zone' => 'psbl.surriel.com'],
            // Log only (LOG_ONLY_IP_LISTS): a listing is recorded and never pauses the IP.
            ['name' => 'dnsbl-2.uceprotect.net', 'test' => '2.0.0.127', 'zone' => 'dnsbl-2.uceprotect.net'],
            ['name' => 'dnsbl-3.uceprotect.net', 'test' => '2.0.0.127', 'zone' => 'dnsbl-3.uceprotect.net'],
        ];
    }

    /** @return list<array{name: string, test: string, zone: string}> */
    public static function domainLists(): array
    {
        $key = self::dqsKey();

        return [
            ['name' => 'dbl.spamhaus.org', 'test' => 'dbltest.com', 'zone' => $key !== '' ? "$key.dbl.dq.spamhaus.net" : 'dbl.spamhaus.org'],
            ['name' => 'multi.surbl.org', 'test' => 'test.surbl.org', 'zone' => 'multi.surbl.org'],
        ];
    }

    /**
     * What a list's answer means.
     *
     * @param  list<string>  $ans
     * @return array{status: 'listed'|'clean'|'error', detail: string}
     */
    public static function interpret(string $list, array $ans): array
    {
        $clean = ['status' => 'clean', 'detail' => 'not listed'];
        $simple = fn (string $label) => $ans ? ['status' => 'listed', 'detail' => "$label: ".implode(', ', $ans)] : $clean;
        switch ($list) {
            case 'zen.spamhaus.org':
                foreach ($ans as $a) {
                    if ($err = self::spamhausError($a)) {
                        return ['status' => 'error', 'detail' => $err];
                    }
                }
                $listed = array_values(array_filter($ans, fn ($a) => preg_match('/^127\.0\.0\.(2|3|4|5|6|7|9|10|11)$/D', $a)));

                return $listed ? ['status' => 'listed', 'detail' => 'Spamhaus ZEN '.implode(', ', $listed).' (SBL/CSS/XBL/PBL)'] : $clean;
            case 'bl.spamcop.net':
                return $simple('SpamCop');
            case 'b.barracudacentral.org':
                return $simple('Barracuda BRBL');
            case 'psbl.surriel.com':
                return $simple('PSBL');
            case 'dnsbl-2.uceprotect.net':
                return $simple('UCEPROTECT level 2 (network)');
            case 'dnsbl-3.uceprotect.net':
                return $simple('UCEPROTECT level 3 (provider)');
            case 'dbl.spamhaus.org':
                foreach ($ans as $a) {
                    if ($err = self::spamhausError($a)) {
                        return ['status' => 'error', 'detail' => $err];
                    }
                }
                if (in_array('127.0.1.255', $ans, true)) {
                    return ['status' => 'error', 'detail' => 'Spamhaus DBL: invalid query'];
                }
                $listed = array_values(array_filter($ans, fn ($a) => preg_match('/^127\.0\.1\.\d+$/D', $a)));

                return $listed ? ['status' => 'listed', 'detail' => 'Spamhaus DBL '.implode(', ', $listed)] : $clean;
            case 'multi.surbl.org':
                if (in_array('127.0.0.1', $ans, true)) {
                    return ['status' => 'error', 'detail' => 'SURBL refused the query (access blocked from this resolver)'];
                }

                return $ans ? ['status' => 'listed', 'detail' => 'SURBL '.implode(', ', $ans)] : $clean;
        }

        return ['status' => 'error', 'detail' => "Unknown list $list"];
    }

    public static function reverseIp(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return implode('.', array_reverse(explode('.', $ip)));
        }
        throw ApiError::badRequest('Only IPv4 blocklist lookups are supported');
    }

    /**
     * A "clean" answer is only meaningful if the list actually answers our resolver. Some lists (notably Spamhaus
     * via public resolvers) return NXDOMAIN for everything, which would look clean. Each list's always-listed test
     * entry is queried first; if it does not come back listed, that list is reported as an error.
     * Cached for 10 minutes per lookup object.
     *
     * @param  array{name: string, test: string, zone: string}  $l
     * @return array{ok: bool, detail: string, at: float}
     */
    private static function listHealth(array $l, ReputationLookup $lookup): array
    {
        self::$health ??= new WeakMap;
        $m = self::$health[$lookup] ?? [];
        $cached = $m[$l['name']] ?? null;
        if ($cached && microtime(true) - $cached['at'] < self::HEALTH_TTL_SECONDS) {
            return $cached;
        }
        try {
            $r = self::interpret($l['name'], $lookup->a("{$l['test']}.{$l['zone']}"));
            $res = $r['status'] === 'listed'
                ? ['ok' => true, 'detail' => '', 'at' => microtime(true)]
                : ['ok' => false, 'at' => microtime(true), 'detail' => $r['status'] === 'error' ? $r['detail']
                    : "{$l['name']} is not answering from this resolver (its test entry is not listed), so a clean result would be meaningless. Set DNSBL_RESOLVERS to your own recursive resolver"
                      .(str_contains($l['name'], 'spamhaus') ? ' or SPAMHAUS_DQS_KEY' : '').'.'];
        } catch (Throwable $e) {
            $res = ['ok' => false, 'detail' => "{$l['name']} test lookup failed: {$e->getMessage()}", 'at' => microtime(true)];
        }
        $m[$l['name']] = $res;
        self::$health[$lookup] = $m;

        return $res;
    }

    /**
     * @param  'ip'|'domain'  $type
     * @return list<array{list: string, status: 'listed'|'clean'|'error', detail: string}>
     */
    public static function checkTarget(string $type, string $target, ReputationLookup $lookup): array
    {
        $lists = $type === 'ip' ? self::ipLists() : self::domainLists();
        $key = $type === 'ip' ? self::reverseIp($target) : strtolower($target);
        $out = [];
        foreach ($lists as $l) {
            $h = self::listHealth($l, $lookup);
            if (! $h['ok']) {
                $out[] = ['list' => $l['name'], 'status' => 'error', 'detail' => $h['detail']];

                continue;
            }
            try {
                $out[] = ['list' => $l['name'], ...self::interpret($l['name'], $lookup->a("$key.{$l['zone']}"))];
            } catch (Throwable $e) {
                $out[] = ['list' => $l['name'], 'status' => 'error', 'detail' => "Lookup failed: {$e->getMessage()}"];
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function quiet(callable $fn): array
    {
        try {
            return array_values($fn());
        } catch (Throwable) {
            return [];
        }
    }

    private static function hostname(string $n): string
    {
        return preg_replace('/\.$/', '', strtolower($n));
    }

    /**
     * PTR + forward-confirmed reverse DNS (FCrDNS): the PTR name must resolve back to the same IP.
     *
     * @return array{names: list<string>, fcrdns: bool, matchesExpected: ?bool}
     */
    public static function checkPtr(string $ip, ReputationLookup $lookup, ?string $expected = null): array
    {
        $names = array_map(self::hostname(...), self::quiet(fn () => $lookup->reverse($ip)));
        $fcrdns = false;
        foreach ($names as $n) {
            if (in_array($ip, self::quiet(fn () => $lookup->a($n)), true)) {
                $fcrdns = true;
            }
        }
        $matches = $expected !== null && $expected !== '' ? in_array(self::hostname($expected), $names, true) : null;

        return ['names' => $names, 'fcrdns' => $fcrdns, 'matchesExpected' => $matches];
    }

    /**
     * Saves the latest result per list and returns what changed since the last check.
     *
     * @param  list<array{list: string, status: string, detail: string}>  $results
     * @return list<array{list: string, event: 'listed'|'delisted', detail: string}>
     */
    private static function record(string $orgId, string $type, string $target, array $results): array
    {
        $transitions = [];
        foreach ($results as $r) {
            $key = ['org_id' => $orgId, 'target_type' => $type, 'target' => $target, 'list' => $r['list']];
            $prev = DB::table('reputation_checks')->where($key)->value('status');
            DB::table('reputation_checks')->upsert(
                [[...$key, 'status' => $r['status'], 'response' => $r['detail'], 'checked_at' => now()]],
                ['org_id', 'target_type', 'target', 'list'], ['status', 'response', 'checked_at'],
            );
            if ($r['status'] === 'listed' && $prev !== 'listed') {
                $transitions[] = ['list' => $r['list'], 'event' => 'listed', 'detail' => $r['detail']];
            }
            if ($r['status'] === 'clean' && $prev === 'listed') {
                $transitions[] = ['list' => $r['list'], 'event' => 'delisted', 'detail' => $r['detail']];
            }
        }

        return $transitions;
    }

    private static function event(string $orgId, string $type, string $target, array $t, string $action): void
    {
        DB::table('reputation_events')->insert([
            'org_id' => $orgId, 'target_type' => $type, 'target' => $target, 'list' => $t['list'], 'event' => $t['event'],
            'response' => $t['detail'], 'action_taken' => $action,
        ]);
    }

    /** @return array{target: string, results: list<array<string, string>>, transitions: list<array<string, string>>} */
    public static function checkDomainReputation(string $orgId, string $domainId, ?ReputationLookup $lookup = null): array
    {
        $lookup ??= self::systemLookup();
        $d = DB::table('domains')->where('id', $domainId)->where('org_id', $orgId)->first(['id', 'name']);
        if (! $d) {
            throw ApiError::notFound('Domain');
        }
        $results = self::checkTarget('domain', $d->name, $lookup);
        $transitions = self::record($orgId, 'domain', $d->name, $results);
        foreach ($transitions as $t) {
            $action = null;
            if ($t['event'] === 'listed' && config('mailinfra.reputation.auto_pause')) {
                DB::transaction(function () use ($orgId, $d, $t, &$action) {
                    $paused = DB::table('mailboxes')->where('domain_id', $d->id)->where('status', '<>', 'disabled')->where('sending_status', '<>', 'paused')
                        ->update([
                            'sending_status' => 'paused',
                            'status' => DB::raw("CASE WHEN status='active' THEN 'paused' ELSE status END"),
                            'paused_reason' => "Domain listed on {$t['list']}: investigate and request delisting before resuming",
                            'updated_at' => now(),
                        ]);
                    DB::update("UPDATE domains SET status = CASE WHEN status='suspended' THEN status ELSE 'warning' END,
                                  notes = CONCAT(COALESCE(notes,''), ?), updated_at = ? WHERE id = ?",
                        ["\n[".now('UTC')->format('Y-m-d')."] Listed on {$t['list']}", now(), $d->id]);
                    $action = "paused $paused mailbox(es)";
                    Audit::log(Actor::system($orgId), 'reputation.auto_pause', ['type' => 'domain', 'id' => $d->id], ['list' => $t['list'], 'paused' => $paused]);
                });
            }
            self::event($orgId, 'domain', $d->name, $t, $action ?? ($t['event'] === 'delisted' ? 'none (resume manually)' : 'alert only'));
        }

        return ['target' => $d->name, 'results' => $results, 'transitions' => $transitions];
    }

    /** @return array{target: string, results: list<array<string, string>>, ptr: array<string, mixed>, transitions: list<array<string, string>>} */
    public static function checkIpReputation(string $orgId, string $ipId, ?ReputationLookup $lookup = null): array
    {
        $lookup ??= self::systemLookup();
        $ip = DB::table('sending_ips')->where('id', $ipId)->where('org_id', $orgId)->first(['id', 'ip', 'expected_ptr', 'provider_id']);
        if (! $ip) {
            throw ApiError::notFound('Sending IP');
        }
        $results = self::checkTarget('ip', $ip->ip, $lookup);
        $ptr = self::checkPtr($ip->ip, $lookup, $ip->expected_ptr);
        DB::table('sending_ips')->where('id', $ipId)->update([
            'ptr_actual' => json_encode($ptr['names'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'fcrdns_ok' => $ptr['fcrdns'], 'last_checked_at' => now(),
        ]);
        $transitions = self::record($orgId, 'ip', $ip->ip, $results);
        // Lists that only alert: one message for all of this check's new listings, and the IP keeps sending.
        $alertLists = array_values(array_map(fn ($t) => $t['list'], array_filter($transitions, fn ($t) => $t['event'] === 'listed' && in_array($t['list'], self::ALERT_ONLY_IP_LISTS, true))));
        $alerted = $alertLists ? Alerts::sendingIpListed($orgId, [
            'id' => $ipId, 'ip' => $ip->ip, 'listedOn' => $alertLists,
            'provider' => $ip->provider_id ? DB::table('providers')->where('id', $ip->provider_id)->value('name') : null,
        ]) : 'off';
        $alertAction = ['sent' => 'alert sent', 'off' => 'alert not sent: no alert address is set', 'failed' => 'alert could not be delivered'][$alerted].' (this list never pauses an IP)';
        foreach ($transitions as $t) {
            // A listed IP is paused where it is: its mail is never moved to another IP, and nothing un-pauses it.
            $action = in_array($t['list'], self::LOG_ONLY_IP_LISTS, true) ? 'logged only (this list never pauses an IP)'
                : (in_array($t['list'], self::ALERT_ONLY_IP_LISTS, true) ? ($t['event'] === 'listed' ? $alertAction : 'none')
                : ($t['event'] === 'listed' ? SendingIps::autoPauseListedIp($orgId, $ipId, $t['list']) : 'none (resume manually)'));
            self::event($orgId, 'ip', $ip->ip, $t, $action);
        }

        return ['target' => $ip->ip, 'results' => $results, 'ptr' => $ptr, 'transitions' => $transitions];
    }

    // ---------------- CRUD + read models ----------------

    /**
     * An IP to monitor (blocklists and PTR only). Without a name it is never used for sending.
     *
     * @param  array{ip: string, providerId?: ?string, expectedPtr?: ?string, notes?: ?string}  $input
     * @return array{id: string}
     */
    public static function addSendingIp(Actor $actor, array $input): array
    {
        if (filter_var($input['ip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw ApiError::badRequest('Enter an IPv4 address');
        }
        if (DB::table('sending_ips')->where('org_id', $actor->orgId)->where('ip', $input['ip'])->exists()) {
            throw ApiError::conflict('IP already registered');
        }
        $providerId = $input['providerId'] ?? null;
        if ($providerId !== null && ! DB::table('providers')->where('id', $providerId)->where('org_id', $actor->orgId)->exists()) {
            throw ApiError::notFound('Provider');
        }
        $id = (string) Str::uuid();
        DB::table('sending_ips')->insert([
            'id' => $id, 'org_id' => $actor->orgId, 'ip' => $input['ip'], 'provider_id' => $providerId,
            'expected_ptr' => $input['expectedPtr'] ?? null, 'notes' => $input['notes'] ?? null,
        ]);
        Audit::log($actor, 'sending_ip.create', ['type' => 'sending_ip', 'id' => $id], ['ip' => $input['ip']]);

        return ['id' => $id];
    }

    /** Postgres wrote timestamps inside json_agg as "2026-12-22T10:00:00.123456+00:00". */
    private static function pgJsonTime(mixed $value): ?string
    {
        return $value === null ? null : Carbon::parse($value, 'UTC')->utc()->format('Y-m-d\TH:i:s.uP');
    }

    /** @return array<string, mixed> */
    public static function reputationOverview(string $orgId): array
    {
        $checks = ['ip' => [], 'domain' => []];
        foreach (DB::table('reputation_checks')->where('org_id', $orgId)->orderBy('list')->get(['target_type', 'target', 'list', 'status', 'response', 'checked_at']) as $c) {
            $row = ['list' => $c->list, 'status' => $c->status, 'response' => $c->response];
            if ($c->target_type === 'domain') {
                $row['checked_at'] = self::pgJsonTime($c->checked_at);
            } else {
                $row['logOnly'] = in_array($c->list, self::LOG_ONLY_IP_LISTS, true);
                $row['alertOnly'] = in_array($c->list, self::ALERT_ONLY_IP_LISTS, true);
            }
            $checks[$c->target_type][strtolower($c->target)][] = $row;
        }
        $ips = DB::table('sending_ips as s')->leftJoin('providers as p', 'p.id', '=', 's.provider_id')->where('s.org_id', $orgId)
            ->orderByRaw('INET_ATON(s.ip)')->orderBy('s.ip')
            ->get(['s.id', 's.ip', 's.expected_ptr', 's.ptr_actual', 's.fcrdns_ok', 's.last_checked_at', 's.notes', 'p.name as provider'])
            ->map(fn ($r) => [...Rows::normalize($r, ['ptr_actual' => null], ['fcrdns_ok'], ['last_checked_at']), 'checks' => $checks['ip'][$r->ip] ?? []])->all();
        $domains = DB::table('domains')->where('org_id', $orgId)->orderBy('name')->limit(2000)->get(['id', 'name', 'status'])
            ->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'status' => $r->status, 'checks' => $checks['domain'][strtolower($r->name)] ?? []])->all();
        $events = DB::table('reputation_events')->where('org_id', $orgId)->orderByDesc('created_at')->orderByDesc('id')->limit(50)->get()
            ->map(fn ($r) => [...Rows::normalize($r, [], [], ['created_at']), 'id' => (int) $r->id])->all();
        $has = fn (array $rows, string $status) => count(array_filter($rows, fn ($x) => in_array($status, array_column($x['checks'], 'status'), true)));

        return [
            'ips' => $ips, 'domains' => $domains, 'events' => $events,
            'summary' => [
                'domainsListed' => $has($domains, 'listed'),
                'ipsListed' => count(array_filter($ips, fn ($x) => (bool) array_filter($x['checks'], fn ($c) => $c['status'] === 'listed' && ! $c['logOnly']))),
                'errors' => $has([...$domains, ...$ips], 'error'),
                'unchecked' => count(array_filter($domains, fn ($d) => ! $d['checks'])),
            ],
            'note' => self::dqsKey() !== '' || config('mailinfra.reputation.dnsbl_resolvers') ? null
                : 'Spamhaus answers public resolvers with a refusal; set DNSBL_RESOLVERS to your own resolver or SPAMHAUS_DQS_KEY for valid Spamhaus results.',
        ];
    }
}
