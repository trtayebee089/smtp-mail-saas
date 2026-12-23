<?php

namespace App\Support\Smtp;

use Closure;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Minimal, dependency-free SMTP client used only for diagnostics. Port of apps/api/src/lib/smtpProbe.ts.
 * It reports each stage separately (connect → TLS → AUTH → optional message acceptance) so that
 * "we could log in" is never confused with "mail was delivered" or "mail reached the inbox".
 * Credentials are never sent over a connection that is not encrypted.
 */
final class SmtpProbe implements SmtpProber
{
    /** @var Closure(): SmtpTransport */
    private Closure $transportFactory;

    private ?SmtpTransport $conn = null;

    /** @param (Closure(): SmtpTransport)|null $transportFactory test hook: a scripted transport */
    public function __construct(?Closure $transportFactory = null)
    {
        $this->transportFactory = $transportFactory ?? fn () => new StreamTransport;
    }

    /** @return list<string> the AUTH mechanisms a server advertised in its EHLO reply, upper-cased */
    public static function parseAuthMechs(string $ehlo): array
    {
        foreach (explode("\n", $ehlo) as $line) {
            if (preg_match('/^250[ -]AUTH[ =]/i', $line)) {
                return preg_split('/\s+/', strtoupper(trim(substr($line, 9))), -1, PREG_SPLIT_NO_EMPTY);
            }
        }

        return [];
    }

    public static function dotStuff(string $text): string
    {
        return preg_replace('/^\./m', '..', preg_replace('/\r?\n/', "\r\n", $text));
    }

    /**
     * Reads one (possibly multi-line) reply: "250-PIPELINING" continues, "250 ok" ends it.
     *
     * @return array{code: int, text: string}
     */
    private function read(int $timeoutMs, string $stage): array
    {
        $deadline = microtime(true) + $timeoutMs / 1000;
        $lines = [];
        while (true) {
            $left = (int) ceil(($deadline - microtime(true)) * 1000);
            $line = $left > 0 ? $this->conn->readLine($left) : false;
            if ($line === false) {
                throw new RuntimeException("Timed out after {$timeoutMs}ms waiting for server reply ($stage)");
            }
            if ($line === null) {
                throw new RuntimeException('Connection closed by server');
            }
            $line = mb_scrub($line, 'UTF-8');
            $lines[] = $line;
            if (preg_match('/^\d{3}(?: |$)/', $line)) {
                return ['code' => (int) substr($line, 0, 3), 'text' => implode("\n", $lines)];
            }
        }
    }

    /** @return array{code: int, text: string} */
    private function cmd(string $line, int $timeoutMs, string $stage): array
    {
        $this->conn->write($line."\r\n");

        return $this->read($timeoutMs, $stage);
    }

