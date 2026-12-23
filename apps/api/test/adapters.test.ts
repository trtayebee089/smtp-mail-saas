import { afterAll, beforeAll, describe, expect, it } from 'vitest';
import pg from 'pg';
import fs from 'node:fs';
import { DovecotSqlAdapter } from '../src/providers/dovecotSql.js';
import { MaildosoAdapter } from '../src/providers/maildoso.js';
import type { ProviderRow } from '../src/providers/types.js';
import { NotSupportedError, ProviderError } from '../src/lib/errors.js';

const baseRow = (over: Partial<ProviderRow>): ProviderRow => ({
  id: 'p1', org_id: 'o1', name: 'x', kind: 'maildoso', config: {}, secret_credential_id: 'cred', smtp_host: 'smtp.mail.example', smtp_port: 587,
  smtp_security: 'starttls', imap_host: null, imap_port: null, connect_timeout_ms: 1000, auth_timeout_ms: 1000, default_daily_limit: 30,
  domain_daily_limit: null, max_mailboxes_per_domain: 10, expected_mx: [], spf_include: null, dkim_selectors: [], enabled: true, is_default: false, ...over,
});

describe('Maildoso adapter (HTTP contract from the published OpenAPI spec)', () => {
  function fakeFetch(handler: (method: string, url: URL, body: any) => { status: number; body: unknown }) {
    const calls: Array<{ method: string; url: string; auth: string | null; body: any }> = [];
    const f = (async (url: string, init: RequestInit) => {
      const body = init.body ? JSON.parse(String(init.body)) : undefined;
      calls.push({ method: init.method!, url, auth: (init.headers as any).Authorization, body });
      const r = handler(init.method!, new URL(url), body);
      return new Response(JSON.stringify(r.body), { status: r.status, headers: { 'Content-Type': 'application/json' } });
    }) as unknown as typeof fetch;
    return { f, calls };
  }
  const make = (config: Record<string, any>, f: typeof fetch) =>
    new MaildosoAdapter({ provider: baseRow({ config }), getSecret: async () => 'pat_test_token', fetchImpl: f });

  it('refuses creation unless base URL is set and allowCreate is explicitly true', async () => {
    const { f, calls } = fakeFetch(() => ({ status: 200, body: {} }));
    expect(make({}, f).createBlockedReason()).toMatch(/base URL/);
    expect(make({ baseUrl: 'https://api.example' }, f).createBlockedReason()).toMatch(/allowCreate=false/);
    await expect(make({ baseUrl: 'https://api.example' }, f).createMailbox({ email: 'a@x.com', firstName: 'A', lastName: 'B', password: 'Abcdefgh1234' }))
      .rejects.toBeInstanceOf(NotSupportedError);
    expect(calls).toHaveLength(0);
  });

  it('looks up with Bearer auth and maps the exact-match account', async () => {
    const { f, calls } = fakeFetch((_m, url) => {
      expect(url.pathname).toBe('/v1/user/accounts-lookup');
      expect(url.searchParams.get('keyword')).toBe('anna@x.com');
      return { status: 200, body: { items: [
        { id: 1, email_account: 'anna@x.com.au', status: 'active' },
        { id: 2, email_account: 'anna@x.com', status: 'active', password: 'pw', smtp: { smtp_host: 'smtp.m.io', port: 587 } },
      ], meta: { total: 2 } } };
    });
    const r = await make({ baseUrl: 'https://api.example/' }, f).lookupMailbox('Anna@x.com');
    expect(r).toMatchObject({ externalId: '2', state: 'active', smtp: { security: 'starttls' }, password: 'pw' });
    expect(calls[0].auth).toBe('Bearer pat_test_token');
  });

  it('adopts an existing account instead of POSTing a duplicate, and POSTs the documented body otherwise', async () => {
    let exists = true;
    const { f, calls } = fakeFetch((m) => {
      if (m === 'GET') return { status: 200, body: { items: exists ? [{ id: 9, email_account: 'b@x.com', status: 'setup_processing' }] : [] } };
      return { status: 202, body: { results: [{ id: 10, email_account: 'c@x.com', status: 'setup_awaiting' }], task_id: 't1' } };
    });
    const a = make({ baseUrl: 'https://api.example', allowCreate: true }, f);
    expect((await a.createMailbox({ email: 'b@x.com', firstName: 'B', lastName: 'B', password: 'Abcdefgh1234' })).state).toBe('pending');
    expect(calls.filter((c) => c.method === 'POST')).toHaveLength(0);
    exists = false;
    const r = await a.createMailbox({ email: 'c@x.com', firstName: 'C', lastName: 'D', password: 'Abcdefgh1234' });
    const post = calls.find((c) => c.method === 'POST')!;
    expect(post.url).toBe('https://api.example/v1/user/accounts');
    expect(post.body).toEqual([{ email_account: 'c@x.com', first_name: 'C', last_name: 'D', password: 'Abcdefgh1234' }]);
    expect(r).toMatchObject({ externalId: '10', state: 'pending', password: 'Abcdefgh1234' });
  });

  it('classifies 4xx as permanent and 5xx/429 as temporary', async () => {
    for (const [status, permanent] of [[400, true], [401, true], [422, true], [429, false], [503, false]] as const) {
      const { f } = fakeFetch(() => ({ status, body: { detail: 'x' } }));
      const err = await make({ baseUrl: 'https://api.example' }, f).lookupMailbox('a@x.com').catch((e) => e);
      expect(err).toBeInstanceOf(ProviderError);
      expect(err.permanent).toBe(permanent);
    }
  });
});

