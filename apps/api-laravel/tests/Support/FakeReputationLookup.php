<?php

namespace Tests\Support;

use App\Support\Dns\ReputationLookup;
use Closure;

/** Blocklist and PTR answers from a fixed table or a closure (port of the `lookup` fakes in the Fastify tests). */
final class FakeReputationLookup implements ReputationLookup
{
    /** Every list answers its always-listed test entry, so a "clean" answer is trusted. */
    public const TEST_POINTS = [
        '2.0.0.127.zen.spamhaus.org' => ['127.0.0.2'], '2.0.0.127.bl.spamcop.net' => ['127.0.0.2'],
        '2.0.0.127.b.barracudacentral.org' => ['127.0.0.2'], '2.0.0.127.psbl.surriel.com' => ['127.0.0.2'],
        '2.0.0.127.dnsbl-2.uceprotect.net' => ['127.0.0.2'], '2.0.0.127.dnsbl-3.uceprotect.net' => ['127.0.0.2'],
        'dbltest.com.dbl.spamhaus.org' => ['127.0.1.2'], 'test.surbl.org.multi.surbl.org' => ['127.0.0.254'],
    ];

    /** @var list<string> every name asked */
    public array $asked = [];

    /**
     * @param  Closure(string): list<string>  $a
     * @param  Closure(string): list<string>  $reverse
     */
    public function __construct(private Closure $a, private Closure $reverse) {}

    /**
     * @param  array<string, list<string>>  $answers  A answers by name, on top of the lists' test entries
     * @param  array<string, list<string>>  $ptr  PTR names by IP
     */
    public static function table(array $answers = [], array $ptr = []): self
    {
        $all = [...self::TEST_POINTS, ...$answers];

        return new self(fn (string $n) => $all[$n] ?? [], fn (string $ip) => $ptr[$ip] ?? []);
    }

    /**
     * Lists exactly one IP on every list that pauses (Spamhaus, Barracuda) and on the log-only ones; `$only` narrows
     * it to the lists whose name matches. No PTR records.
     */
    public static function listing(string $listedIp, string $only = '/spamhaus|barracuda|uceprotect/'): self
    {
        $key = implode('.', array_reverse(explode('.', $listedIp))).'.';

        return new self(fn (string $n) => str_starts_with($n, '2.0.0.127.') || (str_starts_with($n, $key) && preg_match($only, $n)) ? ['127.0.0.2'] : [], fn () => []);
    }

    /** Lists one IP on the two UCEPROTECT network lists only (the log-only lists). */
    public static function listingOnUceprotectOnly(string $listedIp): self
    {
        $key = implode('.', array_reverse(explode('.', $listedIp))).'.';

        return new self(fn (string $n) => str_starts_with($n, '2.0.0.127.') || (str_starts_with($n, $key) && str_contains($n, 'uceprotect')) ? ['127.0.0.2'] : [], fn () => []);
    }

    public function a(string $name): array
    {
        $this->asked[] = $name;

        return ($this->a)($name);
    }

    public function reverse(string $ip): array
    {
        return ($this->reverse)($ip);
    }
}
