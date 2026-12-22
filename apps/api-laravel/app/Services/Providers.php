<?php

namespace App\Services;

use App\Providers\Mail\Registry;
use App\Support\Actor;
use App\Support\ApiError;
use App\Support\Validation;
use App\Support\Vault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * Mail servers (providers). Port of apps/api/src/services/providers.ts, without the inventory sync, which
 * needs the domains and mailboxes modules and is ported with them.
 */
final class Providers
{
    /**
     * Validates provider-specific non-secret config. Secrets are set separately (write-only).
     *
     * @param  array<string, mixed>  $cfg
     * @return array<string, mixed>
     */
    public static function validateKindConfig(string $kind, array $cfg): array
    {
        $out = [];
        if ($kind === 'maildoso') {
            if (isset($cfg['baseUrl']) && $cfg['baseUrl'] !== '') {
                $u = is_string($cfg['baseUrl']) ? parse_url($cfg['baseUrl']) : false;
                if (! $u || empty($u['scheme']) || empty($u['host'])) {
                    throw ApiError::badRequest('config.baseUrl must be a valid URL');
                }
                if (strtolower($u['scheme']) !== 'https') {
                    throw ApiError::badRequest('config.baseUrl must use https');
                }
                $out['baseUrl'] = rtrim($cfg['baseUrl'], '/');
            }
            $out['allowCreate'] = ($cfg['allowCreate'] ?? null) === true;
        } elseif ($kind === 'dovecot_sql') {
            foreach (['usersTable', 'domainsTable'] as $k) {
                if (isset($cfg[$k])) {
                    if (! is_string($cfg[$k]) || ! preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $cfg[$k])) {
                        throw ApiError::badRequest("config.$k is not a valid table name");
                    }
                    $out[$k] = $cfg[$k];
                }
            }
            $out['passwordScheme'] = 'BLF-CRYPT';
            if (isset($cfg['quotaMb'])) {
                $out['quotaMb'] = max(1, min(102400, (int) (is_numeric($cfg['quotaMb']) ? $cfg['quotaMb'] : 0) ?: 1024));
            }
            // Used by the deployment check: the FQDN the server presents (banner/cert/PTR) and the inbound MX port.
            if (isset($cfg['mailHostname']) && $cfg['mailHostname'] !== '') {
                if (! is_string($cfg['mailHostname']) || ! Validation::isValidHostname($cfg['mailHostname'])) {
                    throw ApiError::badRequest('config.mailHostname must be a hostname');
                }
                $out['mailHostname'] = strtolower($cfg['mailHostname']);
            }
            if (isset($cfg['mxPort']) && $cfg['mxPort'] !== '') {
                $p = is_numeric($cfg['mxPort']) ? $cfg['mxPort'] + 0 : null;
                if (! is_int($p) || $p < 1 || $p > 65535) {
                    throw ApiError::badRequest('config.mxPort must be a port number');
                }
                $out['mxPort'] = $p;
            }
        }

