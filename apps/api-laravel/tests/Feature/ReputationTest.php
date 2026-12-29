<?php

namespace Tests\Feature;

use App\Jobs\CheckReputation;
use App\Jobs\ReputationSweep;
use App\Services\Providers;
use App\Services\Reputation;
use App\Support\ApiError;
use App\Support\Dns\ReputationLookup;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\FakeMailServerAdapter;
use Tests\Support\FakeReputationLookup;
use Tests\Support\MailOpsTestCase;

/** Port of the "reputation monitoring" cases of apps/api/test/scale.test.ts, plus the routes and the sweep. */
class ReputationTest extends MailOpsTestCase
{
    private function mailbox(string $domainId, string $providerId, string $email): string
    {
        $id = (string) Str::uuid();
        DB::table('mailboxes')->insert([
            'id' => $id, 'org_id' => $this->orgId, 'domain_id' => $domainId, 'provider_id' => $providerId, 'email' => $email, 'local_part' => explode('@', $email)[0],
            'status' => 'active', 'sending_status' => 'enabled',
        ]);

        return $id;
    }

    public function test_auto_pauses_a_newly_listed_domain_once_records_listing_and_delisting_and_never_auto_resumes(): void
    {
        $p = Providers::create($this->owner(), ['name' => 'P', 'kind' => 'manual', 'config' => [], 'smtpHost' => 'smtp.p.example', 'smtpPort' => 587, 'smtpSecurity' => 'starttls'])['id'];
        $d = $this->domain('listed.example', $p);
        DB::table('domains')->where('id', $d)->update(['status' => 'active']);
        $this->mailbox($d, $p, 'x@listed.example');

        $listed = FakeReputationLookup::table(['listed.example.dbl.spamhaus.org' => ['127.0.1.2']]);
        $r1 = Reputation::checkDomainReputation($this->orgId, $d, $listed);
        $this->assertSame([['list' => 'dbl.spamhaus.org', 'event' => 'listed', 'detail' => 'Spamhaus DBL 127.0.1.2']], $r1['transitions']);
        $m = DB::table('mailboxes')->first();
        $this->assertSame(['paused', 'paused'], [$m->status, $m->sending_status]);
        $this->assertMatchesRegularExpression('/dbl\.spamhaus\.org/', $m->paused_reason);
        $dom = DB::table('domains')->first();
        $this->assertSame('warning', $dom->status);
        $this->assertMatchesRegularExpression('/^\n\[\d{4}-\d\d-\d\d\] Listed on dbl\.spamhaus\.org$/', $dom->notes);
        $this->assertSame([], Reputation::checkDomainReputation($this->orgId, $d, $listed)['transitions']);   // still listed: no duplicate event
        $r3 = Reputation::checkDomainReputation($this->orgId, $d, FakeReputationLookup::table());
        $this->assertSame(['delisted'], array_column($r3['transitions'], 'event'));
        $this->assertSame('paused', DB::table('mailboxes')->value('sending_status'));                         // operator resumes
        $this->assertSame(['listed:paused 1 mailbox(es)', 'delisted:none (resume manually)'],
            DB::table('reputation_events')->orderBy('id')->get()->map(fn ($e) => "$e->event:$e->action_taken")->all());
        $this->assertEquals(['list' => 'dbl.spamhaus.org', 'paused' => 1], $this->audit('reputation.auto_pause'));
    }

    public function test_reports_a_spamhaus_public_resolver_refusal_as_an_error_not_as_clean(): void
    {
        $d = $this->domain('refused.example', null);
        $r = Reputation::checkDomainReputation($this->orgId, $d, FakeReputationLookup::table(['refused.example.dbl.spamhaus.org' => ['127.255.255.254']]));
        $dbl = collect($r['results'])->firstWhere('list', 'dbl.spamhaus.org');
        $this->assertSame('error', $dbl['status']);
        $this->assertMatchesRegularExpression('/refused/', $dbl['detail']);
        $this->assertSame([], $r['transitions']);
        $this->assertSame(0, DB::table('reputation_events')->count());
    }

