import { afterAll, beforeAll, describe, expect, it } from 'vitest';
import fs from 'node:fs';
import type { FastifyInstance } from 'fastify';
import pg from 'pg';
import { buildApp } from '../src/app.js';
import { closePool, one, q } from '../src/db/pool.js';
import type { ImapProbeInput, ImapProbeResult } from '../src/lib/imapProbe.js';
import { storeSecret } from '../src/lib/vault.js';
import { DovecotSqlAdapter } from '../src/providers/dovecotSql.js';
import { overrideAdapterFactory } from '../src/providers/registry.js';
import { closeQueues } from '../src/queue/queues.js';
import { _setImapProber, _setProbeOverrides } from '../src/services/mailboxes.js';
import { createProvider, setProviderSecret } from '../src/services/providers.js';
import { utcDays } from '../src/services/volume.js';
import { actorFor, getPool, makeUser, resetDb, startSmtpServer } from './helpers.js';

/**
 * The three mailbox features over HTTP: the IMAP sign-in result of a mailbox test, sending volume per day, and
 * forwarding. The mail server's database is the scratch database mailserver_test (real Postgres, real schema).
 */
const MAIL_DB = process.env.MAILSERVER_TEST_DB_URL!;
const PASSWORD = 'S3cret-mailbox-pass';
const DOMAIN = 'features.example';

let app: FastifyInstance;
let orgId: string;
let smtp: Awaited<ReturnType<typeof startSmtpServer>>;
let mailDb: pg.Pool;
let own: string; let manual: string; let down: string;
const box: Record<string, string> = {};
const headers: Record<string, { cookie: string; 'x-csrf-token': string }> = {};

async function login(role: string) {
  const res = await app.inject({ method: 'POST', url: '/api/auth/login', payload: { email: `${role}@example.com`, password: 'correct-horse-battery' } });
  headers[role] = { cookie: `mi_session=${res.cookies.find((c) => c.name === 'mi_session')!.value}`, 'x-csrf-token': res.json().csrfToken };
}
async function addMailbox(local: string, providerId: string, domainId: string, imap: { host: string; port: number } | null, domain = DOMAIN) {
  const cred = await storeSecret(getPool(), orgId, 'smtp_password', PASSWORD);
  const m = await one<{ id: string }>(
    `INSERT INTO mailboxes (org_id, domain_id, provider_id, email, local_part, status, sending_status, auth_status, smtp_host, smtp_port, smtp_security, smtp_username, credential_id, imap_host, imap_port, daily_limit)
     VALUES ($1,$2,$3,$4::text,$5,'active','enabled','ok','127.0.0.1',$6,'starttls',$4::text,$7,$8,$9,5) RETURNING id`,
    [orgId, domainId, providerId, `${local}@${domain}`, local, smtp.port, cred, imap?.host ?? null, imap?.port ?? null]);
  box[local] = m!.id;
}
const row = (id: string) => one(`SELECT * FROM mailboxes WHERE id=$1`, [id]);
const alias = async (source: string) => (await mailDb.query(`SELECT destination, active FROM mail_aliases WHERE source=$1`, [source])).rows[0] ?? null;
const auditActions = async () => (await q(`SELECT action, metadata FROM audit_logs WHERE action LIKE 'mailbox.forwarding%' ORDER BY id`)).map((r) => [r.action, r.metadata]);

