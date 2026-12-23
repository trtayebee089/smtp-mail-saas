import pg from 'pg';
import bcrypt from 'bcryptjs';
import { NotSupportedError, ProviderError } from '../lib/errors.js';
import type { AdapterContext, CreateMailboxRequest, ProviderAdapter, RemoteDomain, RemoteMailbox } from './types.js';

/**
 * Self-hosted Postfix + Dovecot provider (the audit's recommended own-infrastructure path).
 * Mailboxes are Dovecot virtual users stored in a Postgres database that both Postfix and Dovecot read
 * (schema in docs/mailserver/mailserver-schema.sql). Provisioning = idempotent INSERT ... ON CONFLICT.
 *
 * config: { usersTable?: "mail_users", domainsTable?: "mail_domains", passwordScheme?: "BLF-CRYPT", quotaMb?: number }
 * secret: the mail-server database URL, kept in the vault.
 *
 * This adapter is PostgreSQL only (the Fastify API is the Postgres stack). The mail server itself can also read
 * MySQL (MAILDB_DRIVER=mysql); the Laravel adapter writes either engine.
 * The mailbox's daily sending limit (mail_users.daily_limit) is enforced by the mail server at submission.
 *
 * Verify the hash format on the real server once with: doveadm pw -t '{BLF-CRYPT}$2y$...' -p '<password>'
 */

const IDENT = /^[a-z_][a-z0-9_]{0,62}$/;
const pools = new Map<string, pg.Pool>();

export function dovecotPasswordHash(password: string, scheme = 'BLF-CRYPT'): string {
  if (scheme !== 'BLF-CRYPT') throw new NotSupportedError(`Password scheme ${scheme} is not supported by this adapter (use BLF-CRYPT)`);
  // Dovecot's BLF-CRYPT expects the $2y$ prefix; bcryptjs emits the algorithmically identical $2b$.
  return `{BLF-CRYPT}${bcrypt.hashSync(password, 12).replace(/^\$2[ab]\$/, '$2y$')}`;
}

export class DovecotSqlAdapter implements ProviderAdapter {
  readonly kind = 'dovecot_sql' as const;
  readonly capabilities = {
    createMailbox: true, lookupMailbox: true, listMailboxes: true, listDomains: true,
    asyncCreation: false, returnsPasswords: false,
  };
  constructor(private ctx: AdapterContext) {}

  private get usersTable() { return this.ident(this.ctx.provider.config?.usersTable ?? 'mail_users'); }
  private get domainsTable() { return this.ident(this.ctx.provider.config?.domainsTable ?? 'mail_domains'); }
  private ident(name: string) {
    if (!IDENT.test(name)) throw new NotSupportedError(`Invalid table name "${name}"`);
    return `"${name}"`;
  }

  createBlockedReason(): string | null {
    if (!this.ctx.provider.secret_credential_id) return 'Mail-server database URL is not configured for this provider.';
    if (!this.ctx.provider.smtp_host || !this.ctx.provider.smtp_port) return 'Provider SMTP host/port are not configured.';
    return null;
  }

  private async pool(): Promise<pg.Pool> {
    const key = this.ctx.provider.id;
    let p = pools.get(key);
    if (!p) {
      const url = await this.ctx.getSecret();
      if (!url) throw new NotSupportedError('Mail-server database URL is not configured');
      p = new pg.Pool({ connectionString: url, max: 3, connectionTimeoutMillis: 8000 });
      pools.set(key, p);
    }
    return p;
  }

  private async run<T extends pg.QueryResultRow>(sql: string, params: unknown[] = []): Promise<T[]> {
    try {
      return (await (await this.pool()).query<T>(sql, params)).rows;
    } catch (e) {
      if (e instanceof ProviderError) throw e;
      const code = (e as any).code as string | undefined;
      // Schema errors (undefined table/column) are permanent; connectivity is temporary.
      const permanent = !!code && /^(42|22|23)/.test(code);
      throw new ProviderError(`Mail-server DB error: ${(e as Error).message}`, permanent);
    }
  }

  private toRemote(row: { email: string; active: boolean }): RemoteMailbox {
    const p = this.ctx.provider;
    return {
      externalId: row.email, email: row.email, state: row.active ? 'active' : 'inactive', rawStatus: row.active ? 'active' : 'inactive',
      username: row.email,
      smtp: p.smtp_host && p.smtp_port ? { host: p.smtp_host, port: p.smtp_port, security: p.smtp_security ?? 'starttls' } : undefined,
      imap: p.imap_host && p.imap_port ? { host: p.imap_host, port: p.imap_port } : undefined,
    };
  }

  async healthCheck() {
    if (!this.ctx.provider.secret_credential_id) return { ok: false, message: 'Mail-server database URL not configured' };
    try {
      const [r] = await this.run<{ users: number; domains: number }>(
        `SELECT (SELECT count(*) FROM ${this.usersTable})::int AS users, (SELECT count(*) FROM ${this.domainsTable})::int AS domains`,
      );
      return { ok: true, message: `Connected to mail-server DB: ${r.users} users, ${r.domains} domains.`, details: r };
    } catch (e) {
      return { ok: false, message: (e as Error).message };
    }
  }

