<?php

namespace Tests\Support;

use App\Support\Mail\ReportInbox;
use App\Support\Mail\ReportInboxSession;
use RuntimeException;

/** An INBOX held in memory, for the bounce polling tests. */
final class FakeReportInbox implements ReportInbox
{
    /** @var list<array{host: string, port: int, user: string, pass: string}> */
    public array $opened = [];

    /** @var list<int> the each read started from */
    public array $readFrom = [];

    public bool $closed = false;

    /** @param array<int, string> $messages uid => raw message */
    public function __construct(public array $messages = [], public ?string $validity = '1', public ?string $failWith = null) {}

    public function open(#[\SensitiveParameter] array $o): ReportInboxSession
    {
        $this->opened[] = $o;
        if ($this->failWith !== null) {
            throw new RuntimeException($this->failWith);
        }

        return new class($this) implements ReportInboxSession
        {
            public function __construct(private readonly FakeReportInbox $box) {}

            public function uidValidity(): ?string
            {
                return $this->box->validity;
            }

            public function messages(int $lastUid): iterable
            {
                $this->box->readFrom[] = $lastUid;
                ksort($this->box->messages);
                $newest = array_key_last($this->box->messages);
                foreach ($this->box->messages as $uid => $raw) {
                    // Like a real server asked for "N:*": the newest message always comes back.
                    if ($uid > $lastUid || $uid === $newest) {
                        yield ['uid' => $uid, 'raw' => $raw];
                    }
                }
            }

            public function logout(): void {}

            public function close(): void
            {
                $this->box->closed = true;
            }
        };
    }
}
