<?php

namespace App\Support\Mail;

/** One signed-in IMAP connection with INBOX open read-only. Nothing is marked as read, moved or deleted. */
interface ReportInboxSession
{
    /** The folder's UIDVALIDITY (changes when the mailbox is recreated), or null when the server gave none. */
    public function uidValidity(): ?string;

    /**
     * Messages with a UID above $lastUid, or, when $lastUid is 0, those received in the last 14 days.
     *
     * @return iterable<array{uid: int, raw: string}>
     */
    public function messages(int $lastUid): iterable;

    public function logout(): void;

    /** Drops the connection without the IMAP goodbye (after an error). Never throws. */
    public function close(): void;
}
