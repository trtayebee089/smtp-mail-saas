<?php

namespace App\Support;

use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\ClientManager;

/**
 * IMAP client factory and header helpers shared by bounce polling and seed placement checks
 * (port of apps/api/src/lib/imap.ts).
 *
 * Port 993 → implicit TLS. Other ports: STARTTLS is REQUIRED in production (credentials are never sent over a
 * plain connection there). Outside production a non-993 port is used as it is, which is what the local
 * GreenMail sandbox needs. (The Node client also upgraded opportunistically outside production; this one
 * does not, and that only affects dev.)
 */
final class Imap
{
    /** @param array{host: string, port: int, user: string, pass: string} $o */
    public static function client(array $o): Client
    {
        $prod = app()->environment('production');
        $port = (int) $o['port'];
        $encryption = $port === 993 ? 'ssl' : ($prod ? 'starttls' : false);
        $allowInvalid = (bool) config('mailinfra.smtp_probe.allow_invalid_certs') && ! $prod;

        return (new ClientManager(['options' => ['fetch_order' => 'desc']]))->make([
            'host' => $o['host'],
            'port' => $port,
            'protocol' => 'imap',
            'encryption' => $encryption,
            'validate_cert' => ! $allowInvalid,
            'username' => $o['user'],
            'password' => $o['pass'],
            'timeout' => 15,
        ]);
    }

    /**
     * Parses the topmost Authentication-Results header (the receiving provider's verdict).
     *
     * @return array{spf: ?string, dkim: ?string, dmarc: ?string, raw: ?string}
     */
    public static function parseAuthResults(string $headerBlock): array
    {
        $unfolded = preg_replace('/\r?\n[ \t]+/', ' ', $headerBlock);
        if (! preg_match('/^Authentication-Results:\s*(.+)$/im', $unfolded, $m)) {
            return ['spf' => null, 'dkim' => null, 'dmarc' => null, 'raw' => null];
        }
        $line = rtrim($m[1], "\r");
        $pick = fn (string $k) => preg_match('/(?:^|[;\s])'.$k.'=([a-z]+)/i', $line, $x) ? strtolower($x[1]) : null;

        return ['spf' => $pick('spf'), 'dkim' => $pick('dkim'), 'dmarc' => $pick('dmarc'), 'raw' => substr($line, 0, 1000)];
    }

    public static function headerValue(string $headerBlock, string $name): ?string
    {
        $unfolded = preg_replace('/\r?\n[ \t]+/', ' ', $headerBlock);

        return preg_match('/^'.preg_quote($name, '/').':\s*(.+)$/im', $unfolded, $m) ? trim($m[1]) : null;
    }

    /** @param list<string> $extra folder names the seed inbox owner listed as spam folders */
    public static function isSpamFolder(string $path, ?string $specialUse, array $extra): bool
    {
        if ($specialUse === '\\Junk') {
            return true;
        }
        foreach ($extra as $e) {
            if (strtolower($e) === strtolower($path)) {
                return true;
            }
        }

        return (bool) preg_match('/^(junk|spam|bulk|bulk mail|junk e-?mail|\[gmail\]\/spam|inbox[.\/]junk|inbox[.\/]spam)$/i', $path);
    }
}
