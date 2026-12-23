<?php

namespace App\Support\Pilot;

use App\Support\Imap;
use DateTimeInterface;
use Throwable;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\IMAP as ImapConst;

/** The real reader: webklex/php-imap through App\Support\Imap (TLS rules live there). */
final class ImapSeedInboxReader implements SeedInboxReader
{
    public function connect(array $o): SeedInboxSession
    {
        $client = Imap::client($o);
        $client->connect();

        return new class($client) implements SeedInboxSession
        {
            private const SPECIAL_USE = ['\\Junk', '\\Sent', '\\Drafts', '\\Trash', '\\Archive', '\\All', '\\Flagged'];

            public function __construct(private readonly Client $client) {}

            public function list(): array
            {
                $out = [];
                foreach ($this->client->getConnection()->folders('', '*')->validatedData() as $path => $info) {
                    $special = null;
                    foreach ((array) ($info['flags'] ?? []) as $flag) {
                        foreach (self::SPECIAL_USE as $known) {
                            if (is_string($flag) && strcasecmp($flag, $known) === 0) {
                                $special = $known;
                            }
                        }
                    }
                    $out[] = ['path' => (string) $path, 'specialUse' => $special];
                }

                return $out;
            }

            public function headers(string $path, DateTimeInterface $since): iterable
            {
                $conn = $this->client->getConnection();
                $conn->examineFolder($path);                         // EXAMINE: read-only
                $uids = $conn->search(['SINCE', $since->format('d-M-Y')], ImapConst::ST_UID)->validatedData();
                $uids = array_values(array_filter(array_map('intval', (array) $uids), fn (int $u) => $u > 0));
                foreach (array_chunk($uids, 100) as $chunk) {
                    // RFC822.HEADER does not set \Seen.
                    foreach ((array) $conn->headers($chunk, 'RFC822', ImapConst::ST_UID)->validatedData() as $raw) {
                        if (is_string($raw)) {
                            yield $raw;
                        }
                    }
                }
            }

            public function logout(): void
            {
                $this->client->disconnect();
            }

            public function close(): void
            {
                try {
                    $this->client->disconnect();
                } catch (Throwable) {
                    // already gone
                }
            }
        };
    }
}
