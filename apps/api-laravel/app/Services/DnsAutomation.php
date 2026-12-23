<?php

namespace App\Services;

use App\Support\Actor;
use App\Support\ApiError;
use App\Support\Dns\DnsHealth;
use App\Support\Dns\NsLookup;
use App\Support\Dns\SystemNsLookup;
use App\Support\DnsProviders\DnsProviderClient;
use App\Support\DnsProviders\Names;
use App\Support\DnsProviders\Registry;
use App\Support\NsDetect;
use App\Support\Rows;
use App\Support\Vault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

/**
 * DNS automation: PLAN → human review → APPLY selected changes → (optional) ROLLBACK, plus a record-level DNS manager.
 * Port of apps/api/src/services/dnsAutomation.ts.
 *
 * Safety rules (enforced here, not only in the UI):
 *  - Nothing is written unless the DNS account has allow_writes = true (owner decision) AND an admin approves the exact change.
 *  - The plan never deletes records. Existing DMARC and DKIM records are never overwritten.
 *  - An existing single SPF record may be UPDATED only by merging in the provider include (all existing
 *    mechanisms kept); multiple SPF records are reported for manual repair, never touched.
 *  - Missing expected MX records are added; unexpected existing MX records are reported, not removed.
 *  - The plan is recomputed at apply time; approved ids that no longer match the live zone are skipped.
 *  - A proposed DMARC record is never stricter than p=none until DKIM is confirmed passing for the domain.
 *  - The record manager only touches A/AAAA/CNAME/MX/TXT, refuses changes that would break mail auth (a second SPF
 *    or DMARC record, CNAME clashes), requires an explicit confirmation for auth records and for every deletion,
 *    and logs before/after so every manual change can be rolled back.
 */
