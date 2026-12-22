<?php

namespace App\Providers\Mail;

/**
 * Manual provider: mailboxes are created outside this system (an existing provider dashboard, a hosting
 * panel, or by hand) and registered here with their SMTP credentials. "Provisioning" for these mailboxes
 * is verification only: SMTP connect, TLS and AUTH, plus DNS. Nothing is ever reported as created.
 */
final class ManualAdapter implements ProviderAdapter
{
    public function kind(): string
    {
        return 'manual';
    }

    public function capabilities(): array
    {
        return [
            'createMailbox' => false, 'lookupMailbox' => false, 'listMailboxes' => false, 'listDomains' => false,
            'asyncCreation' => false, 'returnsPasswords' => false,
        ];
    }

    public function createBlockedReason(): ?string
    {
        return 'Manual providers cannot create mailboxes. Create the mailbox at the provider, then import it with its credentials.';
    }

    public function healthCheck(): array
    {
        return ['ok' => true, 'message' => 'Manual provider: no remote API to check. Mailboxes are verified individually by SMTP tests.'];
    }

    public function lookupMailbox(string $email): ?array
    {
        return null;
    }

    public function createMailbox(array $req): array
    {
        throw new NotSupportedError($this->createBlockedReason());
    }

    public function listMailboxes(): array
    {
        throw new NotSupportedError('Manual providers have no remote inventory to list.');
    }

    public function listDomains(): array
    {
        throw new NotSupportedError('Manual providers have no remote inventory to list.');
    }
}