        return $out;
    }

    /**
     * What the API returns for a provider: everything but the secret reference, plus what the adapter can do.
     *
     * @param  array<string, mixed>  $p  normalised row
     * @return array<string, mixed>
     */
    public static function publicProvider(array $p): array
    {
        $adapter = Registry::adapterFor($p);
        $hasSecret = ! empty($p['secret_credential_id']);
        unset($p['secret_credential_id']);
        if (($p['config'] ?? []) === []) {
            $p['config'] = new stdClass;                           // {} in JSON, as before (never [])
        }

        return [...$p, 'has_secret' => $hasSecret, 'capabilities' => $adapter->capabilities(), 'create_blocked_reason' => $adapter->createBlockedReason()];
    }

    /** @return list<array<string, mixed>> */
    public static function list(string $orgId): array
    {
        $rows = DB::table('providers as p')->where('p.org_id', $orgId)->orderBy('p.created_at')->orderBy('p.id')
            ->selectRaw('p.*, (SELECT count(*) FROM mailboxes m WHERE m.provider_id = p.id) AS mailbox_count,
                         (SELECT count(*) FROM domains d WHERE d.provider_id = p.id) AS domain_count')
            ->get();

        return $rows->map(function ($row) {
            $p = Registry::normalize($row);
            $p['mailbox_count'] = (int) $p['mailbox_count'];
            $p['domain_count'] = (int) $p['domain_count'];

            return self::publicProvider($p);
        })->all();
    }

    /** @return array<string, mixed> */
    public static function get(string $orgId, string $id): array
    {
        return self::publicProvider(Registry::load($id, $orgId));
    }

    /**
     * Keeps exactly one default provider per organization. `true` moves the default here, `false` clears it here.
     * A new enabled provider with no explicit choice becomes the default when the organization has none yet.
     */
    private static function applyDefault(string $orgId, string $id, ?bool $want, bool $isNew): void
    {
        if ($want === null) {
            if (! $isNew || DB::table('providers')->where('org_id', $orgId)->where('is_default', true)->exists()) {
                return;
            }
            if (! DB::table('providers')->where('id', $id)->where('enabled', true)->exists()) {
                return;
            }
            $want = true;
        }
        if ($want) {
            // The old default is cleared first: MySQL checks the one-default-per-organization key per statement.
            DB::transaction(function () use ($orgId, $id) {
                DB::table('providers')->where('org_id', $orgId)->where('is_default', true)->where('id', '<>', $id)->update(['is_default' => false]);
                DB::table('providers')->where('id', $id)->where('org_id', $orgId)->update(['is_default' => true]);
            });

            return;
        }
        DB::table('providers')->where('id', $id)->where('org_id', $orgId)->update(['is_default' => false]);
    }

    private static function json(array $value): string
    {
        return json_encode($value ?: new stdClass, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function jsonList(array $value): string
    {
        return json_encode(array_values($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param  array<string, mixed>  $in  validated body (camelCase keys, see ProviderController::rules)
     * @return array<string, mixed>
     */
    public static function create(Actor $actor, array $in): array
    {
        $cfg = self::validateKindConfig($in['kind'], $in['config'] ?? []);
        if (DB::table('providers')->where('org_id', $actor->orgId)->where('name', $in['name'])->exists()) {
            throw ApiError::conflict('A provider with that name already exists');
        }
        $id = (string) Str::uuid();
        DB::table('providers')->insert([
            'id' => $id, 'org_id' => $actor->orgId, 'name' => $in['name'], 'kind' => $in['kind'], 'config' => self::json($cfg),
            'smtp_host' => $in['smtpHost'] ?? null, 'smtp_port' => $in['smtpPort'] ?? null, 'smtp_security' => $in['smtpSecurity'] ?? null,
            'imap_host' => $in['imapHost'] ?? null, 'imap_port' => $in['imapPort'] ?? null,
            'connect_timeout_ms' => $in['connectTimeoutMs'] ?? 10000, 'auth_timeout_ms' => $in['authTimeoutMs'] ?? 10000,
            'default_daily_limit' => $in['defaultDailyLimit'] ?? 30, 'domain_daily_limit' => $in['domainDailyLimit'] ?? null,
            'max_mailboxes_per_domain' => $in['maxMailboxesPerDomain'] ?? 10,
            'expected_mx' => self::jsonList(array_map('strtolower', $in['expectedMx'] ?? [])),
            'spf_include' => isset($in['spfInclude']) ? strtolower($in['spfInclude']) : null,
            'dkim_selectors' => self::jsonList($in['dkimSelectors'] ?? []),
            'enabled' => $in['enabled'] ?? true,
        ]);
        Audit::log($actor, 'provider.create', ['type' => 'provider', 'id' => $id], ['name' => $in['name'], 'kind' => $in['kind'], 'config' => $cfg]);
        self::applyDefault($actor->orgId, $id, $in['isDefault'] ?? null, true);

        return self::get($actor->orgId, $id);
    }

    /**
     * @param  array<string, mixed>  $in  validated body; only the keys that were sent
     * @return array<string, mixed>
     */
    public static function update(Actor $actor, string $id, array $in): array
    {
        $cur = Registry::load($id, $actor->orgId);
        if (isset($in['kind']) && $in['kind'] !== $cur['kind']) {
            throw ApiError::badRequest('Provider kind cannot be changed; create a new provider instead');
        }
        $cfg = isset($in['config']) ? self::validateKindConfig($cur['kind'], [...$cur['config'], ...$in['config']]) : $cur['config'];
        if (isset($in['name']) && $in['name'] !== $cur['name']
            && DB::table('providers')->where('org_id', $actor->orgId)->where('name', $in['name'])->where('id', '<>', $id)->exists()) {
            throw ApiError::conflict('A provider with that name already exists');
        }

        $set = ['config' => self::json($cfg), 'updated_at' => now()];
        // Sent as null = clear it; not sent = leave it.
        foreach (['smtpHost' => 'smtp_host', 'smtpPort' => 'smtp_port', 'smtpSecurity' => 'smtp_security', 'imapHost' => 'imap_host',
            'imapPort' => 'imap_port', 'domainDailyLimit' => 'domain_daily_limit'] as $key => $col) {
            if (array_key_exists($key, $in)) {
                $set[$col] = $in[$key];
            }
        }
        if (array_key_exists('spfInclude', $in)) {
            $set['spf_include'] = $in['spfInclude'] === null ? null : strtolower($in['spfInclude']);
        }
        // These have no "empty" state: null is the same as not sent.
        foreach (['name' => 'name', 'connectTimeoutMs' => 'connect_timeout_ms', 'authTimeoutMs' => 'auth_timeout_ms',
            'defaultDailyLimit' => 'default_daily_limit', 'maxMailboxesPerDomain' => 'max_mailboxes_per_domain', 'enabled' => 'enabled'] as $key => $col) {
            if (isset($in[$key])) {
                $set[$col] = $in[$key];
            }
        }
        if (isset($in['expectedMx'])) {
            $set['expected_mx'] = self::jsonList(array_map('strtolower', $in['expectedMx']));
        }
        if (isset($in['dkimSelectors'])) {
            $set['dkim_selectors'] = self::jsonList($in['dkimSelectors']);
        }
        DB::table('providers')->where('id', $id)->where('org_id', $actor->orgId)->update($set);
        Audit::log($actor, 'provider.update', ['type' => 'provider', 'id' => $id], [...$in, 'config' => $cfg]);
        self::applyDefault($actor->orgId, $id, $in['isDefault'] ?? null, false);

        return self::get($actor->orgId, $id);
    }

    /**
     * Write-only secret (API token or DB URL). It can be replaced but never read back through the API.
     *
     * @return array{ok: true}
     */
    public static function setSecret(Actor $actor, string $id, string $secret): array
    {
        if (strlen($secret) < 8) {
            throw ApiError::badRequest('Secret looks too short');
        }
        $p = Registry::load($id, $actor->orgId);
        if ($p['kind'] === 'manual') {
            throw ApiError::badRequest('Manual providers have no API secret');
        }
        $kind = $p['kind'] === 'dovecot_sql' ? 'provider_db_url' : 'provider_api_token';
        if ($kind === 'provider_db_url' && ! preg_match('/^postgres(ql)?:\/\//', $secret)) {
            throw ApiError::badRequest('Expected a postgres:// connection URL');
        }
        DB::transaction(function () use ($actor, $p, $id, $kind, $secret) {
            $vault = Vault::fromConfig();
            if (! empty($p['secret_credential_id'])) {
                $vault->replace($p['secret_credential_id'], $secret);
            } else {
                $cred = $vault->store($actor->orgId, $kind, $secret);
                DB::table('providers')->where('id', $id)->update(['secret_credential_id' => $cred, 'updated_at' => now()]);
            }
            Audit::log($actor, 'provider.secret_set', ['type' => 'provider', 'id' => $id], ['rotated' => ! empty($p['secret_credential_id'])]);
        });

        return ['ok' => true];
    }

    /** @return array{ok: bool, message: string, details?: array<string, mixed>} */
    public static function health(Actor $actor, string $id): array
    {
        $res = Registry::adapterFor(Registry::load($id, $actor->orgId))->healthCheck();
        DB::table('providers')->where('id', $id)->update([
            'last_health_at' => now(), 'last_health_ok' => $res['ok'], 'last_health_message' => mb_substr($res['message'], 0, 500),
        ]);

        return $res;
    }

    public static function delete(Actor $actor, string $id): void
    {
        $p = Registry::load($id, $actor->orgId);
        if (DB::table('mailboxes')->where('provider_id', $id)->exists() || DB::table('domains')->where('provider_id', $id)->exists()) {
            throw ApiError::conflict('Provider still has domains or mailboxes; disable it instead');
        }
        DB::table('providers')->where('id', $id)->delete();
        Audit::log($actor, 'provider.delete', ['type' => 'provider', 'id' => $id], ['name' => $p['name']]);
    }
}
