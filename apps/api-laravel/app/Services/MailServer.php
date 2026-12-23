<?php

namespace App\Services;

use App\Providers\Mail\Registry;
use App\Support\Actor;
use App\Support\ApiError;
use App\Support\Dns\ReputationLookup;
use App\Support\MtaCheck;
use App\Support\Rows;
use Illuminate\Support\Facades\DB;

/**
 * Deployment checks for our own mail server (dovecot_sql providers). Port of apps/api/src/services/mailServer.ts.
 * Targets come only from the provider's saved configuration, never from the request, so this cannot be pointed
 * at arbitrary hosts.
 *
 * Provider config keys used here: mailHostname (FQDN in banner/cert/PTR; defaults to smtp_host) and
 * mxPort (default 25). The sending IP for the PTR check is the first sending IP linked to the provider.
 */
final class MailServer
{
    /** @return array<string, mixed> { ready, checks, ip, ips, checkedAt } */
    public static function runServerCheck(Actor $actor, string $providerId, ?ReputationLookup $lookup = null): array
    {
        $lookup ??= Reputation::systemLookup();
        $p = Registry::load($providerId, $actor->orgId);
        if ($p['kind'] !== 'dovecot_sql') {
            throw ApiError::badRequest('Server checks are for our own mail servers (dovecot_sql providers)');
        }
        if (empty($p['smtp_host']) || empty($p['smtp_port'])) {
            throw ApiError::badRequest('Set the provider SMTP host and submission port first');
        }
        $ips = DB::table('sending_ips')->where('org_id', $actor->orgId)->where('provider_id', $providerId)->orderBy('created_at')
            ->get(['ip', 'expected_ptr', 'transport'])->all();
        $ip = $ips[0] ?? null;
        $cfg = is_array($p['config'] ?? null) ? $p['config'] : [];
        $result = MtaCheck::checkMailServer([
            'host' => $p['smtp_host'],
            'hostname' => ! empty($cfg['mailHostname']) ? $cfg['mailHostname'] : $p['smtp_host'],
            'mxPort' => (int) ($cfg['mxPort'] ?? 25),
            'submissionPort' => (int) $p['smtp_port'],
            'imapHost' => $p['imap_host'] ?? null, 'imapPort' => isset($p['imap_port']) ? (int) $p['imap_port'] : null,
            'ip' => $ip?->ip,
            'heloName' => (string) config('mailinfra.smtp_probe.ehlo_name'),
            'lookup' => $lookup,
        ]);
        // Every further IP sends with its own HELO name, which must be its forward-confirmed PTR.
        foreach (array_slice($ips, 1) as $extra) {
            $ptr = Reputation::checkPtr($extra->ip, $lookup, $extra->expected_ptr);
            $names = implode(', ', $ptr['names']);
            $check = ['id' => "ptr:{$extra->ip}", 'label' => "Reverse DNS for {$extra->ip}".($extra->transport ? " ({$extra->transport})" : '')];
            if (! $ptr['names']) {
                $check += ['status' => 'fail', 'detail' => 'No PTR record. Set it at the IP owner, to the HELO name used for this IP.'];
            } elseif (! $ptr['fcrdns']) {
                $check += ['status' => 'fail', 'detail' => "PTR $names does not resolve back to {$extra->ip}."];
            } elseif ($extra->expected_ptr && ! in_array($extra->expected_ptr, $ptr['names'], true)) {
                $check += ['status' => 'warn', 'detail' => "PTR is $names, expected {$extra->expected_ptr}."];
            } else {
                $check += ['status' => 'pass', 'detail' => "{$extra->ip} ↔ {$ptr['names'][0]} (forward-confirmed)"];
            }
            $result['checks'][] = $check;
        }
        $result['ready'] = ! in_array('fail', array_column($result['checks'], 'status'), true);
        $stored = [...$result, 'ip' => $ip?->ip, 'ips' => array_map(fn ($i) => $i->ip, $ips), 'checkedAt' => Rows::iso(now('UTC'))];
        DB::table('providers')->where('id', $providerId)->update([
            'server_check' => json_encode($stored, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'server_checked_at' => now(),
        ]);
        Audit::log($actor, 'provider.server_check', ['type' => 'provider', 'id' => $providerId], [
            'ready' => $result['ready'],
            'failed' => array_values(array_map(fn ($c) => $c['id'], array_filter($result['checks'], fn ($c) => $c['status'] === 'fail'))),
        ]);

        return $stored;
    }
}
