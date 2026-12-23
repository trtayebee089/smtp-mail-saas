<?php

namespace App\Support\DnsProviders;

use App\Providers\Mail\ProviderError;

/**
 * Cloudflare DNS client (API v4). Port of apps/api/src/lib/cloudflare.ts.
 *   GET  /user/tokens/verify
 *   GET  /zones?name=<domain>
 *   GET  /zones/:zone/dns_records?type=&name=&per_page=&page=
 *   POST /zones/:zone/dns_records          { type, name, content, ttl, priority? }
 *   PUT  /zones/:zone/dns_records/:id      { type, name, content, ttl, priority? }
 *   DELETE /zones/:zone/dns_records/:id
 * Use an API token scoped to "Zone → DNS → Edit" for the zones you want automated (and "Zone → Read").
 */
final class CloudflareClient implements DnsProviderClient
{
    public function __construct(private readonly string $token, private readonly string $base = 'https://api.cloudflare.com/client/v4') {}

    public function kind(): string
    {
        return 'cloudflare';
    }

    private function call(string $method, string $path, ?array $body = null): mixed
    {
        $res = JsonCall::send('Cloudflare', $method, $this->base.$path, ['Authorization' => "Bearer {$this->token}", 'Content-Type' => 'application/json'],
            $body === null ? null : JsonCall::encode($body));
        $data = json_decode($res->body(), true);
        if (! $res->successful() || ! is_array($data) || empty($data['success'])) {
            $status = $res->status();
            $msg = implode('; ', array_map(fn ($e) => ($e['code'] ?? '').': '.($e['message'] ?? ''), is_array($data['errors'] ?? null) ? $data['errors'] : [])) ?: "HTTP $status";
            throw new ProviderError("Cloudflare $method ".explode('?', $path)[0]." failed: $msg", $status < 500 && $status !== 429, $status);
        }

        return $data['result'] ?? null;
    }

    private static function norm(array $r): array
    {
        return Names::record((string) $r['id'], (string) $r['type'], Names::fqdn((string) $r['name']), (string) $r['content'], $r['priority'] ?? null, $r['ttl'] ?? 1);
    }

    public function verify(): string
    {
        return 'Token '.($this->call('GET', '/user/tokens/verify')['status'] ?? '');
    }

    public function findZone(string $domain): ?array
    {
        // Walk up so a subdomain finds its parent zone.
        $labels = explode('.', Names::fqdn($domain));
        for ($i = 0; $i < count($labels) - 1; $i++) {
            $r = $this->call('GET', '/zones?name='.Names::enc(implode('.', array_slice($labels, $i))));
            if (! empty($r[0])) {
                return ['id' => (string) $r[0]['id'], 'name' => (string) $r[0]['name'], 'status' => (string) ($r[0]['status'] ?? '')];
            }
        }

        return null;
    }

    public function listRecords(array $zone, string $type, string $name): array
    {
        $r = $this->call('GET', "/zones/{$zone['id']}/dns_records?type=$type&name=".Names::enc(Names::fqdn($name)).'&per_page=100');

        return array_map(self::norm(...), array_values((array) $r));
    }

    public function listAll(array $zone): array
    {
        $out = [];
        for ($page = 1; $page <= 50; $page++) {
            $r = array_values((array) $this->call('GET', "/zones/{$zone['id']}/dns_records?per_page=500&page=$page"));
            array_push($out, ...array_map(self::norm(...), $r));
            if (count($r) < 500) {
                break;
            }
        }

        return $out;
    }

    private function body(array $r): array
    {
        $b = ['type' => $r['type'], 'name' => Names::fqdn($r['name']), 'content' => $r['content'], 'ttl' => $r['ttl'] ?? 1];
        if (($r['priority'] ?? null) !== null) {
            $b['priority'] = $r['priority'];
        }

        return $b;
    }

    public function createRecord(array $zone, array $r): array
    {
        return self::norm($this->call('POST', "/zones/{$zone['id']}/dns_records", $this->body($r)));
    }

    public function updateRecord(array $zone, string $id, array $r): array
    {
        return self::norm($this->call('PUT', "/zones/{$zone['id']}/dns_records/$id", $this->body($r)));
    }

    public function deleteRecord(array $zone, string $id): void
    {
        $this->call('DELETE', "/zones/{$zone['id']}/dns_records/$id");
    }
}
