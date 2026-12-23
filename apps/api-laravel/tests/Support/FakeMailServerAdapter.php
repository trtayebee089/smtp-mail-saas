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

    public static bool $down = false;

    public static function reset(): void
    {
        self::$pushed = [];
        self::$paused = [];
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
}
