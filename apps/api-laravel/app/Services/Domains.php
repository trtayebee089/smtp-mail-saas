<?php

namespace App\Services;

use App\Support\Actor;
use App\Support\ApiError;
use App\Support\Csv;
use App\Support\Dns\DnsHealth;
use App\Support\Dns\DnsLookup;
use App\Support\Dns\SystemLookup;
use App\Support\Rows;
use App\Support\Validation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Domains and their DNS health. Port of apps/api/src/services/domains.ts (and domainHealthReport from analytics.ts).
 * Nothing here writes DNS, and deleting inventory never touches the provider or DNS.
 */
final class Domains
{
    public const STATUSES = ['pending', 'configuring', 'active', 'warning', 'suspended', 'failed'];

    private const SORTS = ['name' => 'd.name', 'created_at' => 'd.created_at', 'status' => 'd.status', 'readiness_score' => 'd.readiness_score', 'dns_checked_at' => 'd.dns_checked_at'];

    private const JSON = ['nameservers' => null, 'domain_connect' => null, 'auto_setup' => null];

    private const DATES = ['dns_verified_at', 'dns_checked_at', 'dns_detected_at', 'domain_connect_checked_at', 'auto_setup_at', 'created_at', 'updated_at'];

    private const SELECT = "d.*, p.name AS provider_name, p.kind AS provider_kind,
        (SELECT count(*) FROM mailboxes m WHERE m.domain_id = d.id AND m.status <> 'disabled') AS mailbox_count,
        (SELECT count(*) FROM mailboxes m WHERE m.domain_id = d.id AND m.status = 'active') AS active_mailbox_count";

    private static function query()
    {
        return DB::table('domains as d')->leftJoin('providers as p', 'p.id', '=', 'd.provider_id')->selectRaw(self::SELECT);
    }

    /**
     * Adds what the Node query built in SQL: each domain's fixed sending IPs, in pool order.
     *
     * @param  list<array<string, mixed>>  $domains
     * @return list<array<string, mixed>>
     */
    private static function withSendingIps(array $domains): array
    {
        $byDomain = DB::table('domain_sending_ips as x')->join('sending_ips as s', 's.id', '=', 'x.sending_ip_id')
            ->whereIn('x.domain_id', array_column($domains, 'id'))->orderBy('x.position')
            ->get(['x.domain_id', 's.id', 's.ip', 's.transport', 's.paused_at'])->groupBy('domain_id');

        return array_map(function (array $d) use ($byDomain) {
            $ips = ($byDomain[$d['id']] ?? collect())->map(fn ($s) => ['id' => $s->id, 'ip' => $s->ip, 'transport' => $s->transport, 'paused' => $s->paused_at !== null])->values()->all();
            $d['sending_ip'] = $ips ? implode(', ', array_column($ips, 'ip')) : null;
            $d['sending_ips'] = $ips;

            return $d;
        }, $domains);
    }

    /** @return array<string, mixed> */
    private static function shape(object $row): array
    {
        $d = Rows::normalize($row, self::JSON, [], self::DATES);
        $d['mailbox_count'] = (int) $d['mailbox_count'];
        $d['active_mailbox_count'] = (int) $d['active_mailbox_count'];

        return $d;
    }

    private static function assertProvider(string $orgId, ?string $providerId): ?object
    {
        if (! $providerId) {
            return null;
        }
        $p = DB::table('providers')->where('id', $providerId)->where('org_id', $orgId)->first(['id', 'max_mailboxes_per_domain']);
        if (! $p) {
            throw ApiError::badRequest('Unknown provider');
        }

        return $p;
    }

