<?php

namespace App\Support\DnsProviders;

use App\Providers\Mail\ProviderError;

/**
 * DigitalOcean DNS (API v2). Port of apps/api/src/lib/dnsProviders/digitalocean.ts.
 *   GET /v2/account                     token check
 *   GET /v2/domains/{domain}            zone lookup
 *   GET /v2/domains/{d}/records?type=&name=<fqdn>&per_page=200&page=   names come back relative ("@")
 *   POST/PUT/DELETE /v2/domains/{d}/records[/{id}]
 * MX/CNAME targets are sent as FQDNs with a trailing dot.
 */
final class DigitalOceanClient implements DnsProviderClient
{
    public function __construct(private readonly string $token, private readonly string $base = 'https://api.digitalocean.com/v2') {}

    public function kind(): string
    {
        return 'digitalocean';
    }

    private function call(string $path, string $method = 'GET', ?array $body = null): mixed
    {
        return JsonCall::call('DigitalOcean', $this->base.$path, $method, ['Authorization' => "Bearer {$this->token}", 'Content-Type' => 'application/json'], $body);
    }

    private function norm(array $r, string $zone): array
    {
        $data = (string) ($r['data'] ?? '');
        $content = preg_match('/^(MX|CNAME|NS)$/', (string) $r['type']) ? ($data === '@' ? $zone : Names::fqdn($data)) : $data;

        return Names::record((string) $r['id'], (string) $r['type'], Names::absName((string) $r['name'], $zone), $content, $r['priority'] ?? null, $r['ttl'] ?? 1800);
    }

    private function body(array $r, string $zone): array
    {
        $data = preg_match('/^(MX|CNAME)$/', $r['type']) ? Names::fqdn($r['content']).'.' : $r['content'];
        $ttl = $r['ttl'] ?? null;

        return ['type' => $r['type'], 'name' => Names::relName($r['name'], $zone), 'data' => $data, 'ttl' => $ttl && $ttl >= 30 ? $ttl : 1800, 'priority' => $r['priority'] ?? null];
    }

    public function verify(): string
    {
        $d = $this->call('/account');

        return 'Account '.($d['account']['status'] ?? 'ok');
    }

    public function findZone(string $domain): ?array
    {
        $labels = explode('.', Names::fqdn($domain));
        for ($i = 0; $i < count($labels) - 1; $i++) {
            $name = implode('.', array_slice($labels, $i));
            try {
                $d = $this->call("/domains/$name");

                return ['id' => (string) $d['domain']['name'], 'name' => (string) $d['domain']['name'], 'status' => 'active'];
            } catch (ProviderError $e) {
                if ($e->httpStatus !== 404) {
                    throw $e;
                }
            }
        }

        return null;
    }

    private function page(array $zone, string $qs): array
    {
        $out = [];
        for ($page = 1; $page <= 50; $page++) {
            $d = $this->call("/domains/{$zone['name']}/records?per_page=200&page=$page$qs");
            $recs = array_values((array) ($d['domain_records'] ?? []));
            foreach ($recs as $r) {
                $out[] = $this->norm($r, $zone['name']);
            }
            if (count($recs) < 200) {
                break;
            }
        }

        return $out;
    }

    public function listRecords(array $zone, string $type, string $name): array
    {
        return $this->page($zone, "&type=$type&name=".Names::enc(Names::fqdn($name)));
    }

    public function listAll(array $zone): array
    {
        return $this->page($zone, '');
    }

    public function createRecord(array $zone, array $r): array
    {
        $d = $this->call("/domains/{$zone['name']}/records", 'POST', $this->body($r, $zone['name']));

        return $this->norm($d['domain_record'], $zone['name']);
    }

    public function updateRecord(array $zone, string $id, array $r): array
    {
        $d = $this->call("/domains/{$zone['name']}/records/$id", 'PUT', $this->body($r, $zone['name']));

        return $this->norm($d['domain_record'], $zone['name']);
    }

    public function deleteRecord(array $zone, string $id): void
    {
        $this->call("/domains/{$zone['name']}/records/$id", 'DELETE');
    }
}
