<?php

namespace App\Services;

use App\Support\Actor;
use App\Support\ApiError;
use App\Support\Dns\DnsHealth;
use App\Support\Dns\DnsLookup;
use App\Support\DnsProviders\Names;
use App\Support\DnsProviders\Registry;
use App\Support\DomainConnect as Dc;
use App\Support\Rows;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * "Connect DNS" for one domain, without anyone typing a provider or registrar. Port of apps/api/src/services/domainConnect.ts.
 *   1. the DNS host is detected from public NS records;
 *   2. API mode: a linked API account (Cloudflare, GoDaddy, DigitalOcean, Porkbun) gets a reviewed plan;
 *   3. Domain Connect: the DNS host advertises Domain Connect and has onboarded our template: one click, the owner approves at the provider;
 *   4. Manual: the exact records to paste, always available.
 * Nothing here writes DNS by itself. Domain Connect changes are approved by the domain owner on the provider's own page.
 *
 * Lookups go through Domains::lookups() ('dns.lookups' binding) and HTTP through Laravel's Http client, so tests fake both.
 */
final class DomainConnect
{
    private const DOMAIN_JSON = ['nameservers' => null, 'domain_connect' => null, 'auto_setup' => null, 'expected_mx' => []];

    /** @return list<DnsLookup> */
    public static function lookups(): array
    {
        return Domains::lookups();
    }

    /**
     * Our Domain Connect identity. Returns the missing settings when it isn't configured.
     *
     * @return array{config: ?array<string, string>, missing: list<string>}
     */
    public static function domainConnectConfig(): array
    {
        $c = (array) config('mailinfra.domain_connect');
        $key = str_replace('\n', "\n", (string) ($c['private_key'] ?? ''));
        if ($key === '' && ! empty($c['private_key_file'])) {
            $key = is_readable($c['private_key_file']) ? (string) @file_get_contents($c['private_key_file']) : '';
        }
        $missing = array_values(array_filter([
            empty($c['provider_id']) ? 'DOMAIN_CONNECT_PROVIDER_ID' : null,
            empty($c['key_domain']) ? 'DOMAIN_CONNECT_KEY_DOMAIN' : null,
            $key === '' ? 'DOMAIN_CONNECT_PRIVATE_KEY' : null,
        ]));
        if ($missing) {
            return ['config' => null, 'missing' => $missing];
        }

        return ['config' => [
            'providerId' => (string) $c['provider_id'], 'providerName' => (string) $c['provider_name'], 'serviceId' => (string) $c['service_id'],
            'keyDomain' => (string) $c['key_domain'], 'keyHost' => (string) $c['key_host'], 'privateKeyPem' => $key,
            'redirectDomain' => (string) parse_url((string) config('mailinfra.app_origin'), PHP_URL_HOST),
        ], 'missing' => []];
    }

    public static function redirectUri(): string
    {
        return preg_replace('/\/\z/', '', (string) config('mailinfra.app_origin')).'/dns/connect-return';
    }

    /** @return array<string, mixed> the domain row with its provider's name, MX and SPF include (JSON columns decoded) */
    private static function loadDomain(string $orgId, string $domainId): array
    {
        $d = DB::table('domains as d')->leftJoin('providers as p', 'p.id', '=', 'd.provider_id')->where('d.id', $domainId)->where('d.org_id', $orgId)
            ->selectRaw('d.*, p.name AS provider_name, p.expected_mx, p.spf_include')->first();
        if (! $d) {
            throw ApiError::notFound('Domain');
        }

        return Rows::normalize($d, self::DOMAIN_JSON);
    }