    /**
     * @param  array<string, mixed>  $in  name, registrar?, dnsProvider?, providerId?, mailboxCapacity?, dkimSelector?, notes?
     * @return array<string, mixed>
     */
    public static function create(Actor $actor, array $in): array
    {
        $v = Validation::validateDomain($in['name']);
        if (! $v['ok']) {
            throw ApiError::badRequest($v['error']);
        }

        return DB::transaction(function () use ($actor, $in, $v) {
            $prov = self::assertProvider($actor->orgId, $in['providerId'] ?? null);
            $dup = DB::table('domains')->where('org_id', $actor->orgId)->where('name', $v['domain'])->value('id');
            if ($dup) {
                throw ApiError::conflict("Domain {$v['domain']} already exists", ['id' => $dup]);
            }
            $id = (string) Str::uuid();
            DB::table('domains')->insert([
                'id' => $id, 'org_id' => $actor->orgId, 'name' => $v['domain'], 'registrar' => $in['registrar'] ?? null,
                'dns_provider' => $in['dnsProvider'] ?? null, 'provider_id' => $in['providerId'] ?? null,
                'mailbox_capacity' => $in['mailboxCapacity'] ?? $prov?->max_mailboxes_per_domain ?? 10,
                'dkim_selector' => ($in['dkimSelector'] ?? null) ?: null, 'notes' => $in['notes'] ?? null,
            ]);
            Audit::log($actor, 'domain.create', ['type' => 'domain', 'id' => $id], ['name' => $v['domain']]);

            return self::get($actor->orgId, $id);
        });
    }

    /**
     * CSV columns (header row required, case-insensitive): domain, registrar, dns_provider, provider,
     * mailbox_capacity, dkim_selector, notes.
     *
     * @return array{summary: array<string, int>, results: list<array<string, mixed>>}
     */
    public static function importCsv(Actor $actor, string $csvText, ?string $defaultProviderId = null): array
    {
        $records = Csv::records($csvText);
        if (count($records) > 5000) {
            throw ApiError::badRequest('At most 5000 domains per import');
        }
        $providers = DB::table('providers')->where('org_id', $actor->orgId)->get(['id', 'name', 'max_mailboxes_per_domain']);
        $byName = $providers->keyBy(fn ($p) => strtolower($p->name));
        $byId = $providers->keyBy('id');
        $results = [];
        $seen = [];

        DB::transaction(function () use ($actor, $records, $defaultProviderId, $byName, $byId, &$results, &$seen) {
            foreach ($records as $i => $r) {
                $row = $i + 2;
                $raw = $r['domain'] ?? $r['domain_name'] ?? $r['name'] ?? '';
                $v = Validation::validateDomain($raw);
                if (! $v['ok']) {
                    $results[] = ['row' => $row, 'value' => $raw, 'result' => 'invalid', 'message' => $v['error']];

                    continue;
                }
                $name = $v['domain'];
                if (isset($seen[$name])) {
                    $results[] = ['row' => $row, 'value' => $name, 'result' => 'duplicate', 'message' => 'Duplicate within this file'];

                    continue;
                }
                $seen[$name] = true;
                $providerId = $defaultProviderId;
                if (($r['provider'] ?? '') !== '') {
                    $p = $byName[strtolower($r['provider'])] ?? null;
                    if (! $p) {
                        $results[] = ['row' => $row, 'value' => $name, 'result' => 'invalid', 'message' => "Unknown provider \"{$r['provider']}\""];

                        continue;
                    }
                    $providerId = $p->id;
                }
                $capRaw = $r['mailbox_capacity'] ?? $r['capacity'] ?? '';
                $cap = $capRaw !== '' ? (is_numeric($capRaw) ? $capRaw + 0 : null) : ($providerId ? ($byId[$providerId]->max_mailboxes_per_domain ?? 10) : 10);
                if (! is_int($cap) || $cap < 0 || $cap > 1000) {
                    $results[] = ['row' => $row, 'value' => $name, 'result' => 'invalid', 'message' => 'mailbox_capacity must be an integer 0-1000'];

                    continue;
                }
                // Checked first, then inserted: only a duplicate is skipped, any other database error still surfaces.
                if (DB::table('domains')->where('org_id', $actor->orgId)->where('name', $name)->exists()) {
                    $results[] = ['row' => $row, 'value' => $name, 'result' => 'duplicate', 'message' => 'Already in inventory'];

                    continue;
                }
                $id = (string) Str::uuid();
                DB::table('domains')->insert([
                    'id' => $id, 'org_id' => $actor->orgId, 'name' => $name, 'registrar' => ($r['registrar'] ?? '') ?: null,
                    'dns_provider' => ($r['dns_provider'] ?? '') ?: null, 'provider_id' => $providerId, 'mailbox_capacity' => $cap,
                    'dkim_selector' => ($r['dkim_selector'] ?? '') ?: null, 'notes' => ($r['notes'] ?? '') ?: null,
                ]);
                $results[] = ['row' => $row, 'value' => $name, 'result' => 'created', 'id' => $id];
            }
            Audit::log($actor, 'domain.import_csv', ['type' => 'domain'], self::summarize($results));
        });

        return ['summary' => self::summarize($results), 'results' => $results];
    }