describe('Dovecot SQL adapter (against a real Postgres mail-server schema)', () => {
  const url = process.env.MAILSERVER_TEST_DB_URL!;
  let adapter: DovecotSqlAdapter;
  beforeAll(async () => {
    if (!/_test(\?|$)/.test(url)) throw new Error(`Refusing to drop mail tables in non-test database: ${url}`);
    const c = new pg.Client({ connectionString: url });
    await c.connect();
    await c.query('DROP TABLE IF EXISTS mail_transport_state; DROP TABLE IF EXISTS mail_aliases; DROP TABLE IF EXISTS mail_users; DROP TABLE IF EXISTS mail_domains;');
    await c.query(fs.readFileSync(new URL('../../../docs/mailserver/mailserver-schema.sql', import.meta.url), 'utf8'));
    await c.end();
    adapter = new DovecotSqlAdapter({ provider: baseRow({ id: 'dov1', kind: 'dovecot_sql' }), getSecret: async () => url });
  });
  afterAll(async () => { await adapter.close(); });

  it('creates idempotently and never overwrites an existing password', async () => {
    const r1 = await adapter.createMailbox({ email: 'Ops@Own-Infra.example', firstName: 'O', lastName: 'P', password: 'First-Password-1' });
    expect(r1).toMatchObject({ email: 'ops@own-infra.example', state: 'active', smtp: { host: 'smtp.mail.example', port: 587 } });
    await adapter.createMailbox({ email: 'ops@own-infra.example', firstName: 'O', lastName: 'P', password: 'Second-Password-2' });
    const c = new pg.Client({ connectionString: url });
    await c.connect();
    const { rows } = await c.query(`SELECT email, password_hash FROM mail_users`);
    await c.end();
    expect(rows).toHaveLength(1);
    expect(rows[0].password_hash).toMatch(/^\{BLF-CRYPT\}\$2y\$/);
    const bcrypt = (await import('bcryptjs')).default;
    expect(bcrypt.compareSync('First-Password-1', rows[0].password_hash.slice(11).replace('$2y$', '$2b$'))).toBe(true);
    expect((await adapter.healthCheck()).message).toMatch(/1 users, 1 domains/);
    expect(await adapter.lookupMailbox('nobody@own-infra.example')).toBeNull();
  });

  it('writes the domain sending IP, never clears it with null, and moves it on request', async () => {
    const c = new pg.Client({ connectionString: url });
    await c.connect();
    const t = async (d: string) => (await c.query(`SELECT transport FROM mail_domains WHERE domain=$1`, [d])).rows[0]?.transport;
    const pool = async (d: string) => (await c.query(`SELECT transports FROM mail_domains WHERE domain=$1`, [d])).rows[0]?.transports;
    await adapter.createMailbox({ email: 'a@ip-bound.example', firstName: 'A', lastName: 'B', password: 'Pw-aaaaaaaa-1', domainTransports: ['ip2', 'ip3'] });
    expect(await t('ip-bound.example')).toBe('ip2');
    expect(await pool('ip-bound.example')).toEqual(['ip2', 'ip3']);
    await adapter.createMailbox({ email: 'b@ip-bound.example', firstName: 'B', lastName: 'C', password: 'Pw-bbbbbbbb-1', domainTransports: [] });
    expect(await pool('ip-bound.example')).toEqual(['ip2', 'ip3']);
    await adapter.setDomainTransports('ip-bound.example', ['ip1']);
    expect(await t('ip-bound.example')).toBe('ip1');
    expect(await pool('ip-bound.example')).toEqual(['ip1']);
    await adapter.setDomainTransports('ip-bound.example', []);
    expect(await t('ip-bound.example')).toBeNull();
    expect(await pool('ip-bound.example')).toEqual([]);
    await expect(adapter.setDomainTransports('ip-bound.example', ['bad name'])).rejects.toThrow(/Invalid transport/);
    await expect(adapter.setDomainTransports('ip-bound.example', ['a', 'b', 'c', 'd', 'e'])).rejects.toThrow(/at most 4/);
    const state = async () => (await c.query(`SELECT transport, paused FROM mail_transport_state ORDER BY transport`)).rows;
    await adapter.setTransportPaused('ip1', true);
    expect(await state()).toEqual([{ transport: 'ip1', paused: true }]);
    await adapter.setTransportPaused('ip1', false);
    expect(await state()).toEqual([{ transport: 'ip1', paused: false }]);
    await c.end();
  });

  it('reads the sending history of many mailboxes in one query, lower case, within the day window', async () => {
    const c = new pg.Client({ connectionString: url });
    await c.connect();
    try {
      await c.query(`DELETE FROM mail_send_counters WHERE email LIKE '%@history.example'`);
      await c.query(`INSERT INTO mail_send_counters (email, day, sent) VALUES
        ('a@history.example', (now() AT TIME ZONE 'UTC')::date, 3), ('a@history.example', (now() AT TIME ZONE 'UTC')::date - 6, 2),
        ('a@history.example', (now() AT TIME ZONE 'UTC')::date - 7, 8), ('b@history.example', (now() AT TIME ZONE 'UTC')::date - 1, 5),
        ('c@history.example', (now() AT TIME ZONE 'UTC')::date, 77)`);
      const day = (back: number) => new Date(Date.UTC(new Date().getUTCFullYear(), new Date().getUTCMonth(), new Date().getUTCDate()) - back * 86400_000).toISOString().slice(0, 10);
      // Seven days including today: the row of seven days ago is outside; c was not asked for.
      expect(await adapter.mailboxSendingHistory(['A@History.example', 'b@history.example', 'nobody@history.example'], 7)).toEqual([
        { email: 'a@history.example', day: day(6), sent: 2 }, { email: 'a@history.example', day: day(0), sent: 3 },
        { email: 'b@history.example', day: day(1), sent: 5 },
      ]);
      expect(await adapter.mailboxSendingHistory(['a@history.example'], 1)).toEqual([{ email: 'a@history.example', day: day(0), sent: 3 }]);
      expect(await adapter.mailboxSendingHistory([], 7)).toEqual([]);
      await expect(adapter.mailboxSendingHistory(['a@history.example'], 0)).rejects.toThrow(/number of days/);
    } finally { await c.end(); }
  });

  it('sets and clears forwarding through mail_aliases, keeps the own copy, and leaves hand-written aliases alone', async () => {
    const c = new pg.Client({ connectionString: url });
    await c.connect();
    const alias = async (s: string) => (await c.query(`SELECT destination, active FROM mail_aliases WHERE source=$1`, [s])).rows[0] ?? null;
    try {
      await c.query(`DELETE FROM mail_aliases WHERE source LIKE '%@fwd.example'`);
      await adapter.setMailboxForward('Kim@Fwd.example', ' Archive@Outside.example ');
      expect(await alias('kim@fwd.example')).toEqual({ destination: 'kim@fwd.example, archive@outside.example', active: true });
      await adapter.setMailboxForward('kim@fwd.example', 'other@outside.example'); // replaces, never a second row
      expect(await alias('kim@fwd.example')).toEqual({ destination: 'kim@fwd.example, other@outside.example', active: true });
      await adapter.setMailboxForward('kim@fwd.example', null);
      expect(await alias('kim@fwd.example')).toEqual({ destination: 'kim@fwd.example, other@outside.example', active: false });
      await adapter.setMailboxForward('kim@fwd.example', 'again@outside.example'); // an inactive row is reused
      expect(await alias('kim@fwd.example')).toEqual({ destination: 'kim@fwd.example, again@outside.example', active: true });
      await adapter.setMailboxForward('nobody@fwd.example', null); // nothing to clear: no row is created
      expect(await alias('nobody@fwd.example')).toBeNull();

      // An active alias that does not deliver to the mailbox itself was written by hand: refused, unchanged.
      await c.query(`INSERT INTO mail_aliases (source, destination) VALUES ('lee@fwd.example', 'boss@outside.example')`);
      for (const v of ['x@outside.example', null]) {
        const err = await adapter.setMailboxForward('lee@fwd.example', v).catch((e) => e);
        expect(err).toBeInstanceOf(ProviderError);
        expect(err.permanent).toBe(true);
        expect(err.message).toMatch(/already has its own forwarding rule/);
      }
      expect(await alias('lee@fwd.example')).toEqual({ destination: 'boss@outside.example', active: true });

      // The destination is a comma-separated list: an address may never add entries to it.
      for (const bad of ['a@b.example, evil@outside.example', 'a@b.example\nevil@outside.example', 'no-at-sign', 'kim@fwd.example']) {
        await expect(adapter.setMailboxForward('kim@fwd.example', bad), bad).rejects.toBeInstanceOf(ProviderError);
      }
      expect(await alias('kim@fwd.example')).toEqual({ destination: 'kim@fwd.example, again@outside.example', active: true });
    } finally { await c.end(); }
  });
});
