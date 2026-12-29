<?php

namespace Tests\Feature;

use App\Services\Providers;
use App\Services\Reputation;
use App\Services\SendingIps;
use App\Support\Actor;
use App\Support\ApiError;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\FakeMailServerAdapter;
use Tests\Support\FakeReputationLookup;
use Tests\Support\MailOpsTestCase;
use Throwable;

/** Port of apps/api/test/sendingIps.test.ts, plus the routes and the pause alert. */
class SendingIpsTest extends MailOpsTestCase
{
    private const HOOK = 'https://hooks.example.test/services/T000/secret-path';

    private function assertRefused(string $pattern, callable $fn): void
    {
        try {
            $fn();
        } catch (Throwable $e) {
            $this->assertMatchesRegularExpression($pattern, $e->getMessage());

            return;
        }
        $this->fail("Expected a refusal matching $pattern");
    }

    private function third(array $x): string
    {
        usleep(2000);

        return SendingIps::addSendingIp($this->owner(), $x['p'], ['ip' => '203.0.113.12', 'transport' => 'ip3', 'expectedPtr' => 'mail3.example.com'])['id'];
    }

    // ---------------- sending IP binding ----------------

    public function test_binds_each_new_domain_to_the_least_loaded_active_ip_once_and_keeps_it(): void
    {
        $x = $this->mta();
        $a = $this->domain('a.example', $x['p']);
        $b = $this->domain('b.example', $x['p']);
        $c = $this->domain('c.example', $x['p']);
        $this->assertSame(['transports' => ['ip1'], 'ips' => ['203.0.113.10'], 'newlyBound' => true], SendingIps::bindDomainSendingIps($a, $x['p']));
        $this->assertSame(['ip2'], SendingIps::bindDomainSendingIps($b, $x['p'])['transports']);
        $this->assertSame(['ip1'], SendingIps::bindDomainSendingIps($c, $x['p'])['transports']);
        // Sticky: asking again never re-balances.
        $this->assertSame(['transports' => ['ip2'], 'ips' => ['203.0.113.11'], 'newlyBound' => false], SendingIps::bindDomainSendingIps($b, $x['p']));
        $this->assertSame(['203.0.113.10'], $this->pool($a));
        $this->assertSame(['203.0.113.11'], $this->pool($b));
        $this->assertSame(['203.0.113.10'], $this->pool($c));
        $this->assertSame('mail2.example.com', DB::table('sending_ips')->where('id', $x['ip2'])->value('expected_ptr'));
    }

    public function test_skips_inactive_ips_for_new_domains_but_leaves_their_domains_where_they_are(): void
    {
        $x = $this->mta();
        $a = $this->domain('a.example', $x['p']);
        SendingIps::bindDomainSendingIps($a, $x['p']);
        SendingIps::updateSendingIp($this->owner(), $x['ip1'], ['active' => false]);
        $b = $this->domain('b.example', $x['p']);
        $c = $this->domain('c.example', $x['p']);
        $this->assertSame(['ip2'], SendingIps::bindDomainSendingIps($b, $x['p'])['transports']);
        $this->assertSame(['ip2'], SendingIps::bindDomainSendingIps($c, $x['p'])['transports']);
        $this->assertSame(['ip1'], SendingIps::bindDomainSendingIps($a, $x['p'])['transports']);
    }

    public function test_uses_the_server_default_when_no_ips_are_named(): void
    {
        $p = Providers::create($this->owner(), ['name' => 'Single IP', 'kind' => 'dovecot_sql', 'config' => []])['id'];
        $d = $this->domain('single.example', $p);
        $this->assertSame(['transports' => [], 'ips' => [], 'newlyBound' => false], SendingIps::bindDomainSendingIps($d, $p));
    }

    public function test_gives_the_sending_ips_line_and_one_spf_record_covering_every_ip(): void
    {
        $x = $this->mta();
        $r = SendingIps::listSendingIps($this->orgId, $x['p']);
        $this->assertSame('SENDING_IPS="ip1:203.0.113.10:mail1.example.com ip2:203.0.113.11:mail2.example.com"', $r['env']);
        $this->assertSame(['name' => '_spf.mail.example', 'value' => 'v=spf1 ip4:203.0.113.10 ip4:203.0.113.11 -all'], $r['spf']);
    }