    /** @return array{total: int, created: int, duplicate: int, invalid: int} */
    public static function summarize(array $results): array
    {
        $count = fn (string $what) => count(array_filter($results, fn ($r) => $r['result'] === $what));

        return ['total' => count($results), 'created' => $count('created'), 'duplicate' => $count('duplicate'), 'invalid' => $count('invalid')];
    }

    /**
     * @param  array{page: int, pageSize: int, sort?: ?string, dir: string, search?: ?string, status?: ?string, providerId?: ?string}  $f
     * @return array{items: list<array<string, mixed>>, total: int, page: int, pageSize: int}
     */
    public static function list(string $orgId, array $f): array
    {
        $filter = function ($q) use ($orgId, $f) {
            $q->where('d.org_id', $orgId);
            if (! empty($f['search'])) {
                $q->where('d.name', 'like', '%'.$f['search'].'%');
            }
            if (! empty($f['status'])) {
                $q->where('d.status', $f['status']);
            }
            if (! empty($f['providerId'])) {
                $q->where('d.provider_id', $f['providerId']);
            }

            return $q;
        };
        $col = self::SORTS[$f['sort'] ?? ''] ?? 'd.created_at';
        $dir = $f['dir'] === 'asc' ? 'asc' : 'desc';
        // Rows without a value go last in both directions, as "NULLS LAST" did.
        $rows = $filter(self::query())->orderByRaw("$col IS NULL")->orderBy($col, $dir)->orderBy('d.id')
            ->limit($f['pageSize'])->offset(($f['page'] - 1) * $f['pageSize'])->get();

        return [
            'items' => self::withSendingIps($rows->map(self::shape(...))->all()),
            'total' => $filter(DB::table('domains as d'))->count(),
            'page' => $f['page'], 'pageSize' => $f['pageSize'],
        ];
    }

    /** @return array<string, mixed> */
    public static function get(string $orgId, string $id): array
    {
        $row = self::query()->where('d.id', $id)->where('d.org_id', $orgId)->first();
        if (! $row) {
            throw ApiError::notFound('Domain');
        }
        $d = self::withSendingIps([self::shape($row)])[0];
        $d['dns_records'] = DB::table('domain_dns_records')->where('domain_id', $id)->orderBy('record_type')->get()
            ->map(fn ($r) => Rows::normalize($r, ['actual' => [], 'issues' => []], [], ['checked_at']))->all();
        $run = DB::table('dns_check_runs')->where('domain_id', $id)->orderByDesc('checked_at')->orderByDesc('id')->first(['score', 'summary', 'checked_at']);
        $d['last_dns_run'] = $run ? Rows::normalize($run, ['summary' => null], [], ['checked_at']) : null;

        return $d;
    }

