<?php

namespace App\Support\Smtp;

use RuntimeException;

/** SmtpTransport over PHP streams (plain TCP, upgraded to TLS in place). */
final class StreamTransport implements SmtpTransport
{
    /** @var resource|null */
    private $stream = null;

    /**
     * Runs $fn with PHP warnings collected instead of raised, and returns [result, warnings].
     *
     * @return array{0: mixed, 1: list<string>}
     */
    private static function quietly(callable $fn): array
    {
        $warnings = [];
        set_error_handler(function (int $no, string $msg) use (&$warnings) {
            $warnings[] = trim(preg_replace('/^[a-z_]+\(\):\s*/i', '', $msg));

            return true;
        });
        try {
            return [$fn(), $warnings];
        } finally {
            restore_error_handler();
        }
    }

    public function connect(string $host, int $port, int $timeoutMs): void
    {
        $target = str_contains($host, ':') ? "[$host]" : $host;       // IPv6 literal
        $errno = 0;
        $errstr = '';
        [$s] = self::quietly(function () use ($target, $port, $timeoutMs, &$errno, &$errstr) {
            return stream_socket_client("tcp://$target:$port", $errno, $errstr, max($timeoutMs, 1) / 1000, STREAM_CLIENT_CONNECT, stream_context_create());
        });
        if (! is_resource($s)) {
            if ($errno === 110 || stripos($errstr, 'timed out') !== false) {
                throw new RuntimeException("TCP connect timed out after {$timeoutMs}ms");
            }
            throw new RuntimeException($errstr !== '' ? $errstr : 'Connection failed');
        }
        $this->stream = $s;
    }

    public function enableTls(string $host, bool $allowInvalidCerts, int $timeoutMs): string
    {
        $s = $this->open();
        $isIp = filter_var($host, FILTER_VALIDATE_IP) !== false;
        // SNI must be a hostname, never an IP literal (RFC 6066).
        stream_context_set_option($s, 'ssl', 'SNI_enabled', ! $isIp);
        stream_context_set_option($s, 'ssl', 'peer_name', $host);
        stream_context_set_option($s, 'ssl', 'verify_peer', ! $allowInvalidCerts);
        stream_context_set_option($s, 'ssl', 'verify_peer_name', ! $allowInvalidCerts);
        stream_context_set_option($s, 'ssl', 'allow_self_signed', $allowInvalidCerts);
        stream_set_timeout($s, intdiv($timeoutMs, 1000), ($timeoutMs % 1000) * 1000);
        $started = microtime(true);
        [$ok, $warnings] = self::quietly(fn () => stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT));
        if ($ok !== true) {
            if (! $warnings && (microtime(true) - $started) * 1000 >= $timeoutMs) {
                throw new RuntimeException("TLS handshake timed out after {$timeoutMs}ms");
            }
            throw new RuntimeException($warnings ? implode(' ', array_unique($warnings)) : 'TLS handshake failed');
        }
        $crypto = stream_get_meta_data($s)['crypto'] ?? [];

        return trim(($crypto['protocol'] ?? 'TLS').' '.($crypto['cipher_name'] ?? ''));
    }

    public function write(string $data): void
    {
        $s = $this->open();
        [$n] = self::quietly(fn () => fwrite($s, $data));
        if ($n === false || $n < strlen($data)) {
            throw new RuntimeException('Connection closed by server');
        }
    }

    public function readLine(int $timeoutMs): string|false|null
    {
        $s = $this->open();
        $timeoutMs = max($timeoutMs, 1);
        stream_set_timeout($s, intdiv($timeoutMs, 1000), ($timeoutMs % 1000) * 1000);
        [$line] = self::quietly(fn () => fgets($s));
        if ($line === false) {
            return (stream_get_meta_data($s)['timed_out'] ?? false) ? false : null;
        }

        return rtrim($line, "\r\n");
    }

    public function close(): void
    {
        if (is_resource($this->stream)) {
            $s = $this->stream;
            self::quietly(fn () => fclose($s));
        }
        $this->stream = null;
    }

    /** @return resource */
    private function open()
    {
        if (! is_resource($this->stream)) {
            throw new RuntimeException('Connection closed by server');
        }

        return $this->stream;
    }

    public function __destruct()
    {
        $this->close();
    }
}