    public function test_validates_names_and_refuses_duplicates(): void
    {
        $x = $this->mta();
        $add = fn (string $ip, string $t) => fn () => SendingIps::addSendingIp($this->owner(), $x['p'], ['ip' => $ip, 'transport' => $t, 'expectedPtr' => 'mail3.example.com']);
        $this->assertRefused('/Postfix service name/', $add('203.0.113.12', 'smtp'));
        $this->assertRefused('/letters, digits/', $add('203.0.113.12', 'IP 3'));
        $this->assertRefused('/already used/', $add('203.0.113.12', 'ip1'));
        $this->assertRefused('/already registered/', $add('203.0.113.10', 'ip3'));
        $this->assertRefused('/IPv4/', $add('2001:db8::1', 'ip3'));
        $manual = Providers::create($this->owner(), ['name' => 'Elsewhere', 'kind' => 'manual', 'config' => []])['id'];
        $this->assertRefused('/own mail servers/', fn () => SendingIps::listSendingIps($this->orgId, $manual));
    }

    // ---------------- moving a domain to another IP ----------------

    public function test_a_move_needs_a_reason_pushes_to_the_mail_server_first_and_is_audited(): void
    {
        $x = $this->mta();
        $a = $this->domain('a.example', $x['p']);
        SendingIps::bindDomainSendingIps($a, $x['p']);
        $this->assertRefused('/reason/', fn () => SendingIps::setDomainSendingIps($this->owner(), $a, [$x['ip2']], ''));
        $this->assertSame(['domain' => 'a.example', 'from' => ['203.0.113.10'], 'to' => ['203.0.113.11']],
            SendingIps::setDomainSendingIps($this->owner(), $a, [$x['ip2']], 'Retiring ip1'));
        $this->assertSame([['a.example', ['ip2']]], FakeMailServerAdapter::$pushed);
        $this->assertEquals(['domain' => 'a.example', 'from' => '203.0.113.10', 'to' => '203.0.113.11', 'reason' => 'Retiring ip1'], $this->audit('domain.sending_ip_move'));
    }

    public function test_refuses_to_move_a_domain_that_is_on_a_blocklist(): void
    {
        $x = $this->mta();
        $a = $this->domain('listed.example', $x['p']);
        SendingIps::bindDomainSendingIps($a, $x['p']);
        DB::table('reputation_checks')->insert(['org_id' => $this->orgId, 'target_type' => 'domain', 'target' => 'listed.example', 'list' => 'dbl.spamhaus.org', 'status' => 'listed']);
        $this->assertRefused('/cannot be moved/', fn () => SendingIps::setDomainSendingIps($this->owner(), $a, [$x['ip2']], 'Try a clean IP'));
        $this->assertSame([], FakeMailServerAdapter::$pushed);
        $this->assertSame(['203.0.113.10'], $this->pool($a));
    }

    public function test_does_not_move_anything_when_the_mail_server_cannot_be_updated(): void
    {
        $x = $this->mta();
        $a = $this->domain('a.example', $x['p']);
        SendingIps::bindDomainSendingIps($a, $x['p']);
        FakeMailServerAdapter::$down = true;
        $this->assertRefused('/unreachable/', fn () => SendingIps::setDomainSendingIps($this->owner(), $a, [$x['ip2']], 'Retiring ip1'));
        $this->assertSame(['203.0.113.10'], $this->pool($a));
    }

    // ---------------- a fixed pool of IPs per domain ----------------

    public function test_binds_a_new_domain_to_as_many_least_loaded_ips_as_the_pool_size_and_keeps_them(): void
    {
        $x = $this->mta();
        $this->third($x);
        $this->assertRefused('/1 to 4/', fn () => SendingIps::setSendingPoolSize($this->owner(), $x['p'], 5));
        SendingIps::setSendingPoolSize($this->owner(), $x['p'], 2);
        $this->assertSame(2, SendingIps::listSendingIps($this->orgId, $x['p'])['poolSize']);
        $a = $this->domain('a.example', $x['p']);
        $b = $this->domain('b.example', $x['p']);
        $this->assertSame(['transports' => ['ip1', 'ip2'], 'ips' => ['203.0.113.10', '203.0.113.11'], 'newlyBound' => true], SendingIps::bindDomainSendingIps($a, $x['p']));
        // ip3 has no domains yet, so it comes first for the next domain.
        $this->assertSame(['ip3', 'ip1'], SendingIps::bindDomainSendingIps($b, $x['p'])['transports']);
        // A later change of the pool size never touches a bound domain.
        SendingIps::setSendingPoolSize($this->owner(), $x['p'], 3);
        $this->assertSame(['transports' => ['ip1', 'ip2'], 'ips' => ['203.0.113.10', '203.0.113.11'], 'newlyBound' => false], SendingIps::bindDomainSendingIps($a, $x['p']));
    }

