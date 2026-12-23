<?php

/*
 * A deliberately broken SMTP server for the deployment check test: no STARTTLS, AUTH over plaintext, and it
 * accepts any recipient without a login (an open relay). It never stores anything.
 * Prints its port on the first line, serves connections one at a time, and exits after $argv[1] seconds.
 */
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (! $server) {
    fwrite(STDERR, "listen failed: $errstr\n");
    exit(1);
}
echo explode(':', stream_socket_get_name($server, false))[1]."\n";
flush();
$until = time() + (int) ($argv[1] ?? 20);
while (time() < $until) {
    $c = @stream_socket_accept($server, 1);
    if (! $c) {
        continue;
    }
    stream_set_timeout($c, 5);
    fwrite($c, "220 mx.wrong.test ESMTP\r\n");
    while (($line = fgets($c)) !== false) {
        $verb = strtoupper(strtok(trim($line), ' :'));
        if ($verb === 'EHLO') {
            fwrite($c, "250-mx.wrong.test\r\n250-AUTH PLAIN LOGIN\r\n250 8BITMIME\r\n");
        } elseif ($verb === 'QUIT') {
            fwrite($c, "221 Bye\r\n");
            break;
        } elseif ($verb === 'DATA') {
            fwrite($c, "554 the check must never send DATA\r\n");
        } else {
            fwrite($c, "250 Ok\r\n");
        }
    }
    fclose($c);
}
