<?php

namespace App\Support;

/**
 * Parses inbound bounce (DSN, RFC 3464) and complaint (ARF, RFC 5965) reports from a raw RFC 5322 message.
 * Port of apps/api/src/lib/bounceParser.ts. Pure: no I/O. The caller matches `messageRefs` against the messages table.
 *
 * Correlation: our outgoing messages carry `X-MI-Message-Id: <uuid>` and `Message-ID: <uuid@domain>`, and DSN/ARF
 * reports normally include the original headers, so any of those UUIDs can be matched.
 * Limitation: base64-encoded report parts are not decoded (rare for delivery-status / feedback-report parts).
 */
final class BounceParser
{
    private const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    private const ADDR = '/<?([^\s<>;"\']+@[^\s<>;"\']+\.[a-z0-9-]{2,})>?/i';

    private static function field(string $block, string $name): ?string
    {
        if (! preg_match('/^'.$name.':[ \t]*(.*(?:\n[ \t]+.*)*)/im', $block, $m)) {
            return null;
        }

        return trim(preg_replace('/\n[ \t]+/', ' ', $m[1]));
    }

    private static function addressFrom(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $v = str_contains($value, ';') ? implode(';', array_slice(explode(';', $value), 1)) : $value;

        return preg_match(self::ADDR, $v, $m) ? strtolower($m[1]) : null;
    }

    private static function severityOf(?string $action, ?string $status): string
    {
        $a = strtolower($action ?? '');
        $s = $status ?? '';
        if (in_array($a, ['delivered', 'relayed', 'expanded'], true)) {
            return 'success';
        }
        if (str_starts_with($s, '5') || $a === 'failed') {
            return str_starts_with($s, '4') ? 'soft' : 'hard';
        }
        if (str_starts_with($s, '4') || $a === 'delayed') {
            return 'soft';
        }

        return 'unknown';
    }

    /** @return list<string> */
    public static function findMessageRefs(string $raw): array
    {
        $refs = [];
        preg_match_all('/X-MI-Message-Id:\s*('.self::UUID.')/i', $raw, $a);
        preg_match_all('/(?:Message-ID|Original-Message-ID|References|In-Reply-To):[^\n]*<('.self::UUID.')@/i', $raw, $b);
        foreach ([...$a[1], ...$b[1]] as $ref) {
            $refs[strtolower($ref)] = true;
        }

        return array_map('strval', array_keys($refs));
    }

    /**
     * @return array{kind: 'dsn', recipients: list<array{recipient: string, action: ?string, status: ?string, diagnostic: ?string, severity: string}>, messageRefs: list<string>, reportingMta: ?string, fallback: bool}
     *                                                                                                                                                                                                                   |array{kind: 'arf', feedbackType: string, recipient: ?string, messageRefs: list<string>, sourceIp: ?string}
     *                                                                                                                                                                                                                   |array{kind: 'unrecognised', reason: string}
     */
    public static function parseReport(string $rawInput): array
    {
        $raw = str_replace("\r\n", "\n", $rawInput);
        $pos = strpos($raw, "\n\n");
        $headerEnd = $pos === false ? -1 : $pos;
        $headers = $headerEnd > 0 ? substr($raw, 0, $headerEnd) : $raw;
        $contentType = strtolower(self::field($headers, 'Content-Type') ?? '');
        $anyReportType = preg_match('/report-type="?([a-z-]+)/i', $raw, $m) ? strtolower($m[1]) : null;
        $reportType = preg_match('/report-type="?([a-z-]+)/', $contentType, $m) ? $m[1] : $anyReportType;
        $refs = self::findMessageRefs(substr($raw, $headerEnd > 0 ? $headerEnd : 0));

        if ($reportType === 'feedback-report' || preg_match('/^Feedback-Type:/im', $raw)) {
            $feedbackType = strtolower(self::field($raw, 'Feedback-Type') ?? 'abuse');
            // Falls back to the To: of the embedded original message (after the feedback-report part).
            preg_match_all('/^To:[ \t]*(.+)$/im', $raw, $tos);
            $rcpt = self::addressFrom(self::field($raw, 'Original-Rcpt-To')) ?? self::addressFrom($tos[1][1] ?? null);

            return ['kind' => 'arf', 'feedbackType' => $feedbackType, 'recipient' => $rcpt, 'messageRefs' => $refs, 'sourceIp' => self::field($raw, 'Source-IP')];
        }

        if ($reportType === 'delivery-status' || preg_match('/^Final-Recipient:/im', $raw)) {
            $recipients = [];
            foreach (preg_split('/\n\s*\n/', $raw) as $block) {
                $addr = self::addressFrom(self::field($block, 'Final-Recipient') ?? self::field($block, 'Original-Recipient'));
                if (! $addr || isset($recipients[$addr])) {
                    continue;
                }
                $action = self::field($block, 'Action');
                $action = $action === null ? null : strtolower($action);
                $status = preg_match('/\d\.\d{1,3}\.\d{1,3}/', self::field($block, 'Status') ?? '', $m) ? $m[0] : null;
                $recipients[$addr] = [
                    'recipient' => $addr, 'action' => $action, 'status' => $status,
                    'diagnostic' => self::field($block, 'Diagnostic-Code'), 'severity' => self::severityOf($action, $status),
                ];
            }
            if ($recipients) {
                return ['kind' => 'dsn', 'recipients' => array_values($recipients), 'messageRefs' => $refs, 'reportingMta' => self::field($raw, 'Reporting-MTA'), 'fallback' => false];
            }
        }

        // Non-standard bounces (some MTAs send plain-text failure notices).
        $subject = self::field($headers, 'Subject') ?? '';
        if (preg_match('/(undeliver|delivery status notification|returned mail|failure notice|mail delivery (failed|subsystem)|delivery has failed)/i', $subject)) {
            $body = (string) substr($raw, $headerEnd);
            $addr = preg_match('/(?:following address(?:\(es\)|es)? failed:\s*|wasn\'t delivered to |could not be delivered to:?\s*\n?\s*|<)([^\s<>@]+@[^\s<>]+\.[a-z]{2,})/i', $body, $m) ? strtolower($m[1]) : null;
            $status = preg_match('/\b([45]\.\d{1,3}\.\d{1,3})\b/', $body, $m) ? $m[1] : (preg_match('/\b5\d\d\b/', $body) ? '5.0.0' : null);
            if ($addr && $status) {
                $diagnostic = null;
                foreach (explode("\n", $body) as $line) {
                    if (str_contains($line, $status)) {
                        $diagnostic = mb_substr(trim($line), 0, 300);
                        break;
                    }
                }

                return ['kind' => 'dsn', 'recipients' => [[
                    'recipient' => $addr, 'action' => 'failed', 'status' => $status, 'diagnostic' => $diagnostic,
                    'severity' => str_starts_with($status, '5') ? 'hard' : 'soft',
                ]], 'messageRefs' => $refs, 'reportingMta' => null, 'fallback' => true];
            }
        }

        return ['kind' => 'unrecognised', 'reason' => 'Not a delivery-status or feedback report'];
    }
}
