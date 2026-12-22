<?php

namespace Tests\Support;

use App\Support\Dns\DnsLookup;
use App\Support\Dns\TemporaryDnsError;

/** A resolver that answers from a fixed table (port of fakeDns/healthyDns in apps/api/test/helpers.ts). */
final class FakeDns implements DnsLookup
{
    /**
     * @param  array<string, list<array{exchange: string, priority: int}>>  $mx
     * @param  array<string, list<string>>  $txt
     */
    public function __construct(private array $mx = [], private array $txt = [], private string $label = 'fake', private bool $down = false) {}

    /** MX, SPF, DKIM (selector "default", 2048-bit sized key) and DMARC all as the test provider expects. */
    public static function healthy(string $domain, string $mxHost = 'mx.test-provider.example'): self
    {
        return new self(
            [$domain => [['exchange' => $mxHost, 'priority' => 10]]],
            [
                $domain => ['v=spf1 include:_spf.test-provider.example ~all'],
                "_dmarc.$domain" => ["v=DMARC1; p=quarantine; rua=mailto:d@$domain"],
                "default._domainkey.$domain" => ['v=DKIM1; k=rsa; p='.base64_encode(str_repeat("\x07", 270))],
            ],
        );
    }

    public static function down(): self
    {
        return new self([], [], 'down', true);
    }

    public function label(): string
    {
        return $this->label;
    }

    public function mx(string $name): array
    {
        return $this->down ? throw new TemporaryDnsError('ETIMEOUT') : ($this->mx[$name] ?? []);
    }

    public function txt(string $name): array
    {
        return $this->down ? throw new TemporaryDnsError('ETIMEOUT') : ($this->txt[$name] ?? []);
    }
}
