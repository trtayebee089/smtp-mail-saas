<?php

namespace Tests\Support;

use App\Support\Smtp\SmtpProber;

/**
 * Stands in for the SMTP client in tests (bound as 'smtp.probe'): signing in works when the username and password
 * are in `users`, like the user table of the local SMTP server in the Node tests. Nothing is sent anywhere.
 */
final class FakeProber implements SmtpProber
{
    /** @var array<string, string> username => password */
    public array $users = [];

    /** @var list<array<string, mixed>> every probe input, in order */
    public array $calls = [];

    public bool $rejectRcpt = false;

    public function probe(array $input): array
    {
        $this->calls[] = $input;
        $ok = isset($input['username'], $input['password']) && ($this->users[$input['username']] ?? null) === $input['password'];
        $r = [
            'connected' => true, 'tls' => $input['security'] === 'ssl' ? 'implicit_ok' : 'starttls_ok', 'tlsDetail' => 'TLSv1.3 TLS_FAKE',
            'auth' => $ok ? 'ok' : 'failed', 'messageAccepted' => null, 'smtpResponse' => $ok ? '235 Authentication successful' : '535 Invalid username or password',
            'error' => $ok ? null : 'Authentication failed: 535 Invalid username or password', 'stageFailed' => $ok ? null : 'auth',
            'durationMs' => 3, 'greeting' => '220 fake ESMTP',
        ];
        if ($ok && ! empty($input['send'])) {
            $r['messageAccepted'] = ! $this->rejectRcpt;
            $r['smtpResponse'] = $this->rejectRcpt ? '550 Recipient rejected' : '250 OK: queued';
            if ($this->rejectRcpt) {
                $r['stageFailed'] = 'rcpt_to';
                $r['error'] = '550 Recipient rejected';
            }
        }

        return $r;
    }
}
