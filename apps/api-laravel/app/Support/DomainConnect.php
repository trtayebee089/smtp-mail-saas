<?php

namespace App\Support;

use App\Support\DnsProviders\Names;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Domain Connect (spec v2, github.com/Domain-Connect/spec), synchronous flow. Port of apps/api/src/lib/domainConnect.ts.
 *
 *   1. Discovery: TXT _domainconnect.<root zone> → host; GET https://<host>/v2/<domain>/settings
 *      → { providerId, providerName, providerDisplayName?, urlAPI, urlSyncUX?, … }  (404 = provider doesn't host the zone)
 *   2. Template support: GET <urlAPI>/v2/domainTemplates/providers/<ourProviderId>/services/<serviceId>  (2xx = supported)
 *   3. Apply: send the operator's browser to
 *      <urlSyncUX>/v2/domainTemplates/providers/<pid>/services/<sid>/apply?domain=…&<vars>&groupId=…&redirect_uri=…&state=…&sig=…&key=…
 *      The DNS provider shows the exact changes and asks the domain owner to approve them. We never see their credentials.
 *   Signature: RS256 over the exact query string (values URL-encoded, sig/key excluded), base64, appended URL-encoded.
 *
 * Conflict rules that shape what we request (spec §conflicts):
 *   - MX replaces existing MX at the same host  → we only request the "mx" group when the domain has no MX yet.
 *   - TXT Prefix "v=DMARC1" replaces an existing DMARC → "dmarc" only when no DMARC record exists.
 *   - SPFM merges into the existing SPF record (nothing is lost) → always safe.
 *   - DKIM TXT at our own selector host (mode None) → only when that selector has no record yet.
 * The template must be onboarded with each DNS provider before step 2 succeeds.
 *
 * Settings: { providerId, providerName, providerDisplayName?, urlAPI, urlSyncUX?, urlAsyncUX?, width?, height? }.
 * Config: { providerId, providerName, serviceId, keyDomain, keyHost, privateKeyPem, redirectDomain }.
 */
final class DomainConnect
{
    /** Discovery host / API URLs come from public DNS: accept only plain https hostnames (no IPs, ports or path tricks). */
    public static function safeHttpsBase(string $raw): ?string
    {
        if (preg_match('/[\s\\\\]/', $raw)) {
            return null;
        }
        $u = parse_url(str_contains($raw, '://') ? $raw : "https://$raw");
        if (! is_array($u) || strtolower($u['scheme'] ?? '') !== 'https' || isset($u['user']) || isset($u['pass'])) {
            return null;
        }
        if (isset($u['port']) && (int) $u['port'] !== 443) {
            return null;
        }
        $host = strtolower($u['host'] ?? '');
        if ($host === '' || ! preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?\z/', $host) || ! str_contains($host, '.') || str_contains($host, '..')) {
            return null;
        }
        // A browser reads a host whose last label is a number (decimal or 0x hex) as an IPv4 address.
        $labels = explode('.', $host);
        if (preg_match('/^(\d+|0x[0-9a-f]*)\z/', end($labels)) || filter_var($host, FILTER_VALIDATE_IP) || preg_match('/(^|\.)localhost\z/', $host)) {
            return null;
        }

        return "https://$host".rtrim($u['path'] ?? '', '/');
    }

    /**
     * @param  callable(string): list<string>  $txt  TXT lookup
     * @return array{status: 'none'|'error', message: string}|array{status: 'found', settings: array<string, mixed>}
     */
    public static function discover(string $domain, callable $txt): array
    {
        try {
            $hosts = $txt("_domainconnect.$domain");
        } catch (Throwable $e) {
            return ['status' => 'error', 'message' => "DNS lookup failed: {$e->getMessage()}"];
        }
        $base = null;
        foreach ($hosts as $h) {
            if ($base = self::safeHttpsBase(trim((string) $h))) {
                break;
            }
        }
        if (! $base) {
            return ['status' => 'none', 'message' => $hosts ? 'The _domainconnect record is not a valid https host' : 'This DNS provider does not advertise Domain Connect'];
        }
        try {
            $res = Http::withHeaders(['Accept' => 'application/json'])->timeout(10)->get("$base/v2/".Names::enc($domain).'/settings');
            if ($res->status() === 404) {
                return ['status' => 'none', 'message' => 'The Domain Connect provider says it does not host this zone'];
            }
            if (! $res->successful()) {
                return ['status' => 'error', 'message' => "Settings request failed (HTTP {$res->status()})"];
            }
            $s = json_decode($res->body(), true);
            if ($s === null && json_last_error() !== JSON_ERROR_NONE) {
                return ['status' => 'error', 'message' => 'Settings request failed: the response is not JSON'];
            }
            if (! is_array($s) || empty($s['providerId']) || empty($s['providerName']) || empty($s['urlAPI'])) {
                return ['status' => 'error', 'message' => 'Settings response is missing providerId/providerName/urlAPI'];
            }
            $urlApi = is_string($s['urlAPI']) ? self::safeHttpsBase($s['urlAPI']) : null;
            $urlSync = ! empty($s['urlSyncUX']) && is_string($s['urlSyncUX']) ? self::safeHttpsBase($s['urlSyncUX']) : null;
            if (! $urlApi) {
                return ['status' => 'error', 'message' => 'Settings urlAPI is not a valid https URL'];
            }
            $s['urlAPI'] = $urlApi;
            unset($s['urlSyncUX']);
            if ($urlSync) {
                $s['urlSyncUX'] = $urlSync;
            }

            return ['status' => 'found', 'settings' => $s];
        } catch (Throwable $e) {
            $why = $e instanceof ConnectionException && preg_match('/timed? ?out/i', $e->getMessage()) ? 'timeout' : $e->getMessage();

            return ['status' => 'error', 'message' => "Settings request failed: $why"];
        }
    }

    /** true = supported, false = the provider does not know our template, null = could not ask. */
    public static function templateSupported(array $settings, string $providerId, string $serviceId): ?bool
    {
        try {
            $res = Http::timeout(10)->get("{$settings['urlAPI']}/v2/domainTemplates/providers/".Names::enc($providerId).'/services/'.Names::enc($serviceId));
            if ($res->status() === 404) {
                return false;
            }

            return $res->successful() ? true : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** RSA-SHA256 (PKCS#1 v1.5) over the query string, base64: the same bytes as Node's crypto.sign('sha256', …). */
    public static function signQuery(string $query, string $privateKeyPem): string
    {
        $key = openssl_pkey_get_private($privateKeyPem);
        if ($key === false || ! openssl_sign($query, $sig, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('The Domain Connect private key could not be used to sign');
        }

        return base64_encode($sig);
    }

    /**
     * @param  array{domain: string, groups: list<string>, variables: array<string, string>, redirectUri: string, state: string}  $p
     */
    public static function buildApplyUrl(array $settings, array $cfg, array $p): string
    {
        if (empty($settings['urlSyncUX'])) {
            throw new RuntimeException('This provider does not support the synchronous Domain Connect flow');
        }
        $pairs = [['domain', $p['domain']]];
        foreach ($p['variables'] as $k => $v) {
            $pairs[] = [(string) $k, (string) $v];
        }
        array_push($pairs, ['groupId', implode(',', $p['groups'])], ['redirect_uri', $p['redirectUri']], ['state', $p['state']]);
        $query = implode('&', array_map(fn ($kv) => $kv[0].'='.Names::enc($kv[1]), $pairs));
        $sig = self::signQuery($query, $cfg['privateKeyPem']);

        return "{$settings['urlSyncUX']}/v2/domainTemplates/providers/".Names::enc($cfg['providerId']).'/services/'.Names::enc($cfg['serviceId'])
            ."/apply?$query&sig=".Names::enc($sig).'&key='.Names::enc($cfg['keyHost']);
    }

    /**
     * The template we submit to the Domain-Connect/Templates repository (file name: <providerId>.<serviceId>.json).
     *
     * @return array<string, mixed>
     */
    public static function buildTemplate(array $cfg): array
    {
        return [
            'providerId' => $cfg['providerId'],
            'providerName' => $cfg['providerName'],
            'serviceId' => $cfg['serviceId'],
            'serviceName' => 'Mailbox authentication (MX, SPF, DKIM, DMARC)',
            'version' => 1,
            'syncBlock' => false,
            'syncPubKeyDomain' => $cfg['keyDomain'],
            'syncRedirectDomain' => $cfg['redirectDomain'],
            'warnPhishing' => true,
            'hostRequired' => false,
            'description' => 'Publishes the mail records needed to send from mailboxes on this domain. SPF is merged into any existing SPF record.',
            'variableDescription' => 'mx: mail exchanger host; spfinclude: SPF include domain; dkimhost: <selector>._domainkey; dkimvalue: DKIM public key record; dmarc: full DMARC record',
            'records' => [
                ['groupId' => 'mx', 'type' => 'MX', 'host' => '@', 'pointsTo' => '%mx%', 'priority' => 10, 'ttl' => 3600],
                ['groupId' => 'spf', 'type' => 'SPFM', 'host' => '@', 'spfRules' => 'include:%spfinclude%'],
                ['groupId' => 'dkim', 'type' => 'TXT', 'host' => '%dkimhost%', 'data' => '%dkimvalue%', 'ttl' => 3600, 'txtConflictMatchingMode' => 'None'],
                ['groupId' => 'dmarc', 'type' => 'TXT', 'host' => '_dmarc', 'data' => '%dmarc%', 'ttl' => 3600, 'txtConflictMatchingMode' => 'Prefix', 'txtConflictMatchingPrefix' => 'v=DMARC1'],
            ],
        ];
    }

    /** The base64 of the DER (SPKI) form of a PEM public key. */
    public static function spkiBase64(string $publicKeyPem): string
    {
        $key = openssl_pkey_get_public($publicKeyPem);
        $pem = $key === false ? null : (openssl_pkey_get_details($key)['key'] ?? null);
        if (! $pem) {
            throw new RuntimeException('Not a public key');
        }

        return preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem);
    }

    /** The public (SPKI, PEM) half of a PEM private key. */
    public static function publicPemOf(string $privateKeyPem): string
    {
        $key = openssl_pkey_get_private($privateKeyPem);
        $pem = $key === false ? null : (openssl_pkey_get_details($key)['key'] ?? null);
        if (! $pem) {
            throw new RuntimeException('Not a private key');
        }

        return $pem;
    }

    /**
     * Public key TXT records to publish at <keyHost>.<keyDomain>: "p=<n>,a=RS256,d=<base64 DER chunk>".
     *
     * @return list<string>
     */
    public static function publicKeyRecords(string $publicKeyPem, int $chunk = 200): array
    {
        $out = [];
        foreach (str_split(self::spkiBase64($publicKeyPem), $chunk) as $i => $part) {
            $out[] = 'p='.($i + 1).",a=RS256,d=$part";
        }

        return $out;
    }

    /** @return array{privateKeyPem: string, publicKeyPem: string} RSA-2048, PKCS#8 and SPKI PEM */
    public static function generateSigningKey(int $bits = 2048): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => $bits]);
        if ($key === false || ! openssl_pkey_export($key, $private)) {
            throw new RuntimeException('Could not generate an RSA key: '.(openssl_error_string() ?: 'unknown OpenSSL error'));
        }

        return ['privateKeyPem' => $private, 'publicKeyPem' => openssl_pkey_get_details($key)['key']];
    }
}
