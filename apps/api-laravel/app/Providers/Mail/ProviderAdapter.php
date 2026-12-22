<?php

namespace App\Providers\Mail;

/**
 * What every mail provider adapter offers (port of ProviderAdapter in apps/api/src/providers/types.ts).
 * Business logic depends on this interface only; Registry is the one place that knows the concrete classes.
 *
 * A "remote mailbox" is an array with the same keys the Node adapters returned:
 *   externalId, email, state (active|pending|failed|inactive|unknown), rawStatus?, username?, domainExternalId?,
 *   firstName?, lastName?, smtp? {host, port, security, securityInferred?}, imap? {host, port}, password?
 * `password` is only set by providers that return it (Maildoso lookup). It is never logged or returned by the API.
 *
 * A "remote domain" is: externalId, name, rawStatus, accountsLimit?, linkedAccounts?
 */
interface ProviderAdapter
{
    public function kind(): string;

    /** @return array{createMailbox: bool, lookupMailbox: bool, listMailboxes: bool, listDomains: bool, asyncCreation: bool, returnsPasswords: bool} */
    public function capabilities(): array;

    /** Explains why creation is unavailable (missing config, disabled flag), or null when it is available. */
    public function createBlockedReason(): ?string;

    /** @return array{ok: bool, message: string, details?: array<string, mixed>} */
    public function healthCheck(): array;

    /** @return array<string, mixed>|null */
    public function lookupMailbox(string $email): ?array;

    /**
     * Must be idempotent at the provider (create-or-adopt).
     *
     * @param  array{email: string, firstName: string, lastName: string, password: string, domainTransports?: list<string>|null}  $req
     * @return array<string, mixed>
     */
    public function createMailbox(array $req): array;

    /** @return list<array<string, mixed>> */
    public function listMailboxes(): array;

    /** @return list<array<string, mixed>> */
    public function listDomains(): array;
}
