<?php

namespace App\Support\Dns;

use NetDNS2\ENUM\Error;
use NetDNS2\Exception as DnsException;
use NetDNS2\Resolver;
use NetDNS2\RR\A;
use NetDNS2\RR\PTR;
use Throwable;

/**
 * Port of systemLookup() in apps/api/src/services/reputation.ts: A and PTR lookups through DNSBL_RESOLVERS if
 * set, otherwise the general DNS_RESOLVERS (the OS default can be an unusable local stub).
 */
final class SystemReputationLookup implements ReputationLookup
{
    private ?Resolver $resolver = null;

    /** @param list<string> $servers */
    public function __construct(private readonly array $servers, private readonly float $timeoutSeconds = 4.0) {}

    public static function fromConfig(): self
    {
        $servers = config('mailinfra.reputation.dnsbl_resolvers') ?: config('mailinfra.dns.resolvers') ?: ['1.1.1.1'];

        return new self(array_values($servers));
    }

    /** @return list<object> */
    private function query(string $name, string $type): array
    {
        $this->resolver ??= new Resolver(['nameservers' => $this->servers, 'timeout' => $this->timeoutSeconds]);
        try {
            return $this->resolver->query($name, $type)->answer;
        } catch (DnsException $e) {
            if ($e->getCode() === Error::DNS_NXDOMAIN->value) {
                return [];                                         // the name does not exist: an empty answer, not a failure
            }
            throw new TemporaryDnsError($e->getMessage());
        } catch (Throwable $e) {
            throw new TemporaryDnsError($e->getMessage());
        }
    }

    public function a(string $name): array
    {
        return array_values(array_map(fn ($rr) => (string) $rr->address, array_filter($this->query($name, 'A'), fn ($rr) => $rr instanceof A)));
    }

    public function reverse(string $ip): array
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return [];
        }
        $name = implode('.', array_reverse(explode('.', $ip))).'.in-addr.arpa';

        return array_values(array_map(fn ($rr) => (string) $rr->ptrdname, array_filter($this->query($name, 'PTR'), fn ($rr) => $rr instanceof PTR)));
    }
}