    public function test_lets_the_owner_set_a_pool_of_up_to_four_ips_with_a_reason(): void
    {
        $x = $this->mta();
        $ip3 = $this->third($x);
        $a = $this->domain('a.example', $x['p']);
        SendingIps::bindDomainSendingIps($a, $x['p']);
        $this->assertSame(['domain' => 'a.example', 'from' => ['203.0.113.10'], 'to' => ['203.0.113.11', '203.0.113.12']],
            SendingIps::setDomainSendingIps($this->owner(), $a, [$x['ip2'], $ip3], 'Spread over two hosts'));
        $this->assertSame([['a.example', ['ip2', 'ip3']]], FakeMailServerAdapter::$pushed);
        $this->assertSame(['203.0.113.11', '203.0.113.12'], $this->pool($a));
        $this->assertRefused('/does not belong|at most/', fn () => SendingIps::setDomainSendingIps($this->owner(), $a, [$x['ip1'], $x['ip2'], $ip3, $x['ip1'], (string) Str::uuid()], 'too many'));
        $this->assertSame([], SendingIps::setDomainSendingIps($this->owner(), $a, [], 'Back to the default IP')['to']);
        $this->assertSame([], $this->pool($a));
    }

    // ---------------- pausing a sending IP ----------------

    public function test_pauses_a_newly_blocklisted_ip_moves_nothing_and_never_resumes_by_itself(): void
    {
        $x = $this->mta();
        SendingIps::setSendingPoolSize($this->owner(), $x['p'], 2);
        $a = $this->domain('a.example', $x['p']);
        SendingIps::bindDomainSendingIps($a, $x['p']);
        $r = Reputation::checkIpReputation($this->orgId, $x['ip1'], FakeReputationLookup::listing('203.0.113.10'));
        $this->assertContains('listed', array_column($r['transitions'], 'event'));
        $this->assertSame([['ip1', true]], FakeMailServerAdapter::$paused);
        $this->assertSame([], FakeMailServerAdapter::$pushed);    // the pool is untouched: nothing is re-routed
        $this->assertSame(['203.0.113.10', '203.0.113.11'], $this->pool($a));
        $row = DB::table('sending_ips')->where('id', $x['ip1'])->first();
        $this->assertNotNull($row->paused_at);
        $this->assertMatchesRegularExpression('/Listed on/', $row->paused_reason);
        $this->assertMatchesRegularExpression('/paused this IP/', DB::table('reputation_events')->where('target', '203.0.113.10')->where('event', 'listed')->orderBy('id')->value('action_taken'));
        // Listed on the two pausing lists at once: paused once, the other says so.
        $this->assertSame(1, DB::table('reputation_events')->where('target', '203.0.113.10')->where('action_taken', 'already paused')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'sending_ip.pause')->count());
        $this->assertSame([['ip' => '203.0.113.10', 'paused_reason' => $row->paused_reason, 'domains' => 1]], SendingIps::pausedSendingIps($this->orgId));

        // Still listed: resuming is refused. A paused IP takes no new domain and cannot be added to a pool.
        $this->assertRefused('/still listed/', fn () => SendingIps::setSendingIpPaused($this->owner(), $x['ip1'], false, ''));
        $b = $this->domain('b.example', $x['p']);
        $this->assertSame(['ip2'], SendingIps::bindDomainSendingIps($b, $x['p'])['transports']);
        $this->assertRefused('/paused/', fn () => SendingIps::setDomainSendingIps($this->owner(), $b, [$x['ip1']], 'try the paused one'));

