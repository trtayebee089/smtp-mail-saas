<?php

namespace App\Support;

use App\Support\Dns\ReputationLookup;
use App\Support\Mta\MtaConnection;
use App\Support\Mta\MtaConnector;
use App\Support\Mta\StreamMtaConnector;
use RuntimeException;
use Throwable;

/**
 * Deployment check for our own mail server. Port of apps/api/src/lib/mtaCheck.ts.
 * Read-only from the server's point of view: it opens SMTP/IMAP connections and walks the dialogue up to
 * RCPT TO, but never sends DATA, so no message is ever delivered.
 *
 * It answers the questions that matter before the first real send:
 *  - is port 25 reachable, and does the banner name match the hostname (and the PTR)?
 *  - does STARTTLS work, and is the certificate trusted and valid for the hostname?
 *  - is the server an OPEN RELAY? (unauthenticated mail to a foreign domain must be refused)
 *  - is AUTH only offered after TLS, and is unauthenticated submission refused?
 *  - does IMAP accept TLS connections?
 *  - does the sending IP have forward-confirmed reverse DNS that matches the hostname?
 */
final class MtaCheck
{
    /** The connector to use. Tests bind 'mta.connector' to a scripted fake. */
    public static function connector(): MtaConnector
    {
        return app()->bound('mta.connector') ? app('mta.connector') : new StreamMtaConnector;
    }

