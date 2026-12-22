<?php

namespace App\Providers\Mail;

use Closure;
use PDO;
use PDOException;
use Throwable;

/**
 * Own mail server (Postfix + Dovecot): creates virtual users in the mail server's own database.
 * Port of apps/api/src/providers/dovecotSql.ts. That database is still PostgreSQL (schema in
 * docs/mailserver/mailserver-schema.sql), so this adapter talks to it through pdo_pgsql; moving it to MySQL is
 * decision D4 of the migration plan and comes later.
 *
 * Passwords are stored as Dovecot `{BLF-CRYPT}$2y$…` hashes. PHP's bcrypt already emits the `$2y$` prefix.
 */
final class DovecotSqlAdapter implements ProviderAdapter
{
    private const IDENT = '/^[a-z_][a-z0-9_]{0,62}$/';

    private const TRANSPORT = '/^[a-z][a-z0-9_-]{0,19}$/';

    private ?PDO $pdo = null;

    /**
     * @param  array<string, mixed>  $provider  normalised providers row (Registry::normalize)
     * @param  Closure(): ?string  $getSecret
     */
    public function __construct(private readonly array $provider, private readonly Closure $getSecret) {}

    public static function passwordHash(string $password, string $scheme = 'BLF-CRYPT'): string
    {
        if ($scheme !== 'BLF-CRYPT') {
            throw new NotSupportedError("Password scheme $scheme is not supported by this adapter (use BLF-CRYPT)");
        }

        return '{BLF-CRYPT}'.password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
    }

    public function kind(): string
    {
        return 'dovecot_sql';
    }

    public function capabilities(): array
    {
        return [
            'createMailbox' => true, 'lookupMailbox' => true, 'listMailboxes' => true, 'listDomains' => true,
            'asyncCreation' => false, 'returnsPasswords' => false,
        ];
    }

    private function ident(string $name): string
    {
        if (! preg_match(self::IDENT, $name)) {
            throw new NotSupportedError("Invalid table name \"$name\"");
        }

        return '"'.$name.'"';
    }

    private function usersTable(): string
    {
        return $this->ident((string) ($this->provider['config']['usersTable'] ?? 'mail_users'));
    }

    private function domainsTable(): string
    {
        return $this->ident((string) ($this->provider['config']['domainsTable'] ?? 'mail_domains'));
    }

    public function createBlockedReason(): ?string
    {
        if (empty($this->provider['secret_credential_id'])) {
            return 'Mail-server database URL is not configured for this provider.';
        }
        if (empty($this->provider['smtp_host']) || empty($this->provider['smtp_port'])) {
            return 'Provider SMTP host/port are not configured.';
        }

        return null;
    }

    /** postgres://user:pass@host:port/db?sslmode=require → a PDO connection. The URL is never put in an error. */
    private function pdo(): PDO
    {
        if ($this->pdo) {
            return $this->pdo;
        }
        $url = ($this->getSecret)();
        if (! $url) {
            throw new NotSupportedError('Mail-server database URL is not configured');
        }
        $p = parse_url($url);
        if (! $p || ! in_array($p['scheme'] ?? '', ['postgres', 'postgresql'], true) || empty($p['host']) || empty($p['path'])) {
            throw new NotSupportedError('Mail-server database URL is not a valid postgres:// URL');
        }
        parse_str($p['query'] ?? '', $query);
        $dsn = 'pgsql:host='.$p['host'].';port='.($p['port'] ?? 5432).';dbname='.rawurldecode(ltrim($p['path'], '/'));
        if (! empty($query['sslmode']) && preg_match('/^[a-z-]+$/', (string) $query['sslmode'])) {
            $dsn .= ';sslmode='.$query['sslmode'];
        }
        try {
            $this->pdo = new PDO($dsn, rawurldecode($p['user'] ?? ''), rawurldecode($p['pass'] ?? ''), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 8,
            ]);
        } catch (PDOException $e) {
            throw self::dbError($e);
        }

