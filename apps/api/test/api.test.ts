import { afterAll, beforeAll, describe, expect, it } from 'vitest';
import type { FastifyInstance } from 'fastify';
import { buildApp } from '../src/app.js';
import { closePool } from '../src/db/pool.js';
import { closeQueues } from '../src/queue/queues.js';
import { one } from '../src/db/pool.js';
import { storeSecret } from '../src/lib/vault.js';
import { getPool, makeUser, resetDb } from './helpers.js';

let app: FastifyInstance;
let orgId: string;

/** One session per user for the whole file: the login route allows 10 attempts per minute per IP. */
const sessions = new Map<string, { cookie: string; csrf: string }>();
async function login(email: string, password: string) {
  const cached = sessions.get(email);
  if (cached) return cached;
  const s = await freshLogin(email, password);
  sessions.set(email, s);
  return s;
}
async function freshLogin(email: string, password: string) {
  const res = await app.inject({ method: 'POST', url: '/api/auth/login', payload: { email, password } });
  expect(res.statusCode).toBe(200);
  const cookie = res.cookies.find((c) => c.name === 'mi_session')!;
  expect(cookie.httpOnly).toBe(true);
  expect(cookie.sameSite).toBe('Strict');
  return { cookie: `mi_session=${cookie.value}`, csrf: res.json().csrfToken as string };
}

beforeAll(async () => {
  orgId = await resetDb();
  await makeUser(orgId, 'owner');
  await makeUser(orgId, 'viewer');
  await makeUser(orgId, 'admin');
  app = await buildApp({ logger: false });
});
afterAll(async () => { await app.close(); await closeQueues(); await closePool(); });