  async lookupMailbox(email: string) {
    const rows = await this.run<{ email: string; active: boolean }>(`SELECT email, active FROM ${this.usersTable} WHERE email = $1`, [email.toLowerCase()]);
    return rows[0] ? this.toRemote(rows[0]) : null;
  }

  /** null/undefined = no limit given; otherwise a whole number from 0 (0 = the mailbox may not send). */
  private checkDailyLimit(limit: number | null | undefined): number | null {
    if (limit == null) return null;
    if (!Number.isInteger(limit) || limit < 0) throw new ProviderError('The daily sending limit must be a whole number, 0 or more', true);
    return limit;
  }

  async createMailbox(req: CreateMailboxRequest & { dailyLimit?: number | null }): Promise<RemoteMailbox> {
    const blocked = this.createBlockedReason();
    if (blocked) throw new NotSupportedError(blocked);
    const email = req.email.toLowerCase();
    const domain = email.split('@')[1];
    const hash = dovecotPasswordHash(req.password, this.ctx.provider.config?.passwordScheme ?? 'BLF-CRYPT');
    const quota = Number(this.ctx.provider.config?.quotaMb ?? 1024);
    // The mailbox's daily sending limit, enforced by the mail server at submission. Absent = leave as is.
    const limit = this.checkDailyLimit(req.dailyLimit);
    const pool = await this.pool();
    const client = await pool.connect();
    try {
      await client.query('BEGIN');
      // The panel owns the domain → sending IP pool; an empty pool here never clears one already set.
      const pool = this.checkTransports(req.domainTransports ?? []);
      await client.query(`INSERT INTO ${this.domainsTable} (domain, transport, transports) VALUES ($1, $2, $3)
         ON CONFLICT (domain) DO UPDATE SET
           transport = COALESCE(EXCLUDED.transport, ${this.domainsTable}.transport),
           transports = CASE WHEN cardinality(EXCLUDED.transports) > 0 THEN EXCLUDED.transports ELSE ${this.domainsTable}.transports END`,
        [domain, pool[0] ?? null, pool]);
      // ON CONFLICT: a retry never duplicates and never overwrites an existing user's password (only a given limit
      // is refreshed). The daily_limit column is only named when a limit is given, so a mail database that has not
      // had the schema upgrade yet keeps working until the panel starts sending limits.
      if (limit === null) {
        await client.query(
          `INSERT INTO ${this.usersTable} (email, domain, password_hash, quota_mb, active) VALUES ($1,$2,$3,$4,true)
           ON CONFLICT (email) DO NOTHING`,
          [email, domain, hash, quota],
        );
      } else {
        await client.query(
          `INSERT INTO ${this.usersTable} (email, domain, password_hash, quota_mb, active, daily_limit) VALUES ($1,$2,$3,$4,true,$5)
           ON CONFLICT (email) DO UPDATE SET daily_limit = EXCLUDED.daily_limit`,
          [email, domain, hash, quota, limit],
        );
      }
      const { rows } = await client.query(`SELECT email, active FROM ${this.usersTable} WHERE email=$1`, [email]);
      await client.query('COMMIT');
      return this.toRemote(rows[0]);
    } catch (e) {
      await client.query('ROLLBACK').catch(() => undefined);
      const code = (e as any).code as string | undefined;
      throw new ProviderError(`Mail-server DB error: ${(e as Error).message}`, !!code && /^(42|22|23)/.test(code));
    } finally {
      client.release();
    }
  }

  private checkTransports(transports: string[]) {
    if (transports.length > 4) throw new ProviderError('A domain can use at most 4 sending IPs', true);
    for (const t of transports) if (!/^[a-z][a-z0-9_-]{0,19}$/.test(t)) throw new ProviderError(`Invalid transport name "${t}"`, true);
    return transports;
  }

  /** `transport` (the first of the pool) is kept in step for mail servers still running the single-IP lookup. */
  async setDomainTransports(domain: string, transports: string[]) {
    const pool = this.checkTransports(transports);
    await this.run(`UPDATE ${this.domainsTable} SET transport=$2, transports=$3 WHERE domain=$1`, [domain.toLowerCase(), pool[0] ?? null, pool]);
  }

  async setTransportPaused(transport: string, paused: boolean) {
    this.checkTransports([transport]);
    await this.run(`INSERT INTO mail_transport_state (transport, paused, changed_at) VALUES ($1, $2, now())
                    ON CONFLICT (transport) DO UPDATE SET paused = EXCLUDED.paused, changed_at = now()`, [transport, paused]);
  }

  /**
   * Set (or clear with null) the mailbox's daily sending limit that the mail server enforces at submission.
   * 0 = the mailbox may not send; null = no limit set (the server counts the mail but does not limit it).
   */
  async setMailboxDailyLimit(email: string, limit: number | null) {
    await this.run(`UPDATE ${this.usersTable} SET daily_limit=$2 WHERE email=$1`, [email.toLowerCase(), this.checkDailyLimit(limit)]);
  }