        return $this->pdo;
    }

    /** Schema errors (undefined table/column, bad data) are permanent; connectivity is temporary. */
    private static function dbError(Throwable $e): ProviderError
    {
        $code = $e instanceof PDOException ? (string) ($e->errorInfo[0] ?? $e->getCode()) : '';

        return new ProviderError('Mail-server DB error: '.$e->getMessage(), (bool) preg_match('/^(42|22|23)/', $code));
    }

    /**
     * @param  list<mixed>  $params
     * @return list<array<string, mixed>>
     */
    private function run(string $sql, array $params = []): array
    {
        $pdo = $this->pdo();
        try {
            $stmt = $pdo->prepare($sql);
            foreach (array_values($params) as $i => $v) {
                $stmt->bindValue($i + 1, $v, is_bool($v) ? PDO::PARAM_BOOL : (is_int($v) ? PDO::PARAM_INT : ($v === null ? PDO::PARAM_NULL : PDO::PARAM_STR)));
            }
            $stmt->execute();

            return $stmt->columnCount() > 0 ? $stmt->fetchAll() : [];
        } catch (PDOException $e) {
            throw self::dbError($e);
        }
    }

    /** @param array{email: string, active: bool} $row */
    private function toRemote(array $row): array
    {
        $p = $this->provider;
        $out = [
            'externalId' => $row['email'], 'email' => $row['email'], 'state' => $row['active'] ? 'active' : 'inactive',
            'rawStatus' => $row['active'] ? 'active' : 'inactive', 'username' => $row['email'],
        ];
        if (! empty($p['smtp_host']) && ! empty($p['smtp_port'])) {
            $out['smtp'] = ['host' => $p['smtp_host'], 'port' => (int) $p['smtp_port'], 'security' => $p['smtp_security'] ?? 'starttls'];
        }
        if (! empty($p['imap_host']) && ! empty($p['imap_port'])) {
            $out['imap'] = ['host' => $p['imap_host'], 'port' => (int) $p['imap_port']];
        }

        return $out;
    }

    public function healthCheck(): array
    {
        if (empty($this->provider['secret_credential_id'])) {
            return ['ok' => false, 'message' => 'Mail-server database URL not configured'];
        }
        try {
            $r = $this->run("SELECT (SELECT count(*) FROM {$this->usersTable()})::int AS users, (SELECT count(*) FROM {$this->domainsTable()})::int AS domains")[0];
            $r = ['users' => (int) $r['users'], 'domains' => (int) $r['domains']];

            return ['ok' => true, 'message' => "Connected to mail-server DB: {$r['users']} users, {$r['domains']} domains.", 'details' => $r];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    public function lookupMailbox(string $email): ?array
    {
        $rows = $this->run("SELECT email, active FROM {$this->usersTable()} WHERE email = ?", [strtolower($email)]);

        return $rows ? $this->toRemote($rows[0]) : null;
    }

    /**
     * @param  list<string>  $transports
     * @return list<string>
     */
    private function checkTransports(array $transports): array
    {
        if (count($transports) > 4) {
            throw new ProviderError('A domain can use at most 4 sending IPs', true);
        }
        foreach ($transports as $t) {
            if (! is_string($t) || ! preg_match(self::TRANSPORT, $t)) {
                throw new ProviderError('Invalid transport name "'.(is_string($t) ? $t : '?').'"', true);
            }
        }

        return array_values($transports);
    }

    /** Postgres array literal. Safe only because every name already passed the TRANSPORT pattern. */
    private static function pgArray(array $names): string
    {
        return '{'.implode(',', $names).'}';
    }

    public function createMailbox(array $req): array
    {
        $blocked = $this->createBlockedReason();
        if ($blocked) {
            throw new NotSupportedError($blocked);
        }
        $email = strtolower($req['email']);
        $domain = explode('@', $email)[1] ?? '';
        $hash = self::passwordHash($req['password'], (string) ($this->provider['config']['passwordScheme'] ?? 'BLF-CRYPT'));
        $quota = (int) ($this->provider['config']['quotaMb'] ?? 1024);
        // The panel owns the domain → sending IP pool; an empty pool here never clears one already set.
        $pool = $this->checkTransports($req['domainTransports'] ?? []);
        $pdo = $this->pdo();
        $domains = $this->domainsTable();
        $users = $this->usersTable();
        try {
            $pdo->beginTransaction();
            $this->run("INSERT INTO $domains (domain, transport, transports) VALUES (?, ?, CAST(? AS text[]))
                ON CONFLICT (domain) DO UPDATE SET
                  transport = COALESCE(EXCLUDED.transport, $domains.transport),
                  transports = CASE WHEN cardinality(EXCLUDED.transports) > 0 THEN EXCLUDED.transports ELSE $domains.transports END",
                [$domain, $pool[0] ?? null, self::pgArray($pool)]);
            // ON CONFLICT DO NOTHING: a retry never duplicates and never overwrites an existing user's password.
            $this->run("INSERT INTO $users (email, domain, password_hash, quota_mb, active) VALUES (?, ?, ?, ?, true)
                ON CONFLICT (email) DO NOTHING", [$email, $domain, $hash, $quota]);
            $rows = $this->run("SELECT email, active FROM $users WHERE email = ?", [$email]);
            $pdo->commit();

            return $this->toRemote($rows[0]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e instanceof ProviderError ? $e : self::dbError($e);
        }
    }

    /**
     * Set the domain's fixed pool of sending IPs (Postfix transports). Empty = the server's default IP.
     * `transport` (the first of the pool) is kept in step for mail servers still running the single-IP lookup.
     *
     * @param  list<string>  $transports
     */
    public function setDomainTransports(string $domain, array $transports): void
    {
        $pool = $this->checkTransports($transports);
        $this->run("UPDATE {$this->domainsTable()} SET transport = ?, transports = CAST(? AS text[]) WHERE domain = ?",
            [$pool[0] ?? null, self::pgArray($pool), strtolower($domain)]);
    }

    /** Hold (or release) the mail of every mailbox that leaves through this transport. */
    public function setTransportPaused(string $transport, bool $paused): void
    {
        $this->checkTransports([$transport]);
        $this->run('INSERT INTO mail_transport_state (transport, paused, changed_at) VALUES (?, ?, now())
            ON CONFLICT (transport) DO UPDATE SET paused = EXCLUDED.paused, changed_at = now()', [$transport, $paused]);
    }

    public function listMailboxes(): array
    {
        return array_map(fn ($r) => $this->toRemote($r), $this->run("SELECT email, active FROM {$this->usersTable()} ORDER BY email"));
    }

    public function listDomains(): array
    {
        return array_map(
            fn ($r) => ['externalId' => $r['domain'], 'name' => $r['domain'], 'rawStatus' => 'present'],
            $this->run("SELECT domain FROM {$this->domainsTable()} ORDER BY domain"),
        );
    }
}
