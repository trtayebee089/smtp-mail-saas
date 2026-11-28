import { afterAll, beforeEach, describe, expect, it } from 'vitest';
import { closePool, one, q } from '../src/db/pool.js';
import { reveal } from '../src/lib/vault.js';
import { MaildosoAdapter } from '../src/providers/maildoso.js';
import { overrideAdapterFactory } from '../src/providers/registry.js';
import { closeQueues } from '../src/queue/queues.js';
import { createDomain } from '../src/services/domains.js';
import { createProvider, syncFromProvider } from '../src/services/providers.js';
import { actorFor, resetDb } from './helpers.js';

afterAll(async () => { await closeQueues(); await closePool(); });

const PASSWORD = 'Md-S3cret-pa55word!';
const acct = (id: number, email: string, status: string, extra: Record<string, unknown> = {}) => ({
  id, email_account: email, password: PASSWORD, status, domain_id: email.endsWith('alpha.example') ? 11 : 12,
  first_name: 'Ana', last_name: 'Lee', smtp: { smtp_host: 'smtp.maildoso.example', port: 587 }, imap: { imap_host: 'imap.maildoso.example', port: 993 }, ...extra,
});

/** Fake Maildoso REST API shaped like the OpenAPI spec (lookup pages with {items, meta}, domains as a plain array). */
function fakeMaildoso(accounts: any[]) {
  const calls: string[] = [];
  const f = (async (url: string, init: RequestInit) => {
    const u = new URL(url);
    calls.push(`${init.method} ${u.pathname}`);
    expect((init.headers as Record<string, string>).Authorization).toBe('Bearer pat_test');
    expect(init.method).toBe('GET'); // a sync must never write at the provider
    const json = (body: unknown) => new Response(JSON.stringify(body), { status: 200, headers: { 'content-type': 'application/json' } });
    if (u.pathname === '/v1/user/domains') return json([
      { id: 11, domain_name: 'alpha.example', domain_status: 'active', accounts_limit: 10, linked_accounts: 3 },
      { id: 12, domain_name: 'beta.example', domain_status: 'active', accounts_limit: 10, linked_accounts: 2 },
    ]);
    if (u.pathname === '/v1/user/accounts-lookup') {
      const off = Number(u.searchParams.get('offset')); const lim = Number(u.searchParams.get('limit'));
      return json({ items: accounts.slice(off, off + lim), meta: { total: accounts.length } });
    }
    return new Response('{"detail":"Not Found"}', { status: 404 });
  }) as unknown as typeof fetch;
  return { f, calls };
}

