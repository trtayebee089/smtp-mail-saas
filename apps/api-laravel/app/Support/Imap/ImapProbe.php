<?php

namespace App\Support\Imap;

use App\Support\Smtp\SmtpTransport;
use App\Support\Smtp\StreamTransport;
use Closure;
use RuntimeException;
use Throwable;

/**
 * Minimal IMAP client used only to check that a mailbox can sign in: connect, TLS, sign in, sign out.
 * It opens no folder and reads no mail. Port 993 is implicit TLS; on any other port STARTTLS is used when the
 * server offers it. With requireTls (production) the password is never sent over a connection without TLS.
 */
final class ImapProbe implements ImapProber
{
    /** @var Closure(): SmtpTransport */
    private Closure $transportFactory;

    private ?SmtpTransport $conn = null;

    private int $tag = 0;

    /** @param (Closure(): SmtpTransport)|null $transportFactory test hook: a scripted transport */
    public function __construct(?Closure $transportFactory = null)
    {
        $this->transportFactory = $transportFactory ?? fn () => new StreamTransport;
    }

    private function line(int $timeoutMs, string $stage): string
    {
        $line = $timeoutMs > 0 ? $this->conn->readLine($timeoutMs) : false;
        if ($line === false) {
            throw new RuntimeException("Timed out after {$timeoutMs}ms waiting for server reply ($stage)");
        }
        if ($line === null) {
            throw new RuntimeException('Connection closed by server');
        }

        return mb_scrub($line, 'UTF-8');
    }

    /**
     * Sends one command and reads up to its tagged reply (or a "+" continuation request).
     *
     * @return array{status: string, text: string, untagged: list<string>} status: OK | NO | BAD | + | other
     */
    private function cmd(string $command, int $timeoutMs, string $stage): array
    {
        $tag = 'a'.(++$this->tag);
        $this->conn->write("$tag $command\r\n");

        return $this->reply($tag, $timeoutMs, $stage);
    }

    /** @return array{status: string, text: string, untagged: list<string>} */
    private function reply(string $tag, int $timeoutMs, string $stage): array
    {
        $deadline = microtime(true) + $timeoutMs / 1000;
        $untagged = [];
        while (true) {
            $line = $this->line((int) ceil(($deadline - microtime(true)) * 1000), $stage);
            if (str_starts_with($line, '+')) {
                return ['status' => '+', 'text' => trim(substr($line, 1)), 'untagged' => $untagged];
            }
            if (str_starts_with($line, "$tag ")) {
                $rest = substr($line, strlen($tag) + 1);
                $parts = explode(' ', $rest, 2);

                return ['status' => strtoupper($parts[0]), 'text' => $rest, 'untagged' => $untagged];
            }
            $untagged[] = $line;
        }
    }

    /**
     * The capabilities named in a greeting, an untagged CAPABILITY line or a response code, upper-cased.
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    public static function capabilities(array $lines): array
    {
        foreach ($lines as $line) {
            if (preg_match('/^\* CAPABILITY (.+)$/i', $line, $m) || preg_match('/\[CAPABILITY ([^\]]+)\]/i', $line, $m)) {
                return preg_split('/\s+/', strtoupper(trim($m[1])), -1, PREG_SPLIT_NO_EMPTY);
            }
        }

        return [];
    }

    /** 993 is implicit TLS; so is a port that only remaps it (10993, 12993), as test and container setups do. */
    public static function isImplicitTlsPort(int $port): bool
    {
        return $port % 1000 === 993;
    }

    private static function quote(string $s): string
    {
        return '"'.addcslashes($s, '"\\').'"';
    }

