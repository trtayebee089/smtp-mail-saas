<?php

namespace App\Support;

use RuntimeException;

/**
 * Stateless, signed unsubscribe tokens: base64url(JSON payload) + "." + base64url(HMAC-SHA256 of the first part).
 * Port of apps/api/src/lib/unsubscribe.ts, byte-for-byte: links already sent by the Node API keep working.
 * The payload names org (o), recipient (e), campaign (c) and message (m) so an unsubscribe can be attributed.
 * Tokens do not expire: an unsubscribe link must keep working (CAN-SPAM requires at least 30 days).
 */
final class Unsubscribe
{
    private static function secret(): string
    {
        $secret = (string) config('mailinfra.unsubscribe_secret');
        if (strlen($secret) < 32) {
            throw new RuntimeException('UNSUBSCRIBE_SECRET must be set (min 32 chars) before sending');
        }

        return $secret;
    }

    private static function b64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function b64urlDecode(string $text): string
    {
        return (string) base64_decode(strtr($text, '-_', '+/'), false);
    }

    /**
     * Keys are written in the order given (the Node API writes o, e, c, m), exactly as JSON.stringify would.
     *
     * @param  array{o: string, e: string, c?: ?string, m?: ?string}  $p
     */
    public static function signUnsubscribe(array $p): string
    {
        $json = json_encode($p, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR);
        $body = self::b64url($json);

        return $body.'.'.self::b64url(hash_hmac('sha256', $body, self::secret(), true));
    }

    /** @return array{o: string, e: string, c?: ?string, m?: ?string}|null */
    public static function verifyUnsubscribe(string $token): ?array
    {
        $parts = explode('.', $token);
        $body = $parts[0] ?? '';
        $sig = $parts[1] ?? '';
        if ($body === '' || $sig === '') {
            return null;
        }
        $expected = hash_hmac('sha256', $body, self::secret(), true);
        $given = self::b64urlDecode($sig);
        if (strlen($given) !== strlen($expected) || ! hash_equals($expected, $given)) {
            return null;
        }
        $p = json_decode(self::b64urlDecode($body), true);

        return is_array($p) && is_string($p['o'] ?? null) && is_string($p['e'] ?? null) ? $p : null;
    }

    public static function unsubscribeUrl(string $token): string
    {
        return rtrim((string) config('mailinfra.public_base_url'), '/').'/u/'.$token;
    }
}
