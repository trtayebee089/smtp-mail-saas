<?php

namespace App\Support\Smtp;

/** The socket under SmtpProbe. StreamTransport is the real one; tests script a fake to check the protocol logic. */
interface SmtpTransport
{
    /** Opens the TCP connection. Throws a RuntimeException whose message says why it failed. */
    public function connect(string $host, int $port, int $timeoutMs): void;

    /**
     * Upgrades the open connection to TLS (implicit TLS right after connect, or after STARTTLS).
     * Returns a short summary such as "TLSv1.3 TLS_AES_256_GCM_SHA384". Throws when the handshake fails.
     */
    public function enableTls(string $host, bool $allowInvalidCerts, int $timeoutMs): string;

    /** Throws when the connection is gone. */
    public function write(string $data): void;

    /** One line without its line ending; false when nothing arrived in time; null when the server closed the connection. */
    public function readLine(int $timeoutMs): string|false|null;

    public function close(): void;
}
