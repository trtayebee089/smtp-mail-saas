<?php

namespace Tests\Support;

use App\Support\Pilot\SeedInboxReader;
use App\Support\Pilot\SeedInboxSession;
use DateTimeInterface;
use RuntimeException;

/**
 * Seed inboxes held in memory, keyed by IMAP username: folder path => list of raw header blocks.
 * Bound as 'pilot.seed_reader' so no test opens a socket.
 */
final class FakeSeedInbox implements SeedInboxReader
{
    /** @var array<string, array<string, list<string>>> */
    public array $folders = [];

    /** @var array<string, array<string, string>> user => folder path => special-use flag */
    public array $specialUse = [];

    /** @var array<string, string> user => error thrown on connect */
    public array $failures = [];

    /** @var list<array{host: string, port: int, user: string, pass: string}> */
    public array $connections = [];

    /** @var list<string> "user:folder" in the order they were read */
    public array $reads = [];

    public int $open = 0;

    public function deliver(string $user, string $folder, string $headers): void
    {
        $this->folders[$user] ??= ['INBOX' => []];
        $this->folders[$user][$folder][] = $headers;
    }

    public function connect(array $o): SeedInboxSession
    {
        $this->connections[] = $o;
        if (isset($this->failures[$o['user']])) {
            throw new RuntimeException($this->failures[$o['user']]);
        }
        $this->folders[$o['user']] ??= ['INBOX' => []];
        $this->open++;

        return new class($this, $o['user']) implements SeedInboxSession
        {
            public function __construct(private readonly FakeSeedInbox $box, private readonly string $user) {}

            public function list(): array
            {
                return array_map(
                    fn (string $path) => ['path' => $path, 'specialUse' => $this->box->specialUse[$this->user][$path] ?? null],
                    array_keys($this->box->folders[$this->user]),
                );
            }

            public function headers(string $path, DateTimeInterface $since): iterable
            {
                $this->box->reads[] = "{$this->user}:$path";

                return $this->box->folders[$this->user][$path] ?? [];
            }

            public function logout(): void
            {
                $this->box->open--;
            }

            public function close(): void
            {
                $this->box->open--;
            }
        };
    }
}
