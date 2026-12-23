<?php

namespace Tests\Feature;

use App\Services\MailServer;
use App\Services\Providers;
use App\Services\SendingIps;
use App\Support\Mta\CertCheck;
use App\Support\Mta\StreamMtaConnector;
use App\Support\MtaCheck;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeMta;
use Tests\Support\FakeReputationLookup;
use Tests\Support\MailOpsTestCase;

/**
 * The mail server deployment check: the logic of apps/api/src/lib/mtaCheck.ts and services/mailServer.ts, and the
 * route. The end-to-end run against the real Postfix container stays in apps/api/test/mta.test.ts.
 */
class ServerCheckTest extends MailOpsTestCase
{
    private const HOST = 'mx.mailinfra.test';

    /** @return array<string, string> check id → status */
    private static function statuses(array $r): array
    {
        return array_column($r['checks'], 'status', 'id');
    }

    private static function detail(array $r, string $id): string
    {
        return array_column($r['checks'], 'detail', 'id')[$id];
    }

    private function check(FakeMta $mta, array $input = []): array
    {
        return MtaCheck::checkMailServer(['host' => self::HOST, 'mxPort' => 25, 'submissionPort' => 587, 'imapPort' => 993,
            'heloName' => 'probe.mailinfra.test', 'connector' => $mta, ...$input]);
    }

    public function test_a_correct_server_passes_every_check_and_no_message_is_ever_sent(): void
    {
        $mta = FakeMta::healthy(self::HOST);
        $lookup = FakeReputationLookup::table([self::HOST => ['192.0.2.1']], ['192.0.2.1' => [self::HOST.'.']]);
        $r = $this->check($mta, ['ip' => '192.0.2.1', 'lookup' => $lookup, 'hostname' => 'MX.mailinfra.test.']);
        $this->assertSame([
            'mx_banner' => 'pass', 'mx_auth_plaintext' => 'pass', 'open_relay' => 'pass', 'mx_tls' => 'pass',
            'sub_auth_plaintext' => 'pass', 'sub_tls' => 'pass', 'sub_auth' => 'pass', 'sub_unauth' => 'pass', 'imap_tls' => 'pass', 'ptr' => 'pass',
        ], self::statuses($r));
        $this->assertTrue($r['ready']);
        $this->assertSame(['id', 'label', 'status', 'detail'], array_keys($r['checks'][0]));
        $this->assertSame('Relay refused: 554 5.7.1 <relay-test@example.com>: Relay access denied', self::detail($r, 'open_relay'));
        $this->assertSame('Mechanisms: PLAIN LOGIN', self::detail($r, 'sub_auth'));
        $this->assertSame('192.0.2.1 ↔ mx.mailinfra.test (forward-confirmed)', self::detail($r, 'ptr'));
        // The dialogue stops before DATA and never tries to log in.
        $verbs = array_map(fn ($s) => strtoupper(strtok(explode(':', $s, 2)[1], ' :')), $mta->sent);
        $this->assertNotContains('DATA', $verbs);
        $this->assertNotContains('AUTH', $verbs);
        $this->assertContains('25:MAIL FROM:<relay-test@example.net>', $mta->sent);
        $this->assertContains('587:MAIL FROM:<postmaster@mx.mailinfra.test>', $mta->sent);
    }

    public function test_flags_an_open_relay_missing_starttls_plaintext_auth_and_missing_ptr(): void
    {
        // Deliberately broken server: no TLS, AUTH over plaintext, accepts any recipient without login.
        $broken = ['greeting' => '220 mx.wrong.test ESMTP', 'reply' => fn (string $cmd) => str_starts_with($cmd, 'EHLO')
            ? [250, "250-mx.wrong.test\n250-AUTH PLAIN LOGIN\n250 8BITMIME"] : [250, '250 2.0.0 Ok']];
        $r = $this->check(new FakeMta([2525 => $broken]), ['hostname' => 'mx.broken.test', 'mxPort' => 2525, 'submissionPort' => 2525, 'imapPort' => null,
            'ip' => '198.51.100.7', 'lookup' => FakeReputationLookup::table()]);
        $s = self::statuses($r);
        $this->assertSame('fail', $s['open_relay']);
        $this->assertMatchesRegularExpression('/OPEN RELAY/', self::detail($r, 'open_relay'));
        $this->assertSame('warn', $s['mx_banner']);
        $this->assertSame('Banner names "mx.wrong.test", expected "mx.broken.test". Set myhostname to the PTR name.', self::detail($r, 'mx_banner'));
        $this->assertSame('fail', $s['mx_auth_plaintext']);
        $this->assertSame('fail', $s['mx_tls']);
        $this->assertSame('fail', $s['sub_auth_plaintext']);
        $this->assertSame('STARTTLS is not offered on the submission port', self::detail($r, 'submission'));
        $this->assertSame('fail', $s['ptr']);
        $this->assertArrayNotHasKey('imap_tls', $s);
        $this->assertFalse($r['ready']);
    }