beforeAll(async () => {
  if (!/_test(\?|$)/.test(MAIL_DB)) throw new Error(`Refusing to drop mail tables in non-test database: ${MAIL_DB}`);
  mailDb = new pg.Pool({ connectionString: MAIL_DB, max: 2 });
  await mailDb.query('DROP TABLE IF EXISTS mail_send_counters; DROP TABLE IF EXISTS mail_transport_state; DROP TABLE IF EXISTS mail_aliases; DROP TABLE IF EXISTS mail_users; DROP TABLE IF EXISTS mail_domains;');
  await mailDb.query(fs.readFileSync(new URL('../../../docs/mailserver/mailserver-schema.sql', import.meta.url), 'utf8'));

  orgId = await resetDb();
  for (const role of ['owner', 'admin', 'operator', 'viewer'] as const) await makeUser(orgId, role);
  smtp = await startSmtpServer({ users: Object.fromEntries(['anna', 'ben', 'cara', 'dora', 'eve'].map((l) => [`${l}@${DOMAIN}`, PASSWORD])) });
  _setProbeOverrides({ allowInvalidCerts: true });
  const a = actorFor(orgId);
  const base = { smtpHost: '127.0.0.1', smtpPort: smtp.port, smtpSecurity: 'starttls' as const, config: {} };
  own = (await createProvider(a, { ...base, name: 'Own server', kind: 'dovecot_sql', connectTimeoutMs: 4000, authTimeoutMs: 5000 })).id;
  await setProviderSecret(a, own, MAIL_DB);
  manual = (await createProvider(a, { ...base, name: 'Elsewhere', kind: 'manual' })).id;
  down = (await createProvider(a, { ...base, name: 'Own server that is down', kind: 'dovecot_sql' })).id;
  await setProviderSecret(a, down, 'postgres://nobody:nothing@127.0.0.1:1/none');
  const d = (await one<{ id: string }>(`INSERT INTO domains (org_id, name) VALUES ($1,$2) RETURNING id`, [orgId, DOMAIN]))!.id;
  const d2 = (await one<{ id: string }>(`INSERT INTO domains (org_id, name) VALUES ($1,'other.example') RETURNING id`, [orgId]))!.id;
  await addMailbox('anna', own, d, { host: 'imap.features.example', port: 993 });
  await addMailbox('ben', own, d, { host: 'imap.features.example', port: 143 });
  await addMailbox('cara', manual, d, null);
  await addMailbox('dora', down, d, null);
  await addMailbox('eve', own, d2, null, 'other.example');

  app = await buildApp({ logger: false });
  for (const role of ['owner', 'admin', 'operator', 'viewer']) await login(role);
});
afterAll(async () => {
  _setImapProber(null); _setProbeOverrides({});
  await app.close(); await smtp.close(); await mailDb.end(); await closeQueues(); await closePool();
});