    public function test_checks_ip_blocklists_alert_only_and_forward_confirmed_reverse_dns(): void
    {
        // An IP that is only monitored (no name on a mail server) is never paused: there is nothing to pause.
        $ip = Reputation::addSendingIp($this->owner(), ['ip' => '192.0.2.10', 'expectedPtr' => 'mta1.mail.example'])['id'];
        $lk = FakeReputationLookup::table(['10.2.0.192.zen.spamhaus.org' => ['127.0.0.3'], 'mta1.mail.example' => ['192.0.2.10']], ['192.0.2.10' => ['mta1.mail.example.']]);
        $r = Reputation::checkIpReputation($this->orgId, $ip, $lk);
        $this->assertSame(['names' => ['mta1.mail.example'], 'fcrdns' => true, 'matchesExpected' => true], $r['ptr']);
        $this->assertSame(['zen.spamhaus.org'], array_column($r['transitions'], 'list'));
        $this->assertSame('alert only', DB::table('reputation_events')->value('action_taken'));
        $row = DB::table('sending_ips')->where('id', $ip)->first();
        $this->assertSame(['mta1.mail.example'], json_decode($row->ptr_actual, true));
        $this->assertSame(1, (int) $row->fcrdns_ok);
        $this->assertNotNull($row->last_checked_at);
        $this->assertFalse(Reputation::checkPtr('192.0.2.10', FakeReputationLookup::table([], ['192.0.2.10' => ['spoofed.example']]))['fcrdns']);
        $this->assertSame([], FakeMailServerAdapter::$paused);
    }

    public function test_reports_a_list_as_an_error_when_its_always_listed_test_entry_does_not_answer(): void
    {
        $d = $this->domain('silent.example', null);
        // Simulates Spamhaus via a public resolver: NXDOMAIN for everything, including dbltest.com.
        $lk = FakeReputationLookup::table(['dbltest.com.dbl.spamhaus.org' => []]);
        $r = Reputation::checkDomainReputation($this->orgId, $d, $lk);
        $dbl = collect($r['results'])->firstWhere('list', 'dbl.spamhaus.org');
        $this->assertSame('error', $dbl['status']);
        $this->assertMatchesRegularExpression('/not answering from this resolver.*SPAMHAUS_DQS_KEY/', $dbl['detail']);
        $this->assertSame('clean', collect($r['results'])->firstWhere('list', 'multi.surbl.org')['status']);
        // The silent list was never asked about the domain itself, and nothing is stored as "clean" for it.
        $this->assertNotContains('silent.example.dbl.spamhaus.org', $lk->asked);
        $this->assertSame('error', DB::table('reputation_checks')->where('list', 'dbl.spamhaus.org')->value('status'));
    }

    public function test_a_resolver_failure_is_an_error_and_a_previous_listing_is_not_cleared_by_it(): void
    {
        $d = $this->domain('flaky.example', null);
        Reputation::checkDomainReputation($this->orgId, $d, FakeReputationLookup::table(['flaky.example.multi.surbl.org' => ['127.0.0.64']]));
        $down = new FakeReputationLookup(
            fn (string $n) => isset(FakeReputationLookup::TEST_POINTS[$n]) ? FakeReputationLookup::TEST_POINTS[$n] : throw new RuntimeException('SERVFAIL'),
            fn () => [],
        );
        $r = Reputation::checkDomainReputation($this->orgId, $d, $down);
        $this->assertSame(['error', 'error'], array_column($r['results'], 'status'));
        $this->assertSame('Lookup failed: SERVFAIL', $r['results'][1]['detail']);
        $this->assertSame([], $r['transitions']);                 // an error is never a delisting
        $dead = new FakeReputationLookup(fn () => throw new RuntimeException('timeout'), fn () => throw new RuntimeException('timeout'));
        $this->assertMatchesRegularExpression('/test lookup failed: timeout/', Reputation::checkTarget('ip', '192.0.2.10', $dead)[0]['detail']);
        $this->assertSame(['names' => [], 'fcrdns' => false, 'matchesExpected' => false], Reputation::checkPtr('192.0.2.10', $dead, 'mta1.mail.example'));
    }

