<?php

namespace App\Support;

/**
 * Port of validateMailboxAddress and validateSmtpEndpoint in apps/api/src/lib/validation.ts.
 * Same rules, same messages. (Kept beside Validation, which holds the domain and hostname checks.)
 */
final class MailboxRules
{
    private const LOCAL = '/^[a-z0-9](?:[a-z0-9._+-]{0,62}[a-z0-9])?$/';

    private const RESERVED = ['postmaster', 'abuse', 'hostmaster', 'webmaster', 'mailer-daemon', 'noc', 'security'];

    /**
     * Validates a mailbox address we intend to create or manage. Deliberately stricter than RFC 5322:
     * no quoted locals, no consecutive dots, and only characters that every provider and sequencer accepts.
     *
     * @return array{ok: true, email: string, localPart: string, domain: string}|array{ok: false, error: string}
     */
    public static function validateMailboxAddress(?string $input): array
    {
        $raw = strtolower(trim((string) $input));
        $at = strrpos($raw, '@');
        if ($at === false || $at < 1) {
            return ['ok' => false, 'error' => 'Email must look like name@domain'];
        }
        $local = substr($raw, 0, $at);
        $d = Validation::validateDomain(substr($raw, $at + 1));
        if (! $d['ok']) {
            return ['ok' => false, 'error' => $d['error']];
        }
        if (strlen($local) > 64) {
            return ['ok' => false, 'error' => 'Local part is longer than 64 characters'];
        }
        if (! preg_match(self::LOCAL, $local) || str_contains($local, '..')) {
            return ['ok' => false, 'error' => 'Local part may use a-z, 0-9, ".", "_", "+", "-" and must start and end with a letter or digit'];
        }
        if (in_array($local, self::RESERVED, true)) {
            return ['ok' => false, 'error' => "\"$local\" is a reserved role address (RFC 2142) and is not provisioned as a sending mailbox"];
        }

        return ['ok' => true, 'email' => "$local@{$d['domain']}", 'localPart' => $local, 'domain' => $d['domain']];
    }

    /**
     * Default SMTP port/encryption pairings. Port 25 is MTA-to-MTA and is not used for submission.
     *
     * @return list<string> the problems found (empty = fine)
     */
    public static function validateSmtpEndpoint(?string $host, int|float|null $port, ?string $security): array
    {
        $problems = [];
        if (! $host || ! Validation::isValidHostname($host)) {
            $problems[] = 'SMTP hostname is missing or invalid';
        }
        if (! $port || $port < 1 || $port > 65535) {
            $problems[] = 'SMTP port is missing or invalid';
        }
        if (! $security || ! in_array($security, ['ssl', 'starttls', 'none'], true)) {
            $problems[] = 'SMTP encryption must be ssl, starttls or none';
        }
        if ($port === 465 && $security === 'starttls') {
            $problems[] = 'Port 465 is implicit TLS. Use encryption "ssl", not "starttls".';
        }
        if ($port === 587 && $security === 'ssl') {
            $problems[] = 'Port 587 normally uses STARTTLS, not implicit SSL.';
        }
        if ($security === 'none') {
            $problems[] = 'Unencrypted SMTP submission is not allowed for credentialed mailboxes.';
        }

        return $problems;
    }
}