final class DnsAutomation
{
    public const EDITABLE_TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'TXT'];

    /** Shown on the proposed DMARC record while DKIM is not confirmed passing for the domain. */
    public const DMARC_HOLD_NOTE = 'Policy is held at p=none because DKIM is not confirmed passing for this domain yet; it can be tightened once DKIM passes.';

    private const HOST_RE = '/^(?=.{1,253}\z)(\*\.)?([a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9])?\.)*[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\z/i';

    private static function cid(mixed ...$parts): string
    {
        return substr(hash('sha256', implode('|', array_map(fn ($p) => $p === null ? '' : (string) $p, $parts))), 0, 16);
    }

    private static function host(string $h): string
    {
        return preg_replace('/\.\z/', '', strtolower($h));
    }

    /**
     * The DMARC policy the plan may propose. Without a passing DKIM check a stricter policy would make receivers
     * quarantine or reject the domain's own mail, so it is never stricter than "none" until DKIM passes.
     * With DKIM passing the plan still starts in monitoring mode: tightening is a deliberate manual edit.
     */
    public static function plannedDmarcPolicy(bool $dkimPassing): string
    {
        return 'none';
    }

    /**
     * @param  array{domain: string, expectedMx: list<string>, spfInclude: ?string, dmarcRua: ?string, dkim: ?array{selector: string, txt: string}, dkimPassing?: bool}  $d
     * @param  array{mx: list<array>, apexTxt: list<array>, dmarcTxt: list<array>, dkimTxt: list<array>, dkimCname: list<array>}  $z
     * @return array{changes: list<array<string, mixed>>, warnings: list<string>}
     */
    public static function computePlan(array $d, array $z): array
    {
        $changes = [];
        $warnings = [];
        $domain = $d['domain'];

        // MX
        $have = array_map(fn ($r) => self::host($r['content']), $z['mx']);
        $expected = array_map(self::host(...), array_values($d['expectedMx']));
        foreach ($expected as $i => $mx) {
            if (! in_array($mx, $have, true)) {
                $priority = ($i + 1) * 10;
                $changes[] = [
                    'id' => self::cid('create', 'MX', $domain, $mx, $priority), 'action' => 'create', 'type' => 'MX', 'name' => $domain, 'content' => $mx, 'priority' => $priority,
                    'purpose' => 'mx', 'risk' => $z['mx'] ? 'high' : 'medium',
                    'reason' => $z['mx'] ? 'Expected MX missing; existing MX records stay in place (review: mail may split between servers)' : 'Domain has no MX record',
                ];
            }
        }
        if ($expected) {
            $extra = array_values(array_filter($have, fn ($h) => ! in_array($h, $expected, true)));
            if ($extra) {
                $warnings[] = 'MX records not belonging to the provider are left untouched: '.implode(', ', $extra).'. Remove them manually only if this domain should not receive mail there.';
            }
        }

        // SPF (apex TXT)
        $spf = array_values(array_filter($z['apexTxt'], fn ($r) => preg_match('/^v=spf1(\s|\z)/i', Names::normTxt($r['content']))));
        if (! empty($d['spfInclude'])) {
            if (count($spf) === 0) {
                $content = "v=spf1 include:{$d['spfInclude']} ~all";
                $changes[] = ['id' => self::cid('create', 'TXT', $domain, $content), 'action' => 'create', 'type' => 'TXT', 'name' => $domain, 'content' => $content,
                    'purpose' => 'spf', 'risk' => 'low', 'reason' => 'No SPF record'];
            } elseif (count($spf) > 1) {
                $warnings[] = count($spf).' SPF records exist (SPF PermError). Merge them by hand; automation will not touch them.';
            } else {
                $current = Names::normTxt($spf[0]['content']);
                $merged = DnsHealth::suggestSpf($current, $d['spfInclude']);
                if ($merged && $merged !== $current) {
                    $changes[] = ['id' => self::cid('update', 'TXT', $domain, $spf[0]['id'], $merged), 'action' => 'update', 'type' => 'TXT', 'name' => $domain, 'content' => $merged,
                        'recordId' => $spf[0]['id'], 'previous' => $current, 'purpose' => 'spf', 'risk' => 'medium',
                        'reason' => 'Add the provider include to the existing SPF record (all existing mechanisms kept)'];
                }
            }
        }

        // DMARC: an existing record is never overwritten; a proposed one stays at p=none until DKIM passes.
        $dmarcName = "_dmarc.$domain";
        $dmarc = array_filter($z['dmarcTxt'], fn ($r) => preg_match('/^v=DMARC1/i', Names::normTxt($r['content'])));
        if (! $dmarc) {
            $dkimPassing = ($d['dkimPassing'] ?? false) === true;
            $content = 'v=DMARC1; p='.self::plannedDmarcPolicy($dkimPassing).'; '.(! empty($d['dmarcRua']) ? "rua=mailto:{$d['dmarcRua']}; " : '').'adkim=r; aspf=r';
            $change = ['id' => self::cid('create', 'TXT', $dmarcName, $content), 'action' => 'create', 'type' => 'TXT', 'name' => $dmarcName, 'content' => $content,
                'purpose' => 'dmarc', 'risk' => 'low', 'reason' => 'No DMARC record. Starts in monitoring mode (p=none); tighten after reviewing reports.'];
            if (! $dkimPassing) {
                $change['note'] = self::DMARC_HOLD_NOTE;
            }
            $changes[] = $change;
        } elseif (count($dmarc) > 1) {
            $warnings[] = 'Multiple DMARC records exist; receivers ignore DMARC. Fix manually.';
        }

        // DKIM (own-MTA keys only)
        if (! empty($d['dkim'])) {
            $name = "{$d['dkim']['selector']}._domainkey.$domain";
            $strip = fn (string $s) => preg_replace('/\s+/', '', $s);
            $existing = array_map(fn ($r) => $strip(Names::normTxt($r['content'])), $z['dkimTxt']);
            if ($z['dkimCname']) {
                $warnings[] = "$name is a CNAME; DKIM for this selector is managed elsewhere and was not changed.";
            } elseif (! $existing) {
                $changes[] = ['id' => self::cid('create', 'TXT', $name, $d['dkim']['txt']), 'action' => 'create', 'type' => 'TXT', 'name' => $name, 'content' => $d['dkim']['txt'],
                    'purpose' => 'dkim', 'risk' => 'low', 'reason' => "Publish DKIM public key for selector {$d['dkim']['selector']}"];
            } elseif (! in_array($strip($d['dkim']['txt']), $existing, true)) {
                $warnings[] = "$name already holds a different key. It was NOT overwritten; use a new selector to rotate.";
            }
        }

        return ['changes' => $changes, 'warnings' => $warnings];
    }

    // ---------------- Accounts ----------------

    /** @return list<array<string, mixed>> never the credential */
    public static function listDnsAccounts(string $orgId): array
    {
        return DB::table('dns_accounts as a')->where('a.org_id', $orgId)->orderBy('a.created_at')
            ->selectRaw('a.id, a.name, a.kind, a.allow_writes, (a.credential_id IS NOT NULL) AS has_token, a.last_verified_at, a.last_verify_ok, a.last_verify_message,
                (SELECT count(*) FROM domains d WHERE d.dns_account_id = a.id) AS domains')
            ->get()->map(function ($r) {
                $a = Rows::normalize($r, [], ['allow_writes', 'has_token', 'last_verify_ok'], ['last_verified_at']);
                $a['has_token'] = (bool) $a['has_token'];
                $a['domains'] = (int) $a['domains'];

                return $a;
            })->all();
    }

    /** @return list<array<string, mixed>> */
    public static function dnsProviderCatalog(): array
    {
        $out = [];
        foreach (Registry::KINDS as $kind => $v) {
            $out[] = ['kind' => $kind, ...$v];
        }

        return $out;
    }

    /**
     * Credentials are stored as one encrypted JSON blob; every field the provider needs must be present.
     *
     * @param  array{token?: ?string, credentials?: ?array<string, string>}  $input
     */
    private static function credentialBlob(string $kind, array $input): string
    {
        if (! Registry::isKind($kind)) {
            throw ApiError::badRequest("No API adapter for \"$kind\". Supported: ".implode(', ', array_keys(Registry::KINDS)));
        }
        $creds = [...($input['credentials'] ?? []), ...(! empty($input['token']) ? ['token' => $input['token']] : [])];
        $spec = Registry::KINDS[$kind];
        $out = [];
        foreach ($spec['fields'] as $f) {
            $v = is_string($creds[$f['key']] ?? null) ? trim($creds[$f['key']]) : '';
            if ($v === '' || mb_strlen($v) < 8) {
                throw ApiError::badRequest("{$spec['label']}: {$f['label']} is required");
            }
            $out[$f['key']] = $v;
        }

        return json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param  array{name: string, kind?: ?string, token?: ?string, credentials?: ?array<string, string>}  $input
     * @return array{id: string}
     */
    public static function createDnsAccount(Actor $actor, array $input): array
    {
        $kind = $input['kind'] ?? 'cloudflare';
        $blob = self::credentialBlob($kind, $input);

        return DB::transaction(function () use ($actor, $input, $kind, $blob) {
            $cred = Vault::fromConfig()->store($actor->orgId, 'dns_api_token', $blob);
            $id = (string) Str::uuid();
            DB::table('dns_accounts')->insert(['id' => $id, 'org_id' => $actor->orgId, 'name' => $input['name'], 'kind' => $kind, 'credential_id' => $cred]);
            Audit::log($actor, 'dns_account.create', ['type' => 'dns_account', 'id' => $id], ['name' => $input['name'], 'kind' => $kind]);

            return ['id' => $id];
        });
    }

    /** @param array{token?: ?string, credentials?: ?array<string, string>} $input */
    public static function setDnsAccountToken(Actor $actor, string $id, array $input): void
    {
        $a = DB::table('dns_accounts')->where('id', $id)->where('org_id', $actor->orgId)->first(['credential_id', 'kind']);
        if (! $a) {
            throw ApiError::notFound('DNS account');
        }
        Vault::fromConfig()->replace($a->credential_id, self::credentialBlob($a->kind, $input));
        Audit::log($actor, 'dns_account.token_rotate', ['type' => 'dns_account', 'id' => $id]);
    }

    /** Enabling writes is an explicit, owner-only, audited decision. */
    public static function setDnsWrites(Actor $actor, string $id, bool $allow): void
    {
        if ($allow && $actor->role !== 'owner') {
            throw ApiError::forbidden('Only an owner can enable DNS writes');
        }
        if (! DB::table('dns_accounts')->where('id', $id)->where('org_id', $actor->orgId)->exists()) {
            throw ApiError::notFound('DNS account');
        }
        DB::table('dns_accounts')->where('id', $id)->where('org_id', $actor->orgId)->update(['allow_writes' => $allow]);
        Audit::log($actor, $allow ? 'dns_account.writes_enabled' : 'dns_account.writes_disabled', ['type' => 'dns_account', 'id' => $id]);
    }

    /** @return array{account: object, client: DnsProviderClient} */
    private static function clientFor(string $accountId, ?string $orgId = null): array
    {
        $q = DB::table('dns_accounts')->where('id', $accountId);
        if ($orgId !== null) {
            $q->where('org_id', $orgId);
        }
        $a = $q->first();
        if (! $a) {
            throw ApiError::notFound('DNS account');
        }

        return ['account' => $a, 'client' => Registry::client($a->kind, Vault::fromConfig()->reveal($a->credential_id))];
    }

    /** Zone handle for a linked domain. Rows linked before dns_zone_name existed were Cloudflare-only and used the domain as apex. */
    private static function zoneOf(string $name, string $zoneId, ?string $zoneName): array
    {
        return ['id' => $zoneId, 'name' => $zoneName ?: $name, 'status' => 'active'];
    }

    /** @return array{ok: true, status: string}|array{ok: false, error: string} */
    public static function verifyDnsAccount(Actor $actor, string $id): array
    {
        ['client' => $client] = self::clientFor($id, $actor->orgId);
        $save = fn (bool $ok, string $message) => DB::table('dns_accounts')->where('id', $id)->where('org_id', $actor->orgId)
            ->update(['last_verified_at' => now(), 'last_verify_ok' => $ok, 'last_verify_message' => $message]);
        try {
            $status = $client->verify();
            $save(true, $status);

            return ['ok' => true, 'status' => $status];
        } catch (Throwable $e) {
            $save(false, mb_substr($e->getMessage(), 0, 300));

            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Link a domain to a DNS account by looking up its zone (read-only).
     *
     * @return array{zoneId: string, zoneStatus: string}
     */
    public static function linkDomain(Actor $actor, string $domainId, string $accountId, ?string $dmarcRua = null): array
    {
        $d = DB::table('domains')->where('id', $domainId)->where('org_id', $actor->orgId)->first(['id', 'name']);
        if (! $d) {
            throw ApiError::notFound('Domain');
        }
        ['account' => $account, 'client' => $client] = self::clientFor($accountId, $actor->orgId);
        $zone = $client->findZone($d->name);
        if (! $zone) {
            throw ApiError::badRequest("Zone {$d->name} not found in this ".Registry::label($account->kind).' account (or the credentials cannot read it)');
        }
        self::saveLink($actor, $domainId, $account, $zone, $dmarcRua, 'dns.link');

        return ['zoneId' => $zone['id'], 'zoneStatus' => $zone['status']];
    }

    private static function saveLink(Actor $actor, string $domainId, object $account, array $zone, ?string $dmarcRua, string $action): void
    {
        $set = ['dns_account_id' => $account->id, 'dns_zone_id' => $zone['id'], 'dns_zone_name' => Names::fqdn($zone['name']),
            'dns_provider' => Registry::label($account->kind), 'updated_at' => now()];
        if ($dmarcRua !== null) {
            $set['dmarc_rua'] = $dmarcRua;
        }
        DB::table('domains')->where('id', $domainId)->where('org_id', $actor->orgId)->update($set);
        Audit::log($actor, $action, ['type' => 'domain', 'id' => $domainId], ['zone' => $zone['id'], 'account' => $account->id, 'kind' => $account->kind]);
    }

    // ---------------- Automatic provider detection and linking (read-only) ----------------

    /** The NS resolver. Tests bind 'dns.ns_lookup' to a fake so nothing leaves the machine. */
    public static function nsResolver(): NsLookup
    {
        return app()->bound('dns.ns_lookup') ? app('dns.ns_lookup') : SystemNsLookup::fromConfig();
    }

    /** @return array{kind: ?string, label: string, nameservers: list<string>, apiSupported: bool} */
    public static function detectDomainProvider(string $orgId, string $domainId): array
    {
        $d = DB::table('domains')->where('id', $domainId)->where('org_id', $orgId)->first(['id', 'name', 'dns_account_id']);
        if (! $d) {
            throw ApiError::notFound('Domain');
        }
        $det = NsDetect::detectDnsProvider((string) $d->name, self::nsResolver());
        $set = ['nameservers' => json_encode($det['nameservers'], JSON_UNESCAPED_SLASHES), 'dns_detected_kind' => $det['kind'],
            'dns_detected_label' => $det['label'], 'dns_detected_at' => now()];
        DB::table('domains')->where('id', $domainId)->update($set);
        DB::table('domains')->where('id', $domainId)->whereNull('dns_account_id')->update(['dns_provider' => $det['label']]);

        return $det;
    }

    /**
     * Detect every (selected) domain's DNS host from its nameservers and, where an API account of that provider exists,
     * find the zone in it and link the domain. Reads only: no record is written.
     *
     * @param  list<string>|null  $domainIds
     * @return array{summary: array<string, int>|stdClass, results: list<array<string, mixed>>}
     */
    public static function autoLinkDomains(Actor $actor, ?array $domainIds = null): array
    {
        $q = DB::table('domains')->where('org_id', $actor->orgId)->orderBy('name');
        if ($domainIds) {
            $q->whereIn('id', $domainIds);
        }
        $domains = $q->get(['id', 'name', 'dns_account_id']);
        $accounts = DB::table('dns_accounts')->where('org_id', $actor->orgId)->orderBy('created_at')->get();
        $clients = [];
        $clientOf = function (object $a) use (&$clients): DnsProviderClient {
            return $clients[$a->id] ??= Registry::client($a->kind, Vault::fromConfig()->reveal($a->credential_id));
        };
        $results = [];
        foreach ($domains as $d) {
            $row = ['domainId' => $d->id, 'domain' => $d->name];
            try {
                $det = self::detectDomainProvider($actor->orgId, $d->id);
            } catch (Throwable $e) {
                $results[] = [...$row, 'detected' => 'unknown', 'result' => 'error', 'message' => "Nameserver lookup failed: {$e->getMessage()}"];

                continue;
            }
            $row['detected'] = $det['label'];
            if ($d->dns_account_id) {
                $results[] = [...$row, 'result' => 'already_linked'];

                continue;
            }
            if (! $det['kind'] || ! $det['apiSupported']) {
                $results[] = [...$row, 'result' => 'no_api', 'message' => 'No API adapter for this DNS host: use Domain Connect or the copy-paste records'];

                continue;
            }
            $candidates = $accounts->where('kind', $det['kind']);
            if ($candidates->isEmpty()) {
                $results[] = [...$row, 'result' => 'no_account', 'message' => "Add a {$det['label']} API account to automate this domain"];

                continue;
            }
            $linked = false;
            $lastErr = null;
            foreach ($candidates as $a) {
                try {
                    $zone = $clientOf($a)->findZone($d->name);
                    if ($zone) {
                        self::saveLink($actor, $d->id, $a, $zone, null, 'dns.auto_link');
                        $results[] = [...$row, 'result' => 'linked', 'account' => $a->name];
                        $linked = true;
                        break;
                    }
                } catch (Throwable $e) {
                    $lastErr = $e->getMessage();
                }
            }
            if (! $linked) {
                $results[] = [...$row, 'result' => $lastErr !== null ? 'error' : 'not_found', 'message' => $lastErr ?? "Not found in any linked {$det['label']} account"];
            }
        }
        $summary = [];
        foreach ($results as $r) {
            $summary[$r['result']] = ($summary[$r['result']] ?? 0) + 1;
        }
        $summary = $summary ?: new stdClass;                       // {} in JSON, never []
        Audit::log($actor, 'dns.auto_link', ['type' => 'domain'], ['summary' => $summary]);

        return ['summary' => $summary, 'results' => $results];
    }

    // ---------------- Plan / apply / rollback ----------------

    /** @return array{d: object, account: object, client: DnsProviderClient, zone: array} */
    private static function loadDomainLink(string $orgId, string $domainId): array
    {
        $d = DB::table('domains as d')->leftJoin('providers as p', 'p.id', '=', 'd.provider_id')
            ->where('d.id', $domainId)->where('d.org_id', $orgId)->selectRaw('d.*, p.expected_mx, p.spf_include')->first();
        if (! $d) {
            throw ApiError::notFound('Domain');
        }
        if (! $d->dns_account_id || ! $d->dns_zone_id) {
            throw ApiError::badRequest('Domain is not linked to a DNS account yet');
        }
        ['account' => $account, 'client' => $client] = self::clientFor($d->dns_account_id);

        return ['d' => $d, 'account' => $account, 'client' => $client, 'zone' => self::zoneOf((string) $d->name, $d->dns_zone_id, $d->dns_zone_name)];
    }

    private static function loadContext(string $orgId, string $domainId): array
    {
        $ctx = self::loadDomainLink($orgId, $domainId);
        ['d' => $d, 'client' => $client, 'zone' => $zone] = $ctx;
        $key = Dkim::activeDkimKey($domainId);
        $name = (string) $d->name;
        $desired = [
            'domain' => $name,
            'expectedMx' => array_values(array_filter((array) json_decode($d->expected_mx ?? '[]', true), 'is_string')),
            'spfInclude' => $d->spf_include ?? null, 'dmarcRua' => $d->dmarc_rua ?? null,
            'dkim' => $key ? ['selector' => $key->selector, 'txt' => $key->public_txt] : null,
            // Only a stored "pass" counts: unknown, pending, warn and fail all keep a proposed DMARC at p=none.
            'dkimPassing' => $d->dkim_status === 'pass',
        ];
        $state = [
            'mx' => $client->listRecords($zone, 'MX', $name),
            'apexTxt' => $client->listRecords($zone, 'TXT', $name),
            'dmarcTxt' => $client->listRecords($zone, 'TXT', "_dmarc.$name"),
            'dkimTxt' => $key ? $client->listRecords($zone, 'TXT', "{$key->selector}._domainkey.$name") : [],
            'dkimCname' => $key ? $client->listRecords($zone, 'CNAME', "{$key->selector}._domainkey.$name") : [],
        ];

        return [...$ctx, 'desired' => $desired, 'state' => $state];
    }

    /** @return array<string, mixed> the plan (read-only: nothing is written) */
    public static function planDomainDns(string $orgId, string $domainId): array
    {
        ['account' => $account, 'desired' => $desired, 'state' => $state] = self::loadContext($orgId, $domainId);

        return [
            ...self::computePlan($desired, $state),
            'writesEnabled' => (bool) $account->allow_writes, 'providerKind' => $account->kind,
            'current' => [
                'mx' => array_map(fn ($r) => ($r['priority'] ?? 'undefined').' '.$r['content'], $state['mx']),
                'apexTxt' => array_map(fn ($r) => Names::normTxt($r['content']), $state['apexTxt']),
                'dmarc' => array_map(fn ($r) => Names::normTxt($r['content']), $state['dmarcTxt']),
            ],
        ];
    }

    /** Every write (applied or failed) is logged with before/after so it can be audited and rolled back. */
    private static function logChange(Actor $actor, string $domainId, string $accountId, array $c): int
    {
        return (int) DB::table('dns_changes')->insertGetId([
            'org_id' => $actor->orgId, 'domain_id' => $domainId, 'dns_account_id' => $accountId, 'action' => $c['action'],
            'record_type' => $c['type'], 'record_name' => $c['name'], 'record_id' => $c['recordId'] ?? null,
            'previous_content' => $c['previous'] ?? null, 'new_content' => $c['content'] ?? null, 'priority' => $c['priority'] ?? null, 'ttl' => $c['ttl'] ?? null,
            'previous_priority' => $c['previousPriority'] ?? null, 'previous_ttl' => $c['previousTtl'] ?? null, 'status' => $c['status'],
            'error' => isset($c['error']) ? mb_substr($c['error'], 0, 500) : null, 'applied_by' => $actor->label, 'source' => $c['source'],
        ]);
    }

    /**
     * @param  list<string>  $approvedIds
     * @return array{results: list<array{id: string, status: string, error?: string}>}
     */
    public static function applyDomainDns(Actor $actor, string $domainId, array $approvedIds): array
    {
        if (! $approvedIds) {
            throw ApiError::badRequest('Approve at least one change');
        }
        ['account' => $account, 'client' => $client, 'zone' => $zone, 'desired' => $desired, 'state' => $state] = self::loadContext($actor->orgId, $domainId);
        if (! $account->allow_writes) {
            throw ApiError::forbidden('DNS writes are disabled for this account. An owner must enable them explicitly.');
        }
        $plan = self::computePlan($desired, $state);
        $results = [];
        foreach ($approvedIds as $id) {
            $c = null;
            foreach ($plan['changes'] as $x) {
                if ($x['id'] === $id) {
                    $c = $x;
                    break;
                }
            }
            if (! $c) {
                $results[] = ['id' => $id, 'status' => 'stale', 'error' => 'Change no longer in the plan (zone changed since review); re-plan and approve again'];

                continue;
            }
            $base = ['action' => $c['action'], 'type' => $c['type'], 'name' => $c['name'], 'previous' => $c['previous'] ?? null, 'content' => $c['content'], 'source' => 'plan'];
            try {
                $rec = $c['action'] === 'create'
                    ? $client->createRecord($zone, ['type' => $c['type'], 'name' => $c['name'], 'content' => $c['content'], 'priority' => $c['priority'] ?? null])
                    : $client->updateRecord($zone, $c['recordId'], ['type' => $c['type'], 'name' => $c['name'], 'content' => $c['content']]);
                self::logChange($actor, $domainId, $account->id, [...$base, 'recordId' => $rec['id'], 'priority' => $c['priority'] ?? null, 'status' => 'applied']);
                $results[] = ['id' => $id, 'status' => 'applied'];
            } catch (Throwable $e) {
                self::logChange($actor, $domainId, $account->id, [...$base, 'recordId' => $c['recordId'] ?? null, 'status' => 'failed', 'error' => $e->getMessage()]);
                $results[] = ['id' => $id, 'status' => 'failed', 'error' => $e->getMessage()];
            }
        }
        Audit::log($actor, 'dns.apply', ['type' => 'domain', 'id' => $domainId], ['results' => $results]);

        return ['results' => $results];
    }

    /** @return list<array<string, mixed>> the last 100 changes, newest first */
    public static function dnsHistory(string $orgId, string $domainId): array
    {
        return DB::table('dns_changes')->where('org_id', $orgId)->where('domain_id', $domainId)->orderByDesc('created_at')->orderByDesc('id')->limit(100)
            ->get(['id', 'action', 'record_type', 'record_name', 'previous_content', 'new_content', 'priority', 'status', 'error', 'applied_by', 'rolled_back_by', 'created_at', 'rolled_back_at', 'source'])
            ->map(fn ($r) => Rows::normalize($r, [], [], ['created_at', 'rolled_back_at']))->all();
    }

    /**
     * Rollback: a created record is deleted (we made it); an updated record gets its previous content back;
     * a deleted record is recreated with its previous content.
     *
     * @return array{ok: true}
     */
    public static function rollbackDnsChange(Actor $actor, int $changeId): array
    {
        $ch = DB::table('dns_changes as c')->join('domains as d', 'd.id', '=', 'c.domain_id')->where('c.id', $changeId)->where('c.org_id', $actor->orgId)
            ->selectRaw('c.*, d.dns_zone_id, d.dns_zone_name, d.name AS domain_name')->first();
        if (! $ch) {
            throw ApiError::notFound('DNS change');
        }
        if ($ch->status !== 'applied' || ! in_array($ch->action, ['create', 'update', 'delete'], true)) {
            throw ApiError::conflict('Only applied create/update/delete changes can be rolled back');
        }
        ['account' => $account, 'client' => $client] = self::clientFor($ch->dns_account_id);
        if (! $account->allow_writes) {
            throw ApiError::forbidden('DNS writes are disabled for this account');
        }
        $zone = self::zoneOf((string) $ch->domain_name, (string) $ch->dns_zone_id, $ch->dns_zone_name);
        $newId = $ch->record_id;
        if ($ch->action === 'create') {
            $client->deleteRecord($zone, (string) $ch->record_id);
        } elseif ($ch->action === 'update') {
            $client->updateRecord($zone, (string) $ch->record_id, ['type' => $ch->record_type, 'name' => $ch->record_name, 'content' => (string) $ch->previous_content,
                'priority' => $ch->previous_priority ?? ($ch->record_type === 'MX' ? $ch->priority : null), 'ttl' => $ch->previous_ttl]);
        } else {
            $newId = $client->createRecord($zone, ['type' => $ch->record_type, 'name' => $ch->record_name, 'content' => (string) $ch->previous_content,
                'priority' => $ch->previous_priority, 'ttl' => $ch->previous_ttl])['id'];
        }
        DB::transaction(function () use ($actor, $ch, $changeId, $newId) {
            DB::table('dns_changes')->where('id', $changeId)->update(['status' => 'rolled_back', 'rolled_back_by' => $actor->label, 'rolled_back_at' => now()]);
            DB::table('dns_changes')->insert([
                'org_id' => $actor->orgId, 'domain_id' => $ch->domain_id, 'dns_account_id' => $ch->dns_account_id, 'action' => "rollback_{$ch->action}",
                'record_type' => $ch->record_type, 'record_name' => $ch->record_name, 'record_id' => $newId,
                'previous_content' => $ch->action === 'delete' ? null : $ch->new_content, 'new_content' => $ch->action === 'create' ? null : $ch->previous_content,
                'status' => 'applied', 'applied_by' => $actor->label, 'source' => $ch->source ?? 'plan',
            ]);
            Audit::log($actor, 'dns.rollback', ['type' => 'domain', 'id' => $ch->domain_id], ['change' => $changeId, 'record' => $ch->record_name]);
        });

        return ['ok' => true];
    }

    // ---------------- Record manager ----------------

    private static function isSpf(array $r): bool
    {
        return $r['type'] === 'TXT' && preg_match('/^v=spf1(\s|\z)/i', Names::normTxt($r['content']));
    }

    private static function isDmarc(array $r): bool
    {
        return $r['type'] === 'TXT' && preg_match('/^_dmarc\./', $r['name']) && preg_match('/^v=DMARC1/i', Names::normTxt($r['content']));
    }

    /** Records whose change can break sending or receiving for the whole domain. */
    public static function isSensitive(array $r): bool
    {
        return $r['type'] === 'MX' || self::isSpf($r) || self::isDmarc($r) || (bool) preg_match('/\._domainkey\./', $r['name']);
    }

    private static function isIp(string $s, int $flag = 0): bool
    {
        return filter_var($s, FILTER_VALIDATE_IP, $flag) !== false;
    }

    /**
     * @param  array{type: string, name: string, content: string, priority?: ?int, ttl?: ?int}  $e
     * @return array{type: string, name: string, content: string, priority: ?int, ttl: ?int}
     */
    private static function validateEdit(array $e, string $zoneName): array
    {
        // Like a zone file: "@", a relative label ("mail", "_dmarc"), the full name, or an absolute name ending in ".".
        $trimmed = trim($e['name']) ?: '@';
        $raw = Names::fqdn($trimmed);
        $inZone = fn (string $n) => $n === $zoneName || str_ends_with($n, ".$zoneName");
        $name = $raw === '@' ? $zoneName : ($inZone($raw) || str_ends_with($trimmed, '.') ? $raw : "$raw.$zoneName");
        if (! preg_match(self::HOST_RE, $name) || ! $inZone($name)) {
            throw ApiError::badRequest("Name must be inside $zoneName");
        }
        $type = $e['type'];
        $content = trim($e['content']);
        $priority = $e['priority'] ?? null;
        $ttl = $e['ttl'] ?? null;
        if ($type === 'A' && ! self::isIp($content, FILTER_FLAG_IPV4)) {
            throw ApiError::badRequest('A record needs an IPv4 address');
        }
        if ($type === 'AAAA' && ! self::isIp($content, FILTER_FLAG_IPV6)) {
            throw ApiError::badRequest('AAAA record needs an IPv6 address');
        }
        if ($type === 'CNAME' || $type === 'MX') {
            $content = Names::fqdn($content);
            if (! preg_match(self::HOST_RE, $content) || self::isIp($content)) {
                throw ApiError::badRequest("$type target must be a hostname");
            }
        }
        if ($type === 'CNAME' && $name === $zoneName) {
            throw ApiError::badRequest('A CNAME cannot be placed at the zone apex');
        }
        if ($type === 'TXT') {
            $content = Names::normTxt($content);
            if ($content === '' || mb_strlen($content) > 2048) {
                throw ApiError::badRequest('TXT value must be 1–2048 characters');
            }
        }
        if ($type === 'MX' && ($priority === null || $priority < 0 || $priority > 65535)) {
            throw ApiError::badRequest('MX needs a priority between 0 and 65535');
        }
        if ($ttl !== null && ($ttl < 1 || $ttl > 86400)) {
            throw ApiError::badRequest('TTL must be between 1 and 86400 seconds');
        }

        return ['type' => $type, 'name' => $name, 'content' => $content, 'priority' => $type === 'MX' ? $priority : null, 'ttl' => $ttl];
    }

    /** Refuse edits that would leave the zone in a state receivers treat as broken. */
    private static function checkConflicts(array $next, array $all, ?string $replacingId = null): void
    {
        $others = array_values(array_filter($all, fn ($r) => $r['id'] !== $replacingId && $r['name'] === $next['name']));
        $some = fn (callable $f) => (bool) array_filter($others, $f);
        if ($next['type'] === 'CNAME' && $others) {
            throw ApiError::conflict("{$next['name']} already has other records; a CNAME must be the only record at its name");
        }
        if ($next['type'] !== 'CNAME' && $some(fn ($r) => $r['type'] === 'CNAME')) {
            throw ApiError::conflict("{$next['name']} is a CNAME; other records cannot share its name");
        }
        if (self::isSpf($next) && $some(self::isSpf(...))) {
            throw ApiError::conflict("{$next['name']} already has an SPF record. Two SPF records make SPF fail: edit the existing one instead");
        }
        if (self::isDmarc($next) && $some(self::isDmarc(...))) {
            throw ApiError::conflict("{$next['name']} already has a DMARC record: edit the existing one instead");
        }
        if ($some(fn ($r) => $r['type'] === $next['type'] && $r['content'] === $next['content'] && ($r['priority'] ?? null) === ($next['priority'] ?? null))) {
            throw ApiError::conflict('That exact record already exists');
        }
    }

    /** TXT values as plain text (providers return them quoted or in chunks). */
    private static function plain(array $records): array
    {
        return array_map(fn ($r) => [...$r, 'content' => $r['type'] === 'TXT' ? Names::normTxt($r['content']) : $r['content']], $records);
    }

    /** Sort key that orders names the way the Node list did (punctuation, then digits, then letters). */
    private static function sortKey(string $name): string
    {
        return strtr(strtolower($name), ['_' => "\x01", '-' => "\x02", '.' => "\x03", '*' => "\x04"]);
    }

    /** @return array<string, mixed> the live zone (read-only) */
    public static function listZoneRecords(string $orgId, string $domainId): array
    {
        ['account' => $account, 'client' => $client, 'zone' => $zone] = self::loadDomainLink($orgId, $domainId);
        $records = $client->listAll($zone);
        $order = ['SOA', 'NS', 'A', 'AAAA', 'CNAME', 'MX', 'TXT'];
        $pos = fn (string $t) => ($i = array_search($t, $order, true)) === false ? -1 : $i;
        usort($records, fn ($a, $b) => strlen($a['name']) <=> strlen($b['name'])
            ?: strcmp(self::sortKey($a['name']), self::sortKey($b['name'])) ?: $pos($a['type']) <=> $pos($b['type']));

        return [
            'zone' => $zone['name'], 'providerKind' => $account->kind, 'accountName' => $account->name, 'writesEnabled' => (bool) $account->allow_writes,
            'records' => array_map(fn ($r) => [...$r, 'editable' => in_array($r['type'], self::EDITABLE_TYPES, true), 'sensitive' => self::isSensitive($r)], self::plain($records)),
        ];
    }

    private static function writable(Actor $actor, string $domainId): array
    {
        $ctx = self::loadDomainLink($actor->orgId, $domainId);
        if (! $ctx['account']->allow_writes) {
            throw ApiError::forbidden('DNS writes are disabled for this account. An owner must enable them (Settings → DNS accounts).');
        }

        return $ctx;
    }

    /**
     * @param  array{type: string, name: string, content: string, priority?: ?int, ttl?: ?int, confirmSensitive?: ?bool}  $input
     * @return array<string, mixed> the created record
     */
    public static function createZoneRecord(Actor $actor, string $domainId, array $input): array
    {
        ['account' => $account, 'client' => $client, 'zone' => $zone] = self::writable($actor, $domainId);
        $e = self::validateEdit($input, $zone['name']);
        if (self::isSensitive($e) && empty($input['confirmSensitive'])) {
            throw ApiError::badRequest('This is a mail-authentication record (MX/SPF/DKIM/DMARC). Confirm it explicitly.');
        }
        self::checkConflicts($e, self::plain($client->listAll($zone)));
        $log = ['action' => 'create', 'type' => $e['type'], 'name' => $e['name'], 'content' => $e['content'], 'source' => 'manual'];
        try {
            $rec = $client->createRecord($zone, $e);
        } catch (Throwable $err) {
            self::logChange($actor, $domainId, $account->id, [...$log, 'recordId' => null, 'status' => 'failed', 'error' => $err->getMessage()]);
            throw $err;
        }
        self::logChange($actor, $domainId, $account->id, [...$log, 'recordId' => $rec['id'], 'priority' => $e['priority'], 'ttl' => $e['ttl'], 'status' => 'applied']);
        Audit::log($actor, 'dns.record_create', ['type' => 'domain', 'id' => $domainId], ['type' => $e['type'], 'name' => $e['name']]);

        return $rec;
    }

    /** @return array{cur: array, all: list<array>} */
    private static function findLive(DnsProviderClient $client, array $zone, string $recordId): array
    {
        $all = self::plain($client->listAll($zone));
        $cur = null;
        foreach ($all as $r) {
            if ($r['id'] === $recordId) {
                $cur = $r;
                break;
            }
        }
        if (! $cur) {
            throw ApiError::notFound('DNS record (it may have been changed at the provider; reload)');
        }
        if (! in_array($cur['type'], self::EDITABLE_TYPES, true)) {
            throw ApiError::forbidden("{$cur['type']} records are not editable here");
        }

        return ['cur' => $cur, 'all' => $all];
    }

    /**
     * @param  array{type: string, name: string, content: string, priority?: ?int, ttl?: ?int, confirmSensitive?: ?bool}  $input
     * @return array<string, mixed> the record after the update
     */
    public static function updateZoneRecord(Actor $actor, string $domainId, string $recordId, array $input): array
    {
        ['account' => $account, 'client' => $client, 'zone' => $zone] = self::writable($actor, $domainId);
        ['cur' => $cur, 'all' => $all] = self::findLive($client, $zone, $recordId);
        $e = self::validateEdit($input, $zone['name']);
        if ($e['type'] !== $cur['type']) {
            throw ApiError::badRequest('Changing the record type is not allowed: create a new record and delete the old one');
        }
        if ((self::isSensitive($cur) || self::isSensitive($e)) && empty($input['confirmSensitive'])) {
            throw ApiError::badRequest('This is a mail-authentication record (MX/SPF/DKIM/DMARC). Confirm the change explicitly.');
        }
        self::checkConflicts($e, $all, $recordId);
        $log = ['action' => 'update', 'type' => $e['type'], 'name' => $e['name'], 'previous' => $cur['content'], 'content' => $e['content'], 'source' => 'manual'];
        try {
            $rec = $client->updateRecord($zone, $recordId, $e);
        } catch (Throwable $err) {
            self::logChange($actor, $domainId, $account->id, [...$log, 'recordId' => $recordId, 'status' => 'failed', 'error' => $err->getMessage()]);
            throw $err;
        }
        self::logChange($actor, $domainId, $account->id, [...$log, 'recordId' => ($rec['id'] ?? '') ?: $recordId, 'priority' => $e['priority'], 'ttl' => $e['ttl'],
            'previousPriority' => $cur['priority'] ?? null, 'previousTtl' => $cur['ttl'] ?? null, 'status' => 'applied']);
        Audit::log($actor, 'dns.record_update', ['type' => 'domain', 'id' => $domainId], ['type' => $e['type'], 'name' => $e['name']]);

        return $rec;
    }

    /**
     * Deleting requires the caller to type back the record name; auth records also need confirmSensitive.
     *
     * @param  array{name: string, confirmSensitive?: ?bool}  $confirm
     * @return array{ok: true}
     */
    public static function deleteZoneRecord(Actor $actor, string $domainId, string $recordId, array $confirm): array
    {
        ['account' => $account, 'client' => $client, 'zone' => $zone] = self::writable($actor, $domainId);
        ['cur' => $cur] = self::findLive($client, $zone, $recordId);
        if (Names::fqdn($confirm['name']) !== $cur['name']) {
            throw ApiError::badRequest("Type the record name ({$cur['name']}) to confirm the deletion");
        }
        if (self::isSensitive($cur) && empty($confirm['confirmSensitive'])) {
            throw ApiError::badRequest('This is a mail-authentication record (MX/SPF/DKIM/DMARC). Deleting it can stop mail: confirm explicitly.');
        }
        $log = ['action' => 'delete', 'type' => $cur['type'], 'name' => $cur['name'], 'recordId' => $recordId, 'previous' => $cur['content'], 'source' => 'manual'];
        try {
            $client->deleteRecord($zone, $recordId);
        } catch (Throwable $err) {
            self::logChange($actor, $domainId, $account->id, [...$log, 'status' => 'failed', 'error' => $err->getMessage()]);
            throw $err;
        }
        self::logChange($actor, $domainId, $account->id, [...$log, 'previousPriority' => $cur['priority'] ?? null, 'previousTtl' => $cur['ttl'] ?? null, 'status' => 'applied']);
        Audit::log($actor, 'dns.record_delete', ['type' => 'domain', 'id' => $domainId], ['type' => $cur['type'], 'name' => $cur['name']]);

        return ['ok' => true];
    }
}
