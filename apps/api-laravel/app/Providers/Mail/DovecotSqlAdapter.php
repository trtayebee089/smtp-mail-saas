<?php

namespace App\Providers\Mail;

use Closure;
use PDO;
use PDOException;
use Throwable;

/**
 * Own mail server (Postfix + Dovecot): creates virtual users in the mail server's own database.
 * Port of apps/api/src/providers/dovecotSql.ts. That database is PostgreSQL (docs/mailserver/mailserver-schema.sql)
 * or MySQL (mailserver-schema.mysql.sql, the mail server then runs with MAILDB_DRIVER=mysql). The engine is taken
 * from the scheme of the provider's secret URL: postgres:// (or postgresql://) or mysql://. Both give the same
 * results; only the SQL dialect differs (upserts, and the sending IP pool is text[] in PostgreSQL, JSON in MySQL).
 *
 * Passwords are stored as Dovecot `{BLF-CRYPT}$2y$…` hashes. PHP's bcrypt already emits the `$2y$` prefix.
 */
final class DovecotSqlAdapter implements ProviderAdapter
{
    private const IDENT = '/^[a-z_][a-z0-9_]{0,62}$/';

    private const TRANSPORT = '/^[a-z][a-z0-9_-]{0,19}$/';

    /** A plain address: no commas, spaces or quotes, because an alias destination is a comma-separated list. */
    private const ADDRESS = '/^[a-z0-9._%+\-]+@[a-z0-9\-]+(\.[a-z0-9\-]+)+$/';

    private ?PDO $pdo = null;

    /** 'pgsql' or 'mysql', known once the secret URL has been read. */
    private string $driver = 'pgsql';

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