    /**
     * The records this domain needs (from its provider and DKIM key), compared with live public DNS.
     * Also decides which Domain Connect groups are safe to request (see App\Support\DomainConnect conflict notes).
     *
     * @param  array<string, mixed>  $d  a row from loadDomain()
     * @return array{records: list<array<string, mixed>>, groups: list<string>, skipped: list<array{group: string, reason: string}>, variables: array<string, string>}
     */
    public static function requiredRecords(array $d): array
    {
        $name = (string) $d['name'];
        $lookups = self::lookups();
        $first = function (callable $fn) use ($lookups): array {
            foreach ($lookups as $l) {
                try {
                    return $fn($l);
                } catch (Throwable) {
                    // next resolver
                }
            }

            return [];
        };
        $mx = $first(fn (DnsLookup $l) => $l->mx($name));
        $apex = $first(fn (DnsLookup $l) => $l->txt($name));
        $dmarc = $first(fn (DnsLookup $l) => $l->txt("_dmarc.$name"));
        $key = Dkim::activeDkimKey($d['id']);
        $dkimHost = $key ? "{$key->selector}._domainkey" : null;
        $dkimTxt = $key ? $first(fn (DnsLookup $l) => $l->txt("$dkimHost.$name")) : [];

        $records = $groups = $skipped = $variables = [];
        $bare = fn ($h) => preg_replace('/\.\z/', '', strtolower((string) $h));
        $have = array_map(fn ($m) => $bare($m['exchange']), $mx);
        $expected = array_map($bare, array_values(is_array($d['expected_mx'] ?? null) ? $d['expected_mx'] : []));
        foreach ($expected as $i => $h) {
            $records[] = ['group' => 'mx', 'type' => 'MX', 'host' => '@', 'value' => $h, 'priority' => ($i + 1) * 10, 'present' => in_array($h, $have, true)];
        }
        if ($expected) {
            $variables['mx'] = $expected[0];
            if (! array_diff($expected, $have)) {
                // already right
            } elseif ($have) {
                $skipped[] = ['group' => 'mx', 'reason' => 'The domain already has MX records ('.implode(', ', $have).'). Domain Connect would replace them, so MX is left out: change it deliberately if mail should move.'];
            } elseif (count($expected) > 1) {
                $skipped[] = ['group' => 'mx', 'reason' => 'The provider needs more than one MX record; Domain Connect sets one. Add them by API or by hand.'];
            } else {
                $groups[] = 'mx';
            }
        }

        $spf = array_values(array_filter(array_map(Names::normTxt(...), $apex), fn ($t) => preg_match('/^v=spf1(\s|\z)/i', $t)));
        $include = $d['spf_include'] ?? null;
        if ($include) {
            $variables['spfinclude'] = $include;
            $ok = count($spf) === 1 && ! array_filter(DnsHealth::analyseSpf($spf[0], $include)['issues'], fn ($i) => str_starts_with($i, 'Missing provider include'));
            $rec = ['group' => 'spf', 'type' => 'TXT', 'host' => '@',
                'value' => count($spf) === 1 && ! $ok ? "merge include:$include into: {$spf[0]}" : "v=spf1 include:$include ~all", 'present' => $ok];
            $note = count($spf) > 1 ? count($spf).' SPF records exist: merge them into one first'
                : (count($spf) === 1 && ! $ok ? 'Add the include to the existing SPF record (one SPF record per domain)' : null);
            if ($note !== null) {
                $rec['note'] = $note;
            }
            $records[] = $rec;
            if (count($spf) > 1) {
                $skipped[] = ['group' => 'spf', 'reason' => 'Several SPF records exist; fix them by hand first'];
            } elseif (! $ok) {
                $groups[] = 'spf';
            }
        }

        $strip = fn (string $s) => preg_replace('/\s+/', '', $s);
        if ($key && $dkimHost) {
            $present = in_array($strip((string) $key->public_txt), array_map(fn ($t) => $strip(Names::normTxt($t)), $dkimTxt), true);
            $records[] = ['group' => 'dkim', 'type' => 'TXT', 'host' => $dkimHost, 'value' => $key->public_txt, 'present' => $present];
            $variables['dkimhost'] = $dkimHost;
            $variables['dkimvalue'] = $key->public_txt;
            if (! $present && $dkimTxt) {
                $skipped[] = ['group' => 'dkim', 'reason' => "$dkimHost already holds a different key; it is never overwritten. Use a new selector."];
            } elseif (! $present) {
                $groups[] = 'dkim';
            }
        } elseif (! empty($d['dkim_selector'])) {
            $records[] = ['group' => 'dkim', 'type' => 'TXT', 'host' => "{$d['dkim_selector']}._domainkey", 'value' => '(value from your mail provider)',
                'present' => ($d['dkim_status'] ?? null) === 'pass', 'note' => 'DKIM for '.($d['provider_name'] ?? 'this provider').' is published with the value the provider gives you'];
        }

        $dmarcRecs = array_values(array_filter(array_map(Names::normTxt(...), $dmarc), fn ($t) => preg_match('/^v=DMARC1/i', $t)));
        $dmarcValue = 'v=DMARC1; p=none; '.(! empty($d['dmarc_rua']) ? "rua=mailto:{$d['dmarc_rua']}; " : '').'adkim=r; aspf=r';
        $records[] = ['group' => 'dmarc', 'type' => 'TXT', 'host' => '_dmarc', 'value' => $dmarcRecs[0] ?? $dmarcValue, 'present' => count($dmarcRecs) > 0,
            'note' => $dmarcRecs ? 'Existing DMARC record is kept as is' : 'Starts in monitoring mode (p=none)'];
        if (! $dmarcRecs) {
            $groups[] = 'dmarc';
            $variables['dmarc'] = $dmarcValue;
        }

        return ['records' => $records, 'groups' => $groups, 'skipped' => $skipped, 'variables' => $variables];
    }