    /**
     * @param  array<string, mixed>  $patch  only the keys that were sent
     * @return array<string, mixed>
     */
    public static function update(Actor $actor, string $id, array $patch): array
    {
        return DB::transaction(function () use ($actor, $id, $patch) {
            $cur = DB::table('domains')->where('id', $id)->where('org_id', $actor->orgId)->lockForUpdate()->first();
            if (! $cur) {
                throw ApiError::notFound('Domain');
            }
            if (array_key_exists('providerId', $patch)) {
                self::assertProvider($actor->orgId, $patch['providerId']);
            }
            if (isset($patch['mailboxCapacity'])) {
                $n = DB::table('mailboxes')->where('domain_id', $id)->where('status', '<>', 'disabled')->count();
                if ($patch['mailboxCapacity'] < $n) {
                    throw ApiError::badRequest("Capacity cannot be lower than the $n mailboxes already on this domain");
                }
            }
            // Only suspend/unsuspend is a manual status change; other statuses are derived from checks.
            if (isset($patch['status']) && ! in_array($patch['status'], ['suspended', 'pending'], true)) {
                throw ApiError::badRequest('Only "suspended" (or "pending" to resume) can be set manually; other statuses come from DNS checks and provisioning');
            }
            $set = ['updated_at' => now()];
            foreach (['registrar' => 'registrar', 'dnsProvider' => 'dns_provider', 'mailboxCapacity' => 'mailbox_capacity', 'status' => 'status'] as $key => $col) {
                if (isset($patch[$key])) {
                    $set[$col] = $patch[$key];
                }
            }
            // Sent as null = clear it; not sent = leave it.
            if (array_key_exists('providerId', $patch)) {
                $set['provider_id'] = $patch['providerId'];
            }
            if (array_key_exists('dkimSelector', $patch)) {
                $set['dkim_selector'] = $patch['dkimSelector'] ?: null;
            }
            if (array_key_exists('notes', $patch)) {
                $set['notes'] = $patch['notes'];
            }
            DB::table('domains')->where('id', $id)->where('org_id', $actor->orgId)->update($set);
            Audit::log($actor, 'domain.update', ['type' => 'domain', 'id' => $id], $patch);

            return self::get($actor->orgId, $id);
        });
    }

    public static function delete(Actor $actor, string $id): void
    {
        DB::transaction(function () use ($actor, $id) {
            $name = DB::table('domains')->where('id', $id)->where('org_id', $actor->orgId)->value('name');
            if ($name === null) {
                throw ApiError::notFound('Domain');
            }
            $n = DB::table('mailboxes')->where('domain_id', $id)->count();
            if ($n > 0) {
                throw ApiError::conflict("Domain has $n mailbox record(s); disable them instead. Deleting inventory never touches the provider or DNS.");
            }
            DB::table('domains')->where('id', $id)->delete();
            Audit::log($actor, 'domain.delete', ['type' => 'domain', 'id' => $id], ['name' => $name]);
        });
    }