  /** What the mail server counted for this mailbox on the current UTC day, and the limit it enforces. */
  async mailboxSendingToday(email: string): Promise<{ sentToday: number; dailyLimit: number | null } | null> {
    const [r] = await this.run<{ daily_limit: number | null; sent: number | null }>(
      `SELECT u.daily_limit, (SELECT c.sent FROM mail_send_counters c WHERE c.email = u.email AND c.day = (now() AT TIME ZONE 'UTC')::date) AS sent
       FROM ${this.usersTable} u WHERE u.email = $1`, [email.toLowerCase()]);
    return r ? { sentToday: r.sent ?? 0, dailyLimit: r.daily_limit } : null;
  }

  /**
   * Recipients the mail server accepted from these mailboxes per UTC day, for the last `days` days including today.
   * One query for all of them. Only days with a count have a row; the caller fills the rest with zero.
   */
  async mailboxSendingHistory(emails: string[], days: number): Promise<Array<{ email: string; day: string; sent: number }>> {
    if (!Number.isInteger(days) || days < 1 || days > 366) throw new ProviderError('The number of days must be between 1 and 366', true);
    const wanted = [...new Set(emails.map((e) => e.toLowerCase()))];
    if (!wanted.length) return [];
    return this.run<{ email: string; day: string; sent: number }>(
      `SELECT lower(email) AS email, to_char(day, 'YYYY-MM-DD') AS day, sent FROM mail_send_counters
       WHERE email = ANY($1::text[]) AND day > (now() AT TIME ZONE 'UTC')::date - $2::int AND day <= (now() AT TIME ZONE 'UTC')::date
       ORDER BY email, day`, [wanted, days]);
  }

  /**
   * Forward a copy of every incoming message of this mailbox to one other address (null = stop forwarding).
   * The alias lists the mailbox itself first, so the mailbox always keeps its own copy.
   * An active alias that somebody wrote by hand (one that does not deliver to the mailbox itself) is never touched.
   * Stopping flips the row to inactive: the panel's database role has no DELETE.
   */
  async setMailboxForward(email: string, forwardTo: string | null) {
    const source = email.toLowerCase();
    const target = forwardTo === null ? null : forwardTo.trim().toLowerCase();
    // The destination column is a comma-separated list, so the address must not be able to add entries to it.
    if (target !== null && (target.length > 254 || !/^[a-z0-9._%+-]+@[a-z0-9-]+(\.[a-z0-9-]+)+$/.test(target))) {
      throw new ProviderError('The forwarding address is not a valid email address', true);
    }
    if (target === source) throw new ProviderError('A mailbox cannot forward to itself', true);
    const pool = await this.pool().catch((e) => { throw e instanceof ProviderError ? e : new ProviderError(`Mail-server DB error: ${(e as Error).message}`); });
    let client: pg.PoolClient;
    try { client = await pool.connect(); } catch (e) { throw new ProviderError(`Mail-server DB error: ${(e as Error).message}`); }
    try {
      await client.query('BEGIN');
      const { rows } = await client.query<{ destination: string; active: boolean }>(
        `SELECT destination, active FROM mail_aliases WHERE source = $1 FOR UPDATE`, [source]);
      const cur = rows[0];
      if (cur?.active && !cur.destination.toLowerCase().split(',').map((d) => d.trim()).includes(source)) {
        throw new ProviderError('The mail server already has its own forwarding rule for this address. It was not changed.', true);
      }
      if (target === null) {
        await client.query(`UPDATE mail_aliases SET active = false WHERE source = $1`, [source]);
      } else {
        await client.query(
          `INSERT INTO mail_aliases (source, destination, active) VALUES ($1, $2, true)
           ON CONFLICT (source) DO UPDATE SET destination = EXCLUDED.destination, active = true`, [source, `${source}, ${target}`]);
      }
      await client.query('COMMIT');
    } catch (e) {
      await client.query('ROLLBACK').catch(() => undefined);
      if (e instanceof ProviderError) throw e;
      const code = (e as any).code as string | undefined;
      throw new ProviderError(`Mail-server DB error: ${(e as Error).message}`, !!code && /^(42|22|23)/.test(code));
    } finally {
      client.release();
    }
  }

  async listMailboxes() {
    const rows = await this.run<{ email: string; active: boolean }>(`SELECT email, active FROM ${this.usersTable} ORDER BY email`);
    return rows.map((r) => this.toRemote(r));
  }

  async listDomains(): Promise<RemoteDomain[]> {
    const rows = await this.run<{ domain: string }>(`SELECT domain FROM ${this.domainsTable} ORDER BY domain`);
    return rows.map((r) => ({ externalId: r.domain, name: r.domain, rawStatus: 'present' }));
  }

  async close() {
    const p = pools.get(this.ctx.provider.id);
    if (p) { pools.delete(this.ctx.provider.id); await p.end(); }
  }
}