    public function probe(array $input): array
    {
        $started = microtime(true);
        // tls names the kind of connection asked for (993 = implicit); stageFailed says whether it worked.
        $r = ['connected' => false, 'tls' => self::isImplicitTlsPort((int) $input['port']) ? 'implicit' : 'none', 'auth' => 'not_attempted', 'stageFailed' => null, 'error' => null, 'durationMs' => 0];
        $password = (string) $input['password'];
        $done = function (?string $stage, Throwable|string|null $err = null) use (&$r, $started, $password): array {
            $r['stageFailed'] = $stage;
            if ($err !== null && $err !== '') {
                $text = $err instanceof Throwable ? $err->getMessage() : $err;
                // A server may repeat the command it refused; the password never leaves this class.
                $r['error'] = mb_substr($password !== '' ? str_replace([$password, base64_encode($password)], '***', $text) : $text, 0, 2000);
            }
            $r['durationMs'] = (int) round((microtime(true) - $started) * 1000);

            return $r;
        };
        $host = $input['host'];
        $port = (int) $input['port'];
        $connectMs = (int) $input['connectTimeoutMs'];
        $authMs = (int) $input['authTimeoutMs'];
        $allowInvalid = ($input['allowInvalidCerts'] ?? false) === true;
        $stage = 'connect';
        $this->tag = 0;
        $this->conn = ($this->transportFactory)();

        try {
            // 1. Connect (+ implicit TLS on 993)
            $this->conn->connect($host, $port, $connectMs);
            $r['connected'] = true;
            if (self::isImplicitTlsPort($port)) {
                $stage = 'tls';
                $this->conn->enableTls($host, $allowInvalid, $connectMs);
                $stage = 'connect';
            }

            // 2. Greeting
            $greeting = $this->line($connectMs, 'greeting');
            if (! preg_match('/^\* (OK|PREAUTH)\b/i', $greeting)) {
                return $done('connect', "Unexpected greeting: $greeting");
            }
            $caps = self::capabilities([$greeting]);
            if (! $caps) {
                $c = $this->cmd('CAPABILITY', $connectMs, 'capability');
                $caps = self::capabilities($c['untagged']);
            }

            // 3. STARTTLS when the server offers it
            if (! self::isImplicitTlsPort($port)) {
                $stage = 'tls';
                if (in_array('STARTTLS', $caps, true)) {
                    $st = $this->cmd('STARTTLS', $connectMs, 'starttls');
                    if ($st['status'] !== 'OK') {
                        return $done('tls', "STARTTLS rejected: {$st['text']}");
                    }
                    $this->conn->enableTls($host, $allowInvalid, $connectMs);
                    $r['tls'] = 'starttls';
                    // What the server said before TLS is not trusted afterwards.
                    $c = $this->cmd('CAPABILITY', $connectMs, 'capability');
                    $caps = self::capabilities($c['untagged']);
                } elseif (($input['requireTls'] ?? true) === true) {
                    return $done('tls', 'Server did not offer STARTTLS; refusing to send the password without encryption');
                }
            }

            // 4. Sign in
            $stage = 'auth';
            $user = (string) $input['username'];
            if (in_array('AUTH=PLAIN', $caps, true)) {
                $rep = $this->cmd('AUTHENTICATE PLAIN', $authMs, 'auth');
                if ($rep['status'] === '+') {
                    $this->conn->write(base64_encode("\0$user\0$password")."\r\n");
                    $rep = $this->reply('a'.$this->tag, $authMs, 'auth');
                }
            } elseif (in_array('LOGINDISABLED', $caps, true)) {
                $r['auth'] = 'failed';

                return $done('auth', 'Server does not allow a password sign-in on this connection');
            } elseif (preg_match('/[\r\n\0]/', $user.$password)) {
                $r['auth'] = 'failed';

                return $done('auth', 'The username or password has characters that cannot be sent to this server');
            } else {
                $rep = $this->cmd('LOGIN '.self::quote($user).' '.self::quote($password), $authMs, 'auth');
            }
            if ($rep['status'] !== 'OK') {
                $r['auth'] = 'failed';

                return $done('auth', "Sign-in failed: {$rep['text']}");
            }
            $r['auth'] = 'ok';

            // 5. Sign out. Nothing was opened or read.
            try {
                $this->cmd('LOGOUT', min($connectMs, 5000), 'logout');
            } catch (Throwable) {
                // the server already hung up; the result stands
            }

            return $done(null);
        } catch (Throwable $e) {
            if ($stage === 'auth') {
                $r['auth'] = 'failed';
            }

            return $done($stage, $e);
        } finally {
            $this->conn?->close();
            $this->conn = null;
        }
    }
}
