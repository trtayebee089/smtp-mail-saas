<?php

namespace Tests\Support;

use App\Providers\Mail\ProviderAdapter;
use App\Providers\Mail\ProviderError;

/**
 * In-memory provider that "creates" mailboxes by registering the credential with the fake SMTP client
 * (port of FakeProvider in apps/api/test/provisioning.test.ts). State is static: call reset() in setUp.
 */
final class FakeProvider implements ProviderAdapter
{
    /** @var array<string, array{password: string, pendingPolls: int}> */
    public static array $remote = [];

    public static int $createCalls = 0;

    /** @var array{pendingPolls?: int, failPermanent?: bool, failTemporary?: int} */
    public static array $behaviour = [];

    public static ?FakeProber $prober = null;

    public static function reset(?FakeProber $prober = null): void
    {
        self::$remote = [];
        self::$createCalls = 0;
        self::$behaviour = [];
        self::$prober = $prober;
    }

    public function kind(): string
    {
        return 'maildoso';
    }

    public function capabilities(): array
    {
        return ['createMailbox' => true, 'lookupMailbox' => true, 'listMailboxes' => false, 'listDomains' => false, 'asyncCreation' => true, 'returnsPasswords' => false];
    }

    public function createBlockedReason(): ?string
    {
        return null;
    }

    public function healthCheck(): array
    {
        return ['ok' => true, 'message' => 'fake'];
    }

    private function view(string $email): ?array
    {
        if (! isset(self::$remote[$email])) {
            return null;
        }
        if (self::$remote[$email]['pendingPolls'] > 0) {
            self::$remote[$email]['pendingPolls']--;

            return ['externalId' => "ext-$email", 'email' => $email, 'state' => 'pending', 'rawStatus' => 'setup_processing'];
        }
        if (self::$prober) {
            self::$prober->users[$email] = self::$remote[$email]['password'];   // becomes usable only once active
        }

        return ['externalId' => "ext-$email", 'email' => $email, 'state' => 'active', 'rawStatus' => 'active'];
    }

    public function lookupMailbox(string $email): ?array
    {
        return $this->view($email);
    }

    public function createMailbox(array $req): array
    {
        if (! empty(self::$behaviour['failPermanent'])) {
            throw new ProviderError('HTTP 400: domain not found at provider', true, 400);
        }
        if ((self::$behaviour['failTemporary'] ?? 0) > 0) {
            self::$behaviour['failTemporary']--;
            throw new ProviderError('HTTP 503', false, 503);
        }
        $existing = $this->view($req['email']);
        if ($existing) {
            return $existing;                                      // adopt, never duplicate
        }
        self::$createCalls++;
        self::$remote[$req['email']] = ['password' => $req['password'], 'pendingPolls' => self::$behaviour['pendingPolls'] ?? 0];

        return $this->view($req['email']);
    }

    public function listMailboxes(): array
    {
        return [];
    }

    public function listDomains(): array
    {
        return [];
    }
}
