<?php

namespace Tests\Unit;

use App\Services\Domains;
use App\Support\Dns\DnsHealth;
use Tests\Support\FakeDns;
use Tests\TestCase;

/** Port of the "DNS health" tests in apps/api/test/unit.test.ts: same answers in, same report out. */
class DnsHealthTest extends TestCase
{
    private const D = 'example.com';

    private const EXP = ['expectedMx' => ['mx.test-provider.example'], 'spfInclude' => '_spf.test-provider.example', 'dkimSelectors' => ['default']];

    public function test_passes_a_correctly_configured_domain_and_scores_it(): void
    {
        $r = DnsHealth::checkDomainHealth(self::D, self::EXP, [FakeDns::healthy(self::D)]);
        $this->assertSame(['mx' => 'pass', 'spf' => 'pass', 'dkim' => 'pass', 'dmarc' => 'pass'], array_map(fn ($c) => $c['status'], $r['checks']));
        $this->assertSame(100, $r['score']);
        $this->assertSame([30, 25, 25, 20], array_column($r['scoreBreakdown'], 'points'));
        $this->assertStringContainsString('not a deliverability guarantee', $r['disclaimer']);
        $this->assertSame(['10 mx.test-provider.example'], $r['checks']['mx']['actual']);
        $this->assertSame('10 mx.test-provider.example', $r['checks']['mx']['expected']);
        $this->assertNull($r['checks']['spf']['recommendation']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $r['checkedAt']);
    }

    public function test_detects_missing_and_multiple_spf_records(): void
    {
        $missing = DnsHealth::checkSpf(self::D, self::EXP, [new FakeDns]);
        $this->assertSame('fail', $missing['status']);
        $this->assertSame('Create a TXT record on example.com: v=spf1 include:_spf.test-provider.example ~all', $missing['recommendation']);
        $multi = DnsHealth::checkSpf(self::D, self::EXP, [new FakeDns([], [self::D => ['v=spf1 include:a.com ~all', 'v=spf1 include:b.com -all']])]);
        $this->assertSame('fail', $multi['status']);
        $this->assertStringContainsString('2 SPF records', $multi['issues'][0]);
    }

    public function test_flags_plus_all_and_a_missing_provider_include_and_builds_a_merged_suggestion(): void
    {
        $this->assertSame('fail', DnsHealth::analyseSpf('v=spf1 +all', null)['status']);
        $this->assertSame('warn', DnsHealth::analyseSpf('v=spf1 include:_spf.google.com ?all', null)['status']);
        $this->assertSame('warn', DnsHealth::analyseSpf('v=spf1 include:_spf.google.com', null)['status']);
        $a = DnsHealth::analyseSpf('v=spf1 include:_spf.google.com ~all', '_spf.test-provider.example');
        $this->assertSame(['warn', 1], [$a['status'], $a['lookups']]);
        // The existing mechanisms are kept; the provider include goes in before "all". Nothing is overwritten.
        $this->assertSame('v=spf1 include:_spf.google.com include:_spf.test-provider.example ~all',
            DnsHealth::suggestSpf('v=spf1 include:_spf.google.com ~all', '_spf.test-provider.example'));
        $this->assertSame('v=spf1 a mx include:_spf.test-provider.example ~all', DnsHealth::suggestSpf('v=spf1 a mx', '_spf.test-provider.example'));
        $this->assertSame('v=spf1 include:_SPF.test-provider.example -all', DnsHealth::suggestSpf('v=spf1 include:_SPF.test-provider.example -all', '_spf.test-provider.example'));
        $this->assertSame('fail', DnsHealth::analyseSpf('v=spf1 '.implode(' ', array_map(fn ($i) => "include:s$i.example.com", range(1, 11))).' ~all', null)['status']);
    }