describe('IMAP sign-in result of the mailbox test', () => {
  const ok: ImapProbeResult = { connected: true, tls: 'implicit', auth: 'ok', stageFailed: null, error: null, durationMs: 12 };
  const test = (id: string) => app.inject({ method: 'POST', url: `/api/mailboxes/${id}/test`, headers: headers.operator });

  it('adds the imap key to the test result and stores it on the mailbox', async () => {
    const seen: ImapProbeInput[] = [];
    _setImapProber(async (i) => { seen.push(i); return ok; });
    const r = await test(box.anna);
    expect(r.statusCode).toBe(200);
    expect(r.json()).toMatchObject({ connected: true, tls: 'starttls_ok', auth: 'ok', imap: ok });
    expect(r.body).not.toContain(PASSWORD);
    // Username = the SMTP username; timeouts come from the mail server row; TLS is not forced outside production.
    expect(seen).toHaveLength(1);
    expect(seen[0]).toMatchObject({ host: 'imap.features.example', port: 993, username: `anna@${DOMAIN}`, password: PASSWORD, connectTimeoutMs: 4000, authTimeoutMs: 5000, requireTls: false });
    const m = await row(box.anna);
    expect(m).toMatchObject({ imap_status: 'ok', last_imap_error: null, auth_status: 'ok', status: 'active' });
    expect(m.last_imap_test_at).toBeInstanceOf(Date);
  });

  it('a failed IMAP sign-in is information only: status, sending and the SMTP result do not change', async () => {
    _setImapProber(async () => ({ connected: true, tls: 'implicit', auth: 'failed', stageFailed: 'auth', error: `Sign-in failed: ${'x'.repeat(3000)}`, durationMs: 40 }));
    const r = await test(box.anna);
    expect(r.statusCode).toBe(200);
    expect(r.json()).toMatchObject({ auth: 'ok', imap: { auth: 'failed', stageFailed: 'auth' } });
    const m = await row(box.anna);
    expect(m).toMatchObject({ imap_status: 'failed', status: 'active', sending_status: 'enabled', auth_status: 'ok', last_error: null });
    expect(m.last_imap_error).toHaveLength(2000);

    // TLS required but missing: the password was not sent; stored as failed with the reason.
    _setImapProber(async () => ({ connected: true, tls: 'none', auth: 'not_attempted', stageFailed: 'tls', error: 'The server does not offer STARTTLS.', durationMs: 5 }));
    expect((await test(box.ben)).json().imap).toMatchObject({ auth: 'not_attempted', stageFailed: 'tls' });
    expect(await row(box.ben)).toMatchObject({ imap_status: 'failed', last_imap_error: 'The server does not offer STARTTLS.', status: 'active', auth_status: 'ok' });
  });

  it('an exception in the IMAP check becomes a failed result without the password, never an error', async () => {
    _setImapProber(async () => { throw new Error(`socket exploded near ${PASSWORD}`); });
    const r = await test(box.anna);
    expect(r.statusCode).toBe(200);
    expect(r.json().imap).toMatchObject({ connected: false, auth: 'not_attempted', stageFailed: 'connect' });
    expect(r.body).not.toContain(PASSWORD);
    expect((await row(box.anna)).last_imap_error).toBe('socket exploded near ***');
  });

  it('returns imap: null for a mailbox without an IMAP host and does not call the check', async () => {
    let calls = 0;
    _setImapProber(async () => { calls++; return ok; });
    const r = await test(box.cara);
    expect(r.statusCode).toBe(200);
    expect(r.json().imap).toBeNull();
    expect(calls).toBe(0);
    expect(await row(box.cara)).toMatchObject({ imap_status: 'unknown', last_imap_test_at: null, last_imap_error: null });
  });

  it('shows the new fields in the list, the detail and at the end of the CSV export', async () => {
    _setImapProber(async () => ok);
    await test(box.anna);
    const list = (await app.inject({ method: 'GET', url: '/api/mailboxes?search=anna', headers: headers.viewer })).json();
    expect(list.items[0]).toMatchObject({ imap_status: 'ok', last_imap_error: null, forward_to: null });
    expect(list.items[0].last_imap_test_at).toBeTruthy();
    const show = (await app.inject({ method: 'GET', url: `/api/mailboxes/${box.cara}`, headers: headers.viewer })).json();
    expect(show).toMatchObject({ imap_status: 'unknown', last_imap_test_at: null, last_imap_error: null, forward_to: null });
    const csv = (await app.inject({ method: 'GET', url: '/api/mailboxes/export.csv', headers: headers.viewer })).body;
    expect(csv.split('\n')[0]).toMatch(/,created_at,forward_to,imap_status$/);
    expect(csv).toMatch(new RegExp(`^anna@${DOMAIN.replace('.', '\\.')},.*,,ok$`, 'm'));
  });
});

