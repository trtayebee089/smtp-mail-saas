<?php

namespace Tests\Support;

use App\Support\Smtp\SmtpTransport;
use RuntimeException;

/**
 * A scripted server for SmtpProbe: `replies` are handed out one per readLine() call (false = nothing arrives in
 * time, null = the server hangs up), and everything the probe writes is kept in `written`.
 */
final class FakeSmtpTransport implements SmtpTransport
{
    /** @var list<string> */
    public array $written = [];

    public int $tlsUpgrades = 0;

    public bool $closed = false;

    /**
     * @param  list<string|false|null>  $replies
     */
    public function __construct(private array $replies, private ?string $connectError = null, private ?string $tlsError = null) {}

    public function connect(string $host, int $port, int $timeoutMs): void
    {
        if ($this->connectError !== null) {
            throw new RuntimeException($this->connectError);
        }
    }

    public function enableTls(string $host, bool $allowInvalidCerts, int $timeoutMs): string
    {
        if ($this->tlsError !== null) {
            throw new RuntimeException($this->tlsError);
        }
        $this->tlsUpgrades++;

        return 'TLSv1.3 TLS_FAKE';
    }

    public function write(string $data): void
    {
        $this->written[] = $data;
    }

    public function readLine(int $timeoutMs): string|false|null
    {
        return $this->replies ? array_shift($this->replies) : false;
    }

    public function close(): void
    {
        $this->closed = true;
    }
}
