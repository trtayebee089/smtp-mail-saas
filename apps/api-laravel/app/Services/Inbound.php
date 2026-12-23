<?php

namespace App\Services;

use App\Support\BounceParser;
use Illuminate\Support\Facades\DB;

/**
 * Applies a parsed DSN/ARF report (port of apps/api/src/services/inbound.ts):
 *  - hard bounce on a bad address (5.1.x, or 5.0.0 from a plain-text notice) → hard_bounce event + suppression
 *  - other permanent failures (5.7.x policy, …) → rejected event (recipient NOT suppressed)
 *  - delayed / 4.x.x                       → soft_bounce event (no suppression)
 *  - ARF complaint                         → complaint event + suppression, then campaign guard evaluation
 * Re-ingesting the same raw message is a no-op (deduplicated by SHA-256).
 */
final class Inbound
{
    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /**
     * @param  array{mailboxId?: ?string, source: 'imap'|'api'}  $opts
     * @return array{duplicate: bool, kind: string, applied: list<string>}
     */
    public static function ingestRawReport(string $orgId, string $raw, array $opts): array
    {
        $mailboxId = $opts['mailboxId'] ?? null;
        $sha = hash('sha256', $raw);
        $parsed = BounceParser::parseReport($raw);
        $inserted = DB::table('inbound_reports')->insertOrIgnore([
            'org_id' => $orgId, 'mailbox_id' => $mailboxId, 'raw_sha256' => $sha, 'kind' => $parsed['kind'],
            'parsed' => json_encode($parsed, self::JSON | JSON_INVALID_UTF8_SUBSTITUTE), 'source' => $opts['source'],
        ]);
        if (! $inserted) {
            return ['duplicate' => true, 'kind' => $parsed['kind'], 'applied' => []];
        }
        $applied = $parsed['kind'] === 'unrecognised' ? [] : self::apply($orgId, $parsed, $mailboxId);
        DB::table('inbound_reports')->where('org_id', $orgId)->where('raw_sha256', $sha)
            ->update(['applied' => json_encode($applied, self::JSON | JSON_INVALID_UTF8_SUBSTITUTE)]);

        return ['duplicate' => false, 'kind' => $parsed['kind'], 'applied' => $applied];
    }

    /** @param list<string> $refs */
    private static function findMessage(string $orgId, array $refs, ?string $recipient, ?string $mailboxId): ?object
    {
        if ($refs) {
            $m = DB::table('messages')->where('org_id', $orgId)->whereIn('id', $refs)
                ->when($recipient, fn ($q) => $q->where('recipient', $recipient))->first();
            if ($m) {
                return $m;
            }
        }
        if ($recipient) {
            // Fallback: most recent accepted message to this recipient (from this mailbox, when known) in the last 30 days.
            return DB::table('messages')->where('org_id', $orgId)->where('recipient', $recipient)->whereIn('status', ['accepted', 'bounced'])
                ->whereRaw('sent_at > UTC_TIMESTAMP(6) - INTERVAL 30 DAY')
                ->when($mailboxId, fn ($q) => $q->where('mailbox_id', $mailboxId))->orderByDesc('sent_at')->first();
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $p  a parsed report of kind dsn or arf
     * @return list<string>
     */
    private static function apply(string $orgId, array $p, ?string $mailboxId): array
    {
        $applied = [];
        $campaigns = [];
        if ($p['kind'] === 'arf') {
            $msg = self::findMessage($orgId, $p['messageRefs'], $p['recipient'], $mailboxId);
            $rcpt = $p['recipient'] ?? $msg?->recipient;
            if (! $rcpt) {
                return ['complaint without identifiable recipient: not applied'];
            }
            DB::transaction(function () use ($orgId, $msg, $mailboxId, $rcpt, $p) {
                DB::table('email_events')->insert([
                    'org_id' => $orgId, 'mailbox_id' => $msg?->mailbox_id ?? $mailboxId, 'domain_id' => $msg?->domain_id, 'message_ref' => $msg?->id,
                    'campaign_id' => $msg?->campaign_id, 'recipient' => $rcpt, 'type' => 'complaint', 'detail' => "Feedback-Type: {$p['feedbackType']}", 'source' => 'fbl',
                ]);
                DB::table('suppressions')->upsert(
                    [['org_id' => $orgId, 'email' => $rcpt, 'reason' => 'complaint', 'source' => 'fbl']], ['org_id', 'email'], ['reason', 'source']);
            });
            $applied[] = "complaint $rcpt → suppressed";
            if ($msg?->campaign_id) {
                $campaigns[$msg->campaign_id] = true;
            }
        } else {
            foreach ($p['recipients'] as $r) {
                if ($r['severity'] === 'success' || $r['severity'] === 'unknown') {
                    continue;
                }
                $msg = self::findMessage($orgId, $p['messageRefs'], $r['recipient'], $mailboxId);
                $status = $r['status'];
                $diagnostic = $r['diagnostic'] ?? '';
                $badAddress = $r['severity'] === 'hard' && (($status && preg_match('/^5\.1\.(1|2|3|6|10)$/', $status))
                    || ($status === '5.0.0' && preg_match('/(user unknown|no such|does not exist|not found|invalid)/i', $diagnostic)));
                $type = $r['severity'] === 'soft' ? 'soft_bounce' : ($badAddress ? 'hard_bounce' : 'rejected');
                $code = preg_match('/\b([45]\d\d)\b/', $diagnostic, $m) ? (int) $m[1] : (str_starts_with((string) $status, '5') ? 550 : 450);
                DB::transaction(function () use ($orgId, $msg, $mailboxId, $r, $type, $code, $status, $diagnostic) {
                    DB::table('email_events')->insert([
                        'org_id' => $orgId, 'mailbox_id' => $msg?->mailbox_id ?? $mailboxId, 'domain_id' => $msg?->domain_id, 'message_ref' => $msg?->id,
                        'campaign_id' => $msg?->campaign_id, 'recipient' => $r['recipient'], 'type' => $type, 'smtp_code' => $code,
                        'detail' => mb_substr(trim(($status ?? '').' '.$diagnostic), 0, 1000), 'source' => 'bounce_parser',
                    ]);
                    if ($type === 'hard_bounce') {
                        DB::table('suppressions')->insertOrIgnore(['org_id' => $orgId, 'email' => $r['recipient'], 'reason' => 'hard_bounce', 'source' => 'dsn']);
                        if ($msg) {
                            DB::table('messages')->where('id', $msg->id)->where('status', 'accepted')
                                ->update(['status' => 'bounced', 'last_response' => "Async bounce $status", 'updated_at' => DB::raw('UTC_TIMESTAMP(6)')]);
                        }
                    }
                });
                $applied[] = "$type {$r['recipient']}".($type === 'hard_bounce' ? ' → suppressed' : '');
                if ($msg?->campaign_id) {
                    $campaigns[$msg->campaign_id] = true;
                }
            }
        }
        foreach (array_keys($campaigns) as $c) {
            $paused = Sending::evaluateCampaignGuards($c);
            if ($paused) {
                $applied[] = "campaign $c auto-paused: $paused";
            }
        }

        return $applied;
    }
}
