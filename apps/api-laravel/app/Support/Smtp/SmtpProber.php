<?php

namespace App\Support\Smtp;

/**
 * Runs one SMTP diagnostic. The real one is SmtpProbe; tests bind 'smtp.probe' in the container to a fake
 * (see App\Services\Mailboxes::prober()), so no test opens a socket by accident.
 */
interface SmtpProber
{
    /**
     * @param  array{host: string, port: int, security: 'ssl'|'starttls'|'none', username?: ?string, password?: ?string,
     *     ehloName: string, connectTimeoutMs: int, authTimeoutMs: int, allowInvalidCerts?: bool,
     *     send?: ?array{from: string, to: string, subject: string, text: string}}  $input
     * @return array{connected: bool, tls: string, tlsDetail: ?string, auth: string, messageAccepted: ?bool,
     *     smtpResponse: ?string, error: ?string, stageFailed: ?string, durationMs: int, greeting: ?string}
     */
    public function probe(array $input): array;
}
