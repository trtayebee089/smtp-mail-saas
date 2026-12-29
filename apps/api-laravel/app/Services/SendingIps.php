<?php

namespace App\Services;

use App\Providers\Mail\Registry;
use App\Support\Actor;
use App\Support\ApiError;
use App\Support\Rows;
use App\Support\Validation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sending IPs of our own mail server, and which domain sends from which IP.
 * Port of apps/api/src/services/sendingIps.ts.
 *
 * Rules (deliberate, see docs/mailserver/DEPLOY.md "Several IPs"):
 * - A domain is bound to a small FIXED pool of IPs (1 to MAX_POOL, the mail server's pool size), chosen when its
 *   first mailbox is created: the active IPs with the fewest domains.
 * - Inside the pool each mailbox always leaves through the same IP (a stable hash of its address, on the mail server).
 *   There is no per-message rotation.
 * - The pool is sticky. Nothing changes it automatically, not a blocklist listing, not a limit.
 * - A blocklisted IP is PAUSED: mail of the mailboxes on it waits in the queue. It is not re-routed to the other
 *   IPs of the pool, no spare IP is swapped in, and it is never un-paused automatically.
 * - Only the platform owner changes a domain's pool, with a reason that is audited. A domain that is itself on a
 *   blocklist cannot be changed: moving listed senders to clean IPs is how filters get evaded.
 */
final class SendingIps
{
    public const MAX_POOL = 4;

    public const TRANSPORT_RE = '/^[a-z][a-z0-9_-]{0,19}$/D';

    private const RESERVED = ['smtp', 'lmtp', 'local', 'virtual', 'relay', 'submission', 'error', 'retry', 'discard'];

    /** @return array<string, mixed> normalised providers row */
    private static function ownProvider(string $orgId, string $providerId): array
    {
        $p = Registry::load($providerId, $orgId);
        if ($p['kind'] !== 'dovecot_sql') {
            throw ApiError::badRequest('Sending IPs apply to our own mail servers (Self-hosted Postfix + Dovecot) only');
        }

        return $p;
    }

    private static function isIpv4(mixed $ip): bool
    {
        return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
    }

    private static function hostname(string $value): string
    {
        return preg_replace('/\.$/', '', strtolower(trim($value)));
    }

    /**
     * Blocklists each IP is listed on right now, by IP address.
     *
     * @param  list<string>  $ips
     * @return array<string, list<string>>
     */
    private static function listedOn(string $orgId, array $ips, bool $actionableOnly = false): array
    {
        $out = [];
        if (! $ips) {
            return $out;
        }
        $rows = DB::table('reputation_checks')->where('org_id', $orgId)->where('target_type', 'ip')->where('status', 'listed')
            ->whereIn('target', $ips)->when($actionableOnly, fn ($q) => $q->whereNotIn('list', Reputation::NON_PAUSING_IP_LISTS))
            ->orderBy('list')->get(['target', 'list']);
        foreach ($rows as $r) {
            $out[$r->target][] = $r->list;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public static function listSendingIps(string $orgId, string $providerId): array
    {
        $p = self::ownProvider($orgId, $providerId);
        $rows = DB::table('sending_ips as s')->where('s.org_id', $orgId)->where('s.provider_id', $providerId)
            ->orderBy('s.created_at')
            ->selectRaw('s.id, s.ip, s.transport, s.expected_ptr, s.ptr_actual, s.fcrdns_ok, s.last_checked_at, s.active, s.notes, s.created_at,
                s.paused_at, s.paused_reason,
                (SELECT count(*) FROM domain_sending_ips x WHERE x.sending_ip_id = s.id) AS domain_count')
            ->get();
        $listed = self::listedOn($orgId, $rows->pluck('ip')->all());
        $ips = $rows->map(function ($row) use ($listed) {
            $r = Rows::normalize($row, ['ptr_actual' => null], ['fcrdns_ok', 'active'], ['last_checked_at', 'created_at', 'paused_at']);
            $r['domain_count'] = (int) $r['domain_count'];
            $r['listed_on'] = $listed[$r['ip']] ?? [];

            return $r;
        })->all();
        $unbound = DB::table('domains as d')->where('d.org_id', $orgId)->where('d.provider_id', $providerId)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('domain_sending_ips as x')->whereColumn('x.domain_id', 'd.id'))
            ->count();
        $usable = array_values(array_filter($ips, fn ($i) => ! empty($i['transport'])));

        return [
            'ips' => $ips,
            'poolSize' => (int) ($p['sending_pool_size'] ?? 1),
            'maxPoolSize' => self::MAX_POOL,
            'unboundDomains' => $unbound,
            // Paste on the mail server (docs/mailserver/DEPLOY.md). Inactive IPs stay listed: their domains still send through them.
            'env' => $usable
                ? 'SENDING_IPS="'.implode(' ', array_map(fn ($i) => "{$i['transport']}:{$i['ip']}:".($i['expected_ptr'] ?? 'SET-PTR-HOSTNAME'), $usable)).'"'
                : null,
            // TXT record for the provider's SPF include name, so every customer domain's `include:` covers all IPs.
            'spf' => $ips
                ? ['name' => $p['spf_include'] ?? null, 'value' => 'v=spf1 '.implode(' ', array_map(fn ($i) => "ip4:{$i['ip']}", $ips)).' -all']
                : null,
        ];
    }

    /**
     * @param  array{ip: string, transport: string, expectedPtr: string, notes?: ?string}  $input
     * @return array{id: string}
     */
    public static function addSendingIp(Actor $actor, string $providerId, array $input): array
    {
        self::ownProvider($actor->orgId, $providerId);
        if (! self::isIpv4($input['ip'])) {
            throw ApiError::badRequest('Enter a public IPv4 address');
        }
        $transport = strtolower(trim($input['transport']));
        if (! preg_match(self::TRANSPORT_RE, $transport) || in_array($transport, self::RESERVED, true)) {
            throw ApiError::badRequest('Name: start with a letter; letters, digits, - and _ only (for example ip1); not a Postfix service name');
        }
        $ptr = self::hostname($input['expectedPtr']);
        if (! Validation::isValidHostname($ptr)) {
            throw ApiError::badRequest('Enter the hostname this IP\'s reverse DNS (PTR) points to, for example mail2.example.com');
        }
        if (DB::table('sending_ips')->where('org_id', $actor->orgId)->where('ip', $input['ip'])->exists()) {
            throw ApiError::conflict('This IP is already registered');
        }
        if (DB::table('sending_ips')->where('provider_id', $providerId)->where('transport', $transport)->exists()) {
            throw ApiError::conflict("The name \"$transport\" is already used on this mail server");
        }
        $id = (string) Str::uuid();
        DB::table('sending_ips')->insert([
            'id' => $id, 'org_id' => $actor->orgId, 'ip' => $input['ip'], 'provider_id' => $providerId, 'transport' => $transport,
            'expected_ptr' => $ptr, 'notes' => $input['notes'] ?? null,
        ]);
        Audit::log($actor, 'sending_ip.create', ['type' => 'sending_ip', 'id' => $id],
            ['ip' => $input['ip'], 'transport' => $transport, 'expectedPtr' => $ptr, 'providerId' => $providerId]);

        return ['id' => $id];
    }

    /**
     * Deactivating an IP only stops NEW domains from being bound to it; domains already on it keep sending through it.
     *
     * @param  array{active?: ?bool, expectedPtr?: ?string, notes?: ?string}  $input  only the keys that were sent
     */
    public static function updateSendingIp(Actor $actor, string $id, array $input): void
    {
        if (! DB::table('sending_ips')->where('id', $id)->where('org_id', $actor->orgId)->exists()) {
            throw ApiError::notFound('Sending IP');
        }
        $set = [];
        $ptr = null;
        if (isset($input['expectedPtr'])) {
            $ptr = self::hostname($input['expectedPtr']);
            if (! Validation::isValidHostname($ptr)) {
                throw ApiError::badRequest('Enter a hostname');
            }
            $set['expected_ptr'] = $ptr;
        }
        if (isset($input['active'])) {
            $set['active'] = (bool) $input['active'];
        }
        if (array_key_exists('notes', $input)) {
            $set['notes'] = $input['notes'];
        }
        if ($set) {
            DB::table('sending_ips')->where('id', $id)->update($set);
        }
        Audit::log($actor, 'sending_ip.update', ['type' => 'sending_ip', 'id' => $id], [...$input, ...($ptr ? ['expectedPtr' => $ptr] : [])]);
    }

    /** @return list<array{id: string, transport: ?string, ip: string, paused: bool}> */
    private static function poolOf(string $domainId): array
    {
        return DB::table('domain_sending_ips as x')->join('sending_ips as s', 's.id', '=', 'x.sending_ip_id')
            ->where('x.domain_id', $domainId)->orderBy('x.position')
            ->get(['s.id', 's.transport', 's.ip', 's.paused_at'])
            ->map(fn ($m) => ['id' => $m->id, 'transport' => $m->transport, 'ip' => $m->ip, 'paused' => $m->paused_at !== null])->all();
    }

    /**
     * @param  list<array{transport: ?string}>  $pool
     * @return list<string>
     */
    private static function names(array $pool): array
    {
        return array_values(array_filter(array_column($pool, 'transport'), fn ($t) => $t !== null && $t !== ''));
    }

    /**
     * The transports a domain's mail leaves through, binding the domain to the least-loaded active IPs (as many as
     * the mail server's pool size) if it has none yet. Called by provisioning before a mailbox is created on our own
     * mail server. Returns no transports when the mail server has no named IPs (single-IP setup: its default
     * address is used).
     *
     * @return array{transports: list<string>, ips: list<string>, newlyBound: bool}
     */
    public static function bindDomainSendingIps(string $domainId, string $providerId): array
    {
        $cur = self::poolOf($domainId);
        if ($cur) {
            return ['transports' => self::names($cur), 'ips' => array_column($cur, 'ip'), 'newlyBound' => false];
        }

        return DB::transaction(function () use ($domainId, $providerId) {
            // Lock the domain row so two concurrent jobs for the same domain bind it once.
            $d = DB::table('domains')->where('id', $domainId)->lockForUpdate()->first(['org_id']);
            if (! $d) {
                throw ApiError::notFound('Domain');
            }
            $again = self::poolOf($domainId);
            if ($again) {
                return ['transports' => self::names($again), 'ips' => array_column($again, 'ip'), 'newlyBound' => false];
            }
            $size = (int) (DB::table('providers')->where('id', $providerId)->value('sending_pool_size') ?? 1);
            $pick = DB::table('sending_ips as s')
                ->where('s.org_id', $d->org_id)->where('s.provider_id', $providerId)->where('s.active', true)
                ->whereNull('s.paused_at')->whereNotNull('s.transport')
                ->orderByRaw('(SELECT count(*) FROM domain_sending_ips x WHERE x.sending_ip_id = s.id)')->orderBy('s.created_at')
                ->limit(min(max($size, 1), self::MAX_POOL))
                ->get(['s.id', 's.transport', 's.ip']);
            foreach ($pick->values() as $i => $s) {
                DB::table('domain_sending_ips')->insert(['domain_id' => $domainId, 'sending_ip_id' => $s->id, 'position' => $i]);
            }

            return ['transports' => $pick->pluck('transport')->all(), 'ips' => $pick->pluck('ip')->all(), 'newlyBound' => $pick->isNotEmpty()];
        });
    }

    /**
     * Owner-only: how many IPs each NEW domain on this mail server gets. Domains already bound keep their pool.
     *
     * @return array{poolSize: int}
     */
    public static function setSendingPoolSize(Actor $actor, string $providerId, mixed $size): array
    {
        self::ownProvider($actor->orgId, $providerId);
        if (! is_int($size) || $size < 1 || $size > self::MAX_POOL) {
            throw ApiError::badRequest('Choose a pool size from 1 to '.self::MAX_POOL);
        }
        DB::table('providers')->where('id', $providerId)->update(['sending_pool_size' => $size, 'updated_at' => now()]);
        Audit::log($actor, 'provider.sending_pool_size', ['type' => 'provider', 'id' => $providerId], ['size' => $size]);

        return ['poolSize' => $size];
    }

    /**
     * Owner-only, audited, with a reason. Pushes the new pool to the mail server right away.
     * An empty list = the server's default IP.
     *
     * @param  list<string>  $sendingIpIds
     * @return array{domain: string, from: list<string>, to: list<string>}
     */
    public static function setDomainSendingIps(Actor $actor, string $domainId, array $sendingIpIds, string $reason): array
    {
        if (mb_strlen(trim($reason)) < 5) {
            throw ApiError::badRequest('Give a reason for the change (it is kept in the activity log)');
        }
        $ids = array_values(array_unique($sendingIpIds));
        if (count($ids) > self::MAX_POOL) {
            throw ApiError::badRequest('A domain can use at most '.self::MAX_POOL.' sending IPs');
        }
        $d = DB::table('domains as d')->leftJoin('providers as p', 'p.id', '=', 'd.provider_id')
            ->where('d.id', $domainId)->where('d.org_id', $actor->orgId)
            ->first(['d.id', 'd.name', 'd.provider_id', 'p.kind as provider_kind']);
        if (! $d) {
            throw ApiError::notFound('Domain');
        }
        if ($d->provider_kind !== 'dovecot_sql') {
            throw ApiError::badRequest('Only domains on our own mail server have sending IPs');
        }
        $listed = DB::table('reputation_checks')->where('org_id', $actor->orgId)->where('target_type', 'domain')
            ->where('target', $d->name)->where('status', 'listed')->pluck('list')->all();
        if ($listed) {
            throw ApiError::badRequest("{$d->name} is listed on ".implode(', ', $listed).'. A listed domain cannot be moved to another IP: fix the cause and get it delisted first.');
        }
        $from = self::poolOf($domainId);
        $keep = array_column($from, 'id');
        $targets = [];
        foreach ($ids as $id) {
            $t = DB::table('sending_ips')->where('id', $id)->where('org_id', $actor->orgId)->where('provider_id', $d->provider_id)
                ->first(['id', 'transport', 'ip', 'paused_at']);
            if (! $t) {
                throw ApiError::badRequest('That IP does not belong to this domain\'s mail server');
            }
            if (! $t->transport) {
                throw ApiError::badRequest("{$t->ip} has no name on the mail server yet");
            }
            if ($t->paused_at !== null && ! in_array($t->id, $keep, true)) {
                throw ApiError::badRequest("{$t->ip} is paused and cannot take a domain");
            }
            $targets[] = ['id' => $t->id, 'transport' => $t->transport, 'ip' => $t->ip];
        }
        $adapter = Registry::adapterFor(Registry::load($d->provider_id, $actor->orgId));
        // Mail server first: if it cannot be reached, nothing changes in the panel either.
        if (method_exists($adapter, 'setDomainTransports')) {
            $adapter->setDomainTransports($d->name, array_column($targets, 'transport'));
        }
        DB::transaction(function () use ($domainId, $targets) {
            DB::table('domain_sending_ips')->where('domain_id', $domainId)->delete();
            foreach ($targets as $i => $t) {
                DB::table('domain_sending_ips')->insert(['domain_id' => $domainId, 'sending_ip_id' => $t['id'], 'position' => $i]);
            }
            DB::table('domains')->where('id', $domainId)->update(['updated_at' => now()]);
        });
        $label = fn (array $l) => $l ? implode(', ', array_column($l, 'ip')) : 'default';
        Audit::log($actor, 'domain.sending_ip_move', ['type' => 'domain', 'id' => $domainId], [
            'domain' => $d->name, 'from' => $label($from), 'to' => $label($targets), 'reason' => trim($reason),
        ]);

        return ['domain' => $d->name, 'from' => array_column($from, 'ip'), 'to' => array_column($targets, 'ip')];
    }

    /**
     * Pause or resume one sending IP. While paused, mail of the mailboxes that leave through it waits in the mail
     * server's queue; it is NOT sent from another IP. Resuming is always a manual owner decision and is refused
     * while the IP is still on a blocklist.
     * `bestEffort` (automatic pause from the blocklist check): the panel state is saved even if the mail server
     * cannot be reached; the returned `pushed` says whether the mail server already holds the mail.
     *
     * @param  array{bestEffort?: bool}  $opts
     * @return array{ip: string, paused: bool, pushed: bool}
     */
    public static function setSendingIpPaused(Actor $actor, string $id, bool $paused, string $reason, array $opts = []): array
    {
        $r = self::applyPaused($actor, $id, $paused, $reason, $opts);

        return ['ip' => $r['ip'], 'paused' => $r['paused'], 'pushed' => $r['pushed']];
    }

    /**
     * setSendingIpPaused plus `changed` (false when the IP already was in that state, also when another process
     * got there first) and, for a pause, the stored time.
     *
     * @param  array{bestEffort?: bool}  $opts
     * @return array{ip: string, paused: bool, pushed: bool, changed: bool, pausedAt: ?string}
     */
    private static function applyPaused(Actor $actor, string $id, bool $paused, string $reason, array $opts = []): array
    {
        $ip = DB::table('sending_ips')->where('id', $id)->where('org_id', $actor->orgId)->first();
        if (! $ip) {
            throw ApiError::notFound('Sending IP');
        }
        if (! $ip->transport || ! $ip->provider_id) {
            throw ApiError::badRequest('This IP is not a named sending IP of a mail server');
        }
        $reason = trim($reason);
        if ($paused && mb_strlen($reason) < 5) {
            throw ApiError::badRequest('Give a reason for the pause (it is kept in the activity log)');
        }
        if (! $paused) {
            $listed = self::listedOn($actor->orgId, [$ip->ip], true)[$ip->ip] ?? [];
            if ($listed) {
                throw ApiError::badRequest("{$ip->ip} is still listed on ".implode(', ', $listed).'. Fix the cause and get it delisted before resuming.');
            }
        }
        $same = ['ip' => $ip->ip, 'paused' => $paused, 'pushed' => true, 'changed' => false, 'pausedAt' => null];
        if (($ip->paused_at !== null) === $paused) {
            return $same;
        }
        $adapter = Registry::adapterFor(Registry::load($ip->provider_id, $actor->orgId));
        $pushed = true;
        try {
            if (method_exists($adapter, 'setTransportPaused')) {
                $adapter->setTransportPaused($ip->transport, $paused);
            }
        } catch (Throwable $e) {
            if (empty($opts['bestEffort'])) {
                throw $e;
            }
            $pushed = false;
        }
        $at = now('UTC');
        // Conditional on the old state: of two processes pausing at once, one changes the row (and alerts).
        $q = DB::table('sending_ips')->where('id', $id);
        $changed = ($paused ? $q->whereNull('paused_at') : $q->whereNotNull('paused_at'))
            ->update(['paused_at' => $paused ? $at : null, 'paused_reason' => $paused ? $reason : null]);
        if (! $changed) {
            return $same;
        }
        Audit::log($actor, $paused ? 'sending_ip.pause' : 'sending_ip.resume', ['type' => 'sending_ip', 'id' => $id],
            ['ip' => $ip->ip, ...($reason !== '' ? ['reason' => $reason] : []), 'pushed' => $pushed]);

        return ['ip' => $ip->ip, 'paused' => $paused, 'pushed' => $pushed, 'changed' => true, 'pausedAt' => $paused ? Rows::iso($at) : null];
    }

    /**
     * Called by the blocklist check when an IP is newly listed. Returns what was done, for the reputation event.
     * When it really pauses the IP (not when it was already paused) the owner is alerted once (Alerts).
     */
    public static function autoPauseListedIp(string $orgId, string $id, string $list): string
    {
        if (! config('mailinfra.reputation.auto_pause')) {
            return 'alert only';
        }
        $ip = DB::table('sending_ips')->where('id', $id)->where('org_id', $orgId)->first(['ip', 'transport', 'provider_id', 'paused_at']);
        if (! $ip || ! $ip->transport || ! $ip->provider_id) {
            return 'alert only';
        }
        if ($ip->paused_at !== null) {
            return 'already paused';
        }
        $r = self::applyPaused(Actor::system($orgId), $id, true, "Listed on $list: investigate and request delisting before resuming", ['bestEffort' => true]);
        if (! $r['changed']) {
            return 'already paused';
        }
        $lists = self::listedOn($orgId, [$ip->ip], true)[$ip->ip] ?? [];
        if (! in_array($list, $lists, true)) {
            $lists[] = $list;
            sort($lists);
        }
        Alerts::sendingIpPaused($orgId, [
            'id' => $id, 'ip' => $ip->ip, 'provider' => DB::table('providers')->where('id', $ip->provider_id)->value('name'),
            'listedOn' => $lists, 'pausedAt' => $r['pausedAt'], 'pushed' => $r['pushed'],
        ]);

        return $r['pushed'] ? 'paused this IP (its mail waits in the queue)' : 'paused in the panel; the mail server could not be reached, pause it again from the panel';
    }

    /**
     * Paused sending IPs of the organisation, for the Dashboard alert.
     *
     * @return list<array{ip: string, paused_reason: ?string, domains: int}>
     */
    public static function pausedSendingIps(string $orgId): array
    {
        return DB::table('sending_ips as s')->where('s.org_id', $orgId)->whereNotNull('s.paused_at')->orderBy('s.paused_at')
            ->selectRaw('s.ip, s.paused_reason, (SELECT count(*) FROM domain_sending_ips x WHERE x.sending_ip_id = s.id) AS domains')
            ->get()->map(fn ($r) => ['ip' => $r->ip, 'paused_reason' => $r->paused_reason, 'domains' => (int) $r->domains])->all();
    }
}