describe('HTTP API security', () => {
  it('rejects bad credentials and unauthenticated access', async () => {
    expect((await app.inject({ method: 'POST', url: '/api/auth/login', payload: { email: 'owner@example.com', password: 'nope' } })).statusCode).toBe(401);
    expect((await app.inject({ method: 'GET', url: '/api/domains' })).statusCode).toBe(401);
  });

  it('requires a CSRF token for cookie-authenticated writes', async () => {
    const s = await login('owner@example.com', 'correct-horse-battery');
    const noCsrf = await app.inject({ method: 'POST', url: '/api/domains', headers: { cookie: s.cookie }, payload: { name: 'a-domain.example' } });
    expect(noCsrf.statusCode).toBe(403);
    const ok = await app.inject({ method: 'POST', url: '/api/domains', headers: { cookie: s.cookie, 'x-csrf-token': s.csrf }, payload: { name: 'a-domain.example' } });
    expect(ok.statusCode).toBe(200);
    const dup = await app.inject({ method: 'POST', url: '/api/domains', headers: { cookie: s.cookie, 'x-csrf-token': s.csrf }, payload: { name: 'A-DOMAIN.example.' } });
    expect(dup.statusCode).toBe(409);
  });

  it('enforces roles', async () => {
    const v = await login('viewer@example.com', 'correct-horse-battery');
    expect((await app.inject({ method: 'GET', url: '/api/domains', headers: { cookie: v.cookie } })).statusCode).toBe(200);
    const w = await app.inject({ method: 'POST', url: '/api/domains', headers: { cookie: v.cookie, 'x-csrf-token': v.csrf }, payload: { name: 'b.example' } });
    expect(w.statusCode).toBe(403);
    expect((await app.inject({ method: 'GET', url: '/api/users', headers: { cookie: v.cookie } })).statusCode).toBe(403);
  });

  it('issues API tokens that work as Bearer without CSRF, and stores only their hash', async () => {
    const s = await login('owner@example.com', 'correct-horse-battery');
    const t = await app.inject({ method: 'POST', url: '/api/api-tokens', headers: { cookie: s.cookie, 'x-csrf-token': s.csrf }, payload: { name: 'campaign-tool', role: 'operator' } });
    const token = t.json().token as string;
    expect(token).toMatch(/^mi_/);
    const list = await app.inject({ method: 'GET', url: '/api/api-tokens', headers: { cookie: s.cookie } });
    expect(list.body).not.toContain(token);
    const r = await app.inject({ method: 'POST', url: '/api/domains', headers: { authorization: `Bearer ${token}` }, payload: { name: 'via-token.example' } });
    expect(r.statusCode).toBe(200);
    expect((await app.inject({ method: 'GET', url: '/api/users', headers: { authorization: `Bearer ${token}` } })).statusCode).toBe(403);
  });

  it('imports domains from CSV with validation and duplicate detection', async () => {
    const s = await login('owner@example.com', 'correct-horse-battery');
    const csv = 'Domain,Registrar,Mailbox Capacity\nimport-one.example,Dynadot,10\nIMPORT-ONE.example,,\nnot a domain,,\nimport-two.example,Namecheap,abc\nimport-three.example,,5';
    const r = await app.inject({ method: 'POST', url: '/api/domains/import', headers: { cookie: s.cookie, 'x-csrf-token': s.csrf }, payload: { csv } });
    expect(r.json().summary).toEqual({ total: 5, created: 2, duplicate: 1, invalid: 2 });
  });

  it('never returns provider secrets', async () => {
    const s = await login('owner@example.com', 'correct-horse-battery');
    const h = { cookie: s.cookie, 'x-csrf-token': s.csrf };
    const p = await app.inject({ method: 'POST', url: '/api/providers', headers: h, payload: { name: 'Maildoso', kind: 'maildoso', config: { baseUrl: 'https://api.maildoso.invalid' } } });
    expect(p.statusCode).toBe(200);
    const id = p.json().id;
    await app.inject({ method: 'PUT', url: `/api/providers/${id}/secret`, headers: h, payload: { secret: 'pat_super_secret_value' } });
    const got = await app.inject({ method: 'GET', url: `/api/providers/${id}`, headers: h });
    expect(got.json()).toMatchObject({ has_secret: true, create_blocked_reason: expect.stringMatching(/allowCreate=false/) });
    expect(got.body).not.toContain('pat_super_secret_value');
    const logs = await app.inject({ method: 'GET', url: '/api/audit-logs', headers: h });
    expect(logs.body).not.toContain('pat_super_secret_value');
    expect(logs.json().items.map((i: any) => i.action)).toContain('provider.secret_set');
  });

  it('accepts an SPF include name with an underscore label, and still rejects junk', async () => {
    const s = await login('owner@example.com', 'correct-horse-battery');
    const h = { cookie: s.cookie, 'x-csrf-token': s.csrf };
    const ok = await app.inject({ method: 'POST', url: '/api/providers', headers: h, payload: { name: 'SPF ok', kind: 'manual', spfInclude: '_spf.mail.example.com' } });
    expect(ok.statusCode).toBe(200);
    for (const bad of ['_spf', 'mail._example.com', 'not a host', '_spf._com']) {
      const r = await app.inject({ method: 'POST', url: '/api/providers', headers: h, payload: { name: `SPF ${bad}`, kind: 'manual', spfInclude: bad } });
      expect(r.statusCode, bad).toBe(400);
    }
  });

  it('lets only the owner set up mail providers', async () => {
    const adm = await login('admin@example.com', 'correct-horse-battery');
    const h = { cookie: adm.cookie, 'x-csrf-token': adm.csrf };
    const r = await app.inject({ method: 'POST', url: '/api/providers', headers: h, payload: { name: 'Sneaky', kind: 'manual' } });
    expect(r.statusCode).toBe(403);
    const list = await app.inject({ method: 'GET', url: '/api/providers', headers: h });
    expect(list.statusCode).toBe(200);
    const id = list.json()[0].id;
    expect((await app.inject({ method: 'PATCH', url: `/api/providers/${id}`, headers: h, payload: { isDefault: true } })).statusCode).toBe(403);
    expect((await app.inject({ method: 'PUT', url: `/api/providers/${id}/secret`, headers: h, payload: { secret: 'another_secret_value' } })).statusCode).toBe(403);
  });

  it('reveals one mailbox password to admins only, audited without the value', async () => {
    const own = await login('owner@example.com', 'correct-horse-battery');
    const oh = { cookie: own.cookie, 'x-csrf-token': own.csrf };
    const p = await app.inject({ method: 'POST', url: '/api/providers', headers: oh, payload: { name: 'Manual reveal', kind: 'manual' } });
    const d = await one<{ id: string }>(`INSERT INTO domains (org_id, name) VALUES ($1, 'reveal.example') RETURNING id`, [orgId]);
    const cred = await storeSecret(getPool(), orgId, 'smtp_password', 'S3cret-mailbox-pass');
    const m = await one<{ id: string }>(`INSERT INTO mailboxes (org_id, domain_id, provider_id, email, local_part, status, smtp_host, smtp_port, smtp_security, smtp_username, credential_id)
      VALUES ($1,$2,$3,'anna@reveal.example','anna','active','smtp.reveal.example',587,'starttls','anna@reveal.example',$4) RETURNING id`, [orgId, d!.id, p.json().id, cred]);
    const url = `/api/mailboxes/${m!.id}/reveal-password`;

    const v = await login('viewer@example.com', 'correct-horse-battery');
    expect((await app.inject({ method: 'POST', url, headers: { cookie: v.cookie, 'x-csrf-token': v.csrf } })).statusCode).toBe(403);
    const adm = await login('admin@example.com', 'correct-horse-battery');
    expect((await app.inject({ method: 'POST', url, headers: { cookie: adm.cookie } })).statusCode).toBe(403);
    const r = await app.inject({ method: 'POST', url, headers: { cookie: adm.cookie, 'x-csrf-token': adm.csrf } });
    expect(r.statusCode).toBe(200);
    expect(r.json()).toEqual({ password: 'S3cret-mailbox-pass' });
    expect(r.headers['cache-control']).toContain('no-store');
    const logs = await app.inject({ method: 'GET', url: '/api/audit-logs', headers: oh });
    expect(logs.json().items.map((i: any) => i.action)).toContain('mailbox.reveal_password');
    expect(logs.body).not.toContain('S3cret-mailbox-pass');
  });

  it('exposes health checks', async () => {
    expect((await app.inject({ method: 'GET', url: '/health/live' })).json()).toEqual({ ok: true });
    const ready = await app.inject({ method: 'GET', url: '/health/ready' });
    expect(ready.json().checks).toEqual({ database: 'ok', redis: 'ok' });
  });
});
