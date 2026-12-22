<?php

namespace App\Support\Dns;

/**
 * One DNS resolver. Pluggable so tests (and later a provider's API) can supply the answers.
 * "No such record" is an empty list; a resolver that cannot be reached or answers SERVFAIL throws TemporaryDnsError.
 */
interface DnsLookup
{
    public function label(): string;

    /** @return list<array{exchange: string, priority: int}> */
    public function mx(string $name): array;

    /** @return list<string> each TXT record with its chunks joined */
    public function txt(string $name): array;
}
