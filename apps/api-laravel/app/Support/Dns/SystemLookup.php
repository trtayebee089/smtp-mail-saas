<?php

namespace App\Support\Dns;

use NetDNS2\ENUM\Error;
use NetDNS2\Exception as DnsException;
use NetDNS2\Resolver;
use Throwable;

/**
 * Asks one chosen public resolver (port of systemLookups() in apps/api/src/lib/dnsHealth.ts).
 * PHP's dns_get_record() cannot pick the nameserver, so this uses NetDNS2 (the library the migration plan names,
 * published today as mikepultz/netdns2).
 */
final class SystemLookup implements DnsLookup
{
    private ?Resolver $resolver = null;

    public function __construct(private readonly string $server, private readonly float $timeoutSeconds = 4.0) {}

    /**
     * One lookup per configured resolver (DNS_RESOLVERS), so answers can be compared.
     *
     * @return list<DnsLookup>
     */
    public static function fromConfig(): array
    {
        $servers = config('mailinfra.dns.resolvers') ?: ['1.1.1.1'];

        return array_map(fn (string $s) => new self($s), array_values($servers));
    }

    public function label(): string
    {
        return $this->server;
    }

    private function resolver(): Resolver
    {
        return $this->resolver ??= new Resolver(['nameservers' => [$this->server], 'timeout' => $this->timeoutSeconds]);
    }

    /** @return list<object> answer records of the asked type */
    private function query(string $name, string $type): array
    {
        try {
            $answer = $this->resolver()->query($name, $type)->answer;
        } catch (DnsException $e) {
            // The name does not exist: an empty answer, not a failure.
            if ($e->getCode() === Error::DNS_NXDOMAIN->value) {
                return [];
            }
            throw new TemporaryDnsError("{$this->server}: {$e->getMessage()}");
        } catch (Throwable $e) {
            throw new TemporaryDnsError("{$this->server}: {$e->getMessage()}");
        }
        $class = 'NetDNS2\\RR\\'.$type;

        return array_values(array_filter($answer, fn ($rr) => $rr instanceof $class));
    }

    public function mx(string $name): array
    {
        return array_map(
            fn ($rr) => ['exchange' => (string) $rr->exchange, 'priority' => (int) $rr->preference],
            $this->query($name, 'MX'),
        );
    }

    public function txt(string $name): array
    {
        return array_map(fn ($rr) => implode('', array_map('strval', $rr->text)), $this->query($name, 'TXT'));
    }
}