    public function test_temporary_refusals_bad_certificates_and_unreachable_ports_are_told_apart(): void
    {
        $mta = FakeMta::healthy(self::HOST, false);
        $r = $this->check($mta, ['ip' => '192.0.2.1', 'lookup' => FakeReputationLookup::table(['other.example' => ['192.0.2.1']], ['192.0.2.1' => ['other.example']])]);
        // An untrusted certificate is a warning on port 25 and IMAP, and a failure on the submission port.
        $this->assertSame(['warn', 'fail', 'warn', 'warn'], [self::statuses($r)['mx_tls'], self::statuses($r)['sub_tls'], self::statuses($r)['imap_tls'], self::statuses($r)['ptr']]);
        $this->assertStringEndsWith('Mail clients and the sending engine will refuse this certificate in production.', self::detail($r, 'sub_tls'));
        $this->assertSame('PTR is other.example, but the server calls itself mx.mailinfra.test. Make them match.', self::detail($r, 'ptr'));
        $this->assertFalse($r['ready']);

        $greylist = ['greeting' => '220 '.self::HOST.' ESMTP', 'reply' => fn (string $cmd) => match (strtoupper(strtok($cmd, ' :'))) {
            'EHLO' => [250, '250-'.self::HOST."\n250 STARTTLS"], 'RCPT' => [450, '450 4.7.1 Try again later'], 'STARTTLS' => [454, '454 TLS not available'], default => [250, '250 Ok'],
        }];
        $r = $this->check(new FakeMta([25 => $greylist]), ['imapPort' => 993]);
        $s = self::statuses($r);
        $this->assertSame('warn', $s['open_relay']);
        $this->assertSame('STARTTLS refused: 454 TLS not available', self::detail($r, 'mx_dialogue'));
        $this->assertSame('TCP connect failed: Connection refused', self::detail($r, 'submission'));
        $this->assertSame('fail', $s['imap_tls']);
        $this->assertSame(['skip', 'No sending IP given.'], [$s['ptr'], self::detail($r, 'ptr')]);

        $r = $this->check(new FakeMta, ['submissionPort' => null, 'imapPort' => null, 'ip' => '192.0.2.1',
            'lookup' => FakeReputationLookup::table([], ['192.0.2.1' => ['spoofed.example']])]);
        $this->assertSame(['mx_banner' => 'fail', 'submission' => 'skip', 'ptr' => 'fail'], self::statuses($r));
        $this->assertStringStartsWith('TCP connect failed: Connection refused. Inbound mail and bounces cannot arrive', self::detail($r, 'mx_banner'));
        $this->assertSame('PTR spoofed.example does not resolve back to 192.0.2.1 (forward-confirmed reverse DNS fails).', self::detail($r, 'ptr'));

        $sender = ['reply' => fn (string $cmd) => match (strtoupper(strtok($cmd, ' :'))) {
            'EHLO' => [250, '250 mail'], 'MAIL' => [550, '550 5.7.1 Sender rejected'], default => [250, '250 Ok'],
        }];
        $this->assertSame('Sender refused before RCPT: 550 5.7.1 Sender rejected', self::detail($this->check(new FakeMta([25 => $sender])), 'open_relay'));
    }

    public function test_auth_mechanisms_and_certificate_names(): void
    {
        $this->assertSame(['PLAIN', 'LOGIN'], MtaCheck::parseAuthMechs("250-mail\n250-AUTH plain  login\n250 OK"));
        $this->assertSame(['PLAIN'], MtaCheck::parseAuthMechs("250-mail\n250 AUTH=PLAIN"));
        $this->assertSame([], MtaCheck::parseAuthMechs("250-mail\n250-AUTHX\n250 STARTTLS"));
        $san = ['subject' => ['CN' => 'ignored.example'], 'extensions' => ['subjectAltName' => 'DNS:mail.example.com, DNS:*.mx.example.com, IP Address:192.0.2.1']];
        $this->assertTrue(CertCheck::covers($san, 'MAIL.example.com.'));
        $this->assertTrue(CertCheck::covers($san, 'a.mx.example.com'));
        $this->assertFalse(CertCheck::covers($san, 'a.b.mx.example.com'));
        $this->assertFalse(CertCheck::covers($san, 'mx.example.com'));
        $this->assertFalse(CertCheck::covers($san, 'ignored.example'));
        $this->assertTrue(CertCheck::covers($san, '192.0.2.1'));
        $this->assertTrue(CertCheck::covers(['subject' => ['CN' => 'only-cn.example']], 'only-cn.example'));
    }

