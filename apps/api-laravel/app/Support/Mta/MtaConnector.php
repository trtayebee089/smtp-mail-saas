<?php

namespace App\Support\Mta;

/**
 * Opens the connections of the deployment check. Bound in the container as 'mta.connector' by tests, so the
 * dialogue can be scripted without a mail server.
 */
interface MtaConnector
{
    /** Plain TCP connection (SMTP on port 25 or the submission port). */
    public function connect(string $host, int $port, int $timeoutMs): MtaConnection;

    /** TLS from the first byte (IMAP on port 993). The certificate is NOT verified here; see certStatus(). */
    public function connectTls(string $host, int $port, ?string $servername, int $timeoutMs): MtaConnection;
}
