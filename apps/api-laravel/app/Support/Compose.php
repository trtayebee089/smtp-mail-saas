<?php

namespace App\Support;

/**
 * Builds the outgoing message. Port of apps/api/src/lib/compose.ts. Every campaign message carries:
 *  - an honest From (display name + the real mailbox address) and optional Reply-To
 *  - List-Unsubscribe (HTTPS) + List-Unsubscribe-Post: One-Click (RFC 8058, required by Gmail/Yahoo bulk-sender rules)
 *  - a visible footer with sender identification (physical address) and the unsubscribe link
 *  - X-MI-Message-Id so bounces and complaints can be matched back to the message
 */
final class Compose
{
    private const VAR = '/\{\{\s*([a-z0-9_]+)\s*\}\}/i';

    /** @param array<string, mixed> $vars */
    public static function renderText(string $tpl, array $vars): string
    {
        return preg_replace_callback(self::VAR, fn (array $m) => (string) ($vars[strtolower($m[1])] ?? ''), $tpl);
    }

    public static function escapeHtml(string $s): string
    {
        return strtr($s, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;', "'" => '&#39;']);
    }

    /** @param array<string, mixed> $vars */
    public static function renderHtml(string $tpl, array $vars): string
    {
        return preg_replace_callback(self::VAR, fn (array $m) => self::escapeHtml((string) ($vars[strtolower($m[1])] ?? '')), $tpl);
    }

    /**
     * @param array{
     *   messageId: string, from: array{name: string, address: string}, to: array{name?: ?string, address: string},
     *   replyTo?: ?string, subject: string, text: string, html?: ?string, vars: array<string, mixed>,
     *   unsubscribeUrl?: ?string, physicalAddress?: ?string, extraHeaders?: array<string, string>
     * } $c  Campaign messages must have unsubscribeUrl and physicalAddress; test messages to authorized recipients may omit them.
     * @return array{
     *   from: array{name: string, address: string}, to: array{name?: string, address: string}, replyTo: ?string,
     *   subject: string, text: string, html: ?string, messageId: string, headers: array<string, string>
     * }
     */
    public static function composeMessage(array $c): array
    {
        $domain = explode('@', $c['from']['address'])[1] ?? '';
        $toName = $c['to']['name'] ?? null;
        $vars = [...['email' => $c['to']['address'], 'name' => $toName ?? ''], ...$c['vars']];
        $text = self::renderText($c['text'], $vars);
        $html = ! empty($c['html']) ? self::renderHtml($c['html'], $vars) : null;
        $headers = [...($c['extraHeaders'] ?? []), 'X-MI-Message-Id' => $c['messageId']];
        $unsub = $c['unsubscribeUrl'] ?? null;
        if ($unsub) {
            $headers['List-Unsubscribe'] = "<$unsub>";
            $headers['List-Unsubscribe-Post'] = 'List-Unsubscribe=One-Click';
            $physical = $c['physicalAddress'] ?? null;
            $footer = [$c['from']['name'].($physical ? " · $physical" : ''), "Unsubscribe: $unsub"];
            $text = preg_replace('/\s+$/u', '', $text)."\n\n--\n".implode("\n", $footer)."\n";
            if ($html !== null) {
                $html .= '<hr style="border:none;border-top:1px solid #ddd;margin:24px 0 8px"><p style="font-size:12px;color:#666">'.self::escapeHtml($footer[0]).'<br>'
                    .'<a href="'.self::escapeHtml($unsub).'">Unsubscribe</a></p>';
            }
        }

        return [
            'from' => ['name' => $c['from']['name'], 'address' => $c['from']['address']],
            'to' => $toName ? ['name' => $toName, 'address' => $c['to']['address']] : ['address' => $c['to']['address']],
            'replyTo' => $c['replyTo'] ?? null,
            'subject' => preg_replace('/[\r\n]+/', ' ', self::renderText($c['subject'], $vars)),
            'text' => $text,
            'html' => $html,
            'messageId' => "<{$c['messageId']}@$domain>",
            'headers' => $headers,
        ];
    }
}
