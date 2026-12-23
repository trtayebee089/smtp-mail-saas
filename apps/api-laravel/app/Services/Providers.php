<?php

namespace App\Services;

use App\Providers\Mail\NotSupportedError;
use App\Providers\Mail\Registry;
use App\Support\Actor;
use App\Support\ApiError;
use App\Support\Validation;
use App\Support\Vault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * Mail servers (providers). Port of apps/api/src/services/providers.ts.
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

    /**
     * Read-only import of a provider's existing inventory (e.g. our 300 Maildoso mailboxes).
     * Creates nothing at the provider. `dryRun` returns the per-row plan and writes nothing.
     * By default only mailboxes the provider reports as active are imported: setup-pending, failed, suspended or
     * deletion-scheduled accounts are listed with the reason instead. New mailboxes land as `pending`; pass verify=true
     * to queue SMTP verification. Existing mailboxes are never changed, except that empty first/last names are filled.
     * Passwords are only ever written to the vault; they never appear in the plan, the response or the audit log.
     *
     * @param  array{verify?: bool, dryRun?: bool, includeNotActive?: bool}  $opts
     * @return array<string, mixed>
     */
    public static function syncFromProvider(Actor $actor, string $id, array $opts = []): array
    {
        $p = Registry::load($id, $actor->orgId);
        $adapter = Registry::adapterFor($p);
        if (! $adapter->capabilities()['listMailboxes']) {
            throw new NotSupportedError("{$p['kind']} providers have no remote inventory to sync");
        }
        $remoteDomains = $adapter->listDomains();
        $remoteMailboxes = $adapter->listMailboxes();
        $includeNotActive = ! empty($opts['includeNotActive']);

        $existingDomains = DB::table('domains')->where('org_id', $actor->orgId)->pluck('id', 'name')->all();
        $existingMb = DB::table('mailboxes as m')->join('providers as pr', 'pr.id', '=', 'm.provider_id')->where('m.org_id', $actor->orgId)
            ->get(['m.id', 'm.email', 'm.provider_id', 'pr.name as provider_name', 'm.first_name', 'm.last_name'])->keyBy(fn ($m) => strtolower($m->email));

        $rows = [];
        $seen = [];
        $byEmail = [];
        foreach ($remoteMailboxes as $mb) {
            $email = strtolower((string) $mb['email']);
            $byEmail[$email] = $mb;
            $domain = explode('@', $email)[1] ?? '';
            $name = implode(' ', array_filter([$mb['firstName'] ?? null, $mb['lastName'] ?? null])) ?: null;
            $rawStatus = $mb['rawStatus'] ?? null;
            $row = [
                'email' => $email, 'domain' => $domain, 'remoteStatus' => $rawStatus,
                'smtp' => ! empty($mb['smtp']) ? "{$mb['smtp']['host']}:{$mb['smtp']['port']}" : null, 'name' => $name, 'action' => 'create', 'reason' => null,
            ];
            $ex = $existingMb[$email] ?? null;
            if (isset($seen[$email])) {
                [$row['action'], $row['reason']] = ['skip', 'Listed twice by the provider'];
            } elseif (! Validation::validateDomain($domain)['ok']) {
                [$row['action'], $row['reason']] = ['skip', 'Invalid domain'];
            } elseif ($ex) {
                $row['action'] = 'existing';
                $row['reason'] = $ex->provider_id === $p['id'] ? 'Already in the inventory; left unchanged' : "Already in the inventory under {$ex->provider_name}; left unchanged";
            } elseif (! $includeNotActive && ($mb['state'] ?? null) !== 'active') {
                [$row['action'], $row['reason']] = ['skip', 'Not active at the provider ('.($rawStatus ?? 'unknown').')'];
            } elseif (empty($mb['password'])) {
                [$row['action'], $row['reason']] = ['skip', 'The provider returned no password'];
            } elseif (empty($mb['smtp'])) {
                [$row['action'], $row['reason']] = ['skip', 'The provider returned no SMTP host'];
            }
            $seen[$email] = true;
            $rows[] = $row;
        }

        $perDomain = [];
        foreach ($rows as $r) {
            if ($r['action'] === 'create') {
                $perDomain[$r['domain']] = ($perDomain[$r['domain']] ?? 0) + 1;
            }
        }
        $remoteByName = [];
        foreach ($remoteDomains as $d) {
            $remoteByName[$d['name']] ??= $d;
        }
        $domainRows = [];
        $domainNames = array_unique([...array_column($remoteDomains, 'name'), ...array_column(array_filter($rows, fn ($r) => $r['action'] === 'create'), 'domain')]);
        foreach ($domainNames as $raw) {
            $v = Validation::validateDomain($raw);
            $remote = $remoteByName[$raw] ?? null;
            if (! $v['ok']) {
                $domainRows[] = ['name' => $raw, 'action' => 'skip', 'remoteStatus' => $remote['rawStatus'] ?? null, 'mailboxes' => 0, 'reason' => 'Invalid domain'];

                continue;
            }
            $domainRows[] = [
                'name' => $v['domain'], 'action' => isset($existingDomains[$v['domain']]) ? 'existing' : 'create',
                'remoteStatus' => $remote['rawStatus'] ?? null, 'mailboxes' => $perDomain[$v['domain']] ?? 0, 'reason' => null,
            ];
        }

        $count = fn (array $list, string $a) => count(array_filter($list, fn ($r) => $r['action'] === $a));
        $summary = [
            'remoteDomains' => count($remoteDomains), 'remoteMailboxes' => count($remoteMailboxes),
            'domainsCreated' => $count($domainRows, 'create'), 'domainsExisting' => $count($domainRows, 'existing'),
            'mailboxesCreated' => $count($rows, 'create'), 'mailboxesExisting' => $count($rows, 'existing'), 'mailboxesSkipped' => $count($rows, 'skip'),
            'namesFilled' => 0,
        ];
        $order = ['create' => 0, 'skip' => 1, 'existing' => 2];
        $sorted = function (array $rows) use ($order): array {
            usort($rows, fn ($a, $b) => $order[$a['action']] <=> $order[$b['action']] ?: strcmp($a['email'], $b['email']));

            return array_slice($rows, 0, 5000);
        };
        if (! empty($opts['dryRun'])) {
            return ['dryRun' => true, ...$summary, 'mailboxes' => $sorted($rows), 'domains' => $domainRows, 'verifyBatch' => null];
        }

        $created = [];
        DB::transaction(function () use ($actor, $p, $id, $includeNotActive, $remoteByName, $existingDomains, $existingMb, $byEmail, &$rows, &$domainRows, &$summary, &$created) {
            $domainIds = $existingDomains;
            foreach ($domainRows as &$d) {
                if ($d['action'] !== 'create') {
                    continue;
                }
                $remote = $remoteByName[$d['name']] ?? null;
                $cap = max((int) $p['max_mailboxes_per_domain'], (int) ($remote['accountsLimit'] ?? 0), $d['mailboxes']);
                $present = DB::table('domains')->where('org_id', $actor->orgId)->where('name', $d['name'])->value('id');
                if ($present) {                                    // added concurrently since the plan was built
                    $d['action'] = 'existing';
                    $summary['domainsCreated']--;
                    $summary['domainsExisting']++;
                    $domainIds[$d['name']] = $present;

                    continue;
                }
                $domainId = (string) Str::uuid();
                DB::table('domains')->insert([
                    'id' => $domainId, 'org_id' => $actor->orgId, 'name' => $d['name'], 'provider_id' => $p['id'], 'external_id' => $remote['externalId'] ?? null,
                    'mailbox_capacity' => $cap, 'notes' => $remote ? "Synced from {$p['name']}; remote status {$remote['rawStatus']}" : "Synced from {$p['name']}",
                ]);
                $domainIds[$d['name']] = $domainId;
            }
            unset($d);
            $vault = Vault::fromConfig();
            foreach ($rows as &$r) {
                $mb = $byEmail[$r['email']];
                if ($r['action'] === 'existing') {
                    $ex = $existingMb[$r['email']] ?? null;
                    if ($ex && $ex->provider_id === $p['id'] && ((! $ex->first_name && ! empty($mb['firstName'])) || (! $ex->last_name && ! empty($mb['lastName'])))) {
                        // Only a missing name is filled; a name already there is never replaced.
                        foreach (['first_name' => $mb['firstName'] ?? null, 'last_name' => $mb['lastName'] ?? null] as $col => $value) {
                            if ($value !== null) {
                                DB::table('mailboxes')->where('id', $ex->id)->whereNull($col)->update([$col => $value]);
                            }
                        }
                        $summary['namesFilled']++;
                    }

                    continue;
                }
                if ($r['action'] !== 'create') {
                    continue;
                }
                $domainId = $domainIds[$r['domain']] ?? null;
                if (! $domainId) {
                    [$r['action'], $r['reason']] = ['skip', 'Domain not imported'];
                    $summary['mailboxesCreated']--;
                    $summary['mailboxesSkipped']++;

                    continue;
                }
                if (DB::table('mailboxes')->where('org_id', $actor->orgId)->where('email', $r['email'])->exists()) {
                    [$r['action'], $r['reason']] = ['existing', 'Added concurrently; left unchanged'];
                    $summary['mailboxesCreated']--;
                    $summary['mailboxesExisting']++;

                    continue;
                }
                $mailboxId = (string) Str::uuid();
                DB::table('mailboxes')->insert([
                    'id' => $mailboxId, 'org_id' => $actor->orgId, 'domain_id' => $domainId, 'provider_id' => $p['id'], 'email' => $r['email'],
                    'local_part' => explode('@', $r['email'])[0], 'external_id' => $mb['externalId'] ?? null,
                    'first_name' => $mb['firstName'] ?? null, 'last_name' => $mb['lastName'] ?? null,
                    'smtp_host' => $mb['smtp']['host'], 'smtp_port' => $mb['smtp']['port'], 'smtp_security' => $mb['smtp']['security'],
                    'smtp_username' => $mb['username'] ?? $r['email'], 'imap_host' => $mb['imap']['host'] ?? null, 'imap_port' => $mb['imap']['port'] ?? null,
                    'daily_limit' => $p['default_daily_limit'], 'status' => 'pending',
                ]);
                $cred = $vault->store($actor->orgId, 'smtp_password', $mb['password']);
                DB::table('mailboxes')->where('id', $mailboxId)->update(['credential_id' => $cred]);
                $created[] = $mailboxId;
            }
            unset($r);
            Audit::log($actor, 'provider.sync', ['type' => 'provider', 'id' => $id], [...$summary, 'includeNotActive' => $includeNotActive]);
        });
        $verify = ! empty($opts['verify']) && $created
            ? Provisioning::requestVerifyBatch($actor, ['mailboxIds' => $created, 'label' => "Verify synced from {$p['name']}"])
            : null;

        return ['dryRun' => false, ...$summary, 'mailboxes' => $sorted($rows), 'domains' => $domainRows, 'verifyBatch' => $verify];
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
