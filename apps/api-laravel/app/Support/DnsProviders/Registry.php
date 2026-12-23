<?php

namespace App\Support\DnsProviders;

use RuntimeException;

/**
 * DNS providers we can write to through their API (port of lib/dnsProviders/index.ts). Detection covers many more
 * (App\Support\NsDetect). `liveTested` is false for adapters built from documentation only: they are tested against
 * the documented request/response shapes but have not run against a real account yet.
 */
final class Registry
{
    public const KINDS = [
        'cloudflare' => ['label' => 'Cloudflare', 'liveTested' => false, 'fields' => [['key' => 'token', 'label' => 'API token', 'hint' => 'Scoped token with Zone → DNS → Edit and Zone → Read']]],
        'godaddy' => ['label' => 'GoDaddy', 'liveTested' => false, 'fields' => [['key' => 'token', 'label' => 'Personal access token', 'hint' => 'Scope domains.dns:update. GoDaddy limits API access to eligible accounts.']]],
        'digitalocean' => ['label' => 'DigitalOcean', 'liveTested' => false, 'fields' => [['key' => 'token', 'label' => 'Personal access token', 'hint' => 'Scopes domain:read/create/update/delete and account:read']]],
        'porkbun' => ['label' => 'Porkbun', 'liveTested' => false, 'fields' => [['key' => 'apiKey', 'label' => 'API key'], ['key' => 'secretKey', 'label' => 'Secret API key', 'hint' => 'Turn on API Access for each domain in your Porkbun account']]],
    ];

    public static function isKind(string $kind): bool
    {
        return isset(self::KINDS[$kind]);
    }

    public static function label(string $kind): string
    {
        return self::KINDS[$kind]['label'] ?? $kind;
    }

    /** The client for an account. Tests may bind 'dns.client_factory' (callable(kind, secret): DnsProviderClient). */
    public static function client(string $kind, string $secret): DnsProviderClient
    {
        if (app()->bound('dns.client_factory')) {
            return app('dns.client_factory')($kind, $secret);
        }

        return self::defaultClient($kind, $secret);
    }

    public static function defaultClient(string $kind, string $secret): DnsProviderClient
    {
        $c = Names::parseCredential($secret);

        return match ($kind) {
            'cloudflare' => new CloudflareClient((string) ($c['token'] ?? '')),
            'godaddy' => new GoDaddyClient((string) ($c['token'] ?? '')),
            'digitalocean' => new DigitalOceanClient((string) ($c['token'] ?? '')),
            'porkbun' => new PorkbunClient((string) ($c['apiKey'] ?? ''), (string) ($c['secretKey'] ?? '')),
            default => throw new RuntimeException("No API adapter for DNS provider \"$kind\""),
        };
    }
}
