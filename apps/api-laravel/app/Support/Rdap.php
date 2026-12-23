<?php

namespace App\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Registrar lookup over RDAP (the structured successor of WHOIS), without third-party services.
 * Port of apps/api/src/lib/rdap.ts:
 *   1. IANA's bootstrap file (data.iana.org/rdap/dns.json) maps each TLD to its registry's RDAP server;
 *   2. the registry answers `GET {server}domain/{name}` with the sponsoring registrar as an entity with role "registrar".
 * Some TLDs (e.g. .io) publish no RDAP server; then the result says so and nothing is guessed.
 */
final class Rdap
{
    private const BOOTSTRAP_URL = 'https://data.iana.org/rdap/dns.json';

    private const BOOTSTRAP_TTL_SECONDS = 24 * 3600;

    private const CACHE_KEY = 'rdap.bootstrap';

    public static function resetCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /** @return array{status: int, body: mixed} */
    private static function getJson(string $url, float $timeoutSeconds): array
    {
        $res = Http::withHeaders(['Accept' => 'application/rdap+json, application/json'])->timeout($timeoutSeconds)->get($url);
        $body = $res->body() === '' ? null : json_decode($res->body(), true);

        return ['status' => $res->status(), 'body' => $body];
    }

    private static function serverFor(string $tld, float $timeoutSeconds): ?string
    {
        $map = Cache::get(self::CACHE_KEY);
        if (! is_array($map)) {
            $r = self::getJson(self::BOOTSTRAP_URL, $timeoutSeconds);
            if ($r['status'] !== 200 || ! is_array($r['body']['services'] ?? null)) {
                throw new RuntimeException("IANA RDAP bootstrap answered HTTP {$r['status']}");
            }
            $map = [];
            foreach ($r['body']['services'] as $service) {
                [$tlds, $urls] = [$service[0] ?? [], $service[1] ?? []];
                $url = null;
                foreach ((array) $urls as $u) {
                    if (is_string($u) && str_starts_with($u, 'https://')) {
                        $url = $u;
                        break;
                    }
                }
                if ($url !== null) {
                    foreach ((array) $tlds as $t) {
                        $map[strtolower((string) $t)] = str_ends_with($url, '/') ? $url : "$url/";
                    }
                }
            }
            Cache::put(self::CACHE_KEY, $map, self::BOOTSTRAP_TTL_SECONDS);
        }

        return $map[$tld] ?? null;
    }

    /**
     * The registrable name to ask the registry about: walks up from subdomains (mail.example.com → example.com).
     *
     * @return list<string>
     */
    private static function candidates(string $domain): array
    {
        $labels = explode('.', preg_replace('/\.\z/', '', strtolower($domain)));
        $out = [];
        for ($i = 0; $i <= count($labels) - 2 && count($out) < 3; $i++) {
            $out[] = implode('.', array_slice($labels, $i));
        }

        return $out;
    }

    /** @return array{name: string, ianaId: ?string}|null */
    private static function registrarOf(mixed $body): ?array
    {
        $walk = function (mixed $entities) use (&$walk): ?array {
            foreach (is_array($entities) ? $entities : [] as $e) {
                if (! is_array($e)) {
                    continue;
                }
                if (in_array('registrar', (array) ($e['roles'] ?? []), true)) {
                    return $e;
                }
                if ($inner = $walk($e['entities'] ?? null)) {
                    return $inner;
                }
            }

            return null;
        };
        $e = $walk(is_array($body) ? ($body['entities'] ?? null) : null);
        if (! $e) {
            return null;
        }
        $fn = null;
        foreach ((array) ($e['vcardArray'][1] ?? []) as $v) {
            if (is_array($v) && ($v[0] ?? null) === 'fn') {
                $fn = $v[3] ?? null;
                break;
            }
        }
        $name = is_string($fn) && trim($fn) !== '' ? trim($fn) : (is_string($e['handle'] ?? null) ? $e['handle'] : null);
        if ($name === null || $name === '') {
            return null;
        }
        $iana = null;
        foreach ((array) ($e['publicIds'] ?? []) as $p) {
            if (is_array($p) && preg_match('/iana/i', (string) ($p['type'] ?? ''))) {
                $iana = $p['identifier'] ?? null;
                break;
            }
        }

        return ['name' => mb_substr($name, 0, 200), 'ianaId' => $iana !== null && $iana !== '' ? (string) $iana : null];
    }

    private static function why(Throwable $e): string
    {
        return $e instanceof ConnectionException && preg_match('/timed? ?out/i', $e->getMessage()) ? 'timeout' : $e->getMessage();
    }

    /**
     * @return array{status: 'found', registrar: string, ianaId: ?string, server: string}|array{status: string, message: string}
     */
    public static function lookupRegistrar(string $domain, float $timeoutSeconds = 6.0): array
    {
        $names = self::candidates($domain);
        if (! $names) {
            return ['status' => 'not_found', 'message' => 'Not a registrable domain name'];
        }
        $parts = explode('.', $names[0]);
        $tld = end($parts);
        try {
            $server = self::serverFor($tld, $timeoutSeconds);
        } catch (Throwable $e) {
            return ['status' => 'error', 'message' => 'RDAP bootstrap unavailable: '.self::why($e)];
        }
        if (! $server) {
            return ['status' => 'unsupported', 'message' => "The .$tld registry publishes no RDAP service, so the registrar can't be looked up automatically"];
        }
        foreach ($names as $name) {
            try {
                $r = self::getJson($server.'domain/'.rawurlencode($name), $timeoutSeconds);
                if ($r['status'] === 404) {
                    continue;
                }
                if ($r['status'] !== 200) {
                    return ['status' => 'error', 'message' => "RDAP server answered HTTP {$r['status']}"];
                }
                $reg = self::registrarOf($r['body']);

                return $reg ? ['status' => 'found', 'registrar' => $reg['name'], 'ianaId' => $reg['ianaId'], 'server' => $server]
                    : ['status' => 'not_found', 'message' => 'The registry record names no registrar'];
            } catch (Throwable $e) {
                return ['status' => 'error', 'message' => 'RDAP lookup failed: '.self::why($e)];
            }
        }

        return ['status' => 'not_found', 'message' => 'The registry has no record of this domain (not registered?)'];
    }
}