    public function test_detects_incorrect_mx_and_propagation_disagreement(): void
    {
        $wrong = DnsHealth::checkMx(self::D, self::EXP, [new FakeDns([self::D => [['exchange' => 'mx.other.net', 'priority' => 10]]])]);
        $this->assertSame('fail', $wrong['status']);
        $this->assertStringContainsString('Incorrect MX', $wrong['issues'][0]);
        $prop = DnsHealth::checkMx(self::D, self::EXP, [FakeDns::healthy(self::D), new FakeDns([], [], 'stale')]);
        $this->assertSame('pending', $prop['status']);
        $this->assertStringContainsString('propagating', implode(',', $prop['issues']));
        $extra = DnsHealth::checkMx(self::D, self::EXP, [new FakeDns([self::D => [['exchange' => 'MX.Other.net.', 'priority' => 20], ['exchange' => 'mx.test-provider.example.', 'priority' => 10]]])]);
        $this->assertSame(['warn', ['10 mx.test-provider.example', '20 mx.other.net']], [$extra['status'], $extra['actual']]);
        $this->assertSame('fail', DnsHealth::checkMx(self::D, self::EXP, [new FakeDns])['status']);
    }

    public function test_reports_a_missing_dkim_selector_and_weak_dmarc(): void
    {
        $dk = DnsHealth::checkDkim(self::D, [...self::EXP, 'dkimSelectors' => ['s2048']], [FakeDns::healthy(self::D)]);
        $this->assertSame('fail', $dk['status']);
        $this->assertStringContainsString('Missing DKIM selector "s2048"', $dk['issues'][0]);
        // No selector configured: the common names are probed, and a find is only a warning until confirmed.
        $probed = DnsHealth::checkDkim(self::D, [...self::EXP, 'dkimSelectors' => []], [FakeDns::healthy(self::D)]);
        $this->assertSame(['warn', ['default']], [$probed['status'], $probed['meta']['selectorsFound']]);
        $this->assertSame('unknown', DnsHealth::checkDkim(self::D, [...self::EXP, 'dkimSelectors' => []], [new FakeDns])['status']);
        $this->assertSame('fail', DnsHealth::analyseDkim('v=DKIM1; k=rsa; p=')['status']);
        $this->assertSame('warn', DnsHealth::analyseDkim('v=DKIM1; k=rsa; p='.base64_encode(str_repeat('x', 100)))['status']);

        $dm = DnsHealth::checkDmarc(self::D, self::EXP, [new FakeDns([], ['_dmarc.'.self::D => ['v=DMARC1; p=none']])]);
        $this->assertSame('warn', $dm['status']);
        $this->assertSame('fail', DnsHealth::checkDmarc(self::D, self::EXP, [new FakeDns])['status']);
        $this->assertSame('fail', DnsHealth::checkDmarc(self::D, self::EXP, [new FakeDns([], ['_dmarc.'.self::D => ['v=DMARC1; p=bogus']])])['status']);
    }

    public function test_treats_resolver_failures_as_pending_not_as_missing(): void
    {
        $r = DnsHealth::checkDomainHealth(self::D, self::EXP, [FakeDns::down()]);
        $this->assertSame(['pending', 'pending', 'fail', 'pending'], array_values(array_map(fn ($c) => $c['status'], $r['checks'])));
        $this->assertSame(8 + 6 + 0 + 5, $r['score']);
        $this->assertStringContainsString('DNS lookup failed: ETIMEOUT', $r['checks']['spf']['issues'][0]);
        // One resolver down, one up: the answer of the one that works counts.
        $this->assertSame('pass', DnsHealth::checkSpf(self::D, self::EXP, [FakeDns::down(), FakeDns::healthy(self::D)])['status']);
    }

    public function test_domain_status_follows_the_required_checks_and_never_lifts_a_suspension(): void
    {
        $report = fn (string $mx, string $spf, string $dkim, string $dmarc) => ['checks' => [
            'mx' => ['status' => $mx], 'spf' => ['status' => $spf], 'dkim' => ['status' => $dkim], 'dmarc' => ['status' => $dmarc],
        ]];
        $req = ['mx', 'spf'];
        $this->assertSame('active', Domains::deriveStatus('pending', $report('pass', 'warn', 'unknown', 'warn'), $req));
        $this->assertSame('warning', Domains::deriveStatus('pending', $report('pass', 'pass', 'fail', 'pass'), $req));
        $this->assertSame('configuring', Domains::deriveStatus('pending', $report('fail', 'pass', 'pass', 'pass'), $req));
        $this->assertSame('warning', Domains::deriveStatus('active', $report('pending', 'pass', 'pass', 'pass'), $req));
        $this->assertSame('suspended', Domains::deriveStatus('suspended', $report('pass', 'pass', 'pass', 'pass'), $req));
    }
}
