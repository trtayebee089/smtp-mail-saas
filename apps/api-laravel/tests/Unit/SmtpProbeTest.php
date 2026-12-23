<?php

namespace Tests\Unit;

use App\Support\Smtp\SmtpProbe;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeSmtpTransport;
use Tests\Support\SmtpTestServer;

/**
 * The SMTP probe. Port of apps/api/test/smtpProbe.test.ts: the first group runs against a real local SMTP server
 * (tests/Support/smtp_server.php, its own process, self-signed certificate), the second checks the protocol logic
 * against a scripted connection for the cases a well-behaved server never produces.
 */
class SmtpProbeTest extends TestCase
{
    private const USERS = ['ok@example.com' => 'Right-Password-1'];

    private const BASE = ['host' => '127.0.0.1', 'ehloName' => 'probe.test', 'connectTimeoutMs' => 5000, 'authTimeoutMs' => 5000, 'allowInvalidCerts' => true];

    private const LOGIN = ['username' => 'ok@example.com', 'password' => 'Right-Password-1'];

    /** @var array<string, SmtpTestServer> */
    private static array $servers = [];

    public static function setUpBeforeClass(): void
    {
        self::$servers = [
            'starttls' => new SmtpTestServer(['users' => self::USERS]),
            'implicit' => new SmtpTestServer(['mode' => 'implicit', 'users' => self::USERS]),
            'plain' => new SmtpTestServer(['mode' => 'plain', 'users' => self::USERS]),
            'rejecting' => new SmtpTestServer(['users' => self::USERS, 'rejectRcpt' => true]),
            'loginOnly' => new SmtpTestServer(['users' => self::USERS, 'authMechs' => 'LOGIN']),
        ];
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$servers as $s) {
            $s->close();
        }
        self::$servers = [];
    }

    /** @param array<string, mixed> $input */
    private static function probe(string $server, array $input): array
    {
        return (new SmtpProbe)->probe([...self::BASE, 'port' => self::$servers[$server]->port, ...$input]);
    }

    private function assertSubset(array $expected, array $actual): void
    {
        $this->assertSame($expected, array_replace($expected, array_intersect_key($actual, $expected)), json_encode($actual));
    }

    public function test_starttls_and_auth_success_records_each_stage(): void
    {
        $r = self::probe('starttls', ['security' => 'starttls', ...self::LOGIN]);
        $this->assertSubset(['connected' => true, 'tls' => 'starttls_ok', 'auth' => 'ok', 'messageAccepted' => null, 'error' => null, 'stageFailed' => null], $r);
        $this->assertStringContainsString('TLS', $r['tlsDetail']);
        $this->assertStringStartsWith('220 localhost', $r['greeting']);
        $this->assertSame(['connected', 'tls', 'tlsDetail', 'auth', 'messageAccepted', 'smtpResponse', 'error', 'stageFailed', 'durationMs', 'greeting'], array_keys($r));
        $this->assertIsInt($r['durationMs']);
    }

    public function test_wrong_password_is_an_auth_failure_not_a_connection_failure(): void
    {
        $r = self::probe('starttls', ['security' => 'starttls', 'username' => 'ok@example.com', 'password' => 'nope']);
        $this->assertSubset(['connected' => true, 'tls' => 'starttls_ok', 'auth' => 'failed', 'stageFailed' => 'auth'], $r);
        $this->assertStringStartsWith('535', $r['smtpResponse']);
        $this->assertSame('Authentication failed: 535 Invalid username or password', $r['error']);
    }

    public function test_implicit_tls_port_465_style(): void
    {
        $this->assertSubset(['connected' => true, 'tls' => 'implicit_ok', 'auth' => 'ok'], self::probe('implicit', ['security' => 'ssl', ...self::LOGIN]));
    }

    public function test_auth_login_is_used_when_plain_is_not_offered(): void
    {
        $this->assertSubset(['tls' => 'starttls_ok', 'auth' => 'ok', 'stageFailed' => null], self::probe('loginOnly', ['security' => 'starttls', ...self::LOGIN]));
        $this->assertSubset(['auth' => 'failed', 'stageFailed' => 'auth'], self::probe('loginOnly', ['security' => 'starttls', 'username' => 'ok@example.com', 'password' => 'nope']));
    }

    public function test_refuses_to_send_credentials_when_starttls_is_not_offered(): void
    {
        $r = self::probe('plain', ['security' => 'starttls', ...self::LOGIN]);
        $this->assertSubset(['connected' => true, 'tls' => 'not_offered', 'auth' => 'not_attempted', 'stageFailed' => 'tls'], $r);
        $this->assertSame('Server did not advertise STARTTLS; refusing to send credentials in clear text', $r['error']);
    }

    public function test_refuses_to_authenticate_over_a_connection_that_is_not_encrypted(): void
    {
        $r = self::probe('plain', ['security' => 'none', ...self::LOGIN]);
        $this->assertSubset(['connected' => true, 'tls' => 'not_attempted', 'auth' => 'not_attempted', 'stageFailed' => 'auth',
            'error' => 'Refusing to authenticate over an unencrypted connection'], $r);
    }

    public function test_rejects_self_signed_certificates_unless_explicitly_allowed(): void
    {
        $r = self::probe('starttls', ['security' => 'starttls', 'allowInvalidCerts' => false, ...self::LOGIN]);
        $this->assertSubset(['connected' => true, 'tls' => 'failed', 'auth' => 'not_attempted', 'stageFailed' => 'tls'], $r);
        $this->assertStringContainsString('certificate', $r['error']);

        $r = self::probe('implicit', ['security' => 'ssl', 'allowInvalidCerts' => false, ...self::LOGIN]);
        $this->assertSubset(['connected' => true, 'tls' => 'failed', 'auth' => 'not_attempted', 'stageFailed' => 'tls'], $r);
    }

    public function test_connection_refused_is_a_connect_failure(): void
    {
        $r = (new SmtpProbe)->probe([...self::BASE, 'port' => 1, 'security' => 'starttls', 'username' => 'a', 'password' => 'b']);
        $this->assertSubset(['connected' => false, 'tls' => 'not_attempted', 'auth' => 'not_attempted', 'stageFailed' => 'connect'], $r);
        $this->assertNotEmpty($r['error']);
    }

    public function test_records_message_acceptance_separately_and_only_acceptance(): void
    {
        $r = self::probe('starttls', ['security' => 'starttls', ...self::LOGIN,
            'send' => ['from' => 'ok@example.com', 'to' => 'seed@test.example', 'subject' => "Test\r\nBcc: x@y", 'text' => "hello\n.leading dot"]]);
        $this->assertSubset(['auth' => 'ok', 'messageAccepted' => true, 'stageFailed' => null], $r);
        $accepted = self::$servers['starttls']->accepted();
        $message = end($accepted);
        $this->assertStringContainsString("hello\r\n.leading dot", $message);      // dot-stuffing undone by the server
        $this->assertStringContainsString("Subject: Test  Bcc: x@y\r\n", $message); // no header can be smuggled in
        $this->assertMatchesRegularExpression('/^Message-ID: <[0-9a-f-]{36}@example\.com>\r$/m', $message);
        $this->assertMatchesRegularExpression('/^Date: \w{3}, \d\d \w{3} \d{4} \d\d:\d\d:\d\d GMT\r$/m', $message);

        $r2 = self::probe('rejecting', ['security' => 'starttls', ...self::LOGIN, 'send' => ['from' => 'ok@example.com', 'to' => 'x@test.example', 'subject' => 'T', 'text' => 'x']]);
        $this->assertSubset(['auth' => 'ok', 'messageAccepted' => false, 'stageFailed' => 'rcpt_to', 'error' => '550 Recipient rejected'], $r2);
        $this->assertSame([], self::$servers['rejecting']->accepted());
    }

    // ---- Scripted connection ----

    /** @return array{0: array<string, mixed>, 1: FakeSmtpTransport} */
    private static function scripted(FakeSmtpTransport $t, array $input): array
    {
        $r = (new SmtpProbe(fn () => $t))->probe([...self::BASE, 'port' => 587, 'connectTimeoutMs' => 50, 'authTimeoutMs' => 50, ...$input]);

        return [$r, $t];
    }

    public function test_the_password_is_never_written_before_tls_is_on(): void
    {
        // STARTTLS refused by the server after advertising it.
        [$r, $t] = self::scripted(new FakeSmtpTransport(['220 hi', '250-x', '250-STARTTLS', '250 AUTH PLAIN', '454 TLS not available']), ['security' => 'starttls', ...self::LOGIN]);
        $this->assertSubset(['tls' => 'failed', 'tlsDetail' => '454 TLS not available', 'auth' => 'not_attempted', 'stageFailed' => 'tls', 'error' => 'STARTTLS rejected: 454 TLS not available'], $r);
        $this->assertSame(["EHLO probe.test\r\n", "STARTTLS\r\n"], $t->written);
        $this->assertTrue($t->closed);

        // The handshake itself fails.
        [$r, $t] = self::scripted(new FakeSmtpTransport(['220 hi', '250-x', '250 STARTTLS', '220 go'], null, 'certificate verify failed'), ['security' => 'starttls', ...self::LOGIN]);
        $this->assertSubset(['tls' => 'failed', 'tlsDetail' => 'certificate verify failed', 'auth' => 'not_attempted', 'stageFailed' => 'tls'], $r);
        $this->assertStringNotContainsString('AUTH', implode('', $t->written));

        // No encryption asked for: connect and EHLO only, the credentials stay here.
        [$r, $t] = self::scripted(new FakeSmtpTransport(['220 hi', '250-x', '250 AUTH PLAIN LOGIN']), ['security' => 'none', ...self::LOGIN]);
        $this->assertSubset(['auth' => 'not_attempted', 'stageFailed' => 'auth'], $r);
        $this->assertSame(["EHLO probe.test\r\n"], $t->written);
    }

    public function test_auth_plain_sends_one_token_after_the_second_ehlo(): void
    {
        [$r, $t] = self::scripted(new FakeSmtpTransport(['220 hi', '250-x', '250 STARTTLS', '220 go', '250-x', '250 AUTH LOGIN PLAIN', '235 2.7.0 ok']), ['security' => 'starttls', ...self::LOGIN]);
        $this->assertSubset(['tls' => 'starttls_ok', 'tlsDetail' => 'TLSv1.3 TLS_FAKE', 'auth' => 'ok', 'smtpResponse' => '235 2.7.0 ok', 'stageFailed' => null], $r);
        $this->assertSame(1, $t->tlsUpgrades);
        $this->assertSame([
            "EHLO probe.test\r\n", "STARTTLS\r\n", "EHLO probe.test\r\n",
            'AUTH PLAIN '.base64_encode("\0ok@example.com\0Right-Password-1")."\r\n", "QUIT\r\n",
        ], $t->written);
    }

    public function test_odd_servers_are_reported_by_stage(): void
    {
        [$r] = self::scripted(new FakeSmtpTransport(['554 go away']), ['security' => 'starttls']);
        $this->assertSubset(['connected' => true, 'stageFailed' => 'greeting', 'error' => 'Unexpected greeting: 554 go away', 'greeting' => '554 go away'], $r);

        [$r] = self::scripted(new FakeSmtpTransport(['220 hi', '502 no EHLO']), ['security' => 'starttls']);
        $this->assertSubset(['stageFailed' => 'ehlo', 'error' => 'EHLO rejected: 502 no EHLO'], $r);

        [$r] = self::scripted(new FakeSmtpTransport(['220 hi', '250-x', '250 STARTTLS', '220 go', '250-x', '250 AUTH CRAM-MD5 GSSAPI']), ['security' => 'starttls', ...self::LOGIN]);
        $this->assertSubset(['auth' => 'not_offered', 'stageFailed' => 'auth', 'error' => 'Server offers no supported AUTH mechanism (advertised: CRAM-MD5 GSSAPI)'], $r);

        // Silence: a timeout names the stage; a hang-up during AUTH is an auth failure.
        [$r] = self::scripted(new FakeSmtpTransport([]), ['security' => 'starttls']);
        $this->assertSubset(['connected' => true, 'stageFailed' => 'greeting', 'error' => 'Timed out after 50ms waiting for server reply (greeting)'], $r);
        [$r] = self::scripted(new FakeSmtpTransport(['220 hi', '250-x', '250 STARTTLS', '220 go', '250 AUTH PLAIN', null]), ['security' => 'starttls', ...self::LOGIN]);
        $this->assertSubset(['auth' => 'failed', 'stageFailed' => 'auth', 'error' => 'Connection closed by server'], $r);

        [$r] = self::scripted(new FakeSmtpTransport([], 'Connection refused'), ['security' => 'ssl']);
        $this->assertSubset(['connected' => false, 'tls' => 'not_attempted', 'stageFailed' => 'connect', 'error' => 'Connection refused'], $r);
        [$r] = self::scripted(new FakeSmtpTransport([], null, 'handshake failure'), ['security' => 'ssl']);
        $this->assertSubset(['connected' => true, 'tls' => 'failed', 'stageFailed' => 'tls', 'error' => 'handshake failure'], $r);
    }

    public function test_a_message_refused_at_each_step_is_not_accepted(): void
    {
        $upTo = ['220 hi', '250-x', '250 STARTTLS', '220 go', '250 AUTH PLAIN', '235 ok'];
        $send = ['send' => ['from' => 'a@b.example', 'to' => 'c@d.example', 'subject' => 'S', 'text' => 'T']];
        foreach ([['mail_from', ['550 sender refused']], ['data', ['250 ok', '251 will forward', '554 no data']], ['data', ['250 ok', '250 ok', '354 go', '552 too big']]] as [$stage, $replies]) {
            [$r] = self::scripted(new FakeSmtpTransport([...$upTo, ...$replies]), ['security' => 'starttls', ...self::LOGIN, ...$send]);
            $this->assertSubset(['auth' => 'ok', 'messageAccepted' => false, 'stageFailed' => $stage, 'error' => end($replies)], $r);
        }
    }
}
