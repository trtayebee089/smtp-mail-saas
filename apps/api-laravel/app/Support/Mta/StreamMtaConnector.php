<?php

namespace App\Support\Mta;

use RuntimeException;

/** The real connector: PHP stream sockets. */
final class StreamMtaConnector implements MtaConnector
{
    public function connect(string $host, int $port, int $timeoutMs): MtaConnection
    {
        return new StreamMtaConnection(self::open("tcp://{$this->bracket($host)}:$port", $timeoutMs, null, 'TCP connect'), false);
    }

    public function connectTls(string $host, int $port, ?string $servername, int $timeoutMs): MtaConnection
    {
        $ctx = stream_context_create(['ssl' => StreamMtaConnection::sslOptions($servername)]);

        return new StreamMtaConnection(self::open("tls://{$this->bracket($host)}:$port", $timeoutMs, $ctx, 'TLS handshake'), true);
    }

    private function bracket(string $host): string
    {
        return str_contains($host, ':') && ! str_starts_with($host, '[') ? "[$host]" : $host;
    }

    /** @return resource */
    private static function open(string $address, int $timeoutMs, mixed $context, string $what)
    {
        $errno = 0;
        $errstr = '';
        $started = microtime(true);
        $args = [$address, &$errno, &$errstr, $timeoutMs / 1000, STREAM_CLIENT_CONNECT];
        if ($context) {
            $args[] = $context;
        }
        $s = @stream_socket_client(...$args);
        if (! $s) {
            if ((microtime(true) - $started) * 1000 >= $timeoutMs - 50 || stripos($errstr, 'timed out') !== false) {
                throw new RuntimeException("$what timed out after {$timeoutMs}ms");
            }
            throw new RuntimeException(trim($errstr) !== '' ? "$what failed: ".trim($errstr) : "$what failed");
        }

        return $s;
    }
}
