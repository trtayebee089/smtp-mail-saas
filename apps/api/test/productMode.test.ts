import { afterAll, afterEach, beforeEach, describe, expect, it } from 'vitest';
import { buildApp } from '../src/app.js';
import { config } from '../src/config.js';
import { closePool } from '../src/db/pool.js';
import { closeQueues } from '../src/queue/queues.js';
import { makeUser, resetDb } from './helpers.js';

const original = config.PRODUCT_MODE;
let orgId: string;
beforeEach(async () => { orgId = await resetDb(); });
afterEach(() => { (config as any).PRODUCT_MODE = original; });
afterAll(async () => { await closeQueues(); await closePool(); });

async function session(mode: 'full' | 'mailboxes') {
  (config as any).PRODUCT_MODE = mode;
  const app = await buildApp({ logger: false });
  await makeUser(orgId, 'owner');
  const res = await app.inject({ method: 'POST', url: '/api/auth/login', payload: { email: 'owner@example.com', password: 'correct-horse-battery' } });
  const cookie = `mi_session=${res.cookies.find((c) => c.name === 'mi_session')!.value}`;
  const get = (url: string) => app.inject({ method: 'GET', url, headers: { cookie } });
  return { app, login: res.json(), get };
}

// Endpoints that belong to sending, pilot, go-live/warm-up, suppressions and reputation.
const HIDDEN = ['/api/v1/campaigns', '/api/golive', '/api/warmup', '/api/suppressions', '/api/reputation', '/api/pilot/report'];
// The phase-1 flow: domains, DNS, mailboxes, creation, providers, hand-off to tools, settings.
const KEPT = ['/api/domains', '/api/mailboxes', '/api/volume', '/api/provisioning/batches', '/api/providers', '/api/dns-accounts', '/api/tool-accounts', '/api/users'];

describe('PRODUCT_MODE', () => {
  it('mailboxes: hides sending, pilot, warm-up, suppressions and reputation; keeps the mailbox flow', async () => {
    const { app, login, get } = await session('mailboxes');
    try {
      expect(login.mode).toBe('mailboxes');
      expect((await get('/api/auth/me')).json().mode).toBe('mailboxes');
      for (const url of HIDDEN) expect((await get(url)).statusCode, url).toBe(404);
      for (const url of KEPT) expect((await get(url)).statusCode, url).toBe(200);
    } finally { await app.close(); }
  });

  it('full: every feature is available, as before', async () => {
    const { app, login, get } = await session('full');
    try {
      expect(login.mode).toBe('full');
      for (const url of [...HIDDEN, ...KEPT]) expect((await get(url)).statusCode, url).not.toBe(404);
    } finally { await app.close(); }
  });
});
