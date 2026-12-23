<?php

namespace App\Support\Mta;

use RuntimeException;
use Throwable;

/** An SMTP (or IMAP greeting) conversation over a PHP stream. Diagnostics only: it never authenticates or sends DATA. */
final class StreamMtaConnection implements MtaConnection
{
    /** @param resource $stream */
    public function __construct(private $stream, private bool $encrypted) {}

    /**
     * The handshake does not reject a bad certificate, so "TLS works" and "the certificate is good" are
     * reported separately (certStatus()).
     *
     * @return array<string, mixed>
     */
    public static function sslOptions(?string $servername): array
    {
        $o = [
            'verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true,
            'capture_peer_cert' => true, 'capture_peer_cert_chain' => true,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ];
        // SNI must be a hostname, never an IP literal (RFC 6066).
        if ($servername !== null && $servername !== '' && filter_var($servername, FILTER_VALIDATE_IP) === false) {
            $o['peer_name'] = $servername;
            $o['SNI_enabled'] = true;
        } else {
            $o['SNI_enabled'] = false;
        }

        return $o;
    }

    private function line(int $timeoutMs, string $timeoutMessage): string
    {
        $deadline = microtime(true) + $timeoutMs / 1000;
        $buf = '';
        while (true) {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                throw new RuntimeException($timeoutMessage);
            }
            stream_set_timeout($this->stream, (int) floor($left), (int) (($left - floor($left)) * 1_000_000));
            $chunk = @fgets($this->stream, 8192);
            if ($chunk === false || $chunk === '') {
                if (stream_get_meta_data($this->stream)['timed_out'] ?? false) {
                    throw new RuntimeException($timeoutMessage);
                }
                throw new RuntimeException('Connection closed by server');
            }
            $buf .= $chunk;
            if (str_ends_with($buf, "\n")) {
                return rtrim($buf, "\r\n");
            }
        }
    }

    public function read(int $timeoutMs, string $stage): array
    {
        $lines = [];
        while (true) {
            $line = $this->line($timeoutMs, "Timed out after {$timeoutMs}ms waiting for server reply ($stage)");
            $lines[] = $line;
            // Final line of a (possibly multi-line) reply: "250 ok" vs continuation "250-PIPELINING"
            if (preg_match('/^\d{3}(?: |$)/', $line)) {
                return ['code' => (int) substr($line, 0, 3), 'text' => implode("\n", $lines)];
            }
        }
    }

    public function cmd(string $line, int $timeoutMs, string $stage): array
    {
        if (@fwrite($this->stream, $line."\r\n") === false) {
            throw new RuntimeException('Connection closed by server');
        }

        return $this->read($timeoutMs, $stage);
    }

    public function startTls(?string $servername, int $timeoutMs): void
    {
        foreach (self::sslOptions($servername) as $k => $v) {
            stream_context_set_option($this->stream, 'ssl', $k, $v);
        }
        stream_set_timeout($this->stream, (int) ceil($timeoutMs / 1000));
        $ok = @stream_socket_enable_crypto($this->stream, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
        if ($ok !== true) {
            if (stream_get_meta_data($this->stream)['timed_out'] ?? false) {
                throw new RuntimeException("TLS handshake timed out after {$timeoutMs}ms");
            }
            $err = error_get_last()['message'] ?? '';
            throw new RuntimeException('TLS handshake failed'.($err !== '' ? ': '.preg_replace('/^stream_socket_enable_crypto\(\):\s*/', '', $err) : ''));
        }
        $this->encrypted = true;
    }

    public function certStatus(string $hostname): array
    {
        $meta = stream_get_meta_data($this->stream)['crypto'] ?? [];
        $protocol = trim(($meta['protocol'] ?? 'TLS').' '.($meta['cipher_name'] ?? ''));
        $opts = stream_context_get_options($this->stream)['ssl'] ?? [];
        $cert = $opts['peer_certificate'] ?? null;
        if (! $this->encrypted || ! $cert) {
            return ['trusted' => false, 'detail' => "$protocol; certificate not trusted (no certificate presented)"];
        }

        return CertCheck::status($cert, $opts['peer_certificate_chain'] ?? [], $hostname, $protocol);
    }

    public function readLine(int $timeoutMs, string $what): string
    {
        return $this->line($timeoutMs, "No $what");
    }

    public function close(?string $farewell = null): void
    {
        try {
            if (is_resource($this->stream)) {
                if ($farewell !== null) {
                    @fwrite($this->stream, $farewell."\r\n");
                }
                @fclose($this->stream);
            }
        } catch (Throwable) {
            // closing anyway
        }
    }
}