    public function test_list_answers_are_interpreted_per_list(): void
    {
        $this->assertSame('10.2.0.192', Reputation::reverseIp('192.0.2.10'));
        try {
            Reputation::reverseIp('2001:db8::1');
            $this->fail('IPv6 must be refused');
        } catch (ApiError $e) {
            $this->assertSame('Only IPv4 blocklist lookups are supported', $e->getMessage());
        }
        $this->assertSame(['status' => 'listed', 'detail' => 'Spamhaus ZEN 127.0.0.2, 127.0.0.11 (SBL/CSS/XBL/PBL)'], Reputation::interpret('zen.spamhaus.org', ['127.0.0.2', '127.0.0.11', '127.0.0.8']));
        $this->assertSame('clean', Reputation::interpret('zen.spamhaus.org', ['127.0.0.8'])['status']);
        $this->assertSame('error', Reputation::interpret('zen.spamhaus.org', ['127.0.0.2', '127.255.255.252'])['status']);
        $this->assertSame(['status' => 'error', 'detail' => 'Spamhaus DBL: invalid query'], Reputation::interpret('dbl.spamhaus.org', ['127.0.1.255']));
        $this->assertSame('error', Reputation::interpret('multi.surbl.org', ['127.0.0.1'])['status']);
        $this->assertSame(['status' => 'listed', 'detail' => 'SpamCop: 127.0.0.2'], Reputation::interpret('bl.spamcop.net', ['127.0.0.2']));
        $this->assertSame(['status' => 'clean', 'detail' => 'not listed'], Reputation::interpret('psbl.surriel.com', []));
        // With a DQS key the Spamhaus zones change; the list names shown to people do not.
        config(['mailinfra.reputation.spamhaus_dqs_key' => 'abc123']);
        $this->assertSame('abc123.zen.dq.spamhaus.net', Reputation::ipLists()[0]['zone']);
        $this->assertSame('abc123.dbl.dq.spamhaus.net', Reputation::domainLists()[0]['zone']);
        $this->assertSame('zen.spamhaus.org', Reputation::ipLists()[0]['name']);
    }

    // ---------------- routes ----------------

    public function test_reputation_routes_do_not_exist_in_mailbox_mode(): void
    {
        $this->getJson('/api/reputation')->assertStatus(404)->assertExactJson(['error' => 'not_found', 'message' => 'Route not found']);
        $owner = $this->actingAsRole('owner');
        $owner->getJson('/api/reputation')->assertStatus(404);
        $owner->postJson('/api/reputation/check', [])->assertStatus(404);
        $owner->postJson('/api/sending-ips', ['ip' => '192.0.2.10'])->assertStatus(404);
        $this->assertSame(0, DB::table('sending_ips')->count());
    }

