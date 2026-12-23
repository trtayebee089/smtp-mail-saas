<?php

namespace App\Support\Mta;

use OpenSSLCertificate;

/**
 * Judges a certificate after a handshake that accepted anything (port of certStatus() in
 * apps/api/src/lib/mtaCheck.ts): trusted chain, valid dates, and a name that covers the hostname.
 */
final class CertCheck
{
    /**
     * @param  list<OpenSSLCertificate>  $chain  as presented by the server (leaf first)
     * @return array{trusted: bool, detail: string}
     */
    public static function status(OpenSSLCertificate $cert, array $chain, string $hostname, string $protocol): array
    {
        $info = openssl_x509_parse($cert) ?: [];
        $reason = self::untrustedReason($cert, $chain, $info);
        if ($reason !== null) {
            return ['trusted' => false, 'detail' => "$protocol; certificate not trusted ($reason)"];
        }
        if (! self::covers($info, $hostname)) {
            return ['trusted' => false, 'detail' => "$protocol; certificate does not cover $hostname"];
        }
        $t = (int) ($info['validTo_time_t'] ?? 0);
        // The same text OpenSSL (and Node's valid_to) prints: "Dec  3 12:00:00 2027 GMT".
        $expires = gmdate('M', $t).' '.str_pad(gmdate('j', $t), 2, ' ', STR_PAD_LEFT).' '.gmdate('H:i:s Y', $t).' GMT';

        return ['trusted' => true, 'detail' => "$protocol; trusted certificate for $hostname, expires $expires"];
    }

    /**
     * @param  list<OpenSSLCertificate>  $chain
     * @param  array<string, mixed>  $info
     */
    private static function untrustedReason(OpenSSLCertificate $cert, array $chain, array $info): ?string
    {
        $now = time();
        if ($now > (int) ($info['validTo_time_t'] ?? 0)) {
            return 'certificate has expired';
        }
        if ($now < (int) ($info['validFrom_time_t'] ?? 0)) {
            return 'certificate is not yet valid';
        }
        $loc = openssl_get_cert_locations();
        $ca = array_values(array_filter([$loc['default_cert_file'] ?? null, $loc['default_cert_dir'] ?? null, ini_get('openssl.cafile') ?: null],
            fn ($p) => is_string($p) && $p !== '' && file_exists($p)));
        $intermediates = null;
        try {
            $pem = '';
            foreach (array_slice($chain, 1) as $c) {
                if (openssl_x509_export($c, $out)) {
                    $pem .= $out;
                }
            }
            if ($pem !== '') {
                $intermediates = tempnam(sys_get_temp_dir(), 'mtachain');
                file_put_contents($intermediates, $pem);
            }
            $ok = $intermediates
                ? openssl_x509_checkpurpose($cert, X509_PURPOSE_SSL_SERVER, $ca, $intermediates)
                : openssl_x509_checkpurpose($cert, X509_PURPOSE_SSL_SERVER, $ca);
        } finally {
            if ($intermediates) {
                @unlink($intermediates);
            }
        }
        while (openssl_error_string() !== false) {
            // drain OpenSSL's error queue
        }
        if ($ok === true) {
            return null;
        }
        $selfSigned = isset($info['subject'], $info['issuer']) && $info['subject'] == $info['issuer'];

        return $selfSigned ? 'self-signed certificate' : 'unable to verify the certificate chain';
    }

    /**
     * Subject alternative names (or the common name when there are none), with a single leading wildcard label.
     *
     * @param  array<string, mixed>  $info
     */
    public static function covers(array $info, string $hostname): bool
    {
        $host = rtrim(strtolower($hostname), '.');
        $names = [];
        $ips = [];
        foreach (explode(',', (string) ($info['extensions']['subjectAltName'] ?? '')) as $part) {
            $part = trim($part);
            if (stripos($part, 'DNS:') === 0) {
                $names[] = strtolower(substr($part, 4));
            } elseif (stripos($part, 'IP Address:') === 0) {
                $ips[] = strtolower(trim(substr($part, 11)));
            }
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return in_array($host, $ips, true);
        }
        if (! $names) {
            $cn = $info['subject']['CN'] ?? null;
            $names = array_map('strtolower', array_filter(is_array($cn) ? $cn : [$cn], 'is_string'));
        }
        foreach ($names as $n) {
            $n = rtrim($n, '.');
            if ($n === $host) {
                return true;
            }
            if (str_starts_with($n, '*.') && substr_count($host, '.') >= 2 && substr($host, strpos($host, '.')) === substr($n, 1)) {
                return true;
            }
        }

        return false;
    }
}
