<?php

namespace Tests\Unit;

use App\Support\Validation;
use PHPUnit\Framework\TestCase;

/** Same answers as validateDomain / isValidHostname / isValidDnsName in apps/api/src/lib/validation.ts. */
class ValidationTest extends TestCase
{
    public function test_domains_are_normalised_and_checked(): void
    {
        $this->assertSame(['ok' => true, 'domain' => 'example.com'], Validation::validateDomain('  Example.COM. '));
        $this->assertSame(['ok' => true, 'domain' => 'xn--bcher-kva.example'], Validation::validateDomain('bücher.example'));
        $this->assertSame('Domain is empty', Validation::validateDomain('  ')['error']);
        $this->assertSame('Domain must include a TLD, e.g. example.com', Validation::validateDomain('localhost')['error']);
        $this->assertSame('Invalid top-level domain', Validation::validateDomain('example.c0m')['error']);
        foreach (['https://example.com', 'example.com/path', 'example.com:25', 'a@example.com', '*.example.com', 'exa mple.com'] as $bad) {
            $this->assertStringStartsWith('Enter a bare domain', Validation::validateDomain($bad)['error'], $bad);
        }
        foreach (['-a.example.com', 'a-.example.com', 'a..example.com', str_repeat('a', 64).'.example.com'] as $bad) {
            $this->assertFalse(Validation::validateDomain($bad)['ok'], $bad);
        }
    }

    public function test_hostnames_accept_ipv4_and_dns_names_accept_underscore_labels(): void
    {
        $this->assertTrue(Validation::isValidHostname('smtp.mail.example'));
        $this->assertTrue(Validation::isValidHostname('192.0.2.10'));
        $this->assertFalse(Validation::isValidHostname('192.0.2.256'));
        $this->assertFalse(Validation::isValidHostname(''));
        $this->assertFalse(Validation::isValidHostname('not a host'));
        $this->assertFalse(Validation::isValidHostname('_spf.mail.example'));

        $this->assertTrue(Validation::isValidDnsName('_spf.mail.example'));
        $this->assertTrue(Validation::isValidDnsName('_a._b.mail.example'));
        $this->assertFalse(Validation::isValidDnsName('selector._domainkey.mail.example'));   // only leading labels may start with _
        $this->assertFalse(Validation::isValidDnsName('_spf.example'));
        $this->assertFalse(Validation::isValidDnsName('mail._bad.example'));
    }
}
