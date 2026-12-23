<?php

namespace App\Support\SendingTools;

interface SendingToolClient
{
    /** 'instantly' or 'smartlead'. */
    public function kind(): string;

    /** Checks the API key. Returns a short status text, or throws a ProviderError. */
    public function verify(): string;

    /**
     * Adds one mailbox to the tool.
     *
     * @param  array{email: string, firstName: string, lastName: string, smtpHost: string, smtpPort: int, imapHost: string, imapPort: int, username: string, password: string, dailyLimit: int}  $m
     * @return array{status: 'pushed'|'exists', remoteId: string|null, message?: string}
     */
    public function push(array $m): array;
}
