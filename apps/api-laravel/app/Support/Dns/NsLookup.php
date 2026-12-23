<?php

namespace App\Support\Dns;

/**
 * Nameserver lookups for DNS host detection (port of NsLookup in apps/api/src/lib/nsDetect.ts).
 * "No such record" is an empty list; a resolver failure throws. Tests bind 'dns.ns_lookup' to a fake.
 */
interface NsLookup
{
    /** @return list<string> nameserver host names */
    public function ns(string $name): array;

    /** @return list<string> each TXT record with its chunks joined */
    public function txt(string $name): array;
}
