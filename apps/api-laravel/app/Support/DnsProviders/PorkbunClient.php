<?php

namespace App\Support\DnsProviders;

use App\Providers\Mail\ProviderError;
use Throwable;

/**
 * Porkbun (API v3). Port of apps/api/src/lib/dnsProviders/porkbun.ts. Auth via X-API-Key / X-Secret-API-Key headers.
 *   POST /ping                             key check
 *   POST /dns/retrieve/{domain}            → { status, records:[{id,name,type,content,ttl,prio}] }  (id/ttl/prio are strings)
 *   POST /dns/create/{domain}              { name (subdomain, "" = apex), type, content, ttl, prio } → { id }
 *   POST /dns/edit/{domain}/{id}           POST /dns/delete/{domain}/{id}
 * "API Access" must be switched on per domain in the Porkbun account (API_ACCESS_DISABLED otherwise).
 */
final class PorkbunClient implements DnsProviderClient
{
    public function __construct(private readonly string $apiKey, private readonly string $secretKey, private readonly string $base = 'https://api.porkbun.com/api/json/v3') {}

    public function kind(): string
    {
        return 'porkbun';
    }

    private function call(string $path, array $body = []): mixed
    {
        try {
            $d = JsonCall::call('Porkbun', $this->base.$path, 'POST',
                ['Content-Type' => 'application/json', 'X-API-Key' => $this->apiKey, 'X-Secret-API-Key' => $this->secretKey], $body);
        } catch (ProviderError $e) {
            if (preg_match('/API_ACCESS_DISABLED/i', $e->getMessage())) {
                throw new ProviderError('Porkbun: API access is off for this domain. Turn it on for the domain in your Porkbun account.', true, 403);
            }
            throw $e;
        }
        if (is_array($d) && ! empty($d['status']) && $d['status'] !== 'SUCCESS') {
            throw new ProviderError('Porkbun '.implode('/', array_slice(explode('/', $path), 0, 3)).': '.($d['message'] ?? $d['code'] ?? $d['status']), true);
        }

        return $d;
    }

    private function norm(array $r, string $zone): array
    {
        $content = (string) ($r['content'] ?? '');
        $type = (string) ($r['type'] ?? '');
        $prio = $r['prio'] ?? null;
        $hasPrio = $type === 'MX' || ($prio !== null && $prio !== '' && $prio !== '0');

        return Names::record((string) $r['id'], $type, Names::absName((string) ($r['name'] ?? ''), $zone),
            preg_match('/^(MX|CNAME|NS)$/', $type) ? Names::fqdn($content) : $content, $hasPrio ? (int) ($prio ?? 0) : null, (int) ($r['ttl'] ?? 600));
    }

    private function body(array $r, string $zone): array
    {
        $b = ['name' => Names::relName($r['name'], $zone, ''), 'type' => $r['type'], 'content' => $r['content'], 'ttl' => (string) max(600, $r['ttl'] ?? 600)];
        if (($r['priority'] ?? null) !== null) {
            $b['prio'] = (string) $r['priority'];
        }

        return $b;
    }

    public function verify(): string
    {
        $this->call('/ping');

        return 'API key accepted';
    }

    public function findZone(string $domain): ?array
    {
        $labels = explode('.', Names::fqdn($domain));
        for ($i = 0; $i < count($labels) - 1; $i++) {
            $name = implode('.', array_slice($labels, $i));
            try {
                $this->call("/dns/retrieve/$name");

                return ['id' => $name, 'name' => $name, 'status' => 'active'];
            } catch (Throwable $e) {
                if ($e instanceof ProviderError && $e->httpStatus === 403) {
                    throw $e;
                }
            }
        }

        return null;
    }

    public function listAll(array $zone): array
    {
        $d = $this->call("/dns/retrieve/{$zone['name']}");

        return array_map(fn ($r) => $this->norm((array) $r, $zone['name']), array_values((array) ($d['records'] ?? [])));
    }

    public function listRecords(array $zone, string $type, string $name): array
    {
        return array_values(array_filter($this->listAll($zone), fn ($r) => $r['type'] === $type && $r['name'] === Names::fqdn($name)));
    }

    public function createRecord(array $zone, array $r): array
    {
        $d = $this->call("/dns/create/{$zone['name']}", $this->body($r, $zone['name']));

        return Names::record((string) ($d['id'] ?? ''), $r['type'], Names::fqdn($r['name']), $r['content'], $r['priority'] ?? null, max(600, $r['ttl'] ?? 600));
    }

    public function updateRecord(array $zone, string $id, array $r): array
    {
        $this->call("/dns/edit/{$zone['name']}/$id", $this->body($r, $zone['name']));

        return Names::record($id, $r['type'], Names::fqdn($r['name']), $r['content'], $r['priority'] ?? null, max(600, $r['ttl'] ?? 600));
    }

    public function deleteRecord(array $zone, string $id): void
    {
        $this->call("/dns/delete/{$zone['name']}/$id");
    }
}
