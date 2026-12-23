<?php

namespace Tests\Support;

use App\Support\Mta\MtaConnection;
use App\Support\Mta\MtaConnector;
use Closure;
use RuntimeException;

/**
 * A scripted mail server for the deployment check. Each port has a greeting and a responder
 * fn(string $command, bool $tls): array{0: int, 1: string} (code, full reply text).
 */
final class FakeMta implements MtaConnector
{
    /** @var list<string> "port:command" for every command sent, in order */
    public array $sent = [];

    /** @var list<string> hosts connected to */
    public array $hosts = [];

    /**
     * @param  array<int, array{greeting?: string, reply: Closure, cert?: array{trusted: bool, detail: string}}>  $smtp  by port
     * @param  array<int, array{greeting: string, cert?: array{trusted: bool, detail: string}}>  $imap  by port
     */
    public function __construct(private array $smtp = [], private array $imap = []) {}

    /** A correctly set up server on ports 25 and 587, and IMAP on 993. */
    public static function healthy(string $hostname, bool $trustedCert = true): self
    {
        $cert = $trustedCert
            ? ['trusted' => true, 'detail' => "TLSv1.3 TLS_AES_256_GCM_SHA384; trusted certificate for $hostname, expires Dec  3 12:00:00 2027 GMT"]
            : ['trusted' => false, 'detail' => 'TLSv1.3 TLS_AES_256_GCM_SHA384; certificate not trusted (self-signed certificate)'];
        $reply = fn (bool $submission) => function (string $cmd, bool $tls) use ($hostname, $submission) {
            $verb = strtoupper(strtok($cmd, ' :'));

            return match (true) {
                $verb === 'EHLO' => [250, "250-$hostname\n250-PIPELINING\n".($tls ? ($submission ? "250-AUTH PLAIN LOGIN\n" : '') : "250-STARTTLS\n").'250 8BITMIME'],
                $verb === 'STARTTLS' => [220, '220 2.0.0 Ready to start TLS'],
                $verb === 'MAIL' => [250, '250 2.1.0 Ok'],
                $verb === 'RCPT' => $submission ? [554, '554 5.7.1 Access denied'] : [554, '554 5.7.1 <relay-test@example.com>: Relay access denied'],
                $verb === 'RSET' => [250, '250 2.0.0 Ok'],
                default => [502, '502 5.5.2 Error: command not recognized'],
            };
        };

        return new self(
            [25 => ['greeting' => "220 $hostname ESMTP", 'reply' => $reply(false), 'cert' => $cert],
                587 => ['greeting' => "220 $hostname ESMTP", 'reply' => $reply(true), 'cert' => $cert]],
            [993 => ['greeting' => '* OK [CAPABILITY IMAP4rev1] Dovecot ready.', 'cert' => $cert]],
        );
    }

    public function connect(string $host, int $port, int $timeoutMs): MtaConnection
    {
        $this->hosts[] = $host;
        if (! isset($this->smtp[$port])) {
            throw new RuntimeException('TCP connect failed: Connection refused');
        }

        return $this->connection($port, $this->smtp[$port], false);
    }

    public function connectTls(string $host, int $port, ?string $servername, int $timeoutMs): MtaConnection
    {
        $this->hosts[] = $host;
        if (! isset($this->imap[$port])) {
            throw new RuntimeException('TLS handshake failed: Connection refused');
        }

        return $this->connection($port, $this->imap[$port], true);
    }

    /** @param array<string, mixed> $script */
    private function connection(int $port, array $script, bool $tls): MtaConnection
    {
        $log = function (string $cmd) use ($port) {
            $this->sent[] = "$port:$cmd";
        };

        return new class($script, $tls, $log) implements MtaConnection
        {
            private bool $greeted = false;

            public function __construct(private array $script, private bool $tls, private Closure $log) {}

            public function read(int $timeoutMs, string $stage): array
            {
                if ($this->greeted) {
                    throw new RuntimeException("Timed out after {$timeoutMs}ms waiting for server reply ($stage)");
                }
                $this->greeted = true;
                $g = $this->script['greeting'] ?? '220 mail ESMTP';

                return ['code' => (int) substr($g, 0, 3), 'text' => $g];
            }

            public function cmd(string $line, int $timeoutMs, string $stage): array
            {
                ($this->log)($line);
                [$code, $text] = ($this->script['reply'])($line, $this->tls);

                return ['code' => $code, 'text' => $text];
            }

            public function startTls(?string $servername, int $timeoutMs): void
            {
                $this->tls = true;
            }

            public function certStatus(string $hostname): array
            {
                return $this->script['cert'] ?? ['trusted' => true, 'detail' => "TLSv1.3; trusted certificate for $hostname, expires Dec  3 12:00:00 2027 GMT"];
            }

            public function readLine(int $timeoutMs, string $what): string
            {
                return $this->script['greeting'];
            }

            public function close(?string $farewell = null): void {}
        };
    }
}
