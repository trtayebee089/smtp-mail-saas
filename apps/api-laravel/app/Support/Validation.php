<?php

namespace App\Support;

/** Port of the domain and hostname checks in apps/api/src/lib/validation.ts. Same rules, same messages. */
final class Validation
{
    private const LABEL = '/^(?!-)[a-z0-9-]{1,63}(?<!-)$/';

    private const TLD = '/^(?:[a-z]{2,63}|xn--[a-z0-9-]{1,59})$/';

    /**
     * Normalises and validates a bare domain name (no scheme, path, port or wildcard).
     *
     * @return array{ok: true, domain: string}|array{ok: false, error: string}
     */
    public static function validateDomain(?string $input): array
    {
        $raw = preg_replace('/\.$/', '', strtolower(trim((string) $input)));
        if ($raw === '') {
            return ['ok' => false, 'error' => 'Domain is empty'];
        }
        if (preg_match('/[\/:@\s*]/', $raw)) {
            return ['ok' => false, 'error' => 'Enter a bare domain such as example.com (no scheme, path, port, @ or wildcard)'];
        }
        $ascii = idn_to_ascii($raw, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
        if ($ascii === false || $ascii === '') {
            return ['ok' => false, 'error' => 'Domain contains invalid characters'];
        }
        $ascii = strtolower($ascii);
        if (strlen($ascii) > 253) {
            return ['ok' => false, 'error' => 'Domain is longer than 253 characters'];
        }
        $labels = explode('.', $ascii);
        if (count($labels) < 2) {
            return ['ok' => false, 'error' => 'Domain must include a TLD, e.g. example.com'];
        }
        foreach ($labels as $label) {
            if (! preg_match(self::LABEL, $label)) {
                return ['ok' => false, 'error' => 'Each label must be 1-63 chars of a-z, 0-9 or "-", not starting or ending with "-"'];
            }
        }
        if (! preg_match(self::TLD, $labels[count($labels) - 1])) {
            return ['ok' => false, 'error' => 'Invalid top-level domain'];
        }

        return ['ok' => true, 'domain' => $ascii];
    }

    /** A DNS name that may hold TXT records, so labels such as `_spf` or `_dmarc` are allowed (not the last two labels). */
    public static function isValidDnsName(?string $name): bool
    {
        $labels = explode('.', preg_replace('/\.$/', '', strtolower(trim((string) $name))));
        $i = 0;
        while ($i < count($labels) - 2 && preg_match('/^_[a-z0-9-]{1,62}$/', $labels[$i])) {
            $i++;
        }

        return self::validateDomain(implode('.', array_slice($labels, $i)))['ok'];
    }

    public static function isValidHostname(?string $host): bool
    {
        if ($host === null || $host === '') {
            return false;
        }
        if (preg_match('/^\d{1,3}(\.\d{1,3}){3}$/', $host)) {
            foreach (explode('.', $host) as $octet) {
                if ((int) $octet > 255) {
                    return false;
                }
            }

            return true;
        }

        return self::validateDomain($host)['ok'];
    }
}
