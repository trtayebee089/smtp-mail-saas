<?php

namespace App\Support\Imap;

/**
 * Runs one IMAP sign-in check. The real one is ImapProbe; tests bind 'imap.probe' in the container to a fake
 * (see App\Services\Mailboxes::imapProber()), so no test opens a socket by accident.
 */
interface ImapProber
{
    /**
     * @param  array{host: string, port: int, username: string, password: string, connectTimeoutMs: int, authTimeoutMs: int,
     *     allowInvalidCerts?: bool, requireTls?: bool}  $input  requireTls = never send the password without TLS
     * @return array{connected: bool, tls: 'implicit'|'starttls'|'none', auth: 'ok'|'failed'|'not_attempted',
     *     stageFailed: 'connect'|'tls'|'auth'|null, error: ?string, durationMs: int}
     */
    public function probe(array $input): array;
}
