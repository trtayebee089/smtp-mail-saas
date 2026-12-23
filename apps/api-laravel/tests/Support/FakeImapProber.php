<?php

namespace Tests\Support;

use App\Support\Imap\ImapProber;
use RuntimeException;

/**
 * Stands in for the IMAP client in tests (bound as 'imap.probe'): signing in works when the username and password
 * are in `users`. Nothing is sent anywhere.
 */
final class FakeImapProber implements ImapProber
{
    /** @var array<string, string> username => password */
    public array $users = [];

    /** @var list<array<string, mixed>> every probe input, in order */
    public array $calls = [];

    /** The check itself breaks (a bug, a missing extension): callers must carry on. */
    public bool $explode = false;

    public function probe(array $input): array
    {
        $this->calls[] = $input;
        if ($this->explode) {
            throw new RuntimeException('IMAP client blew up');
        }
        $ok = ($this->users[$input['username']] ?? null) === $input['password'];

        return [
            'connected' => true, 'tls' => $input['port'] === 993 ? 'implicit' : 'starttls', 'auth' => $ok ? 'ok' : 'failed',
            'stageFailed' => $ok ? null : 'auth', 'error' => $ok ? null : 'Sign-in failed: NO [AUTHENTICATIONFAILED] Authentication failed.', 'durationMs' => 4,
        ];
    }
}
