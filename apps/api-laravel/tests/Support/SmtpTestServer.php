<?php

namespace Tests\Support;

use RuntimeException;

/** Starts tests/Support/smtp_server.php as its own process and tells the test which port it listens on. */
final class SmtpTestServer
{
    /** @var resource */
    private $proc;

    public int $port;

    private string $usersFile;

    private string $acceptedFile;

    /** @param array{mode?: 'starttls'|'implicit'|'plain', users?: array<string, string>, rejectRcpt?: bool, authMechs?: string} $opts */
    public function __construct(array $opts = [])
    {
        $this->usersFile = tempnam(sys_get_temp_dir(), 'smtp-users-');
        $this->acceptedFile = tempnam(sys_get_temp_dir(), 'smtp-accepted-');
        $this->setUsers($opts['users'] ?? []);
        $arg = json_encode([
            'mode' => $opts['mode'] ?? 'starttls', 'usersFile' => $this->usersFile, 'acceptedFile' => $this->acceptedFile,
            'rejectRcpt' => $opts['rejectRcpt'] ?? false, 'authMechs' => $opts['authMechs'] ?? 'PLAIN LOGIN',
        ]);
        $this->proc = proc_open([PHP_BINARY, __DIR__.'/smtp_server.php', $arg], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']], $pipes);
        if (! is_resource($this->proc)) {
            throw new RuntimeException('Could not start the SMTP test server');
        }
        stream_set_timeout($pipes[1], 20);
        $line = (string) fgets($pipes[1]);
        if (! preg_match('/^PORT (\d+)/', $line, $m)) {
            $this->close();
            throw new RuntimeException('The SMTP test server did not start: '.trim($line));
        }
        $this->port = (int) $m[1];
    }

    /** @param array<string, string> $users username => password; read by the server at every sign-in */
    public function setUsers(array $users): void
    {
        file_put_contents($this->usersFile, json_encode((object) $users));
    }

    /** @return list<string> the message texts the server accepted, oldest first */
    public function accepted(): array
    {
        $out = [];
        foreach (array_filter(explode("\n", (string) file_get_contents($this->acceptedFile))) as $line) {
            $out[] = json_decode($line, true)['data'];
        }

        return $out;
    }

    public function close(): void
    {
        if (is_resource($this->proc)) {
            proc_terminate($this->proc, 9);
            proc_close($this->proc);
        }
        @unlink($this->usersFile);
        @unlink($this->acceptedFile);
    }
}
