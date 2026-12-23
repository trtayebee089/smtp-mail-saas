<?php

namespace App\Support\Smtp;

/**
 * Classifies an SMTP submission outcome into what the sending engine should do.
 * Port of apps/api/src/lib/smtpClassify.ts. Rules (RFC 5321 / RFC 3463):
 *  - auth failure (535/534/530, EAUTH)            → pause mailbox, hold message (not the recipient's fault)
 *  - network / timeout / no reply code            → temporary: retry with backoff
 *  - 4xx                                          → temporary: retry with backoff (deferred)
 *  - 5xx with x.1.x (bad mailbox/address) or "user unknown" wording → hard bounce: suppress recipient, never retry
 *  - other 5xx (x.7.x policy, spam, blocked, ...) → rejected: never retry; counts toward the mailbox circuit breaker
 */
final class SmtpClassify
{
    private const HARD_TEXT = '/(user unknown|unknown user|no such (user|mailbox|recipient)|does not exist|mailbox (unavailable|not found)|recipient (address )?rejected: (user|address) unknown|invalid (recipient|mailbox)|address rejected)/i';

    public static function enhancedStatus(string $text): ?string
    {
        return preg_match('/\b([245])\.(\d{1,3})\.(\d{1,3})\b/', $text, $m) ? $m[0] : null;
    }

    /**
     * @param  array{code?: ?string, responseCode?: ?int, response?: ?string, message?: ?string}  $err
     * @return array{kind: 'auth'|'temporary'|'hard_bounce'|'rejected', code: ?int, text: string, enhanced?: ?string}
     */
    public static function classifySmtpError(array $err): array
    {
        $code = is_int($err['responseCode'] ?? null) ? $err['responseCode'] : null;
        $text = mb_substr((string) ($err['response'] ?? $err['message'] ?? 'unknown error'), 0, 1000);
        if (($err['code'] ?? null) === 'EAUTH' || in_array($code, [535, 534, 530], true)) {
            return ['kind' => 'auth', 'code' => $code, 'text' => $text];
        }
        if ($code === null || $code < 500) {
            return ['kind' => 'temporary', 'code' => $code, 'text' => $text];
        }
        $enhanced = self::enhancedStatus($text);
        if (($enhanced && preg_match('/^5\.1\.(1|2|3|6|10)$/', $enhanced))
            || (! str_starts_with((string) $enhanced, '5.7') && preg_match(self::HARD_TEXT, $text))) {
            return ['kind' => 'hard_bounce', 'code' => $code, 'text' => $text, 'enhanced' => $enhanced];
        }

        return ['kind' => 'rejected', 'code' => $code, 'text' => $text, 'enhanced' => $enhanced];
    }

    /** Backoff for temporary failures: 5m, 30m, 2h, 6h, 12h. */
    public static function backoffMs(int $attempt): int
    {
        $steps = [5, 30, 120, 360, 720];

        return $steps[min(max($attempt, 1), count($steps)) - 1] * 60_000;
    }
}
