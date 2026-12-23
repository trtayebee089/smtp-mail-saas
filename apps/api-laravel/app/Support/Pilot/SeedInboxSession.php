<?php

namespace App\Support\Pilot;

use DateTimeInterface;

/** One signed-in IMAP connection to a seed inbox. Everything here is read-only. */
interface SeedInboxSession
{
    /**
     * Every folder of the account.
     *
     * @return list<array{path: string, specialUse: ?string}>
     */
    public function list(): array;

    /**
     * The raw header block of each message received in this folder since the given day. The folder is opened
     * read-only and messages are not marked as read.
     *
     * @return iterable<string>
     */
    public function headers(string $path, DateTimeInterface $since): iterable;

    public function logout(): void;

    /** Drops the connection without the IMAP goodbye (after an error). Never throws. */
    public function close(): void;
}
