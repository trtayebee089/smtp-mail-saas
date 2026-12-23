<?php

namespace App\Support\Mail;

use App\Support\Imap;
use Throwable;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\IMAP as ImapConst;

/** The real inbox reader: webklex/php-imap through App\Support\Imap (TLS rules live there). */
final class ImapReportInbox implements ReportInbox
{
    public function open(#[\SensitiveParameter] array $o): ReportInboxSession
    {
        $client = Imap::client($o);
        $client->connect();
        try {
            // EXAMINE opens the folder read-only, so fetching a message cannot set \Seen.
            $status = (array) $client->getConnection()->examineFolder('INBOX')->validatedData();
        } catch (Throwable $e) {
            try {
                $client->disconnect();
            } catch (Throwable) {
                // already gone
            }
            throw $e;
        }
        $validity = isset($status['uidvalidity']) ? (string) $status['uidvalidity'] : null;

        return new class($client, $validity) implements ReportInboxSession
        {
            public function __construct(private readonly Client $client, private readonly ?string $validity) {}

            public function uidValidity(): ?string
            {
                return $this->validity;
            }

            public function messages(int $lastUid): iterable
            {
                $conn = $this->client->getConnection();
                $criteria = $lastUid > 0 ? ['UID', ($lastUid + 1).':*'] : ['SINCE', gmdate('d-M-Y', time() - 14 * 86400)];
                $uids = array_map('intval', (array) $conn->search($criteria, ImapConst::ST_UID)->validatedData());
                $uids = array_values(array_filter($uids, fn (int $u) => $u > $lastUid));   // "N:*" always returns the newest message
                sort($uids);
                foreach ($uids as $uid) {
                    $raw = ((array) $conn->fetch(['RFC822'], [$uid], null, ImapConst::ST_UID)->validatedData())[$uid] ?? null;
                    yield ['uid' => $uid, 'raw' => is_string($raw) ? $raw : ''];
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
