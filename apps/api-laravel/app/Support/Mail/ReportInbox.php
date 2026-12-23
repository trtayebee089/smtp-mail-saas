<?php

namespace App\Support\Mail;

/**
 * Opens a sending mailbox's INBOX over IMAP to look for bounce and complaint reports.
 * Bound as 'sending.report_inbox' in tests so nothing leaves the machine (see App\Services\ImapPoller::inbox()).
 */
interface ReportInbox
{
    /**
     * Connects, signs in and opens INBOX read-only. Throws when the server cannot be reached or refuses the login.
     *
     * @param  array{host: string, port: int, user: string, pass: string}  $o
     */
    public function open(#[\SensitiveParameter] array $o): ReportInboxSession;
}