    public function test_full_mode_overview_check_and_monitored_ips(): void
    {
        config(['mailinfra.product_mode' => 'full']);
        $this->app->instance('reputation.lookup', FakeReputationLookup::table(
            ['listed.example.dbl.spamhaus.org' => ['127.0.1.2'], '10.2.0.192.bl.spamcop.net' => ['127.0.0.2'], 'mta1.mail.example' => ['192.0.2.10']],
            ['192.0.2.10' => ['mta1.mail.example']],
        ));
        $d = $this->domain('listed.example', null);
        $this->domain('quiet.example', null);

        $this->getJson('/api/reputation')->assertStatus(401);
        $viewer = $this->actingAsRole('viewer');
        $viewer->postJson('/api/reputation/check', [])->assertStatus(403);
        $viewer->postJson('/api/sending-ips', ['ip' => '192.0.2.10'])->assertStatus(403);
        $this->actingAsRole('admin')->postJson('/api/sending-ips', ['ip' => '192.0.2.10'])->assertStatus(403)->assertJsonPath('message', 'Requires owner role');

        $owner = $this->actingAsRole('owner');
        $owner->postJson('/api/sending-ips', ['ip' => 'not-an-ip'])->assertStatus(400)->assertExactJson(['error' => 'bad_request', 'message' => 'Enter an IPv4 address']);
        $owner->postJson('/api/sending-ips', [])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $ip = $owner->postJson('/api/sending-ips', ['ip' => '192.0.2.10', 'expectedPtr' => 'mta1.mail.example', 'notes' => null])->assertOk()->json('id');
        $owner->postJson('/api/sending-ips', ['ip' => '192.0.2.10'])->assertStatus(409)->assertJsonPath('message', 'IP already registered');
        $owner->postJson('/api/sending-ips', ['ip' => '192.0.2.11', 'providerId' => (string) Str::uuid()])->assertStatus(404);

        $op = $this->actingAsRole('operator');
        $op->postJson('/api/reputation/check', ['domainIds' => ['nope']])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        // No ids = everything of the organisation; three targets are checked right away.
        $res = $op->postJson('/api/reputation/check')->assertOk()->assertJsonPath('mode', 'inline')->assertJsonCount(2, 'domains')->assertJsonCount(1, 'ips')->json();
        $this->assertSame(['target', 'results', 'ptr', 'transitions'], array_keys($res['ips'][0]));
        $this->assertSame(['names' => ['mta1.mail.example'], 'fcrdns' => true, 'matchesExpected' => true], $res['ips'][0]['ptr']);
        $this->assertSame([['list' => 'bl.spamcop.net', 'event' => 'listed', 'detail' => 'SpamCop: 127.0.0.2']], $res['ips'][0]['transitions']);
        $op->postJson('/api/reputation/check', ['ipIds' => [(string) Str::uuid()]])->assertStatus(404)->assertJsonPath('message', 'Sending IP not found');

        $o = $viewer->getJson('/api/reputation')->assertOk()->json();
        $this->assertSame(['ips', 'domains', 'events', 'summary', 'note'], array_keys($o));
        $this->assertSame(['domainsListed' => 1, 'ipsListed' => 1, 'errors' => 0, 'unchecked' => 0], $o['summary']);
        $this->assertMatchesRegularExpression('/DNSBL_RESOLVERS/', $o['note']);
        $this->assertSame(['id', 'ip', 'expected_ptr', 'ptr_actual', 'fcrdns_ok', 'last_checked_at', 'notes', 'provider', 'checks'], array_keys($o['ips'][0]));
        $this->assertSame([$ip, '192.0.2.10', ['mta1.mail.example'], true, null], [$o['ips'][0]['id'], $o['ips'][0]['ip'], $o['ips'][0]['ptr_actual'], $o['ips'][0]['fcrdns_ok'], $o['ips'][0]['provider']]);
        $this->assertSame(['b.barracudacentral.org', 'bl.spamcop.net', 'dnsbl-2.uceprotect.net', 'dnsbl-3.uceprotect.net', 'psbl.surriel.com', 'zen.spamhaus.org'], array_column($o['ips'][0]['checks'], 'list'));
        $this->assertSame([false, false, true, true, false, false], array_column($o['ips'][0]['checks'], 'logOnly'));
        $this->assertSame(['list' => 'bl.spamcop.net', 'status' => 'listed', 'response' => 'SpamCop: 127.0.0.2', 'logOnly' => false, 'alertOnly' => true], $o['ips'][0]['checks'][1]);
        $this->assertSame(['listed.example', 'quiet.example'], array_column($o['domains'], 'name'));
        $this->assertSame($d, $o['domains'][0]['id']);
        $this->assertSame(['list', 'status', 'response', 'checked_at'], array_keys($o['domains'][0]['checks'][0]));
        $this->assertSame('listed', $o['domains'][0]['checks'][0]['status']);
        $this->assertCount(2, $o['events']);
        $this->assertSame(['id', 'org_id', 'target_type', 'target', 'list', 'event', 'response', 'action_taken', 'created_at'], array_keys($o['events'][0]));
        $this->assertIsInt($o['events'][0]['id']);
        $this->assertEqualsCanonicalizing(['paused 0 mailbox(es)', 'alert not sent: no alert address is set (this list never pauses an IP)'], array_column($o['events'], 'action_taken'));

        config(['mailinfra.reputation.spamhaus_dqs_key' => 'abc123']);
        $viewer->getJson('/api/reputation')->assertOk()->assertJsonPath('note', null);
    }