        return $name;
    }

    /** Quoted for the engine in use. Call only after pdo(), which reads the engine from the secret URL. */
    private function quoted(string $name): string
    {
        return $this->driver === 'mysql' ? '`'.$name.'`' : '"'.$name.'"';
    }

    private function usersTable(): string
    {
        $name = $this->ident((string) ($this->provider['config']['usersTable'] ?? 'mail_users'));
        $this->pdo();

        return $this->quoted($name);
    }

    private function domainsTable(): string
    {
        $name = $this->ident((string) ($this->provider['config']['domainsTable'] ?? 'mail_domains'));
        $this->pdo();

        return $this->quoted($name);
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

    /**
     * postgres://user:pass@host:port/db?sslmode=require or mysql://user:pass@host:port/db → a PDO connection.
     * The URL is never put in an error.
     */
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
        $scheme = strtolower((string) ($p['scheme'] ?? ''));
        $driver = match ($scheme) {
            'postgres', 'postgresql' => 'pgsql',
            'mysql' => 'mysql',
            default => null,
        };
        $name = rawurldecode(ltrim((string) ($p['path'] ?? ''), '/'));
        // The name goes into a DSN: refuse anything that could add another DSN setting.
        if (! $p || ! $driver || empty($p['host']) || $name === '' || preg_match('/[;=\s]/', $name.$p['host'])) {
            throw new NotSupportedError('Mail-server database URL is not a valid postgres:// or mysql:// URL');
        }
        if (! extension_loaded('pdo_'.$driver)) {
            throw new NotSupportedError("The pdo_$driver PHP extension is needed for a $scheme:// mail-server database");
        }
        parse_str($p['query'] ?? '', $query);
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 8];
        if ($driver === 'mysql') {
            $dsn = 'mysql:host='.$p['host'].';port='.($p['port'] ?? 3306).';dbname='.$name.';charset=utf8mb4';
            // One statement per call, and real prepared statements, as with PostgreSQL.
            $options[PDO::MYSQL_ATTR_MULTI_STATEMENTS] = false;
            $options[PDO::ATTR_EMULATE_PREPARES] = false;
        } else {
            $dsn = 'pgsql:host='.$p['host'].';port='.($p['port'] ?? 5432).';dbname='.$name;
            if (! empty($query['sslmode']) && preg_match('/^[a-z-]+$/', (string) $query['sslmode'])) {
                $dsn .= ';sslmode='.$query['sslmode'];
            }
        }
        try {
            $this->pdo = new PDO($dsn, rawurldecode($p['user'] ?? ''), rawurldecode($p['pass'] ?? ''), $options);
            $this->driver = $driver;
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
            $r = $this->run("SELECT (SELECT count(*) FROM {$this->usersTable()}) AS users, (SELECT count(*) FROM {$this->domainsTable()}) AS domains")[0];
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

    /**
     * The pool as one bound value: a Postgres array literal or a JSON array.
     * Safe only because every name already passed the TRANSPORT pattern.
     */
    private function poolValue(array $names): string
    {
        return $this->driver === 'mysql' ? json_encode(array_values($names)) : '{'.implode(',', $names).'}';
    }

    /** The SQL that turns the bound pool value into the column's type. */
    private function poolCast(): string
    {
        return $this->driver === 'mysql' ? 'CAST(? AS JSON)' : 'CAST(? AS text[])';
    }

    /** null = no limit set by the panel; otherwise a whole number from 0 (0 = the mailbox may not send). */
    private static function checkDailyLimit(mixed $limit): ?int
    {
        if ($limit === null) {
            return null;
        }
        if (! is_int($limit) || $limit < 0) {
            throw new ProviderError('The daily sending limit must be a whole number, 0 or more', true);
        }

        return $limit;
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
        // The mailbox's daily sending limit, enforced by the mail server at submission. Absent = leave as is.
        $limit = self::checkDailyLimit($req['dailyLimit'] ?? null);
        $pdo = $this->pdo();
        $domains = $this->domainsTable();
        $users = $this->usersTable();
        $mysql = $this->driver === 'mysql';
        // The daily_limit column is only named when a limit is given, so a mail database that has not had the
        // schema upgrade yet keeps working until the panel starts sending limits.
        $cols = 'email, domain, password_hash, quota_mb, active'.($limit === null ? '' : ', daily_limit');
        $marks = '?, ?, ?, ?, true'.($limit === null ? '' : ', ?');
        $userParams = $limit === null ? [$email, $domain, $hash, $quota] : [$email, $domain, $hash, $quota, $limit];
        try {
            $pdo->beginTransaction();
            if ($mysql) {
                $this->run("INSERT INTO $domains (domain, transport, transports) VALUES (?, ?, {$this->poolCast()}) AS new
                    ON DUPLICATE KEY UPDATE
                      transport = COALESCE(new.transport, $domains.transport),
                      transports = IF(JSON_LENGTH(new.transports) > 0, new.transports, $domains.transports)",
                    [$domain, $pool[0] ?? null, $this->poolValue($pool)]);
                // A retry never duplicates and never overwrites an existing user's password (only a given limit is refreshed).
                $this->run("INSERT INTO $users ($cols) VALUES ($marks) AS new
                    ON DUPLICATE KEY UPDATE ".($limit === null ? "email = $users.email" : 'daily_limit = new.daily_limit'), $userParams);
            } else {
                $this->run("INSERT INTO $domains (domain, transport, transports) VALUES (?, ?, {$this->poolCast()})
                    ON CONFLICT (domain) DO UPDATE SET
                      transport = COALESCE(EXCLUDED.transport, $domains.transport),
                      transports = CASE WHEN cardinality(EXCLUDED.transports) > 0 THEN EXCLUDED.transports ELSE $domains.transports END",
                    [$domain, $pool[0] ?? null, $this->poolValue($pool)]);
                // ON CONFLICT: a retry never duplicates and never overwrites an existing user's password (only a given limit is refreshed).
                $this->run("INSERT INTO $users ($cols) VALUES ($marks)
                    ON CONFLICT (email) DO ".($limit === null ? 'NOTHING' : 'UPDATE SET daily_limit = EXCLUDED.daily_limit'), $userParams);
            }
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
        $table = $this->domainsTable();
        $this->run("UPDATE $table SET transport = ?, transports = {$this->poolCast()} WHERE domain = ?",
            [$pool[0] ?? null, $this->poolValue($pool), strtolower($domain)]);
    }

    /** Hold (or release) the mail of every mailbox that leaves through this transport. */
    public function setTransportPaused(string $transport, bool $paused): void
    {
        $this->checkTransports([$transport]);
        $this->pdo();
        $this->run($this->driver === 'mysql'
            ? 'INSERT INTO mail_transport_state (transport, paused, changed_at) VALUES (?, ?, now()) AS new
                ON DUPLICATE KEY UPDATE paused = new.paused, changed_at = now()'
            : 'INSERT INTO mail_transport_state (transport, paused, changed_at) VALUES (?, ?, now())
                ON CONFLICT (transport) DO UPDATE SET paused = EXCLUDED.paused, changed_at = now()', [$transport, $paused]);
    }

    /**
     * Set (or clear with null) the mailbox's daily sending limit that the mail server enforces at submission.
     * 0 = the mailbox may not send; null = no limit set (the server counts the mail but does not limit it).
     * Needs the daily_limit column (docs/mailserver: rerun the schema on an older mail database).
     */
    public function setMailboxDailyLimit(string $email, ?int $limit): void
    {
        $limit = self::checkDailyLimit($limit);
        $this->run("UPDATE {$this->usersTable()} SET daily_limit = ? WHERE email = ?", [$limit, strtolower($email)]);
    }

    /**
     * What the mail server has counted for this mailbox on the current UTC day (recipients accepted at
     * submission), and the limit it enforces. null when the mailbox is not on the mail server.
     *
     * @return array{sentToday: int, dailyLimit: ?int}|null
     */
    public function mailboxSendingToday(string $email): ?array
    {
        $today = gmdate('Y-m-d');
        $rows = $this->run("SELECT u.daily_limit, (SELECT c.sent FROM mail_send_counters c WHERE c.email = u.email AND c.day = ?) AS sent
            FROM {$this->usersTable()} u WHERE u.email = ?", [$today, strtolower($email)]);
        if (! $rows) {
            return null;
        }

        return ['sentToday' => (int) ($rows[0]['sent'] ?? 0), 'dailyLimit' => $rows[0]['daily_limit'] === null ? null : (int) $rows[0]['daily_limit']];
    }

    /**
     * What the mail server counted per mailbox and UTC day (recipients accepted at submission) for the last
     * $days days including today. Only days with a counter row come back; one query for all the addresses.
     *
     * @param  list<string>  $emails
     * @return list<array{email: string, day: string, sent: int}>
     */
    public function mailboxSendingHistory(array $emails, int $days): array
    {
        $emails = array_values(array_unique(array_map(fn ($e) => strtolower((string) $e), $emails)));
        if (! $emails) {
            return [];
        }
        if ($days < 1 || $days > 366) {
            throw new ProviderError('The number of days must be between 1 and 366', true);
        }
        $now = time();
        $marks = implode(', ', array_fill(0, count($emails), '?'));
        $rows = $this->run("SELECT email, day, sent FROM mail_send_counters WHERE day >= ? AND day <= ? AND lower(email) IN ($marks) ORDER BY email, day",
            [gmdate('Y-m-d', $now - ($days - 1) * 86400), gmdate('Y-m-d', $now), ...$emails]);

        return array_map(fn ($r) => ['email' => strtolower((string) $r['email']), 'day' => substr((string) $r['day'], 0, 10), 'sent' => (int) $r['sent']], $rows);
    }

    /**
     * Forward a copy of every message that arrives for $email to $forwardTo (null = stop forwarding).
     * The alias keeps the mailbox's own address as its first destination, so the mailbox always keeps its copy.
     * An active alias for this address that does not deliver to the mailbox itself was written by hand: it is
     * left alone and the change is refused. Clearing only switches the row off (the panel's role has no DELETE).
     */
    public function setMailboxForward(string $email, ?string $forwardTo): void
    {
        $email = strtolower(trim($email));
        $forwardTo = $forwardTo === null ? null : strtolower(trim($forwardTo));
        if ($forwardTo !== null && (strlen($forwardTo) > 254 || ! preg_match(self::ADDRESS, $forwardTo))) {
            throw new ProviderError('The forwarding address is not a valid email address', true);
        }
        if ($forwardTo === $email) {
            throw new ProviderError('A mailbox cannot forward to itself', true);
        }
        $pdo = $this->pdo();
        try {
            $pdo->beginTransaction();
            $rows = $this->run('SELECT destination, active FROM mail_aliases WHERE source = ? FOR UPDATE', [$email]);
            if ($rows && $rows[0]['active'] && ! in_array($email, array_map(fn ($d) => strtolower(trim($d)), explode(',', (string) $rows[0]['destination'])), true)) {
                throw new ProviderError('The mail server already has its own forwarding rule for this address. It was not changed.', true);
            }
            if ($forwardTo === null) {
                $this->run('UPDATE mail_aliases SET active = false WHERE source = ?', [$email]);
            } elseif ($this->driver === 'mysql') {
                $this->run('INSERT INTO mail_aliases (source, destination, active) VALUES (?, ?, true) AS new
                    ON DUPLICATE KEY UPDATE destination = new.destination, active = true', [$email, "$email, $forwardTo"]);
            } else {
                $this->run('INSERT INTO mail_aliases (source, destination, active) VALUES (?, ?, true)
                    ON CONFLICT (source) DO UPDATE SET destination = EXCLUDED.destination, active = true', [$email, "$email, $forwardTo"]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e instanceof ProviderError ? $e : self::dbError($e);
        }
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
