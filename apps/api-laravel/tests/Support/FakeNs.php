<?php

namespace Tests\Support;

use App\Support\Dns\NsLookup;
use App\Support\Dns\TemporaryDnsError;

/** Nameserver answers from a fixed table (port of nsFake in apps/api/test/connect.test.ts). */
final class FakeNs implements NsLookup
{
    /**
     * @param  array<string, list<string>>  $ns
     * @param  array<string, list<string>>  $txt
     */
    public function __construct(private array $ns = [], private array $txt = [], private bool $down = false) {}

    public static function down(): self
    {
        return new self([], [], true);
    }

    public function ns(string $name): array
    {
        return $this->down ? throw new TemporaryDnsError('SERVFAIL') : ($this->ns[$name] ?? []);
    }

    public function txt(string $name): array
    {
        return $this->txt[$name] ?? [];
    }
}
