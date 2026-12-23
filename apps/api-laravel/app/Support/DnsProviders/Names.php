<?php

namespace App\Support\DnsProviders;

use RuntimeException;

/**
 * Port of apps/api/src/lib/dnsProviders/types.ts (and normTxt from lib/cloudflare.ts).
 * Names are always FQDNs without a trailing dot.
 *
 * A DNS record is an array { id, type, name, content, priority?, ttl }; a zone is { id, name, status }.
 */
final class Names
{
    public static function fqdn(string $name): string
    {
        return preg_replace('/\.\z/', '', strtolower($name));
    }

    /** Relative host for providers that want "@" / "sub" instead of a FQDN. */
    public static function relName(string $name, string $zone, string $apex = '@'): string
    {
        $n = self::fqdn($name);
        $z = self::fqdn($zone);
        if ($n === $z) {
            return $apex;
        }
        if (! str_ends_with($n, ".$z")) {
            throw new RuntimeException("$name is not inside zone $zone");
        }

        return substr($n, 0, -(strlen($z) + 1));
    }

    public static function absName(string $rel, string $zone): string
    {
        if ($rel === '' || $rel === '@') {
            return self::fqdn($zone);
        }
        if (str_ends_with($rel, '.')) {
            return self::fqdn($rel);
        }

        return self::fqdn(str_ends_with($rel, ".$zone") || $rel === $zone ? $rel : "$rel.$zone");
    }

    /**
     * Accounts store either a bare token (legacy Cloudflare) or a JSON object of credential fields.
     *
     * @return array<string, string>
     */
    public static function parseCredential(string $secret): array
    {
        $t = trim($secret);
        if (str_starts_with($t, '{')) {
            $data = json_decode($t, true);
            if (is_array($data)) {
                return $data;
            }
        }

        return ['token' => $t];
    }

    /** Providers return TXT content sometimes quoted / split into "..." "..." chunks; normalise for comparison. */
    public static function normTxt(string $s): string
    {
        $t = trim($s);
        if (! str_starts_with($t, '"')) {
            return $t;
        }
        preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/s', $t, $m);

        return implode('', $m[1]);
    }

    /**
     * One record in the common shape. "priority" is left out when the record has none, as in the Node JSON.
     *
     * @return array{id: string, type: string, name: string, content: string, priority?: int, ttl: int}
     */
    public static function record(string $id, string $type, string $name, string $content, mixed $priority, mixed $ttl): array
    {
        $r = ['id' => $id, 'type' => $type, 'name' => $name, 'content' => $content];
        if ($priority !== null) {
            $r['priority'] = (int) $priority;
        }
        $r['ttl'] = (int) $ttl;

        return $r;
    }

    /** encodeURIComponent(), exactly: rawurlencode() also escapes ! ' ( ) * which JavaScript leaves alone. */
    public static function enc(string $v): string
    {
        return str_replace(['%21', '%27', '%28', '%29', '%2A'], ['!', "'", '(', ')', '*'], rawurlencode($v));
    }
}
