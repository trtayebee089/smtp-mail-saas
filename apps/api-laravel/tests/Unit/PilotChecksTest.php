<?php

namespace Tests\Unit;

use App\Services\Pilot;
use App\Support\Imap;
use Tests\TestCase;

/** Pilot go/no-go logic (port of the "pilot go/no-go logic" cases in apps/api/test/pilot.test.ts). No database. */
class PilotChecksTest extends TestCase
{
    private const BASE = [
        'authAttempted' => 100, 'authOk' => 100, 'accepted' => 1000, 'hardBounces' => 5, 'complaints' => 0, 'rejected' => 3,
        'placementResolved' => 60, 'inbox' => 54, 'found' => 58, 'dmarcPass' => 58, 'readiness' => 95, 'domains' => 30,
    ];

    public function test_passes_a_healthy_cohort(): void
    {
        $r = Pilot::cohortChecks(self::BASE);
        $this->assertSame('go', $r['verdict']);
        $this->assertSame(array_fill(0, 7, 'pass'), array_column($r['checks'], 'status'));
        $this->assertSame(['key', 'label', 'threshold', 'value', 'display', 'sample', 'minSample', 'status'], array_keys($r['checks'][0]));
        $this->assertSame(['100.0%', '0.50%', '0.000%', '0.30%', '90.0%', '100.0%', '95/100'], array_column($r['checks'], 'display'));
    }

    public function test_fails_on_any_breached_threshold_even_with_other_checks_passing(): void
    {
        $r = Pilot::cohortChecks([...self::BASE, 'complaints' => 2]);          // 0.2% > 0.1%
        $this->assertSame('no_go', $r['verdict']);
        $this->assertSame('fail', array_column($r['checks'], null, 'key')['complaint']['status']);
    }

    public function test_refuses_to_decide_below_the_minimum_sample(): void
    {
        $r = Pilot::cohortChecks([...self::BASE, 'accepted' => 50, 'hardBounces' => 0, 'rejected' => 0]);
        $this->assertSame('insufficient_data', $r['verdict']);
        $hb = array_column($r['checks'], null, 'key')['hard_bounce'];
        $this->assertSame(['insufficient_data', 50, 200], [$hb['status'], $hb['sample'], $hb['minSample']]);
    }

    public function test_no_data_is_never_a_pass(): void
    {
        $r = Pilot::cohortChecks(array_fill_keys(array_keys(self::BASE), 0) + ['readiness' => null]);
        $r2 = Pilot::cohortChecks([...array_fill_keys(array_keys(self::BASE), 0), 'readiness' => null]);
        $this->assertSame('insufficient_data', $r2['verdict']);
        $this->assertSame(array_fill(0, 7, null), array_column($r2['checks'], 'value'));
        $this->assertSame(array_fill(0, 7, '—'), array_column($r2['checks'], 'display'));
        $this->assertSame('insufficient_data', $r['verdict']);
    }

    public function test_evaluate(): void
    {
        $this->assertSame('pass', Pilot::evaluate('min', 0.98, 0.98, 20, 20));
        $this->assertSame('fail', Pilot::evaluate('min', 0.97, 0.98, 20, 20));
        $this->assertSame('pass', Pilot::evaluate('max', 0.02, 0.02, 200, 200));
        $this->assertSame('fail', Pilot::evaluate('max', 0.021, 0.02, 200, 200));
        $this->assertSame('insufficient_data', Pilot::evaluate('max', 0.0, 0.02, 199, 200));
        $this->assertSame('insufficient_data', Pilot::evaluate('min', null, 0.8, 500, 30));
    }

    public function test_csv_of_no_rows_is_a_single_empty_header(): void
    {
        $this->assertSame("empty\n", Pilot::toCsv([]));
        $this->assertSame("a,b\n1,\"x,y\"\n", Pilot::toCsv([['a' => 1, 'b' => 'x,y']]));
    }

    public function test_parses_authentication_results_folded_first_header_wins(): void
    {
        $r = Imap::parseAuthResults("Authentication-Results: mx.google.com;\r\n dkim=pass header.i=@a.b;\r\n spf=pass (google.com: domain) smtp.mailfrom=a.b;\r\n dmarc=fail (p=NONE)\r\nAuthentication-Results: other; spf=fail");
        $this->assertSame(['pass', 'pass', 'fail'], [$r['spf'], $r['dkim'], $r['dmarc']]);
        $this->assertNull(Imap::parseAuthResults('Subject: x')['spf']);
    }
}
