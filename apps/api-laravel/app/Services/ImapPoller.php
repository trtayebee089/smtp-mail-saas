<?php

namespace App\Services;

use App\Support\Mail\ImapReportInbox;
use App\Support\Mail\ReportInbox;
use App\Support\Vault;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Read-only IMAP polling of a sending mailbox's INBOX for DSN/ARF reports. Port of apps/api/src/services/imapPoller.ts.
 *  - The folder is opened read-only, so messages are not marked as read, moved or deleted.
 *  - Only messages that look like reports are ingested; replies and other mail are ignored.
 *  - Tracks UIDVALIDITY + last UID per mailbox; the first poll looks back 14 days.
 * The scheduled sweep runs only with BOUNCE_POLLING_ENABLED=true.
 */
final class ImapPoller
{
    private const LOOKS_LIKE_REPORT = '/multipart\/report|report-type=|^Feedback-Type:|^Final-Recipient:|mailer-daemon|postmaster|undeliver|delivery status notification|returned mail|failure notice/im';

    /** The inbox reader. Tests bind 'sending.report_inbox' to a fake so nothing leaves the machine. */
    public static function inbox(): ReportInbox
    {
        return app()->bound('sending.report_inbox') ? app('sending.report_inbox') : new ImapReportInbox;
    }

    /** @return array{skipped: string}|array{scanned: int, found: int} */
    public static function pollMailboxForReports(string $mailboxId): array
    {
        $now = DB::raw('UTC_TIMESTAMP(6)');
        $m = DB::table('mailboxes')->where('id', $mailboxId)->first(['id', 'org_id', 'email', 'smtp_username', 'imap_host', 'imap_port', 'credential_id']);
        if (! $m || ! $m->imap_host || ! $m->imap_port || ! $m->credential_id) {
            return ['skipped' => 'no IMAP settings or credential'];
        }
        $state = DB::table('mailbox_imap_state')->where('mailbox_id', $mailboxId)->first();
        $found = $scanned = 0;
        $lastUid = (int) ($state->last_uid ?? 0);
        $session = null;
        try {
            $session = self::inbox()->open([
                'host' => $m->imap_host, 'port' => (int) $m->imap_port, 'user' => $m->smtp_username ?: $m->email, 'pass' => Vault::fromConfig()->reveal($m->credential_id),
            ]);
            $validity = $session->uidValidity();
            if (($state->uid_validity ?? null) && $validity !== $state->uid_validity) {
                $lastUid = 0;                                      // mailbox was recreated
            }
            foreach ($session->messages($lastUid) as $msg) {
                if ($msg['uid'] <= $lastUid) {
                    continue;
                }
                $scanned++;
                $lastUid = max($lastUid, (int) $msg['uid']);
                if (! preg_match(self::LOOKS_LIKE_REPORT, substr($msg['raw'], 0, 20000))) {
                    continue;
                }
                $r = Inbound::ingestRawReport($m->org_id, $msg['raw'], ['mailboxId' => $mailboxId, 'source' => 'imap']);
                if (! $r['duplicate'] && $r['kind'] !== 'unrecognised') {
                    $found++;
                }
            }
            $values = ['uid_validity' => $validity, 'last_uid' => $lastUid, 'last_polled_at' => $now, 'last_error' => null];
            if ($state) {
                DB::table('mailbox_imap_state')->where('mailbox_id', $mailboxId)->update([...$values, 'reports_found' => DB::raw('reports_found + '.$found)]);
            } else {
                DB::table('mailbox_imap_state')->insert([...$values, 'mailbox_id' => $mailboxId, 'reports_found' => $found]);
            }
            $session->logout();

            return ['scanned' => $scanned, 'found' => $found];
        } catch (Throwable $e) {
            DB::table('mailbox_imap_state')->upsert(
                [['mailbox_id' => $mailboxId, 'last_polled_at' => $now, 'last_error' => mb_substr($e->getMessage(), 0, 500)]], ['mailbox_id'], ['last_polled_at', 'last_error']);
            $session?->close();
            throw $e;
        }
    }
}
