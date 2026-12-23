<?php

namespace App\Support\Mta;

/**
 * One open connection to a mail server, as the deployment check uses it. Failures throw RuntimeException with a
 * message that is safe to show (no credentials are ever sent on these connections).
 */
interface MtaConnection
{
    /**
     * The next complete SMTP reply (all lines of a multi-line reply joined with "\n").
     *
     * @return array{code: int, text: string}
     */
    public function read(int $timeoutMs, string $stage): array;

    /** @return array{code: int, text: string} */
    public function cmd(string $line, int $timeoutMs, string $stage): array;

    /** Upgrade to TLS after a 220 answer to STARTTLS. The certificate is NOT verified here; see certStatus(). */
    public function startTls(?string $servername, int $timeoutMs): void;

    /**
     * Whether the certificate presented on this (TLS) connection is trusted and valid for the hostname.
     *
     * @return array{trusted: bool, detail: string}
     */
    public function certStatus(string $hostname): array;

    /** The first line the server sends by itself (IMAP greeting). */
    public function readLine(int $timeoutMs, string $what): string;

    /** Say QUIT (when given) and close. Never throws. */
    public function close(?string $farewell = null): void;
}
