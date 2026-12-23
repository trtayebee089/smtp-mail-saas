<?php

namespace App\Support\Dns;

use NetDNS2\ENUM\Error;
use NetDNS2\Exception as DnsException;
use NetDNS2\Resolver;

/** Asks the configured resolvers (DNS_RESOLVERS) for NS and TXT records. Port of systemNsLookup() in lib/nsDetect.ts. */
final class SystemNsLookup implements NsLookup
{
    private ?Resolver $resolver = null;

    /** @param list<string> $servers */
    public function __construct(private readonly array $servers, private readonly float $timeoutSeconds = 4.0) {}

    public static function fromConfig(): self
    {
        return new self(array_values(config('mailinfra.dns.resolvers') ?: ['1.1.1.1']));
    }

    private function resolver(): Resolver
    {
        return $this->resolver ??= new Resolver(['nameservers' => $this->servers, 'timeout' => $this->timeoutSeconds]);
    }

    /** @return list<object> */
    private function query(string $name, string $type): array
    {
        try {
            $answer = $this->resolver()->query($name, $type)->answer;
        } catch (DnsException $e) {
            if ($e->getCode() === Error::DNS_NXDOMAIN->value) {       // the name does not exist: an empty answer
                return [];
            }
            throw new TemporaryDnsError($e->getMessage());
        }
        $class = 'NetDNS2\\RR\\'.$type;

        return array_values(array_filter($answer, fn ($rr) => $rr instanceof $class));
    }

    public function ns(string $name): array
    {
        return array_map(fn ($rr) => (string) $rr->nsdname, $this->query($name, 'NS'));
    }

    public function txt(string $name): array
    {
        return array_map(fn ($rr) => implode('', array_map('strval', $rr->text)), $this->query($name, 'TXT'));
    }
}
