<?php

namespace App\Support\Dns;

/**
 * The two lookups blocklist and reverse-DNS checks need (port of `Lookup` in apps/api/src/services/reputation.ts).
 * "No such name" is an empty list; a resolver that cannot be reached or answers SERVFAIL/REFUSED throws.
 * Bound in the container as 'reputation.lookup' by tests, so nothing leaves the machine.
 */
interface ReputationLookup
{
    /** @return list<string> IPv4 addresses of the name's A records */
    public function a(string $name): array;

    /** @return list<string> PTR names of the IPv4 address */
    public function reverse(string $ip): array;
}