    /** A real self-signed certificate is judged from what the handshake captured: not trusted, by name. */
    public function test_a_self_signed_certificate_is_not_trusted(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        $cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'localhost'], $key), null, $key, 2);
        $s = CertCheck::status($cert, [$cert], 'localhost', 'TLSv1.3 TLS_AES_256_GCM_SHA384');
        $this->assertSame(['trusted' => false, 'detail' => 'TLSv1.3 TLS_AES_256_GCM_SHA384; certificate not trusted (self-signed certificate)'], $s);
    }

    /** The stream connector against a real socket: a small broken server in a child process (plain text, no TLS). */
    public function test_the_real_connector_finds_an_open_relay_on_a_live_socket(): void
    {
        $proc = proc_open([PHP_BINARY, base_path('tests/fixtures/broken-smtp-server.php'), '20'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($proc);
        try {
            $port = (int) trim((string) fgets($pipes[1]));
            $this->assertGreaterThan(0, $port);
            $r = MtaCheck::checkMailServer(['host' => '127.0.0.1', 'hostname' => 'mx.broken.test', 'mxPort' => $port, 'submissionPort' => $port, 'imapPort' => null,
                'ip' => '198.51.100.7', 'heloName' => 'probe.mailinfra.test', 'timeoutMs' => 4000, 'lookup' => FakeReputationLookup::table(), 'connector' => new StreamMtaConnector]);
            $s = self::statuses($r);
            $this->assertSame(['mx_banner' => 'warn', 'mx_auth_plaintext' => 'fail', 'open_relay' => 'fail', 'mx_tls' => 'fail', 'sub_auth_plaintext' => 'fail', 'submission' => 'fail', 'ptr' => 'fail'], $s);
            $this->assertMatchesRegularExpression('/OPEN RELAY: the server accepted mail for relay-test@example\.com without authentication \(250 Ok\)/', self::detail($r, 'open_relay'));
            $this->assertFalse($r['ready']);

            // Nothing listens on a closed port: reported, not thrown.
            $closed = MtaCheck::checkMailServer(['host' => '127.0.0.1', 'mxPort' => 1, 'submissionPort' => null, 'heloName' => 'probe.mailinfra.test', 'timeoutMs' => 2000, 'connector' => new StreamMtaConnector]);
            $this->assertSame('fail', self::statuses($closed)['mx_banner']);
            $this->assertMatchesRegularExpression('/^TCP connect (failed|timed out)/', self::detail($closed, 'mx_banner'));
        } finally {
            proc_terminate($proc);
            proc_close($proc);
        }
    }

    // ---------------- the provider check and its route ----------------

    public function test_the_provider_check_uses_only_saved_settings_checks_every_ip_and_is_stored_and_audited(): void
    {
        $x = $this->mta(['smtpHost' => 'smtp.mailinfra.test', 'smtpPort' => 587, 'smtpSecurity' => 'starttls', 'imapHost' => 'imap.mailinfra.test', 'imapPort' => 993,
            'config' => ['mailHostname' => self::HOST]]);
        $mta = FakeMta::healthy(self::HOST);
        $this->app->instance('mta.connector', $mta);
        // The first IP is checked against the server hostname, the second against its own PTR.
        $ptrs = ['203.0.113.10' => [self::HOST], '203.0.113.11' => ['mail2.example.com']];
        $lookup = FakeReputationLookup::table([self::HOST => ['203.0.113.10'], 'mail2.example.com' => ['203.0.113.11']], $ptrs);

        $r = MailServer::runServerCheck($this->owner(), $x['p'], $lookup);
        $s = self::statuses($r);
        $this->assertSame(['ready', 'checks', 'ip', 'ips', 'checkedAt'], array_keys($r));
        $this->assertSame(['pass', 'pass', 'pass', 'pass'], [$s['open_relay'], $s['sub_unauth'], $s['ptr'], $s['ptr:203.0.113.11']]);
        $this->assertTrue($r['ready']);
        $this->assertSame(['203.0.113.10', ['203.0.113.10', '203.0.113.11']], [$r['ip'], $r['ips']]);
        $last = end($r['checks']);
        $this->assertSame(['id' => 'ptr:203.0.113.11', 'label' => 'Reverse DNS for 203.0.113.11 (ip2)', 'status' => 'pass', 'detail' => '203.0.113.11 ↔ mail2.example.com (forward-confirmed)'], $last);
        $this->assertSame(['smtp.mailinfra.test', 'smtp.mailinfra.test', 'imap.mailinfra.test'], $mta->hosts);
        $row = DB::table('providers')->where('id', $x['p'])->first();
        $this->assertCount(count($r['checks']), json_decode($row->server_check, true)['checks']);
        $this->assertNotNull($row->server_checked_at);
        $this->assertEquals(['ready' => true, 'failed' => []], $this->audit('provider.server_check'));

        // A further IP with the wrong or no reverse DNS makes the server not ready.
        usleep(2000);
        SendingIps::addSendingIp($this->owner(), $x['p'], ['ip' => '203.0.113.12', 'transport' => 'ip3', 'expectedPtr' => 'mail3.example.com']);
        $r = MailServer::runServerCheck($this->owner(), $x['p'], $lookup);
        $this->assertSame('fail', self::statuses($r)['ptr:203.0.113.12']);
        $this->assertFalse($r['ready']);
        $this->assertEquals(['ready' => false, 'failed' => ['ptr:203.0.113.12']], $this->audit('provider.server_check'));
        $wrong = FakeReputationLookup::table([self::HOST => ['203.0.113.10'], 'else.example' => ['203.0.113.11']], [...$ptrs, '203.0.113.11' => ['else.example']]);
        $this->assertSame('PTR is else.example, expected mail2.example.com.', self::detail(MailServer::runServerCheck($this->owner(), $x['p'], $wrong), 'ptr:203.0.113.11'));
    }

    public function test_the_route_is_owner_only_and_refuses_other_kinds_and_unconfigured_servers(): void
    {
        $x = $this->mta();
        $this->app->instance('mta.connector', FakeMta::healthy(self::HOST));
        $this->app->instance('reputation.lookup', FakeReputationLookup::table());
        $manual = Providers::create($this->owner(), ['name' => 'Elsewhere', 'kind' => 'manual', 'config' => []])['id'];
        $this->postJson("/api/providers/{$x['p']}/server-check")->assertStatus(401);
        $this->actingAsRole('admin')->postJson("/api/providers/{$x['p']}/server-check")->assertStatus(403);
        $owner = $this->actingAsRole('owner');
        $owner->postJson("/api/providers/$manual/server-check")->assertStatus(400)
            ->assertExactJson(['error' => 'bad_request', 'message' => 'Server checks are for our own mail servers (dovecot_sql providers)']);
        $owner->postJson("/api/providers/{$x['p']}/server-check")->assertStatus(400)->assertJsonPath('message', 'Set the provider SMTP host and submission port first');
        // A target in the request is ignored: only the saved settings are used.
        DB::table('providers')->where('id', $x['p'])->update(['smtp_host' => self::HOST, 'smtp_port' => 587]);
        $res = $owner->postJson("/api/providers/{$x['p']}/server-check", ['host' => 'victim.example', 'mxPort' => 22])->assertOk()
            ->assertJsonPath('ready', false)->assertJsonPath('ip', '203.0.113.10')->assertJsonPath('checks.0.id', 'mx_banner')->assertJsonPath('checks.0.status', 'pass')->json();
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $res['checkedAt']);
        $this->assertSame('fail', array_column($res['checks'], 'status', 'id')['ptr']);
        $owner->getJson("/api/providers/{$x['p']}")->assertOk()->assertJsonPath('server_check.ip', '203.0.113.10');
    }

    public function test_the_mta_check_command_prints_each_check_and_exits_by_result(): void
    {
        $this->app->instance('mta.connector', FakeMta::healthy(self::HOST));
        $this->app->instance('reputation.lookup', FakeReputationLookup::table([self::HOST => ['192.0.2.1']], ['192.0.2.1' => [self::HOST]]));
        $this->artisan('mta:check')->expectsOutputToContain('--host <mail server> is required')->assertExitCode(2);
        $this->artisan('mta:check', ['--host' => self::HOST, '--ip' => '192.0.2.1'])
            ->expectsOutputToContain('PASS  Not an open relay')->expectsOutputToContain('READY: no failing checks.')->assertExitCode(0);
        $this->artisan('mta:check', ['--host' => self::HOST, '--ip' => '192.0.2.9', '--imap-port' => '0'])
            ->expectsOutputToContain('FAIL  Reverse DNS for 192.0.2.9')->expectsOutputToContain('NOT READY')->assertExitCode(1);
    }
}
