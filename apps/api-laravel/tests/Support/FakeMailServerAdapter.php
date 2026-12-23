<?php

namespace Tests\Support;

use App\Providers\Mail\ProviderAdapter;
use App\Providers\Mail\ProviderError;

/** Stands in for our own mail server: records what the panel pushes to it, or refuses when "down". */
final class FakeMailServerAdapter implements ProviderAdapter
{
    /** @var list<array{0: string, 1: list<string>}> domain → transports pushed */
    public static array $pushed = [];

    /** @var list<array{0: string, 1: bool}> transport → paused */
    public static array $paused = [];

    /** @var list<array{0: string, 1: ?string}> mailbox → forwarding address (null = off) */
    public static array $forwards = [];

    /** @var list<array{email: string, day: string, sent: int}> the mail server's counters */
    public static array $counters = [];

    /** @var list<array{0: list<string>, 1: int}> every history query: addresses, days */
    public static array $historyCalls = [];

    /** Addresses whose alias was written by hand: forwarding is refused for them. */
    public static array $handWritten = [];

    public static bool $down = false;

    public static function reset(): void
    {
        self::$pushed = [];
        self::$paused = [];
        self::$forwards = [];
        self::$counters = [];
        self::$historyCalls = [];
        self::$handWritten = [];
        self::$down = false;
    }

    public function kind(): string
    {
        return 'dovecot_sql';
    }

    public function capabilities(): array
    {
        return ['createMailbox' => true, 'lookupMailbox' => true, 'listMailboxes' => true, 'listDomains' => true, 'asyncCreation' => false, 'returnsPasswords' => false];
    }

    public function createBlockedReason(): ?string
    {
        return null;
    }

    public function healthCheck(): array
    {
        return ['ok' => true, 'message' => ''];
    }

    public function lookupMailbox(string $email): ?array
    {
        return null;
    }

    public function createMailbox(array $req): array
    {
        return ['externalId' => $req['email'], 'email' => $req['email'], 'state' => 'active'];
    }

    public function listMailboxes(): array
    {
        return [];
    }

    public function listDomains(): array
    {
        return [];
    }

    public function setDomainTransports(string $domain, array $transports): void
    {
        if (self::$down) {
            throw new ProviderError('Mail-server DB error: mail-server DB unreachable', false);
        }
        self::$pushed[] = [$domain, $transports];
    }

    public function setTransportPaused(string $transport, bool $paused): void
    {
        if (self::$down) {
            throw new ProviderError('Mail-server DB error: mail-server DB unreachable', false);
        }
        self::$paused[] = [$transport, $paused];
    }

    public function setMailboxForward(string $email, ?string $forwardTo): void
    {
        if (self::$down) {
            throw new ProviderError('Mail-server DB error: mail-server DB unreachable', false);
        }
        if (in_array($email, self::$handWritten, true)) {
            throw new ProviderError('The mail server already has its own forwarding rule for this address. It was not changed.', true);
        }
        self::$forwards[] = [$email, $forwardTo];
    }

    public function mailboxSendingHistory(array $emails, int $days): array
    {
        if (self::$down) {
            throw new ProviderError('Mail-server DB error: mail-server DB unreachable', false);
        }
        self::$historyCalls[] = [$emails, $days];
        $from = gmdate('Y-m-d', time() - ($days - 1) * 86400);

        return array_values(array_filter(self::$counters, fn ($c) => in_array($c['email'], $emails, true) && $c['day'] >= $from));
    }
}