    /** The domain with its mailbox sign-in counts (the health card of the domain page). */
    public static function healthReport(string $orgId, string $id): ?array
    {
        $row = DB::table('domains as d')->leftJoin('mailboxes as m', 'm.domain_id', '=', 'd.id')
            ->where('d.id', $id)->where('d.org_id', $orgId)->groupBy('d.id')
            ->selectRaw("d.name, d.status, d.readiness_score, d.mx_status, d.spf_status, d.dkim_status, d.dmarc_status, d.dns_checked_at,
                count(m.id) AS mailboxes, coalesce(sum(m.auth_status = 'ok'), 0) AS auth_ok,
                coalesce(sum(m.auth_status = 'failed'), 0) AS auth_failed, coalesce(sum(m.status IN ('failed', 'warning')), 0) AS unhealthy")
            ->first();
        if (! $row) {
            return null;
        }
        $r = Rows::normalize($row, [], [], ['dns_checked_at']);
        foreach (['mailboxes', 'auth_ok', 'auth_failed', 'unhealthy'] as $k) {
            $r[$k] = (int) $r[$k];
        }

        return $r;
    }

    /**
     * Derive domain status from DNS results without overriding manual suspension or provisioning failure.
     *
     * @param  list<string>  $required  record types that must be in place (PROVISIONING_REQUIRED_DNS)
     */
    public static function deriveStatus(string $current, array $report, array $required): string
    {
        if ($current === 'suspended') {
            return $current;
        }
        $ok = fn (string $t) => in_array($report['checks'][$t]['status'], ['pass', 'warn'], true);
        $requiredOk = count(array_filter($required, fn ($t) => ! $ok($t))) === 0;
        $anyFail = in_array('fail', array_column($report['checks'], 'status'), true);
        if ($requiredOk) {
            return $anyFail ? 'warning' : 'active';
        }

        return in_array($current, ['active', 'warning'], true) ? 'warning' : 'configuring';
    }

    /**
     * The resolvers to ask. Tests bind 'dns.lookups' to fakes so nothing leaves the machine.
     *
     * @return list<DnsLookup>
     */
    public static function lookups(): array
    {
        return app()->bound('dns.lookups') ? app('dns.lookups') : SystemLookup::fromConfig();
    }

    /**
     * Runs the DNS checks for one domain and saves them. Read-only towards DNS. Safe to call concurrently (last write wins).
     *
     * @param  list<DnsLookup>|null  $lookups
     * @return array<string, mixed> the health report plus domainStatus
     */
    public static function runDnsCheck(string $orgId, string $domainId, ?array $lookups = null): array
    {
        $d = DB::table('domains as d')->leftJoin('providers as p', 'p.id', '=', 'd.provider_id')
            ->where('d.id', $domainId)->where('d.org_id', $orgId)
            ->first(['d.name', 'd.status', 'd.dkim_selector', 'p.expected_mx', 'p.spf_include', 'p.dkim_selectors']);
        if (! $d) {
            throw ApiError::notFound('Domain');
        }
        $list = fn (?string $json) => array_values(array_filter((array) json_decode($json ?? '[]', true), 'is_string'));
        $selectors = array_values(array_unique(array_filter([$d->dkim_selector, ...$list($d->dkim_selectors)])));
        $report = DnsHealth::checkDomainHealth($d->name, [
            'expectedMx' => $list($d->expected_mx), 'spfInclude' => $d->spf_include, 'dkimSelectors' => $selectors,
        ], $lookups ?? self::lookups());
        $status = self::deriveStatus($d->status, $report, config('mailinfra.provisioning.required_dns'));
        $json = fn ($v) => json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        DB::transaction(function () use ($domainId, $report, $status, $json) {
            $now = now();
            foreach ($report['checks'] as $c) {
                DB::table('domain_dns_records')->upsert([[
                    'domain_id' => $domainId, 'record_type' => $c['type'], 'status' => $c['status'], 'expected' => $c['expected'],
                    'actual' => $json(array_values($c['actual'])), 'issues' => $json(array_values($c['issues'])),
                    'recommendation' => $c['recommendation'], 'checked_at' => $now,
                ]], ['domain_id', 'record_type'], ['status', 'expected', 'actual', 'issues', 'recommendation', 'checked_at']);
            }
            DB::table('dns_check_runs')->insert([
                'domain_id' => $domainId, 'score' => $report['score'],
                'summary' => $json(['breakdown' => $report['scoreBreakdown'], 'disclaimer' => $report['disclaimer']]),
            ]);
            $set = [
                'mx_status' => $report['checks']['mx']['status'], 'spf_status' => $report['checks']['spf']['status'],
                'dkim_status' => $report['checks']['dkim']['status'], 'dmarc_status' => $report['checks']['dmarc']['status'],
                'readiness_score' => $report['score'], 'status' => $status, 'dns_checked_at' => $now, 'updated_at' => $now,
            ];
            if (array_unique(array_column($report['checks'], 'status')) === ['pass']) {
                $set['dns_verified_at'] = $now;
            }
            DB::table('domains')->where('id', $domainId)->update($set);
        });

        return [...$report, 'domainStatus' => $status];
    }
}
