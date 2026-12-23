<?php

namespace Tests\Unit;

use App\Support\Imap\ImapProbe;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeSmtpTransport;

/** The IMAP sign-in check against a scripted connection: each stage is reported on its own and no mail is read. */
class ImapProbeTest extends TestCase
{
    private const SECRET = 'Right-Pass "9"';

    /** @return array{array<string, mixed>, FakeSmtpTransport} */
    private static function probe(FakeSmtpTransport $t, array $input = []): array
    {
        $r = (new ImapProbe(fn () => $t))->probe([
            'host' => 'imap.example.test', 'port' => 993, 'username' => 'ok@example.com', 'password' => self::SECRET,
            'connectTimeoutMs' => 5000, 'authTimeoutMs' => 5000, 'requireTls' => true, ...$input,
        ]);

        return [$r, $t];
    }

    public function test_implicit_tls_on_993_signs_in_and_out_without_opening_a_folder(): void
    {
        [$r, $t] = self::probe(new FakeSmtpTransport([
            '* OK [CAPABILITY IMAP4rev1 SASL-IR AUTH=PLAIN] Dovecot ready.', '+ ', '* CAPABILITY IMAP4rev1 IDLE', 'a1 OK Logged in', '* BYE Logging out', 'a2 OK Logout completed.',
        ]));
        $this->assertSame(['connected', 'tls', 'auth', 'stageFailed', 'error', 'durationMs'], array_keys($r));
        $this->assertSame([true, 'implicit', 'ok', null, null], [$r['connected'], $r['tls'], $r['auth'], $r['stageFailed'], $r['error']]);
        $this->assertIsInt($r['durationMs']);
        $this->assertSame(1, $t->tlsUpgrades);
        $this->assertSame(["a1 AUTHENTICATE PLAIN\r\n", base64_encode("\0ok@example.com\0".self::SECRET)."\r\n", "a2 LOGOUT\r\n"], $t->written);
        $this->assertTrue($t->closed);
    }

    public function test_other_ports_upgrade_with_starttls_and_ask_for_the_capabilities_again(): void
    {
        [$r, $t] = self::probe(new FakeSmtpTransport([
            '* OK IMAP ready', '* CAPABILITY IMAP4rev1 STARTTLS LOGINDISABLED', 'a1 OK done', 'a2 OK Begin TLS', '* CAPABILITY IMAP4rev1', 'a3 OK done', 'a4 OK welcome', null,
        ]), ['port' => 143]);
        $this->assertSame([true, 'starttls', 'ok', null, null], [$r['connected'], $r['tls'], $r['auth'], $r['stageFailed'], $r['error']]);
        $this->assertSame(1, $t->tlsUpgrades);
        $this->assertSame(["a1 CAPABILITY\r\n", "a2 STARTTLS\r\n", "a3 CAPABILITY\r\n", 'a4 LOGIN "ok@example.com" "Right-Pass \\"9\\""'."\r\n", "a5 LOGOUT\r\n"], $t->written);
    }

    public function test_a_wrong_password_is_an_auth_failure_and_the_password_is_never_in_the_error(): void
    {
        [$r] = self::probe(new FakeSmtpTransport(['* OK [CAPABILITY IMAP4rev1] ready', 'a1 NO [AUTHENTICATIONFAILED] Authentication failed.']));
        $this->assertSame([true, 'implicit', 'failed', 'auth', 'Sign-in failed: NO [AUTHENTICATIONFAILED] Authentication failed.'], [$r['connected'], $r['tls'], $r['auth'], $r['stageFailed'], $r['error']]);

        [$r] = self::probe(new FakeSmtpTransport(['* OK [CAPABILITY IMAP4rev1] ready', 'a1 BAD could not parse: LOGIN "ok@example.com" "'.self::SECRET.'"']));
        $this->assertSame(['failed', 'auth'], [$r['auth'], $r['stageFailed']]);
        $this->assertStringNotContainsString(self::SECRET, $r['error']);

        [$r] = self::probe(new FakeSmtpTransport(['* OK [CAPABILITY IMAP4rev1] ready']));        // the server says nothing more
        $this->assertSame(['failed', 'auth'], [$r['auth'], $r['stageFailed']]);
        $this->assertStringContainsString('Timed out', $r['error']);
    }

    public function test_the_password_is_not_sent_without_tls_when_tls_is_required(): void
    {
        $script = ['* OK [CAPABILITY IMAP4rev1 AUTH=PLAIN] plain server', '+ ', 'a1 OK in', 'a2 OK bye'];
        [$r, $t] = self::probe(new FakeSmtpTransport($script), ['port' => 143]);
        $this->assertSame([true, 'none', 'not_attempted', 'tls'], [$r['connected'], $r['tls'], $r['auth'], $r['stageFailed']]);
        $this->assertStringContainsString('STARTTLS', $r['error']);
        $this->assertSame([], $t->written);

        // Outside production (a local sandbox) the sign-in goes ahead and the result says there was no TLS.
        [$r, $t] = self::probe(new FakeSmtpTransport($script), ['port' => 143, 'requireTls' => false]);
        $this->assertSame([true, 'none', 'ok', null], [$r['connected'], $r['tls'], $r['auth'], $r['stageFailed']]);
        $this->assertSame(0, $t->tlsUpgrades);
    }

    public function test_connect_and_tls_failures_are_reported_as_their_own_stage(): void
    {
        [$r] = self::probe(new FakeSmtpTransport([], 'Connection refused'));
        $this->assertSame([false, 'implicit', 'not_attempted', 'connect', 'Connection refused'], [$r['connected'], $r['tls'], $r['auth'], $r['stageFailed'], $r['error']]);

        [$r] = self::probe(new FakeSmtpTransport([], null, 'certificate verify failed'));
        $this->assertSame([true, 'implicit', 'not_attempted', 'tls', 'certificate verify failed'], [$r['connected'], $r['tls'], $r['auth'], $r['stageFailed'], $r['error']]);

        [$r] = self::probe(new FakeSmtpTransport(['* BYE too many connections']));
        $this->assertSame([true, 'not_attempted', 'connect'], [$r['connected'], $r['auth'], $r['stageFailed']]);

        [$r] = self::probe(new FakeSmtpTransport(['* OK ready', '* CAPABILITY IMAP4rev1 STARTTLS', 'a1 OK', 'a2 BAD no tls today']), ['port' => 143]);
        $this->assertSame(['none', 'not_attempted', 'tls'], [$r['tls'], $r['auth'], $r['stageFailed']]);
    }
}