        // Delisted: still paused until the owner resumes it.
        Reputation::checkIpReputation($this->orgId, $x['ip1'], FakeReputationLookup::listing('198.51.100.99'));
        $this->assertNotNull(DB::table('sending_ips')->where('id', $x['ip1'])->value('paused_at'));
        $this->assertSame(['ip' => '203.0.113.10', 'paused' => false, 'pushed' => true], SendingIps::setSendingIpPaused($this->owner(), $x['ip1'], false, ''));
        $this->assertSame([['ip1', true], ['ip1', false]], FakeMailServerAdapter::$paused);
        $this->assertNull(DB::table('sending_ips')->where('id', $x['ip1'])->value('paused_at'));
        $this->assertSame([], SendingIps::pausedSendingIps($this->orgId));
    }

    public function test_records_a_uceprotect_level_2_or_3_listing_without_pausing_and_it_never_blocks_a_resume(): void
    {
        $x = $this->mta();
        $r = Reputation::checkIpReputation($this->orgId, $x['ip1'], FakeReputationLookup::listingOnUceprotectOnly('203.0.113.10'));
        $lists = array_column($r['transitions'], 'list');
        sort($lists);
        $this->assertSame(['dnsbl-2.uceprotect.net', 'dnsbl-3.uceprotect.net'], $lists);
        $this->assertNull(DB::table('sending_ips')->where('id', $x['ip1'])->value('paused_at'));
        $actions = DB::table('reputation_events')->where('target', '203.0.113.10')->where('event', 'listed')->pluck('action_taken')->all();
        $this->assertCount(2, $actions);
        foreach ($actions as $a) {
            $this->assertStringContainsString('logged only', $a);
        }

        // A pause by hand can be lifted while the IP is still on those two lists.
        SendingIps::setSendingIpPaused($this->owner(), $x['ip1'], true, 'checking the server');
        $this->assertFalse(SendingIps::setSendingIpPaused($this->owner(), $x['ip1'], false, '')['paused']);
    }

    public function test_owner_pauses_by_hand_with_a_reason_and_an_automatic_pause_is_kept_when_the_mail_server_is_unreachable(): void
    {
        $x = $this->mta();
        $this->assertRefused('/reason/', fn () => SendingIps::setSendingIpPaused($this->owner(), $x['ip1'], true, ''));
        $this->assertSame(['ip' => '203.0.113.10', 'paused' => true, 'pushed' => true], SendingIps::setSendingIpPaused($this->owner(), $x['ip1'], true, 'Host maintenance'));
        FakeMailServerAdapter::$down = true;
        $this->assertRefused('/unreachable/', fn () => SendingIps::setSendingIpPaused($this->owner(), $x['ip2'], true, 'By hand, server down'));
        $this->assertNull(DB::table('sending_ips')->where('id', $x['ip2'])->value('paused_at'));
        Reputation::checkIpReputation($this->orgId, $x['ip2'], FakeReputationLookup::listing('203.0.113.11'));
        $this->assertNotNull(DB::table('sending_ips')->where('id', $x['ip2'])->value('paused_at'));
        $this->assertMatchesRegularExpression('/could not be reached/', DB::table('reputation_events')->where('target', '203.0.113.11')->orderBy('id')->value('action_taken'));
    }

    public function test_auto_pause_can_be_switched_off(): void
    {
        $x = $this->mta();
        config(['mailinfra.reputation.auto_pause' => false, 'mailinfra.alert_webhook_url' => self::HOOK]);
        Http::fake();
        Reputation::checkIpReputation($this->orgId, $x['ip1'], FakeReputationLookup::listing('203.0.113.10'));
        $this->assertNull(DB::table('sending_ips')->where('id', $x['ip1'])->value('paused_at'));
        $this->assertSame('alert only', DB::table('reputation_events')->orderBy('id')->value('action_taken'));
        Http::assertNothingSent();
    }

    // ---------------- alert when an IP is paused automatically ----------------

    public function test_an_automatic_pause_sends_one_alert_to_the_webhook_and_never_a_second_one(): void
    {
        $x = $this->mta();
        config(['mailinfra.alert_webhook_url' => self::HOOK]);
        Http::fake([self::HOOK => Http::response('ok', 200)]);
        Reputation::checkIpReputation($this->orgId, $x['ip1'], FakeReputationLookup::listing('203.0.113.10'));

        Http::assertSentCount(1);
        Http::assertSent(function (HttpRequest $req) {
            $b = $req->data();
            $this->assertSame(self::HOOK, $req->url());
            $this->assertSame(['event', 'ip', 'provider', 'listedOn', 'pausedAt', 'text'], array_keys($b));
            $this->assertSame('sending_ip.paused', $b['event']);
            $this->assertSame('203.0.113.10', $b['ip']);
            $this->assertSame('Own MTA', $b['provider']);
            $this->assertSame(['b.barracudacentral.org', 'zen.spamhaus.org'], $b['listedOn']);
            $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $b['pausedAt']);
            $this->assertMatchesRegularExpression('/203\.0\.113\.10.*Own MTA.*paused automatically.*zen\.spamhaus\.org/', $b['text']);

            return true;
        });
        $sent = $this->audit('sending_ip.alert_sent');
        $this->assertEquals(['event' => 'sending_ip.paused', 'ip' => '203.0.113.10', 'channel' => 'webhook'], $sent);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'sending_ip.alert_failed')->count());

        // Checked again while still listed, and listed again after a manual look: no second alert for this pause.
        Reputation::checkIpReputation($this->orgId, $x['ip1'], FakeReputationLookup::listing('203.0.113.10'));
        Reputation::checkIpReputation($this->orgId, $x['ip1'], FakeReputationLookup::listing('198.51.100.99'));
        Reputation::checkIpReputation($this->orgId, $x['ip1'], FakeReputationLookup::listing('203.0.113.10'));
        $this->assertSame('already paused', SendingIps::autoPauseListedIp($this->orgId, $x['ip1'], 'zen.spamhaus.org'));
        Http::assertSentCount(1);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'sending_ip.alert_sent')->count());
    }

    public function test_a_spamcop_or_psbl_listing_sends_one_alert_and_never_pauses_or_blocks_a_resume(): void
    {
        $x = $this->mta();
        config(['mailinfra.alert_webhook_url' => self::HOOK]);
        Http::fake([self::HOOK => Http::response('ok', 200)]);
        $r = Reputation::checkIpReputation($this->orgId, $x['ip1'], FakeReputationLookup::listing('203.0.113.10', '/spamcop|psbl/'));
        $lists = array_column($r['transitions'], 'list');
        sort($lists);
        $this->assertSame(['bl.spamcop.net', 'psbl.surriel.com'], $lists);
        $this->assertNull(DB::table('sending_ips')->where('id', $x['ip1'])->value('paused_at'));

        Http::assertSentCount(1);
        Http::assertSent(function (HttpRequest $req) {
            $b = $req->data();
            $this->assertSame(['event', 'ip', 'provider', 'listedOn', 'text'], array_keys($b));
            $this->assertSame(['sending_ip.listed', '203.0.113.10', 'Own MTA', ['bl.spamcop.net', 'psbl.surriel.com']], [$b['event'], $b['ip'], $b['provider'], $b['listedOn']]);
            $this->assertMatchesRegularExpression('/203\.0\.113\.10.*now listed on bl\.spamcop\.net, psbl\.surriel\.com.*not paused/', $b['text']);

            return true;
        });
        $this->assertEquals(['event' => 'sending_ip.listed', 'ip' => '203.0.113.10', 'channel' => 'webhook'], $this->audit('sending_ip.alert_sent'));
        $this->assertSame(['alert sent (this list never pauses an IP)', 'alert sent (this list never pauses an IP)'],
            DB::table('reputation_events')->where('target', '203.0.113.10')->where('event', 'listed')->pluck('action_taken')->all());

        // Still listed at the next check: no second alert. A pause by hand can be lifted while it is listed there.
        Reputation::checkIpReputation($this->orgId, $x['ip1'], FakeReputationLookup::listing('203.0.113.10', '/spamcop|psbl/'));
        Http::assertSentCount(1);
        SendingIps::setSendingIpPaused($this->owner(), $x['ip1'], true, 'checking the cause');
        $this->assertFalse(SendingIps::setSendingIpPaused($this->owner(), $x['ip1'], false, '')['paused']);

        // Without an alert address the listing is still recorded, and the event says no alert went out.
        config(['mailinfra.alert_webhook_url' => '']);
        Reputation::checkIpReputation($this->orgId, $x['ip1'], FakeReputationLookup::listing('198.51.100.99'));
        Reputation::checkIpReputation($this->orgId, $x['ip1'], FakeReputationLookup::listing('203.0.113.10', '/spamcop/'));
        $this->assertSame('alert not sent: no alert address is set (this list never pauses an IP)',
            DB::table('reputation_events')->where('target', '203.0.113.10')->where('event', 'listed')->orderByDesc('id')->value('action_taken'));
        $this->assertNull(DB::table('sending_ips')->where('id', $x['ip1'])->value('paused_at'));
    }

    public function test_a_pause_by_hand_and_an_empty_webhook_send_nothing(): void
    {
        $x = $this->mta();
        Http::fake();
        // No URL: the pause happens, nothing is sent, and no "sent" entry is written.
        config(['mailinfra.alert_webhook_url' => '']);
        Reputation::checkIpReputation($this->orgId, $x['ip1'], FakeReputationLookup::listing('203.0.113.10'));
        $this->assertNotNull(DB::table('sending_ips')->where('id', $x['ip1'])->value('paused_at'));
        // A URL, but the owner pauses by hand: that is not an automatic pause.
        config(['mailinfra.alert_webhook_url' => self::HOOK]);
        SendingIps::setSendingIpPaused($this->owner(), $x['ip2'], true, 'Host maintenance');
        Http::assertNothingSent();
        $this->assertSame(0, DB::table('audit_logs')->whereIn('action', ['sending_ip.alert_sent', 'sending_ip.alert_failed'])->count());
    }

    public function test_a_failed_alert_never_stops_the_pause_and_is_recorded_without_the_address(): void
    {
        $x = $this->mta();
        config(['mailinfra.alert_webhook_url' => self::HOOK]);
        Http::fake([self::HOOK => Http::response('nope', 500)]);
        $r = Reputation::checkIpReputation($this->orgId, $x['ip1'], FakeReputationLookup::listing('203.0.113.10'));
        $this->assertNotEmpty($r['transitions']);
        $this->assertNotNull(DB::table('sending_ips')->where('id', $x['ip1'])->value('paused_at'));
        $this->assertEquals(['event' => 'sending_ip.paused', 'ip' => '203.0.113.10', 'channel' => 'webhook', 'error' => 'HTTP 500'], $this->audit('sending_ip.alert_failed'));
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'sending_ip.alert_sent')->count());

        // The webhook cannot be reached at all: still paused, still recorded, still no address anywhere.
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out for '.self::HOOK));
        Reputation::checkIpReputation($this->orgId, $x['ip2'], FakeReputationLookup::listing('203.0.113.11'));
        $this->assertNotNull(DB::table('sending_ips')->where('id', $x['ip2'])->value('paused_at'));
        $this->assertSame('timeout', $this->audit('sending_ip.alert_failed')['error']);
        $this->assertSame(0, DB::table('audit_logs')->where('metadata', 'like', '%hooks.example.test%')->count());
        $this->assertSame(0, DB::table('audit_logs')->where('metadata', 'like', '%secret-path%')->count());
    }

    public function test_the_alert_says_so_when_the_mail_server_could_not_be_reached(): void
    {
        $x = $this->mta();
        config(['mailinfra.alert_webhook_url' => self::HOOK]);
        Http::fake([self::HOOK => Http::response('ok', 200)]);
        FakeMailServerAdapter::$down = true;
        Reputation::checkIpReputation($this->orgId, $x['ip1'], FakeReputationLookup::listing('203.0.113.10'));
        Http::assertSent(fn (HttpRequest $req) => (bool) preg_match('/mail server could not be reached/', $req->data()['text']));
    }

    // ---------------- routes ----------------

    public function test_sending_ip_routes_are_for_the_owner_only(): void
    {
        $x = $this->mta();
        $d = $this->domain('a.example', $x['p']);
        $this->getJson("/api/providers/{$x['p']}/sending-ips")->assertStatus(401);
        $admin = $this->actingAsRole('admin');
        $admin->getJson("/api/providers/{$x['p']}/sending-ips")->assertStatus(403)->assertJsonPath('message', 'Requires owner role');
        $admin->postJson("/api/providers/{$x['p']}/sending-ips", ['ip' => '203.0.113.12', 'transport' => 'ip3', 'expectedPtr' => 'mail3.example.com'])->assertStatus(403);
        $admin->patchJson("/api/sending-ips/{$x['ip1']}", ['active' => false])->assertStatus(403);
        $admin->patchJson("/api/providers/{$x['p']}/sending-pool", ['size' => 2])->assertStatus(403);
        $admin->postJson("/api/sending-ips/{$x['ip1']}/pause", ['reason' => 'Host maintenance'])->assertStatus(403);
        $admin->postJson("/api/sending-ips/{$x['ip1']}/resume")->assertStatus(403);
        $admin->postJson("/api/domains/$d/sending-ip", ['sendingIpIds' => [$x['ip2']], 'reason' => 'Retiring ip1'])->assertStatus(403);
        $admin->postJson("/api/providers/{$x['p']}/server-check")->assertStatus(403);
        $this->assertNull(DB::table('sending_ips')->where('id', $x['ip1'])->value('paused_at'));
    }

    public function test_the_owner_manages_ips_the_pool_and_pauses_through_the_api(): void
    {
        $x = $this->mta();
        $d = $this->domain('a.example', $x['p']);
        $owner = $this->actingAsRole('owner');

        $id = $owner->postJson("/api/providers/{$x['p']}/sending-ips", ['ip' => ' 203.0.113.12 ', 'transport' => 'IP3', 'expectedPtr' => 'Mail3.Example.com.', 'notes' => 'third'])
            ->assertOk()->assertJsonStructure(['id'])->json('id');
        $owner->postJson("/api/providers/{$x['p']}/sending-ips", ['ip' => '203.0.113.13', 'transport' => 'ip4'])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $owner->postJson("/api/providers/{$x['p']}/sending-ips", ['ip' => '203.0.113.12', 'transport' => 'ip9', 'expectedPtr' => 'm.example.com'])
            ->assertStatus(409)->assertExactJson(['error' => 'conflict', 'message' => 'This IP is already registered']);
        $owner->getJson('/api/providers/not-a-uuid/sending-ips')->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $owner->getJson('/api/providers/'.Str::uuid().'/sending-ips')->assertStatus(404)->assertJsonPath('message', 'Provider not found');

        $owner->patchJson("/api/sending-ips/$id", ['active' => false, 'notes' => null, 'expectedPtr' => 'mail3.example.com'])->assertOk()->assertExactJson(['ok' => true]);
        $owner->patchJson("/api/sending-ips/$id", ['active' => 'no'])->assertStatus(400);
        $owner->patchJson('/api/sending-ips/'.Str::uuid(), ['active' => false])->assertStatus(404)->assertJsonPath('message', 'Sending IP not found');

        $owner->patchJson("/api/providers/{$x['p']}/sending-pool", ['size' => 2])->assertOk()->assertExactJson(['poolSize' => 2]);
        $owner->patchJson("/api/providers/{$x['p']}/sending-pool", ['size' => 5])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $owner->patchJson("/api/providers/{$x['p']}/sending-pool", ['size' => '2'])->assertStatus(400);

        DB::table('reputation_checks')->insert(['org_id' => $this->orgId, 'target_type' => 'ip', 'target' => '203.0.113.11', 'list' => 'b.barracudacentral.org', 'status' => 'listed']);
        $list = $owner->getJson("/api/providers/{$x['p']}/sending-ips")->assertOk()
            ->assertJsonPath('poolSize', 2)->assertJsonPath('maxPoolSize', 4)->assertJsonPath('unboundDomains', 1)
            ->assertJsonPath('ips.1.listed_on', ['b.barracudacentral.org'])->assertJsonPath('ips.0.listed_on', [])
            ->assertJsonPath('ips.2.active', false)->assertJsonPath('ips.2.transport', 'ip3')->assertJsonPath('ips.2.expected_ptr', 'mail3.example.com')
            ->assertJsonPath('ips.2.notes', null)->assertJsonPath('ips.0.domain_count', 0)->assertJsonPath('ips.0.fcrdns_ok', null)
            ->assertJsonPath('spf.name', '_spf.mail.example')->json();
        $this->assertSame(['id', 'ip', 'transport', 'expected_ptr', 'ptr_actual', 'fcrdns_ok', 'last_checked_at', 'active', 'notes', 'created_at',
            'paused_at', 'paused_reason', 'domain_count', 'listed_on'], array_keys($list['ips'][0]));
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $list['ips'][0]['created_at']);
        $this->assertStringContainsString('ip3:203.0.113.12:mail3.example.com', $list['env']);

        // Domain pool: the older single-id body and the list body.
        $owner->postJson("/api/domains/$d/sending-ip", ['sendingIpId' => $x['ip2'], 'reason' => 'Start on ip2'])->assertOk()
            ->assertExactJson(['domain' => 'a.example', 'from' => [], 'to' => ['203.0.113.11']]);
        $owner->postJson("/api/domains/$d/sending-ip", ['sendingIpIds' => [$x['ip1'], $x['ip2']], 'reason' => 'Two hosts'])->assertOk()
            ->assertJsonPath('to', ['203.0.113.10', '203.0.113.11']);
        $owner->postJson("/api/domains/$d/sending-ip", ['sendingIpIds' => [$x['ip1']]])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $owner->postJson("/api/domains/$d/sending-ip", ['sendingIpIds' => [$x['ip1']], 'reason' => 'no'])->assertStatus(400)->assertJsonPath('error', 'bad_request');
        $owner->postJson("/api/domains/$d/sending-ip", ['sendingIpIds' => array_fill(0, 5, $x['ip1']), 'reason' => 'too many'])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $this->assertSame(['203.0.113.10', '203.0.113.11'], $this->pool($d));

        // Pause and resume. A listed IP cannot be resumed.
        $owner->postJson("/api/sending-ips/{$x['ip1']}/pause", [])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $owner->postJson("/api/sending-ips/{$x['ip1']}/pause", ['reason' => ''])->assertStatus(400)->assertJsonPath('error', 'bad_request');
        $owner->postJson("/api/sending-ips/{$x['ip1']}/pause", ['reason' => 'Host maintenance'])->assertOk()
            ->assertExactJson(['ip' => '203.0.113.10', 'paused' => true, 'pushed' => true]);
        $owner->postJson("/api/sending-ips/{$x['ip1']}/resume")->assertOk()->assertExactJson(['ip' => '203.0.113.10', 'paused' => false, 'pushed' => true]);
        $owner->postJson("/api/sending-ips/{$x['ip2']}/pause", ['reason' => 'Listed, looking into it'])->assertOk();
        $owner->postJson("/api/sending-ips/{$x['ip2']}/resume")->assertStatus(400)
            ->assertJsonPath('message', '203.0.113.11 is still listed on b.barracudacentral.org. Fix the cause and get it delisted before resuming.');
        $this->assertNotNull(DB::table('sending_ips')->where('id', $x['ip2'])->value('paused_at'));
        // The pool of the domain did not change when one of its IPs was paused.
        $this->assertSame(['203.0.113.10', '203.0.113.11'], $this->pool($d));
        $this->assertEquals(['ip' => '203.0.113.10', 'reason' => 'Host maintenance', 'pushed' => true],
            (array) json_decode(DB::table('audit_logs')->where('action', 'sending_ip.pause')->orderBy('id')->value('metadata'), true));
    }

    public function test_another_organisation_cannot_touch_these_ips(): void
    {
        $x = $this->mta();
        DB::table('organizations')->insert(['name' => 'Other org']);
        $other = DB::table('organizations')->where('name', 'Other org')->value('id');
        $stranger = new Actor($other, 'owner@other.example', 'owner', 'session');
        foreach ([
            fn () => SendingIps::listSendingIps($other, $x['p']),
            fn () => SendingIps::updateSendingIp($stranger, $x['ip1'], ['active' => false]),
            fn () => SendingIps::setSendingIpPaused($stranger, $x['ip1'], true, 'Not mine to pause'),
            fn () => SendingIps::setSendingPoolSize($stranger, $x['p'], 2),
        ] as $fn) {
            try {
                $fn();
                $this->fail('Expected not found');
            } catch (ApiError $e) {
                $this->assertSame(404, $e->status);
            }
        }
        $this->assertSame('alert only', SendingIps::autoPauseListedIp($other, $x['ip1'], 'zen.spamhaus.org'));
    }
}
