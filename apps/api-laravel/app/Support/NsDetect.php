<?php

namespace App\Support;

use App\Support\Dns\NsLookup;

/**
 * Work out who hosts a domain's DNS from its public NS records, so nobody has to type the provider or registrar.
 * Port of apps/api/src/lib/nsDetect.ts. Detection is read-only: it only names the provider. Whether we can *write*
 * depends on an API account being linked (App\Support\DnsProviders) or on Domain Connect.
 */
final class NsDetect
{
    /** Pattern → provider. `kind` matches an API adapter in DnsProviders\Registry when `api` is set. */
    private const KNOWN = [
        ['re' => '/\.ns\.cloudflare\.com\z/', 'kind' => 'cloudflare', 'label' => 'Cloudflare', 'api' => true],
        ['re' => '/\.domaincontrol\.com\z/', 'kind' => 'godaddy', 'label' => 'GoDaddy', 'api' => true],
        ['re' => '/^ns[1-3]\.digitalocean\.com\z/', 'kind' => 'digitalocean', 'label' => 'DigitalOcean', 'api' => true],
        ['re' => '/(^|\.)porkbun\.com\z/', 'kind' => 'porkbun', 'label' => 'Porkbun', 'api' => true],
        ['re' => '/\.registrar-servers\.com\z/', 'kind' => 'namecheap', 'label' => 'Namecheap'],
        ['re' => '/\.awsdns-\d+\.(com|net|org|co\.uk)\z/', 'kind' => 'route53', 'label' => 'Amazon Route 53'],
        ['re' => '/^ns-cloud-[a-e]\d\.googledomains\.com\z/', 'kind' => 'google', 'label' => 'Google Cloud DNS / Squarespace'],
        ['re' => '/\.ui-dns\.(com|de|org|biz)\z/', 'kind' => 'ionos', 'label' => 'IONOS'],
        ['re' => '/\.dns-parking\.com\z/', 'kind' => 'hostinger', 'label' => 'Hostinger'],
        ['re' => '/\.name\.com\z/', 'kind' => 'namecom', 'label' => 'Name.com'],
        ['re' => '/\.gandi\.net\z/', 'kind' => 'gandi', 'label' => 'Gandi'],
        ['re' => '/\.ns\.hetzner\.(com|de)\z/', 'kind' => 'hetzner', 'label' => 'Hetzner'],
        ['re' => '/\.vercel-dns\.com\z/', 'kind' => 'vercel', 'label' => 'Vercel'],
        ['re' => '/\.azure-dns\.(com|net|org|info)\z/', 'kind' => 'azure', 'label' => 'Azure DNS'],
        ['re' => '/\.hover\.com\z/', 'kind' => 'hover', 'label' => 'Hover'],
        ['re' => '/\.dyna-ns\.net\z/', 'kind' => 'dynadot', 'label' => 'Dynadot'],
        ['re' => '/\.dnsowl\.com\z/', 'kind' => 'namesilo', 'label' => 'NameSilo'],
        ['re' => '/\.spaceship\.net\z/', 'kind' => 'spaceship', 'label' => 'Spaceship'],
    ];

    /**
     * @param  list<string>  $ns
     * @return array{kind: ?string, label: string, nameservers: list<string>, apiSupported: bool}
     */
    public static function classifyNameservers(array $ns): array
    {
        $nameservers = array_values(array_unique(array_map(fn ($n) => preg_replace('/\.\z/', '', strtolower((string) $n)), $ns)));
        sort($nameservers, SORT_STRING);
        $matches = fn (array $k, string $n) => (bool) preg_match($k['re'], $n);
        foreach (self::KNOWN as $k) {
            if ($nameservers && count(array_filter($nameservers, fn ($n) => ! $matches($k, $n))) === 0) {
                return ['kind' => $k['kind'], 'label' => $k['label'], 'nameservers' => $nameservers, 'apiSupported' => ! empty($k['api'])];
            }
        }
        // Mixed or unknown nameservers: report the first match if any, otherwise the NS domain itself.
        foreach (self::KNOWN as $k) {
            if (array_filter($nameservers, fn ($n) => $matches($k, $n))) {
                return ['kind' => $k['kind'], 'label' => "{$k['label']} (mixed nameservers)", 'nameservers' => $nameservers, 'apiSupported' => false];
            }
        }
        $base = isset($nameservers[0]) ? implode('.', array_slice(explode('.', $nameservers[0]), -2)) : '';

        return ['kind' => null, 'label' => $base !== '' ? "Unknown ($base)" : 'No nameservers found', 'nameservers' => $nameservers, 'apiSupported' => false];
    }

    /**
     * NS lookup walking up to the registered zone (a subdomain may have no NS of its own).
     *
     * @return array{kind: ?string, label: string, nameservers: list<string>, apiSupported: bool}
     */
    public static function detectDnsProvider(string $domain, NsLookup $lookup): array
    {
        $labels = explode('.', preg_replace('/\.\z/', '', strtolower($domain)));
        for ($i = 0; $i < count($labels) - 1; $i++) {
            $ns = $lookup->ns(implode('.', array_slice($labels, $i)));
            if ($ns) {
                return self::classifyNameservers($ns);
            }
        }

        return self::classifyNameservers([]);
    }
}
