<?php

namespace App\Support\DnsProviders;

use App\Providers\Mail\ProviderError;

/**
 * GoDaddy DNS, API v3 with a Personal Access Token. Port of apps/api/src/lib/dnsProviders/godaddy.ts.
 *   GET    /v3/domains/zones/{zone}/dns-records?type=&name=
 *   POST   /v3/domains/zones/{zone}/dns-records            { name (relative, "@"), type, data, ttl, priority? }
 *   PUT    /v3/domains/zones/{zone}/dns-records/{recordId} (full replace)
 *   DELETE /v3/domains/zones/{zone}/dns-records/{recordId}
 * Needs scope domains.dns:update. GoDaddy limits API access by account eligibility (403 with a code).
 * NOT VERIFIED against a live account: the list wrapper and id field are parsed leniently.
 */
final class GoDaddyClient implements DnsProviderClient
{
    public function __construct(private readonly string $token, private readonly string $base = 'https://api.godaddy.com') {}

    public function kind(): string
    {
        return 'godaddy';
    }

    private function call(string $path, string $method = 'GET', ?array $body = null): mixed
    {
        return JsonCall::call('GoDaddy', $this->base.$path, $method,
            ['Authorization' => "Bearer {$this->token}", 'Content-Type' => 'application/json', 'Accept' => 'application/json'], $body);
    }

    private static function items(mixed $d): array
    {
        if (! is_array($d)) {
            return [];
        }

        return array_is_list($d) ? $d : ($d['records'] ?? $d['items'] ?? $d['data'] ?? $d['dnsRecords'] ?? []);
    }

    private function norm(array $r, string $zone): array
    {
        $data = (string) ($r['data'] ?? $r['value'] ?? $r['content'] ?? '');
        $type = (string) ($r['type'] ?? '');

        return Names::record((string) ($r['recordId'] ?? $r['id'] ?? ''), $type, Names::absName((string) ($r['name'] ?? '@'), $zone),
            preg_match('/^(MX|CNAME|NS)$/', $type) ? Names::fqdn($data) : $data, $r['priority'] ?? null, $r['ttl'] ?? 3600);
    }

    private function body(array $r, string $zone): array
    {
        $b = ['name' => Names::relName($r['name'], $zone), 'type' => $r['type'], 'data' => $r['content'], 'ttl' => max(600, $r['ttl'] ?? 3600)];
        if (($r['priority'] ?? null) !== null) {
            $b['priority'] = $r['priority'];
        }

        return $b;
    }

    private function records(string $zone, string $qs = ''): array
    {
        return array_map(fn ($r) => $this->norm((array) $r, $zone), array_values(self::items($this->call("/v3/domains/zones/$zone/dns-records$qs"))));
    }

    public function verify(): string
    {
        $this->call('/v3/domains/zones?limit=1');

        return 'Token accepted';
    }

    public function findZone(string $domain): ?array
    {
        $labels = explode('.', Names::fqdn($domain));
        for ($i = 0; $i < count($labels) - 1; $i++) {
            $name = implode('.', array_slice($labels, $i));
            try {
                $this->records($name, '?type=NS');

                return ['id' => $name, 'name' => $name, 'status' => 'active'];
            } catch (ProviderError $e) {
                if ($e->httpStatus !== 404) {
                    throw $e;
                }
            }
        }

        return null;
    }

    public function listRecords(array $zone, string $type, string $name): array
    {
        return $this->records($zone['name'], "?type=$type&name=".Names::enc(Names::relName($name, $zone['name'])));
    }

    public function listAll(array $zone): array
    {
        return $this->records($zone['name']);
    }

    public function createRecord(array $zone, array $r): array
    {
        $body = $this->body($r, $zone['name']);
        $d = $this->call("/v3/domains/zones/{$zone['name']}/dns-records", 'POST', $body);
        $rec = is_array($d) ? (array_is_list($d) ? ($d[0] ?? []) : ($d['record'] ?? $d)) : [];

        return $this->norm([...$body, ...(array) $rec], $zone['name']);
    }

    public function updateRecord(array $zone, string $id, array $r): array
    {
        $this->call("/v3/domains/zones/{$zone['name']}/dns-records/$id", 'PUT', $this->body($r, $zone['name']));

        return Names::record($id, $r['type'], Names::fqdn($r['name']), $r['content'], $r['priority'] ?? null, $r['ttl'] ?? 3600);
    }

    public function deleteRecord(array $zone, string $id): void
    {
        $this->call("/v3/domains/zones/{$zone['name']}/dns-records/$id", 'DELETE');
    }
}
