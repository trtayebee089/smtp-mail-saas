<?php

/*
 * A tiny SMTP server for the SMTP probe tests (the PHP stand-in for startSmtpServer in apps/api/test/helpers.ts).
 * Started as its own process by Tests\Support\SmtpTestServer. Self-signed certificate, STARTTLS or implicit TLS,
 * AUTH PLAIN and LOGIN against a JSON file of users, and it keeps what it accepted in a JSON-lines file.
 *
 * Usage: php smtp_server.php '{"mode":"starttls|implicit|plain","usersFile":"...","acceptedFile":"...","rejectRcpt":false}'
 */

$opts = json_decode($argv[1] ?? '{}', true) ?: [];
$mode = $opts['mode'] ?? 'starttls';

// Self-signed certificate for "localhost".
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$csr = openssl_csr_new(['commonName' => 'localhost'], $key, ['digest_alg' => 'sha256']);
$cert = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);
openssl_x509_export($cert, $certPem);
openssl_pkey_export($key, $keyPem);
$pem = tempnam(sys_get_temp_dir(), 'smtp-test-');
file_put_contents($pem, $certPem.$keyPem);
register_shutdown_function(fn () => @unlink($pem));

$ctx = stream_context_create(['ssl' => ['local_cert' => $pem, 'verify_peer' => false, 'allow_self_signed' => true]]);
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
if (! $server) {
    fwrite(STDERR, "listen failed: $errstr\n");
    exit(1);
}
$name = stream_socket_get_name($server, false);
echo 'PORT '.substr($name, strrpos($name, ':') + 1)."\n";
flush();

$users = fn (): array => json_decode((string) @file_get_contents($opts['usersFile'] ?? ''), true) ?: [];
$say = fn ($c, string $line) => @fwrite($c, $line."\r\n");
$tls = fn ($c): bool => @stream_socket_enable_crypto($c, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER) === true;

while (true) {
    $c = @stream_socket_accept($server, 3600);
    if (! $c) {
        continue;
    }
    stream_set_timeout($c, 5);
    $secure = false;
    if ($mode === 'implicit') {
        if (! $tls($c)) {
            fclose($c);

            continue;
        }
        $secure = true;
    }
    $say($c, '220 localhost ESMTP test server');
    $from = null;
    $loginStep = null;
    $loginUser = '';
    while (($line = fgets($c)) !== false) {
        $line = rtrim($line, "\r\n");
        if ($loginStep === 'user') {
            $loginUser = (string) base64_decode($line);
            $loginStep = 'pass';
            $say($c, '334 UGFzc3dvcmQ6');

            continue;
        }
        if ($loginStep === 'pass') {
            $loginStep = null;
            $ok = ($users()[$loginUser] ?? null) === base64_decode($line);
            $say($c, $ok ? '235 Authentication successful' : '535 Invalid username or password');

            continue;
        }
        $verb = strtoupper(strtok($line, ' ') ?: '');
        if ($verb === 'EHLO' || $verb === 'HELO') {
            $say($c, '250-localhost');
            if ($mode === 'starttls' && ! $secure) {
                $say($c, '250-STARTTLS');
            }
            if ($secure || $mode === 'plain') {
                $say($c, '250-AUTH '.($opts['authMechs'] ?? 'PLAIN LOGIN'));
            }
            $say($c, '250 PIPELINING');
        } elseif ($verb === 'STARTTLS' && $mode === 'starttls' && ! $secure) {
            $say($c, '220 Ready to start TLS');
            if (! $tls($c)) {
                break;
            }
            $secure = true;
        } elseif ($verb === 'AUTH' && preg_match('/^AUTH PLAIN (\S+)$/i', $line, $m)) {
            $parts = explode("\0", (string) base64_decode($m[1]));
            $ok = count($parts) === 3 && ($users()[$parts[1]] ?? null) === $parts[2];
            $say($c, $ok ? '235 Authentication successful' : '535 Invalid username or password');
        } elseif ($verb === 'AUTH' && preg_match('/^AUTH LOGIN$/i', $line)) {
            $loginStep = 'user';
            $say($c, '334 VXNlcm5hbWU6');
        } elseif ($verb === 'MAIL') {
            $from = $line;
            $say($c, '250 Accepted');
        } elseif ($verb === 'RCPT') {
            $say($c, ! empty($opts['rejectRcpt']) ? '550 Recipient rejected' : '250 Accepted');
        } elseif ($verb === 'DATA') {
            $say($c, '354 End data with <CR><LF>.<CR><LF>');
            $data = '';
            while (($l = fgets($c)) !== false) {
                if (rtrim($l, "\r\n") === '.') {
                    break;
                }
                $data .= str_starts_with($l, '.') ? substr($l, 1) : $l;   // undo dot-stuffing
            }
            if (! empty($opts['acceptedFile'])) {
                file_put_contents($opts['acceptedFile'], json_encode(['from' => $from, 'data' => $data])."\n", FILE_APPEND);
            }
            $say($c, '250 OK: queued');
        } elseif ($verb === 'QUIT') {
            $say($c, '221 Bye');
            break;
        } else {
            $say($c, '500 Unknown command');
        }
    }
    @fclose($c);
}