    /** @return list<string> AUTH mechanisms offered in an EHLO reply */
    public static function parseAuthMechs(string $ehlo): array
    {
        foreach (explode("\n", $ehlo) as $l) {
            if (preg_match('/^250[ -]AUTH[ =]/i', $l)) {
                return preg_split('/\s+/', strtoupper(trim(substr($l, 9))), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            }
        }

        return [];
    }

    private static function firstLine(string $t): string
    {
        return explode("\n", $t)[0];
    }

    private static function hostname(string $n): string
    {
        return preg_replace('/\.$/', '', strtolower($n));
    }

    /** SNI must be a hostname, never an IP literal. */
    private static function sni(string $host): ?string
    {
        return filter_var($host, FILTER_VALIDATE_IP) !== false ? null : $host;
    }

    /** @return array{conn: MtaConnection, greeting: string} */
    private static function open(MtaConnector $connector, string $host, int $port, int $timeout): array
    {
        $conn = $connector->connect($host, $port, $timeout);
        try {
            $g = $conn->read($timeout, 'greeting');
        } catch (Throwable $e) {
            $conn->close();
            throw $e;
        }
        if ($g['code'] !== 220) {
            $conn->close();
            throw new RuntimeException("Unexpected greeting: {$g['text']}");
        }

        return ['conn' => $conn, 'greeting' => $g['text']];
    }

    private static function startTls(MtaConnection $c, string $servername, int $timeout): void
    {
        $r = $c->cmd('STARTTLS', $timeout, 'starttls');
        if ($r['code'] !== 220) {
            throw new RuntimeException("STARTTLS refused: {$r['text']}");
        }
        $c->startTls(self::sni($servername), $timeout);
    }

    /**
     * @param  array{host: string, hostname?: ?string, mxPort?: ?int, submissionPort?: ?int, imapPort?: ?int, imapHost?: ?string,
     *     ip?: ?string, heloName: string, timeoutMs?: ?int, lookup?: ?ReputationLookup, relayTest?: array{from: string, to: string}|null,
     *     connector?: ?MtaConnector}  $input
     *     host: where to connect (DNS name or IP). hostname: the FQDN the server should present (banner, certificate,
     *     PTR), defaults to host. ip: the address that sends mail, for the PTR/FCrDNS check. relayTest: foreign
     *     addresses for the relay test; they never receive anything, the dialogue stops before DATA.
     * @return array{ready: bool, checks: list<array{id: string, label: string, status: 'pass'|'warn'|'fail'|'skip', detail: string}>}
     */
    public static function checkMailServer(array $input): array
    {
        $connector = $input['connector'] ?? self::connector();
        $t = (int) ($input['timeoutMs'] ?? 10000);
        $host = $input['host'];
        $hostname = self::hostname($input['hostname'] ?? $host);
        $mxPort = (int) ($input['mxPort'] ?? 25);
        $relay = $input['relayTest'] ?? ['from' => 'relay-test@example.net', 'to' => 'relay-test@example.com'];
        $helo = $input['heloName'];
        $checks = [];
        $add = function (string $id, string $label, string $status, string $detail) use (&$checks) {
            $checks[] = ['id' => $id, 'label' => $label, 'status' => $status, 'detail' => $detail];
        };

        // ---- Port 25: banner, STARTTLS, no AUTH, not an open relay ----
        $mx = null;
        try {
            $mx = self::open($connector, $host, $mxPort, $t);
            $bannerHost = preg_match('/^220[ -](\S+)/', $mx['greeting'], $m) ? strtolower($m[1]) : '';
            $add('mx_banner', "Port $mxPort reachable", $bannerHost === $hostname ? 'pass' : 'warn',
                $bannerHost === $hostname ? 'Banner: '.self::firstLine($mx['greeting']) : "Banner names \"$bannerHost\", expected \"$hostname\". Set myhostname to the PTR name.");
        } catch (Throwable $e) {
            $add('mx_banner', "Port $mxPort reachable", 'fail', "{$e->getMessage()}. Inbound mail and bounces cannot arrive; many providers also block outbound port 25 by default.");
        }

        if ($mx) {
            $c = $mx['conn'];
            try {
                $ehlo = $c->cmd("EHLO $helo", $t, 'ehlo');
                if ($ehlo['code'] !== 250) {
                    throw new RuntimeException("EHLO refused: {$ehlo['text']}");
                }
                $plainAuth = (bool) self::parseAuthMechs($ehlo['text']);
                $add('mx_auth_plaintext', "No AUTH on port $mxPort before TLS", $plainAuth ? 'fail' : 'pass',
                    $plainAuth ? 'AUTH is offered over plaintext on port 25. Passwords could be sent unencrypted.' : 'AUTH is not offered before TLS.');

                // Relay test first, on the plaintext session, exactly as an abuser would try it.
                $mf = $c->cmd("MAIL FROM:<{$relay['from']}>", $t, 'mail_from');
                if ($mf['code'] >= 400) {
                    $add('open_relay', 'Not an open relay', 'pass', 'Sender refused before RCPT: '.self::firstLine($mf['text']));
                } else {
                    $rc = $c->cmd("RCPT TO:<{$relay['to']}>", $t, 'rcpt_to');
                    if ($rc['code'] >= 500) {
                        $add('open_relay', 'Not an open relay', 'pass', 'Relay refused: '.self::firstLine($rc['text']));
                    } elseif ($rc['code'] >= 400) {
                        $add('open_relay', 'Not an open relay', 'warn', 'Temporarily refused ('.self::firstLine($rc['text']).'); re-run to confirm a permanent refusal.');
                    } else {
                        $add('open_relay', 'Not an open relay', 'fail', "OPEN RELAY: the server accepted mail for {$relay['to']} without authentication (".self::firstLine($rc['text']).'). Fix before sending anything.');
                    }
                }
                try {
                    $c->cmd('RSET', $t, 'rset');
                } catch (Throwable) {
                    // a failed RSET shows up in the next step
                }

                if (preg_match('/^250[ -]STARTTLS/im', $ehlo['text'])) {
                    self::startTls($c, $hostname, $t);
                    $cs = $c->certStatus($hostname);
                    $add('mx_tls', "STARTTLS on port $mxPort", $cs['trusted'] ? 'pass' : 'warn', $cs['detail']);
                } else {
                    $add('mx_tls', "STARTTLS on port $mxPort", 'fail', 'STARTTLS is not offered. Gmail and Outlook mark unencrypted mail and some receivers refuse it.');
                }
            } catch (Throwable $e) {
                $add('mx_dialogue', "SMTP dialogue on port $mxPort", 'fail', $e->getMessage());
            } finally {
                $c->close('QUIT');
            }
        }

        // ---- Submission: TLS required before AUTH, unauthenticated mail refused ----
        $subPort = (int) ($input['submissionPort'] ?? 0);
        if ($subPort) {
            $sub = null;
            try {
                $sub = self::open($connector, $host, $subPort, $t);
                $c = $sub['conn'];
                $ehlo = $c->cmd("EHLO $helo", $t, 'ehlo');
                if ($ehlo['code'] !== 250) {
                    throw new RuntimeException("EHLO refused: {$ehlo['text']}");
                }
                $plainAuth = (bool) self::parseAuthMechs($ehlo['text']);
                $add('sub_auth_plaintext', 'Submission requires TLS before AUTH', $plainAuth ? 'fail' : 'pass',
                    $plainAuth ? 'AUTH is offered before STARTTLS.' : 'AUTH is only offered after STARTTLS.');
                if (! preg_match('/^250[ -]STARTTLS/im', $ehlo['text'])) {
                    throw new RuntimeException('STARTTLS is not offered on the submission port');
                }
                self::startTls($c, $hostname, $t);
                $cs = $c->certStatus($hostname);
                $add('sub_tls', "TLS certificate on port $subPort", $cs['trusted'] ? 'pass' : 'fail',
                    $cs['trusted'] ? $cs['detail'] : "{$cs['detail']}. Mail clients and the sending engine will refuse this certificate in production.");
                $ehlo2 = $c->cmd("EHLO $helo", $t, 'ehlo');
                $mechs = self::parseAuthMechs($ehlo2['text']);
                $add('sub_auth', 'AUTH offered after TLS', $mechs ? 'pass' : 'fail',
                    $mechs ? 'Mechanisms: '.implode(' ', $mechs) : 'No AUTH mechanism offered after TLS; mailboxes cannot log in.');
                $mf = $c->cmd("MAIL FROM:<postmaster@$hostname>", $t, 'mail_from');
                $rc = $mf['code'] < 400 ? $c->cmd("RCPT TO:<{$relay['to']}>", $t, 'rcpt_to') : $mf;
                $add('sub_unauth', 'Unauthenticated submission refused', $rc['code'] >= 500 ? 'pass' : ($rc['code'] >= 400 ? 'warn' : 'fail'),
                    $rc['code'] >= 400 ? 'Refused: '.self::firstLine($rc['text']) : 'Accepted without login ('.self::firstLine($rc['text']).'): anyone could send through this port.');
                $c->close('QUIT');
            } catch (Throwable $e) {
                $add('submission', "Submission port $subPort", 'fail', $e->getMessage());
                if ($sub) {
                    $sub['conn']->close('QUIT');
                }
            }
        } else {
            $add('submission', 'Submission port', 'skip', 'No submission port configured.');
        }

        // ---- IMAP (implicit TLS on 993, otherwise STARTTLS is not attempted here) ----
        $imapPort = (int) ($input['imapPort'] ?? 0);
        if ($imapPort) {
            $s = null;
            try {
                $s = $connector->connectTls($input['imapHost'] ?? $host, $imapPort, self::sni($hostname), $t);
                $greeting = $s->readLine($t, 'IMAP greeting');
                $cs = $s->certStatus($hostname);
                $ok = str_starts_with($greeting, '* OK');
                $add('imap_tls', "IMAP TLS on port $imapPort", ! $ok ? 'fail' : ($cs['trusted'] ? 'pass' : 'warn'),
                    $ok ? $cs['detail'] : 'Unexpected greeting: '.substr($greeting, 0, 80));
            } catch (Throwable $e) {
                $add('imap_tls', "IMAP TLS on port $imapPort", 'fail', $e->getMessage());
            } finally {
                $s?->close();
            }
        }

        // ---- PTR / forward-confirmed reverse DNS ----
        $ip = $input['ip'] ?? null;
        $lookup = $input['lookup'] ?? null;
        if ($ip && $lookup) {
            $quiet = function (callable $fn): array {
                try {
                    return array_values($fn());
                } catch (Throwable) {
                    return [];
                }
            };
            $names = array_map(self::hostname(...), $quiet(fn () => $lookup->reverse($ip)));
            $fcrdns = false;
            foreach ($names as $n) {
                if (in_array($ip, $quiet(fn () => $lookup->a($n)), true)) {
                    $fcrdns = true;
                }
            }
            if (! $names) {
                $add('ptr', "Reverse DNS for $ip", 'fail', 'No PTR record. Gmail, Outlook and Yahoo reject or junk mail from IPs without reverse DNS. Ask the IP owner to set it.');
            } elseif (! $fcrdns) {
                $add('ptr', "Reverse DNS for $ip", 'fail', 'PTR '.implode(', ', $names)." does not resolve back to $ip (forward-confirmed reverse DNS fails).");
            } elseif (! in_array($hostname, $names, true)) {
                $add('ptr', "Reverse DNS for $ip", 'warn', 'PTR is '.implode(', ', $names).", but the server calls itself $hostname. Make them match.");
            } else {
                $add('ptr', "Reverse DNS for $ip", 'pass', "$ip ↔ $hostname (forward-confirmed)");
            }
        } else {
            $add('ptr', 'Reverse DNS', 'skip', 'No sending IP given.');
        }

        return ['ready' => ! in_array('fail', array_column($checks, 'status'), true), 'checks' => $checks];
    }
}