describe('sending volume', () => {
  const days14 = utcDays(14);
  const today = days14[13]; const yesterday = days14[12];
  const get = (url: string, role = 'viewer') => app.inject({ method: 'GET', url, headers: headers[role] });

  beforeAll(async () => {
    await mailDb.query(`INSERT INTO mail_send_counters (email, day, sent) VALUES
      ($1, $3::date, 4), ($1, $4::date, 5), ($1, $3::date - 20, 9), ($1, $3::date - 40, 7), ($2, $4::date, 2), ('stranger@elsewhere.example', $3::date, 99)`,
      [`anna@${DOMAIN}`, `ben@${DOMAIN}`, today, yesterday]);
  });

  it('gives the full series for one mailbox, oldest first, zeros filled, ending today', async () => {
    const r = await get(`/api/mailboxes/${box.anna}/volume`);
    expect(r.statusCode).toBe(200);
    const b = r.json();
    expect(b).toMatchObject({ available: true, reason: null, dailyLimit: 5 });
    expect(b.days.map((d: any) => d.day)).toEqual(days14);
    expect(b.days.map((d: any) => d.sent)).toEqual([0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 5, 4]);
    expect((await get(`/api/mailboxes/${box.anna}/volume?days=1`)).json().days).toEqual([{ day: today, sent: 4 }]);
    const long = (await get(`/api/mailboxes/${box.anna}/volume?days=90`)).json().days;
    expect(long).toHaveLength(90);
    expect(long.reduce((n: number, d: any) => n + d.sent, 0)).toBe(4 + 5 + 9 + 7);
    for (const bad of ['0', '91', 'abc']) expect((await get(`/api/mailboxes/${box.anna}/volume?days=${bad}`)).statusCode, bad).toBe(400);
    expect((await get(`/api/mailboxes/00000000-0000-4000-8000-000000000000/volume`)).statusCode).toBe(404);
    expect((await app.inject({ method: 'GET', url: `/api/mailboxes/${box.anna}/volume` })).statusCode).toBe(401);
  });

  it('says so when counts are not available or the mail server cannot be reached, and never shows fake zeros', async () => {
    const none = await get(`/api/mailboxes/${box.cara}/volume`);
    expect(none.statusCode).toBe(200);
    expect(none.json()).toEqual({ available: false, reason: 'Sending counts are not available for this mailbox.', dailyLimit: 5, days: [] });
    const unreachable = await get(`/api/mailboxes/${box.dora}/volume`);
    expect(unreachable.statusCode).toBe(200);
    expect(unreachable.json()).toEqual({ available: false, reason: 'The mail server could not be reached.', dailyLimit: 5, days: [] });
  });

  it('lists mailboxes by day with one mail server query per mail server', async () => {
    let calls = 0;
    const restore = overrideAdapterFactory('dovecot_sql', (ctx) => {
      const real = new DovecotSqlAdapter(ctx);
      const history = real.mailboxSendingHistory.bind(real);
      real.mailboxSendingHistory = async (emails, days) => { calls++; return history(emails, days); };
      return real;
    });
    try {
      const r = await get('/api/volume');
      expect(r.statusCode).toBe(200);
      const b = r.json();
      expect(b).toMatchObject({ total: 5, page: 1, pageSize: 50 });
      expect(b.days).toEqual(utcDays(7));
      expect(b.items.map((i: any) => i.email)).toEqual([`anna@${DOMAIN}`, `ben@${DOMAIN}`, `cara@${DOMAIN}`, `dora@${DOMAIN}`, 'eve@other.example']);
      expect(Object.keys(b.items[0]).sort()).toEqual(['available', 'counts', 'daily_limit', 'domain_name', 'email', 'id', 'total']);
      expect(b.items[0]).toEqual({ id: box.anna, email: `anna@${DOMAIN}`, domain_name: DOMAIN, daily_limit: 5, available: true, counts: [0, 0, 0, 0, 0, 5, 4], total: 9 });
      expect(b.items[1]).toMatchObject({ available: true, counts: [0, 0, 0, 0, 0, 2, 0], total: 2 });
      expect(b.items[2]).toMatchObject({ available: false, counts: null, total: null }); // not our own mail server
      expect(b.items[3]).toMatchObject({ available: false, counts: null, total: null }); // mail server down
      expect(b.items[4]).toMatchObject({ available: true, counts: [0, 0, 0, 0, 0, 0, 0], total: 0 });
      expect(calls).toBe(2); // the reachable server once for its three mailboxes, the unreachable one once
    } finally { restore(); }
  });

  it('supports the day switch, search, domain filter and paging of the mailbox list', async () => {
    const thirty = (await get('/api/volume?days=30&search=ANNA')).json();
    expect(thirty.days).toHaveLength(30);
    expect(thirty.total).toBe(1);
    expect(thirty.items[0].total).toBe(4 + 5 + 9);
    expect((await get('/api/volume?days=14')).json().days).toEqual(days14);
    const other = await one<{ id: string }>(`SELECT id FROM domains WHERE name='other.example'`);
    expect((await get(`/api/volume?domainId=${other!.id}`)).json().items.map((i: any) => i.email)).toEqual(['eve@other.example']);
    expect((await get('/api/volume?search=&domainId=')).json().total).toBe(5);
    const page2 = (await get('/api/volume?page=2&pageSize=2')).json();
    expect(page2).toMatchObject({ total: 5, page: 2, pageSize: 2 });
    expect(page2.items.map((i: any) => i.email)).toEqual([`cara@${DOMAIN}`, `dora@${DOMAIN}`]);
    for (const bad of ['8', '90', '0']) expect((await get(`/api/volume?days=${bad}`)).statusCode, bad).toBe(400);
    expect((await app.inject({ method: 'GET', url: '/api/volume' })).statusCode).toBe(401);
  });
});

