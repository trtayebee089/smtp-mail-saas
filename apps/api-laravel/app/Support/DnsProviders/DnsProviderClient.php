<?php

namespace App\Support\DnsProviders;

/**
 * Common shape every DNS provider adapter implements (port of DnsProviderClient in lib/dnsProviders/types.ts).
 * Records and zones are arrays, see Names. Failures throw App\Providers\Mail\ProviderError, never with credentials in the text.
 *
 * @phpstan-type Zone array{id: string, name: string, status: string}
 * @phpstan-type Record array{id: string, type: string, name: string, content: string, priority?: int, ttl: int}
 * @phpstan-type RecordInput array{type: string, name: string, content: string, priority?: ?int, ttl?: ?int}
 */
interface DnsProviderClient
{
    public function kind(): string;

    /** Cheap authenticated call; returns a short status text or throws ProviderError. */
    public function verify(): string;

    /** The zone holding this domain, or null when the account can't see it. */
    public function findZone(string $domain): ?array;

    /** @return list<array<string, mixed>> */
    public function listRecords(array $zone, string $type, string $name): array;

    /** @return list<array<string, mixed>> */
    public function listAll(array $zone): array;

    /** @return array<string, mixed> the created record */
    public function createRecord(array $zone, array $r): array;

    /** @return array<string, mixed> the record after the update */
    public function updateRecord(array $zone, string $id, array $r): array;

    public function deleteRecord(array $zone, string $id): void;
}
