<?php

namespace Tests\Support;

use App\Support\Mail\SmtpSender;
use App\Support\Mail\SmtpSendError;

/**
 * Stands in for the SMTP server of apps/api/test/sending.test.ts: checks the account's password and answers
 * per recipient (unknown* → 550 5.1.1, greylist* → 451, blocked* → 554 5.7.1, anything else is accepted).
 * Nothing leaves the machine; accepted messages are kept in $received.
 */
final class FakeSmtpSender implements SmtpSender
{
    /** @var array<string, string> username => password */
    public array $users = [];

    /** @var list<array{server: array<string, mixed>, mail: array<string, mixed>}> */
    public array $received = [];

    public int $rcptCalls = 0;

    public function send(array $server, #[\SensitiveParameter] string $password, array $mail): string
    {
        if (($this->users[$server['username']] ?? null) !== $password) {
            throw new SmtpSendError('Failed to authenticate on SMTP server', 'EAUTH', 535, '535 5.7.8 Authentication credentials invalid');
        }
        $this->rcptCalls++;
        $to = $mail['to']['address'];
        if (str_starts_with($to, 'unknown')) {
            throw new SmtpSendError('Recipient refused', null, 550, "550 5.1.1 <$to>: Recipient address rejected: User unknown");
        }
        if (str_starts_with($to, 'greylist')) {
            throw new SmtpSendError('Recipient deferred', null, 451, '451 4.7.1 Greylisted, try again later');
        }
        if (str_starts_with($to, 'blocked')) {
            throw new SmtpSendError('Recipient refused', null, 554, '554 5.7.1 Message rejected as spam');
        }
        $this->received[] = ['server' => $server, 'mail' => $mail];

        return '250 2.0.0 Ok: queued as FAKE'.count($this->received);
    }

    /** @return list<string> */
    public function recipients(): array
    {
        return array_map(fn ($r) => $r['mail']['to']['address'], $this->received);
    }
}