    public function probe(array $input): array
    {
        $started = microtime(true);
        $r = [
            'connected' => false, 'tls' => 'not_attempted', 'tlsDetail' => null, 'auth' => 'not_attempted', 'messageAccepted' => null,
            'smtpResponse' => null, 'error' => null, 'stageFailed' => null, 'durationMs' => 0, 'greeting' => null,
        ];
        $done = function (?string $stage, Throwable|string|null $err = null) use (&$r, $started): array {
            if ($stage) {
                $r['stageFailed'] = $stage;
            }
            if ($err !== null && $err !== '') {
                $r['error'] = $err instanceof Throwable ? $err->getMessage() : $err;
            }
            $r['durationMs'] = (int) round((microtime(true) - $started) * 1000);

            return $r;
        };
        $allowInvalid = ($input['allowInvalidCerts'] ?? false) === true;
        $host = $input['host'];
        $security = $input['security'];
        $connectMs = (int) $input['connectTimeoutMs'];
        $authMs = (int) $input['authTimeoutMs'];
        $stage = 'connect';
        $this->conn = ($this->transportFactory)();

        try {
            // 1. Connect (+ implicit TLS)
            try {
                $this->conn->connect($host, (int) $input['port'], $connectMs);
            } catch (Throwable $e) {
                return $done('connect', $e);
            }
            $r['connected'] = true;
            if ($security === 'ssl') {
                try {
                    $r['tlsDetail'] = $this->conn->enableTls($host, $allowInvalid, $connectMs);
                    $r['tls'] = 'implicit_ok';
                } catch (Throwable $e) {
                    // A TLS-level failure after TCP connected (certificate, protocol) is reported as a TLS failure.
                    $r['tls'] = 'failed';
                    $r['tlsDetail'] = $e->getMessage();

                    return $done('tls', $e);
                }
            }

            // 2. Greeting
            $stage = 'greeting';
            $greet = $this->read($connectMs, 'greeting');
            $r['greeting'] = mb_substr($greet['text'], 0, 200);
            $r['smtpResponse'] = $greet['text'];
            if ($greet['code'] !== 220) {
                return $done('greeting', "Unexpected greeting: {$greet['text']}");
            }

            $stage = 'ehlo';
            $ehlo = $this->cmd("EHLO {$input['ehloName']}", $connectMs, 'ehlo');
            $r['smtpResponse'] = $ehlo['text'];
            if ($ehlo['code'] !== 250) {
                return $done('ehlo', "EHLO rejected: {$ehlo['text']}");
            }

            // 3. STARTTLS
            if ($security === 'starttls') {
                $stage = 'tls';
                if (! preg_match('/^250[ -]STARTTLS/im', $ehlo['text'])) {
                    $r['tls'] = 'not_offered';

                    return $done('tls', 'Server did not advertise STARTTLS; refusing to send credentials in clear text');
                }
                $st = $this->cmd('STARTTLS', $connectMs, 'starttls');
                if ($st['code'] !== 220) {
                    $r['tls'] = 'failed';
                    $r['tlsDetail'] = $st['text'];

                    return $done('tls', "STARTTLS rejected: {$st['text']}");
                }
                try {
                    $r['tlsDetail'] = $this->conn->enableTls($host, $allowInvalid, $connectMs);
                    $r['tls'] = 'starttls_ok';
                } catch (Throwable $e) {
                    $r['tls'] = 'failed';
                    $r['tlsDetail'] = $e->getMessage();

                    return $done('tls', $e);
                }
                $stage = 'ehlo';
                $ehlo = $this->cmd("EHLO {$input['ehloName']}", $connectMs, 'ehlo');
                $r['smtpResponse'] = $ehlo['text'];
                if ($ehlo['code'] !== 250) {
                    return $done('ehlo', "EHLO after STARTTLS rejected: {$ehlo['text']}");
                }
            }

            // 4. AUTH
            if (isset($input['username'], $input['password'])) {
                $stage = 'auth';
                if ($security === 'none') {
                    $r['auth'] = 'not_attempted';

                    return $done('auth', 'Refusing to authenticate over an unencrypted connection');
                }
                $mechs = self::parseAuthMechs($ehlo['text']);
                if (in_array('PLAIN', $mechs, true)) {
                    $reply = $this->cmd('AUTH PLAIN '.base64_encode("\0{$input['username']}\0{$input['password']}"), $authMs, 'auth');
                } elseif (in_array('LOGIN', $mechs, true)) {
                    $reply = $this->cmd('AUTH LOGIN', $authMs, 'auth');
                    if ($reply['code'] === 334) {
                        $reply = $this->cmd(base64_encode($input['username']), $authMs, 'auth');
                    }
                    if ($reply['code'] === 334) {
                        $reply = $this->cmd(base64_encode($input['password']), $authMs, 'auth');
                    }
                } else {
                    $r['auth'] = 'not_offered';

                    return $done('auth', 'Server offers no supported AUTH mechanism (advertised: '.(implode(' ', $mechs) ?: 'none').')');
                }
                $r['smtpResponse'] = $reply['text'];
                if ($reply['code'] !== 235) {
                    $r['auth'] = 'failed';

                    return $done('auth', "Authentication failed: {$reply['text']}");
                }
                $r['auth'] = 'ok';
            }

            // 5. Optional message submission (acceptance only: not delivery, not inbox placement)
            if (! empty($input['send'])) {
                $m = $input['send'];
                $stage = 'mail_from';
                $rep = $this->cmd("MAIL FROM:<{$m['from']}>", $authMs, 'mail_from');
                $r['smtpResponse'] = $rep['text'];
                if ($rep['code'] !== 250) {
                    $r['messageAccepted'] = false;

                    return $done('mail_from', $rep['text']);
                }
                $stage = 'rcpt_to';
                $rep = $this->cmd("RCPT TO:<{$m['to']}>", $authMs, 'rcpt_to');
                $r['smtpResponse'] = $rep['text'];
                if ($rep['code'] !== 250 && $rep['code'] !== 251) {
                    $r['messageAccepted'] = false;

                    return $done('rcpt_to', $rep['text']);
                }
                $stage = 'data';
                $rep = $this->cmd('DATA', $authMs, 'data');
                if ($rep['code'] !== 354) {
                    $r['messageAccepted'] = false;
                    $r['smtpResponse'] = $rep['text'];

                    return $done('data', $rep['text']);
                }
                $domain = explode('@', $m['from'])[1] ?? '';
                $body = implode("\r\n", [
                    "From: <{$m['from']}>",
                    "To: <{$m['to']}>",
                    'Subject: '.preg_replace('/[\r\n]/', ' ', $m['subject']),
                    'Date: '.gmdate('D, d M Y H:i:s').' GMT',
                    'Message-ID: <'.Str::uuid()."@$domain>",
                    'MIME-Version: 1.0',
                    'Content-Type: text/plain; charset=utf-8',
                    'Content-Transfer-Encoding: 8bit',
                    '',
                    self::dotStuff($m['text']),
                ]);
                $rep = $this->cmd("$body\r\n.", max($authMs, 30000), 'data');
                $r['smtpResponse'] = $rep['text'];
                $r['messageAccepted'] = $rep['code'] === 250;
                if (! $r['messageAccepted']) {
                    return $done('data', $rep['text']);
                }
            }

            try {
                $this->conn->write("QUIT\r\n");
            } catch (Throwable) {
                // the server already hung up; the result stands
            }

            return $done(null);
        } catch (Throwable $e) {
            if ($stage === 'auth' && $r['auth'] === 'not_attempted') {
                $r['auth'] = 'failed';
            }
            if ($stage === 'tls' && $r['tls'] === 'not_attempted') {
                $r['tls'] = 'failed';
            }
            if (in_array($stage, ['mail_from', 'rcpt_to', 'data'], true)) {
                $r['messageAccepted'] = false;
            }

            return $done($stage, $e);
        } finally {
            $this->conn?->close();
            $this->conn = null;
        }
    }
}