    public function test_more_than_twenty_targets_are_queued(): void
    {
        config(['mailinfra.product_mode' => 'full']);
        Bus::fake([CheckReputation::class]);
        for ($i = 0; $i < 21; $i++) {
            $this->domain("d$i.example", null);
        }
        $this->actingAsRole('operator')->postJson('/api/reputation/check', [])->assertOk()->assertExactJson(['mode' => 'queued', 'queued' => 21]);
        Bus::assertDispatchedTimes(CheckReputation::class, 21);
        $this->assertSame(0, DB::table('reputation_checks')->count());
    }

    // ---------------- sweep ----------------

    public function test_the_sweep_checks_only_named_sending_ips_in_mailbox_mode_and_everything_in_full_mode(): void
    {
        $x = $this->mta();
        $this->domain('a.example', $x['p']);
        $monitored = Reputation::addSendingIp($this->owner(), ['ip' => '192.0.2.10'])['id'];

        Bus::fake([CheckReputation::class]);
        $this->assertSame(2, (new ReputationSweep)->handle());
        Bus::assertDispatchedTimes(CheckReputation::class, 2);
        Bus::assertNotDispatched(CheckReputation::class, fn (CheckReputation $j) => $j->type === 'domain' || $j->id === $monitored);
        Bus::assertDispatched(CheckReputation::class, fn (CheckReputation $j) => $j->type === 'ip' && $j->id === $x['ip1'] && $j->orgId === $this->orgId);

        config(['mailinfra.product_mode' => 'full']);
        Bus::fake([CheckReputation::class]);
        $this->assertSame(4, (new ReputationSweep)->handle());
        Bus::assertDispatched(CheckReputation::class, fn (CheckReputation $j) => $j->type === 'domain');
        Bus::assertDispatched(CheckReputation::class, fn (CheckReputation $j) => $j->id === $monitored);
    }

    public function test_the_check_job_uses_the_bound_lookup_pauses_a_listed_ip_and_ignores_deleted_targets(): void
    {
        $x = $this->mta();
        $this->app->instance('reputation.lookup', FakeReputationLookup::listing('203.0.113.10'));
        $this->assertInstanceOf(ReputationLookup::class, Reputation::systemLookup());
        (new CheckReputation($this->orgId, 'ip', $x['ip1']))->handle();
        $this->assertNotNull(DB::table('sending_ips')->where('id', $x['ip1'])->value('paused_at'));
        $this->assertNull(DB::table('sending_ips')->where('id', $x['ip2'])->value('paused_at'));
        (new CheckReputation($this->orgId, 'ip', (string) Str::uuid()))->handle();
        (new CheckReputation($this->orgId, 'domain', (string) Str::uuid()))->handle();
        $this->assertSame('rep-ip-'.$x['ip1'], (new CheckReputation($this->orgId, 'ip', $x['ip1']))->uniqueId());
    }

    public function test_the_sweep_is_scheduled(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => $e->description === 'mailops:reputation-sweep');
        $this->assertCount(1, $events);
    }
}