    /**
     * Domain Connect discovery for the domain, cached on the domain row for six hours.
     *
     * @return array{status: string, message?: string, settings?: array<string, mixed>}
     */
    private static function discoverFor(array $d, bool $refresh): array
    {
        $fresh = ! empty($d['domain_connect_checked_at']) && Carbon::parse($d['domain_connect_checked_at'], 'UTC')->diffInSeconds(now(), true) < 6 * 3600;
        if (! $refresh && $fresh && is_array($d['domain_connect'] ?? null) && $d['domain_connect']) {
            return $d['domain_connect'];
        }
        $txt = function (string $n): array {
            foreach (self::lookups() as $l) {
                try {
                    return $l->txt($n);
                } catch (Throwable) {
                    // next resolver
                }
            }

            return [];
        };
        $r = Dc::discover((string) $d['name'], $txt);
        $out = $r['status'] === 'found' ? ['status' => 'found', 'settings' => $r['settings']] : ['status' => $r['status'], 'message' => $r['message']];
        DB::table('domains')->where('id', $d['id'])->update([
            'domain_connect' => json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'domain_connect_checked_at' => now(),
        ]);

        return $out;
    }

    private static function account(?object $a): ?array
    {
        return $a ? Rows::normalize($a, [], ['allow_writes']) : null;
    }

    /**
     * @param  array{refresh?: bool}  $opts
     * @return array<string, mixed>
     */
    public static function connectOverview(string $orgId, string $domainId, array $opts = []): array
    {
        $refresh = ! empty($opts['refresh']);
        $d = self::loadDomain($orgId, $domainId);
        $detectError = null;
        if ($refresh || empty($d['dns_detected_at'])) {
            // A failed NS lookup leaves the host unknown; the records to add are still worked out.
            try {
                DnsAutomation::detectDomainProvider($orgId, $domainId);
            } catch (Throwable $e) {
                $detectError = "Nameserver lookup failed: {$e->getMessage()}";
            }
            $d = self::loadDomain($orgId, $domainId);
        }
        $cols = ['id', 'name', 'kind', 'allow_writes'];
        $accounts = $d['dns_detected_kind']
            ? DB::table('dns_accounts')->where('org_id', $orgId)->where('kind', $d['dns_detected_kind'])->orderBy('created_at')->get($cols)->map(self::account(...))->all()
            : [];
        $linked = $d['dns_account_id'] ? self::account(DB::table('dns_accounts')->where('id', $d['dns_account_id'])->first($cols)) : null;
        $req = self::requiredRecords($d);
        $dc = self::discoverFor($d, $refresh);
        ['config' => $cfg, 'missing' => $missing] = self::domainConnectConfig();

        $s = $dc['settings'] ?? [];
        $pname = $s['providerDisplayName'] ?? $s['providerName'] ?? null;
        if ($dc['status'] !== 'found') {
            $dcState = ['status' => $dc['status'] === 'error' ? 'error' : 'unsupported', 'message' => $dc['message'] ?? 'Not available'];
        } elseif (empty($s['urlSyncUX'])) {
            $dcState = ['status' => 'unsupported', 'message' => "$pname supports Domain Connect, but not the one-click (synchronous) flow", 'providerName' => $s['providerName']];
        } elseif (! $cfg) {
            $dcState = ['status' => 'not_configured', 'message' => "Domain Connect is available at $pname, but this panel is not set up for it yet (missing ".implode(', ', $missing).')', 'providerName' => $s['providerName']];
        } else {
            $sup = Dc::templateSupported($s, $cfg['providerId'], $cfg['serviceId']);
            $dcState = $sup === true ? ['status' => 'available', 'message' => "One click: $pname shows the changes and the domain owner approves them there", 'providerName' => $pname, 'groups' => $req['groups']]
                : ($sup === false ? ['status' => 'template_missing', 'message' => "$pname supports Domain Connect but has not onboarded our template yet ({$cfg['providerId']}/{$cfg['serviceId']})", 'providerName' => $pname]
                    : ['status' => 'error', 'message' => "Could not ask $pname whether our template is supported", 'providerName' => $pname]);
        }

        $apiSupported = ! empty($d['dns_detected_kind']) && Registry::isKind($d['dns_detected_kind']);
        $missingCount = count(array_filter($req['records'], fn ($r) => ! $r['present']));
        $recommended = $linked ? 'api' : ($dcState['status'] === 'available' ? 'domain_connect' : ($apiSupported && $accounts ? 'api' : 'manual'));

        return [
            'domain' => ['id' => $d['id'], 'name' => $d['name'], 'provider' => $d['provider_name']],
            'detected' => ['kind' => $d['dns_detected_kind'], 'label' => $d['dns_detected_label'], 'nameservers' => $d['nameservers'] ?? [],
                'checkedAt' => Rows::iso($d['dns_detected_at']), 'apiSupported' => $apiSupported, 'error' => $detectError],
            'api' => ['linked' => $linked, 'candidates' => $accounts, 'zoneId' => $d['dns_zone_id']],
            'domainConnect' => $dcState,
            'manual' => ['records' => $req['records'], 'missing' => $missingCount],
            'skippedGroups' => $req['skipped'],
            'recommended' => $recommended,
            'upToDate' => $missingCount === 0,
        ];
    }