describe('Maildoso inventory sync', () => {
  let orgId: string;
  let restore: (() => void) | undefined;
  let api: ReturnType<typeof fakeMaildoso>;
  beforeEach(async () => {
    orgId = await resetDb();
    restore?.();
    api = fakeMaildoso([
      acct(1, 'ana@alpha.example', 'active'),
      acct(2, 'ben@alpha.example', 'active', { first_name: 'Ben', last_name: null }),
      acct(3, 'cara@alpha.example', 'setup_processing'),
      acct(4, 'dan@beta.example', 'deletion_scheduled'),
      acct(5, 'eve@beta.example', 'active', { password: undefined }),
      acct(6, 'old@beta.example', 'active', { first_name: 'Olga', last_name: 'Old' }),
    ]);
    restore = overrideAdapterFactory('maildoso', (ctx) => new MaildosoAdapter({ ...ctx, getSecret: async () => 'pat_test', fetchImpl: api.f }));
  });

  async function setup() {
    const a = actorFor(orgId);
    const p = await createProvider(a, { name: 'Maildoso', kind: 'maildoso', config: { baseUrl: 'https://api.maildoso.example' }, maxMailboxesPerDomain: 10 });
    // One mailbox already in the inventory (e.g. from an earlier CSV import), without names.
    const d = await createDomain(a, { name: 'beta.example', providerId: p.id });
    await q(`INSERT INTO mailboxes (org_id, domain_id, provider_id, email, local_part, status) VALUES ($1,$2,$3,'old@beta.example','old','active')`, [orgId, d.id, p.id]);
    return { a, p };
  }

  it('previews without writing anything, with a reason for every skipped account and no passwords', async () => {
    const { a, p } = await setup();
    const before = await one(`SELECT (SELECT count(*) FROM mailboxes) AS m, (SELECT count(*) FROM domains) AS d, (SELECT count(*) FROM credentials) AS c`);
    const r = await syncFromProvider(a, p.id, { dryRun: true });
    expect(r.dryRun).toBe(true);
    expect(r).toMatchObject({ remoteMailboxes: 6, remoteDomains: 2, mailboxesCreated: 2, mailboxesExisting: 1, mailboxesSkipped: 3, domainsCreated: 1, domainsExisting: 1 });
    const by = Object.fromEntries(r.mailboxes.map((m) => [m.email, m]));
    expect(by['ana@alpha.example']).toMatchObject({ action: 'create', name: 'Ana Lee', smtp: 'smtp.maildoso.example:587', remoteStatus: 'active' });
    expect(by['cara@alpha.example']).toMatchObject({ action: 'skip', reason: 'Not active at the provider (setup_processing)' });
    expect(by['dan@beta.example']).toMatchObject({ action: 'skip', reason: 'Not active at the provider (deletion_scheduled)' });
    expect(by['eve@beta.example']).toMatchObject({ action: 'skip', reason: 'The provider returned no password' });
    expect(by['old@beta.example']).toMatchObject({ action: 'existing' });
    expect(r.mailboxes.map((m) => m.action)).toEqual(['create', 'create', 'skip', 'skip', 'skip', 'existing']);
    expect(JSON.stringify(r)).not.toContain(PASSWORD);
    expect(await one(`SELECT (SELECT count(*) FROM mailboxes) AS m, (SELECT count(*) FROM domains) AS d, (SELECT count(*) FROM credentials) AS c`)).toEqual(before);
    expect(api.calls.every((c) => c.startsWith('GET '))).toBe(true);
  });

  it('imports only active accounts with names, stores passwords encrypted, fills missing names, and is idempotent', async () => {
    const { a, p } = await setup();
    const r = await syncFromProvider(a, p.id, {});
    expect(r).toMatchObject({ dryRun: false, mailboxesCreated: 2, mailboxesExisting: 1, mailboxesSkipped: 3, domainsCreated: 1, namesFilled: 1 });
    const rows = await q(`SELECT email, first_name, last_name, status, smtp_host, smtp_port, smtp_security, smtp_username, external_id, credential_id FROM mailboxes ORDER BY email`);
    expect(rows.map((m) => m.email)).toEqual(['ana@alpha.example', 'ben@alpha.example', 'old@beta.example']);
    const ana = rows[0];
    expect(ana).toMatchObject({ first_name: 'Ana', last_name: 'Lee', status: 'pending', smtp_host: 'smtp.maildoso.example', smtp_port: 587, smtp_security: 'starttls', smtp_username: 'ana@alpha.example', external_id: '1' });
    expect(rows[1]).toMatchObject({ first_name: 'Ben', last_name: null });
    expect(rows[2]).toMatchObject({ first_name: 'Olga', last_name: 'Old', status: 'active' }); // names filled, nothing else touched
    expect(await reveal((await import('../src/db/pool.js')).getPool(), ana.credential_id)).toBe(PASSWORD);
    const plain = await one(`SELECT count(*)::int AS n FROM credentials WHERE position(convert_to($1, 'UTF8') in ciphertext) > 0`, [PASSWORD]);
    expect(plain!.n).toBe(0);
    const logs = await q(`SELECT metadata::text AS d FROM audit_logs WHERE action='provider.sync'`);
    expect(logs).toHaveLength(1);
    expect(logs[0].d).not.toContain(PASSWORD);
    expect(JSON.stringify(r)).not.toContain(PASSWORD);

    const again = await syncFromProvider(a, p.id, {});
    expect(again).toMatchObject({ mailboxesCreated: 0, mailboxesExisting: 3, domainsCreated: 0, namesFilled: 0 });
  });

  it('includes setup-pending and other non-active accounts only when asked', async () => {
    const { a, p } = await setup();
    const r = await syncFromProvider(a, p.id, { dryRun: true, includeNotActive: true });
    expect(r.mailboxes.filter((m) => m.action === 'create').map((m) => m.email).sort()).toEqual(['ana@alpha.example', 'ben@alpha.example', 'cara@alpha.example', 'dan@beta.example']);
  });
});