describe('forwarding', () => {
  const put = (id: string, forwardTo: unknown, role = 'admin') => app.inject({ method: 'PUT', url: `/api/mailboxes/${id}/forwarding`, headers: headers[role], payload: { forwardTo } });
  const bulk = (payload: Record<string, unknown>, role = 'admin') => app.inject({ method: 'POST', url: '/api/mailboxes/forwarding', headers: headers[role], payload });

  it('is for admins and owners only', async () => {
    for (const role of ['viewer', 'operator']) {
      expect((await put(box.anna, 'x@outside.example', role)).statusCode, role).toBe(403);
      expect((await bulk({ ids: [box.anna], forwardTo: 'x@outside.example' }, role)).statusCode, role).toBe(403);
    }
    expect(await alias(`anna@${DOMAIN}`)).toBeNull();
  });

  it('writes the mail server first (the mailbox keeps its copy), then saves and audits', async () => {
    const r = await put(box.anna, '  Archive@Outside.Example ');
    expect(r.statusCode).toBe(200);
    expect(r.json()).toMatchObject({ id: box.anna, email: `anna@${DOMAIN}`, forward_to: 'archive@outside.example' });
    expect(r.json()).not.toHaveProperty('credential_id');
    expect(await alias(`anna@${DOMAIN}`)).toEqual({ destination: `anna@${DOMAIN}, archive@outside.example`, active: true });
    // Changing the address replaces it; there is still exactly one row.
    expect((await put(box.anna, 'second@outside.example', 'owner')).json().forward_to).toBe('second@outside.example');
    expect(await alias(`anna@${DOMAIN}`)).toEqual({ destination: `anna@${DOMAIN}, second@outside.example`, active: true });
    expect(await auditActions()).toEqual([
      ['mailbox.forwarding_set', { forwardTo: 'archive@outside.example' }],
      ['mailbox.forwarding_set', { forwardTo: 'second@outside.example' }],
    ]);
  });

  it('refuses bad addresses, the own address, chains and mailboxes on other mail servers', async () => {
    const bad = async (id: string, v: unknown, re: RegExp) => {
      const r = await put(id, v);
      expect(r.statusCode, String(v)).toBe(400);
      expect(r.json()).toMatchObject({ error: expect.any(String), message: expect.stringMatching(re) });
    };
    await bad(box.ben, 'not an address', /valid email/);
    await bad(box.ben, 'a@b.example, evil@outside.example', /valid email/); // must not be able to add a second target
    await bad(box.ben, `${'a'.repeat(250)}@outside.example`, /./);
    await bad(box.ben, 42, /./);
    await bad(box.ben, ` BEN@${DOMAIN} `, /own address/);
    await bad(box.ben, `anna@${DOMAIN}`, /forwards its own mail/); // anna forwards already: no chains
    await bad(box.cara, 'x@outside.example', /^Forwarding is not available for this mailbox\.$/);
    expect((await put('00000000-0000-4000-8000-000000000000', 'x@outside.example')).statusCode).toBe(404);
    expect((await app.inject({ method: 'PUT', url: `/api/mailboxes/${box.ben}/forwarding`, headers: headers.admin, payload: {} })).statusCode).toBe(400);
    expect((await row(box.ben)).forward_to).toBeNull();
    expect(await alias(`ben@${DOMAIN}`)).toBeNull();
    // A mailbox of ours that does not forward is a fine target.
    expect((await put(box.ben, `eve@other.example`)).statusCode).toBe(200);
    expect((await put(box.ben, null)).statusCode).toBe(200);
  });

  it('saves nothing when the mail server cannot be written', async () => {
    const r = await put(box.dora, 'x@outside.example');
    expect(r.statusCode).toBe(502);
    expect(r.json()).toMatchObject({ error: 'provider_error', message: expect.any(String) });
    expect((await row(box.dora)).forward_to).toBeNull();
    expect((await q(`SELECT 1 FROM audit_logs WHERE target_id=$1 AND action LIKE 'mailbox.forwarding%'`, [box.dora]))).toHaveLength(0);
  });

  it('never touches a forwarding rule that was written on the mail server by hand', async () => {
    await mailDb.query(`INSERT INTO mail_aliases (source, destination) VALUES ($1, 'boss@outside.example')`, [`eve@other.example`]);
    for (const v of ['x@outside.example', null]) {
      const r = await put(box.eve, v);
      expect(r.statusCode).toBe(422);
      expect(r.json().message).toMatch(/already has its own forwarding rule/);
    }
    expect(await alias('eve@other.example')).toEqual({ destination: 'boss@outside.example', active: true });
    expect((await row(box.eve)).forward_to).toBeNull();
    // Once that rule is switched off, the panel may use the row.
    await mailDb.query(`UPDATE mail_aliases SET active=false WHERE source='eve@other.example'`);
    expect((await put(box.eve, 'x@outside.example')).statusCode).toBe(200);
    expect(await alias('eve@other.example')).toEqual({ destination: 'eve@other.example, x@outside.example', active: true });
    expect((await put(box.eve, null)).statusCode).toBe(200);
  });

  it('turning it off flips the row to inactive (nothing is deleted) and clears the address', async () => {
    const r = await put(box.anna, null);
    expect(r.statusCode).toBe(200);
    expect(r.json().forward_to).toBeNull();
    expect(await alias(`anna@${DOMAIN}`)).toEqual({ destination: `anna@${DOMAIN}, second@outside.example`, active: false });
    expect((await auditActions()).at(-1)).toEqual(['mailbox.forwarding_cleared', {}]);
    // An empty address means off as well; turning off twice is fine.
    expect((await put(box.anna, '  ')).json().forward_to).toBeNull();
  });

  it('bulk: each mailbox on its own, failures listed, the rest carry on', async () => {
    const before = (await q(`SELECT count(*)::int AS n FROM audit_logs WHERE action = 'mailbox.forwarding_set'`))[0].n;
    const missing = '00000000-0000-4000-8000-000000000000';
    const r = await bulk({ ids: [box.anna, box.ben, box.cara, box.dora, missing, box.anna], forwardTo: 'Team@Outside.Example' });
    expect(r.statusCode).toBe(200);
    const b = r.json();
    expect(b.updated).toBe(2);
    expect(b.failed).toHaveLength(3);
    expect(b.failed[0]).toEqual({ id: box.cara, email: `cara@${DOMAIN}`, error: 'Forwarding is not available for this mailbox.' });
    expect(b.failed[1]).toMatchObject({ id: box.dora, email: `dora@${DOMAIN}`, error: expect.any(String) });
    expect(b.failed[2]).toEqual({ id: missing, email: '', error: 'Mailbox not found' });
    for (const l of ['anna', 'ben']) {
      expect((await row(box[l])).forward_to).toBe('team@outside.example');
      expect(await alias(`${l}@${DOMAIN}`)).toEqual({ destination: `${l}@${DOMAIN}, team@outside.example`, active: true });
    }
    expect((await q(`SELECT count(*)::int AS n FROM audit_logs WHERE action = 'mailbox.forwarding_set'`))[0].n).toBe(before + 2);

    const off = await bulk({ ids: [box.anna, box.ben], forwardTo: null });
    expect(off.json()).toEqual({ updated: 2, failed: [] });
    expect((await alias(`ben@${DOMAIN}`)).active).toBe(false);
    expect((await row(box.ben)).forward_to).toBeNull();

    expect((await bulk({ ids: [], forwardTo: null })).statusCode).toBe(400);
    expect((await bulk({ ids: [box.anna], forwardTo: 'nope' })).statusCode).toBe(400);
    expect((await bulk({ ids: Array.from({ length: 501 }, () => missing), forwardTo: null })).statusCode).toBe(400);
  });
});