    /**
     * Build the signed apply URL for the operator's browser. The DNS provider asks the owner to approve.
     *
     * @return array{url: string, groups: list<string>, providerName: string}
     */
    public static function startDomainConnect(Actor $actor, string $domainId): array
    {
        ['config' => $cfg, 'missing' => $missing] = self::domainConnectConfig();
        if (! $cfg) {
            throw ApiError::badRequest('Domain Connect is not configured (missing '.implode(', ', $missing).'). See docs/DNS_CONNECT.md.');
        }
        $d = self::loadDomain($actor->orgId, $domainId);
        $dc = self::discoverFor($d, true);
        $s = $dc['settings'] ?? [];
        if ($dc['status'] !== 'found' || empty($s['urlSyncUX'])) {
            throw ApiError::badRequest($dc['message'] ?? 'This DNS provider does not offer one-click Domain Connect');
        }
        if (Dc::templateSupported($s, $cfg['providerId'], $cfg['serviceId']) !== true) {
            throw ApiError::conflict("{$s['providerName']} has not onboarded our Domain Connect template yet. Use the API or the copy-paste records.");
        }
        $req = self::requiredRecords($d);
        if (! $req['groups']) {
            throw ApiError::conflict('Nothing to add: the records Domain Connect can set are already in place (or deliberately left out, see notes)');
        }
        $state = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
        $has = fn (string $g) => in_array($g, $req['groups'], true);
        $vars = array_filter($req['variables'], fn ($k) => ($k === 'mx' && $has('mx')) || ($k === 'spfinclude' && $has('spf'))
            || (str_starts_with($k, 'dkim') && $has('dkim')) || ($k === 'dmarc' && $has('dmarc')), ARRAY_FILTER_USE_KEY);
        $url = Dc::buildApplyUrl($s, $cfg, ['domain' => (string) $d['name'], 'groups' => $req['groups'], 'variables' => $vars, 'redirectUri' => self::redirectUri(), 'state' => $state]);
        DB::table('domain_connect_sessions')->insert([
            'id' => (string) Str::uuid(), 'org_id' => $actor->orgId, 'domain_id' => $domainId, 'state' => $state, 'provider_name' => $s['providerName'],
            'groups' => json_encode($req['groups']), 'variables' => json_encode((object) $vars, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'started_by' => $actor->label,
        ]);
        Audit::log($actor, 'dns.domain_connect_start', ['type' => 'domain', 'id' => $domainId], ['provider' => $s['providerName'], 'groups' => $req['groups']]);

        return ['url' => $url, 'groups' => $req['groups'], 'providerName' => $s['providerName']];
    }

    /**
     * The provider redirects the browser back with ?state=…[&error=…]. We never trust that alone:
     * the result is whatever public DNS shows afterwards.
     *
     * @param  array{state: string, error?: ?string}  $input
     * @return array{status: string, domainId: string, message: ?string}
     */
    public static function completeDomainConnect(Actor $actor, array $input): array
    {
        $s = DB::table('domain_connect_sessions')->where('state', $input['state'])->where('org_id', $actor->orgId)->first();
        if (! $s) {
            throw ApiError::notFound('Domain Connect session');
        }
        if ($s->status !== 'started') {
            return ['status' => $s->status, 'domainId' => $s->domain_id, 'message' => $s->message];
        }
        $finish = fn (string $status, ?string $message) => DB::table('domain_connect_sessions')->where('id', $s->id)
            ->update(['status' => $status, 'message' => $message, 'returned_at' => now()]);
        if (Carbon::parse($s->created_at, 'UTC')->diffInSeconds(now(), true) > 3600) {
            DB::table('domain_connect_sessions')->where('id', $s->id)->update(['status' => 'expired', 'returned_at' => now()]);

            return ['status' => 'expired', 'domainId' => $s->domain_id, 'message' => 'This link is older than an hour. Start again.'];
        }
        $error = $input['error'] ?? null;
        if ($error) {
            $msg = $error === 'access_denied' ? 'The change was cancelled at the DNS provider' : 'The DNS provider returned: '.mb_substr($error, 0, 200);
            $finish('error', $msg);
            Audit::log($actor, 'dns.domain_connect_error', ['type' => 'domain', 'id' => $s->domain_id], ['error' => mb_substr($error, 0, 200)]);

            return ['status' => 'error', 'domainId' => $s->domain_id, 'message' => $msg];
        }
        $asked = array_values((array) json_decode($s->groups, true));
        $remaining = $asked;
        try {
            Domains::runDnsCheck($actor->orgId, $s->domain_id, self::lookups());
            $req = self::requiredRecords(self::loadDomain($actor->orgId, $s->domain_id));
            $remaining = array_values(array_filter($asked, fn ($g) => in_array($g, $req['groups'], true)));
        } catch (Throwable) {
            // keep remaining = all; the message below says so
        }
        $status = $remaining ? 'incomplete' : 'verified';
        $message = $remaining ? 'Approved at the provider. Still not visible in public DNS: '.implode(', ', $remaining).' (propagation can take a few minutes; re-check later)'
            : 'All requested records are now visible in public DNS';
        $finish($status, $message);
        Audit::log($actor, 'dns.domain_connect_return', ['type' => 'domain', 'id' => $s->domain_id], ['status' => $status, 'remaining' => $remaining]);

        return ['status' => $status, 'domainId' => $s->domain_id, 'message' => $message];
    }

    /** @return list<array<string, mixed>> */
    public static function domainConnectHistory(string $orgId, string $domainId): array
    {
        return DB::table('domain_connect_sessions')->where('org_id', $orgId)->where('domain_id', $domainId)->orderByDesc('created_at')->limit(20)
            ->get(['id', 'provider_name', 'groups', 'status', 'message', 'started_by', 'created_at', 'returned_at'])
            ->map(fn ($r) => Rows::normalize($r, ['groups' => []], [], ['created_at', 'returned_at']))->all();
    }

    /**
     * One row per domain for the DNS page: detection, connection mode and record status.
     *
     * @return list<array<string, mixed>>
     */
    public static function dnsOverview(string $orgId): array
    {
        return DB::table('domains as d')->leftJoin('dns_accounts as a', 'a.id', '=', 'd.dns_account_id')->leftJoin('providers as p', 'p.id', '=', 'd.provider_id')
            ->where('d.org_id', $orgId)->orderBy('d.name')
            ->selectRaw("d.id, d.name, d.dns_provider, d.dns_detected_kind, d.dns_detected_label, d.dns_detected_at, d.nameservers,
                d.dns_account_id, a.name AS dns_account_name, a.allow_writes,
                JSON_UNQUOTE(JSON_EXTRACT(d.domain_connect, '$.status')) AS dc_status,
                JSON_UNQUOTE(JSON_EXTRACT(d.domain_connect, '$.settings.providerName')) AS dc_provider,
                d.mx_status, d.spf_status, d.dkim_status, d.dmarc_status, d.readiness_score, d.dns_checked_at, p.name AS provider_name")
            ->get()->map(fn ($r) => Rows::normalize($r, ['nameservers' => null], ['allow_writes'], ['dns_detected_at', 'dns_checked_at']))->all();
    }
}
