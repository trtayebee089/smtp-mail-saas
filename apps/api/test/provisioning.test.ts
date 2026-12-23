import { afterAll, beforeAll, beforeEach, describe, expect, it } from 'vitest';
import { Redis } from 'ioredis';
import { one, q, closePool } from '../src/db/pool.js';
import { ProviderError } from '../src/lib/errors.js';
import { overrideAdapterFactory } from '../src/providers/registry.js';
import type { AdapterContext, CreateMailboxRequest, ProviderAdapter, RemoteMailbox } from '../src/providers/types.js';
import { runDnsCheck, createDomain } from '../src/services/domains.js';
import { _setImapProber, _setProbeOverrides, importMailboxesCsv, listMailboxes, exportMailboxesCsv, getMailbox } from '../src/services/mailboxes.js';
import { createProvider, updateProvider } from '../src/services/providers.js';
import { requestCreateBatch, requestVerifyBatch, retryJob, runProvisioningJob, getBatch } from '../src/services/provisioning.js';
import { closeQueues } from '../src/queue/queues.js';
import { startWorkers } from '../src/queue/worker.js';
import { actorFor, fakeDns, healthyDns, resetDb, startSmtpServer } from './helpers.js';

/** In-memory provider that "creates" mailboxes by registering the credential on the local SMTP server. */
class FakeProvider implements ProviderAdapter {
  static remote = new Map<string, { password: string; pendingPolls: number }>();
  static createCalls = 0;
  static behaviour: { pendingPolls?: number; failPermanent?: boolean; failTemporary?: number } = {};
  static smtpUsers: Record<string, string> = {};
  readonly kind = 'maildoso' as const;
  readonly capabilities = { createMailbox: true, lookupMailbox: true, listMailboxes: false, listDomains: false, asyncCreation: true, returnsPasswords: false };
  constructor(private ctx: AdapterContext) {}
  createBlockedReason() { return null; }
  async healthCheck() { return { ok: true, message: 'fake' }; }
  private view(email: string): RemoteMailbox | null {
    const r = FakeProvider.remote.get(email);
    if (!r) return null;
    if (r.pendingPolls > 0) { r.pendingPolls--; return { externalId: `ext-${email}`, email, state: 'pending', rawStatus: 'setup_processing' }; }
    FakeProvider.smtpUsers[email] = r.password; // becomes usable only once active
    return { externalId: `ext-${email}`, email, state: 'active', rawStatus: 'active' };
  }
  async lookupMailbox(email: string) { return this.view(email); }
  async createMailbox(req: CreateMailboxRequest) {
    if (FakeProvider.behaviour.failPermanent) throw new ProviderError('HTTP 400: domain not found at provider', true, 400);
    if ((FakeProvider.behaviour.failTemporary ?? 0) > 0) { FakeProvider.behaviour.failTemporary!--; throw new ProviderError('HTTP 503', false, 503); }
    const existing = this.view(req.email);
    if (existing) return existing; // adopt, never duplicate
    FakeProvider.createCalls++;
    FakeProvider.remote.set(req.email, { password: req.password, pendingPolls: FakeProvider.behaviour.pendingPolls ?? 0 });
    return this.view(req.email)!;
  }
  async listMailboxes(): Promise<RemoteMailbox[]> { return []; }
  async listDomains() { return []; }
}

let orgId: string;
let smtp: Awaited<ReturnType<typeof startSmtpServer>>;
let restore: () => void;
const DOMAIN = 'pilot-one.example';

async function setupProviderAndDomain(capacity = 10) {
  const a = actorFor(orgId);
  const p = await createProvider(a, {
    name: 'Fake Maildoso', kind: 'maildoso', config: {}, smtpHost: '127.0.0.1', smtpPort: smtp.port, smtpSecurity: 'starttls',
    maxMailboxesPerDomain: 50, expectedMx: ['mx.test-provider.example'], spfInclude: '_spf.test-provider.example', dkimSelectors: ['default'],
  });
  const d = await createDomain(a, { name: DOMAIN, providerId: p.id, mailboxCapacity: capacity });
  return { a, p, d };
}

const jobsOf = (batchId: string) => q(`SELECT * FROM provisioning_jobs WHERE batch_id=$1 ORDER BY created_at`, [batchId]);
const run = (id: string, finalAttempt = false) => runProvisioningJob(id, { finalAttempt, dnsLookups: [healthyDns(DOMAIN)], asyncPollMs: 10 });

beforeAll(async () => {
  smtp = await startSmtpServer({ users: FakeProvider.smtpUsers });
  restore = overrideAdapterFactory('maildoso', (ctx) => new FakeProvider(ctx));
  _setProbeOverrides({ allowInvalidCerts: true });
  const r = new Redis('redis://127.0.0.1:63799/15');
  await r.flushdb();
  await r.quit();
});
afterAll(async () => { restore(); await smtp.close(); await closeQueues(); await closePool(); });
beforeEach(async () => {
  orgId = await resetDb();
  FakeProvider.remote.clear();
  FakeProvider.createCalls = 0;
  FakeProvider.behaviour = {};
  for (const k of Object.keys(FakeProvider.smtpUsers)) delete FakeProvider.smtpUsers[k];
});

describe('provisioning workflow', () => {
  it('provisions a mailbox end to end and only marks it Active after auth + DNS pass', async () => {
    const { a, d } = await setupProviderAndDomain();
    const res = await requestCreateBatch(a, { domainId: d.id, mailboxes: [{ localPart: 'anna', firstName: 'Anna', lastName: 'Lee' }] });
    expect(res.queued).toBe(1);
    const [job] = await jobsOf(res.batchId);
    expect(await run(job.id)).toEqual({ outcome: 'succeeded' });
    const m = await one(`SELECT * FROM mailboxes WHERE email='anna@${DOMAIN}'`);
    expect(m).toMatchObject({ status: 'active', auth_status: 'ok', sending_status: 'enabled', external_id: `ext-anna@${DOMAIN}` });
    const steps = (await one(`SELECT steps_log FROM provisioning_jobs WHERE id=$1`, [job.id]))!.steps_log.map((s: any) => s.step);
    expect(steps).toEqual(['validate_domain', 'capacity', 'validate_address', 'provision', 'smtp_config', 'smtp_auth', 'dns']);
    const test = await one(`SELECT * FROM smtp_tests WHERE mailbox_id=$1`, [m.id]);
    expect(test).toMatchObject({ connected: true, tls: 'starttls_ok', auth: 'ok', message_accepted: null });
  });

  it('checks the IMAP sign-in after creation and stores it, without it deciding whether the mailbox goes active', async () => {
    const { a, p, d } = await setupProviderAndDomain();
    await updateProvider(a, p.id, { imapHost: 'imap.test-provider.example', imapPort: 993 });
    const outcomes = [
      async () => ({ connected: true, tls: 'implicit' as const, auth: 'ok' as const, stageFailed: null, error: null, durationMs: 7 }),
      async () => ({ connected: true, tls: 'implicit' as const, auth: 'failed' as const, stageFailed: 'auth' as const, error: 'Sign-in failed: no', durationMs: 7 }),
      async () => { throw new Error('IMAP check blew up'); },
    ];
    const locals = ['ima', 'imb', 'imc'];
    try {
      for (const [i, local] of locals.entries()) {
        _setImapProber(outcomes[i]);
        const res = await requestCreateBatch(a, { domainId: d.id, mailboxes: [{ localPart: local }] });
        const [job] = await jobsOf(res.batchId);
        expect(await run(job.id), local).toEqual({ outcome: 'succeeded' });
      }
    } finally { _setImapProber(null); }
    const rows = await q(`SELECT local_part, status, sending_status, auth_status, imap_status, last_imap_error, last_error, last_imap_test_at IS NOT NULL AS tested FROM mailboxes ORDER BY local_part`);
    expect(rows).toEqual([
      { local_part: 'ima', status: 'active', sending_status: 'enabled', auth_status: 'ok', imap_status: 'ok', last_imap_error: null, last_error: null, tested: true },
      { local_part: 'imb', status: 'active', sending_status: 'enabled', auth_status: 'ok', imap_status: 'failed', last_imap_error: 'Sign-in failed: no', last_error: null, tested: true },
      { local_part: 'imc', status: 'active', sending_status: 'enabled', auth_status: 'ok', imap_status: 'failed', last_imap_error: 'IMAP check blew up', last_error: null, tested: true },
    ]);
    const steps = (await q(`SELECT j.steps_log FROM provisioning_jobs j JOIN mailboxes m ON m.id=j.mailbox_id WHERE m.local_part='imb'`))[0].steps_log;
    expect(steps.map((s: any) => [s.step, s.ok]).slice(-3)).toEqual([['smtp_auth', true], ['imap_auth', false], ['dns', true]]);
  });

  it('is idempotent: duplicate delivery, duplicate request and retries never duplicate the mailbox', async () => {
    const { a, d } = await setupProviderAndDomain();
    const res = await requestCreateBatch(a, { domainId: d.id, mailboxes: [{ localPart: 'bob' }, { localPart: 'bob' }] });
    expect(res.queued).toBe(1);
    expect(res.rejected[0].reason).toMatch(/Duplicate in request/);
    const [job] = await jobsOf(res.batchId);
    await run(job.id);
    expect((await run(job.id)).outcome).toBe('skipped'); // second delivery of the same queue job
    const again = await requestCreateBatch(a, { domainId: d.id, mailboxes: [{ localPart: 'bob' }] });
    expect(again.queued).toBe(0);
    expect(again.rejected[0].reason).toMatch(/Already exists/);
    expect(FakeProvider.createCalls).toBe(1);
    expect((await one(`SELECT count(*)::int AS n FROM mailboxes`))!.n).toBe(1);
  });

  it('enforces domain capacity atomically', async () => {
    const { a, d } = await setupProviderAndDomain(2);
    await expect(requestCreateBatch(a, { domainId: d.id, mailboxes: [{ localPart: 'a1' }, { localPart: 'a2' }, { localPart: 'a3' }] }))
      .rejects.toThrow(/Capacity exceeded/);
    expect((await one(`SELECT count(*)::int AS n FROM mailboxes`))!.n).toBe(0);
  });

  it('waits for asynchronous providers instead of faking success', async () => {
    const { a, d } = await setupProviderAndDomain();
    FakeProvider.behaviour.pendingPolls = 2; // creation response + one poll still pending
    const res = await requestCreateBatch(a, { domainId: d.id, mailboxes: [{ localPart: 'carl' }] });
    const [job] = await jobsOf(res.batchId);
    expect((await run(job.id)).outcome).toBe('waiting');
    expect((await one(`SELECT status FROM mailboxes WHERE email=$1`, [`carl@${DOMAIN}`]))!.status).toBe('provisioning');
    expect((await one(`SELECT status FROM provisioning_jobs WHERE id=$1`, [job.id]))!.status).toBe('waiting_provider');
    expect((await run(job.id)).outcome).toBe('waiting');
    expect((await run(job.id)).outcome).toBe('succeeded');
    expect(FakeProvider.createCalls).toBe(1);
  });

  it('retries temporary provider errors and fails permanently on permanent ones', async () => {
    const { a, d } = await setupProviderAndDomain();
    FakeProvider.behaviour.failTemporary = 1;
    const r1 = await requestCreateBatch(a, { domainId: d.id, mailboxes: [{ localPart: 'dan' }] });
    const [j1] = await jobsOf(r1.batchId);
    expect((await run(j1.id)).outcome).toBe('retry');
    expect((await run(j1.id)).outcome).toBe('succeeded');

    FakeProvider.behaviour.failPermanent = true;
    const r2 = await requestCreateBatch(a, { domainId: d.id, mailboxes: [{ localPart: 'eve' }] });
    const [j2] = await jobsOf(r2.batchId);
    const out = await run(j2.id);
    expect(out).toMatchObject({ outcome: 'failed' });
    const m = await one(`SELECT status, last_error FROM mailboxes WHERE email=$1`, [`eve@${DOMAIN}`]);
    expect(m).toMatchObject({ status: 'failed' });
    expect(m!.last_error).toMatch(/domain not found/);

    // Operator fixes the cause, then retries: same job row, new generation, no duplicate mailbox.
    FakeProvider.behaviour.failPermanent = false;
    const rt = await retryJob(a, j2.id);
    expect(rt.generation).toBe(2);
    expect((await run(j2.id)).outcome).toBe('succeeded');
    await expect(retryJob(a, j2.id)).rejects.toThrow(/only failed or cancelled/);
  });

  it('marks the mailbox Warning (not Active) when required DNS fails', async () => {
    const { a, d } = await setupProviderAndDomain();
    const res = await requestCreateBatch(a, { domainId: d.id, mailboxes: [{ localPart: 'fay' }] });
    const [job] = await jobsOf(res.batchId);
    const out = await runProvisioningJob(job.id, { finalAttempt: false, dnsLookups: [fakeDns({})] });
    expect(out.outcome).toBe('failed');
    const m = await one(`SELECT status, auth_status, sending_status, last_error FROM mailboxes WHERE email=$1`, [`fay@${DOMAIN}`]);
    expect(m).toMatchObject({ status: 'warning', auth_status: 'ok', sending_status: 'not_ready' });
    expect(m!.last_error).toMatch(/MX=fail, SPF=fail/);
  });

  it('auth failure is retried, then fails on the final attempt', async () => {
    const { a, d } = await setupProviderAndDomain();
    const res = await requestCreateBatch(a, { domainId: d.id, mailboxes: [{ localPart: 'gus' }] });
    const [job] = await jobsOf(res.batchId);
    // Simulate the provider changing the password behind our back.
    FakeProvider.remote.set(`gus@${DOMAIN}`, { password: 'Some-Other-Password-9', pendingPolls: 0 });
    expect((await run(job.id)).outcome).toBe('retry');
    expect((await run(job.id, true)).outcome).toBe('failed');
    expect((await one(`SELECT auth_status, status FROM mailboxes WHERE email=$1`, [`gus@${DOMAIN}`]))).toMatchObject({ auth_status: 'failed', status: 'failed' });
  });

  it('refuses to create on a manual provider and verifies imported mailboxes instead', async () => {
    const a = actorFor(orgId);
    const manual = await createProvider(a, { name: 'Existing (manual)', kind: 'manual', config: {}, smtpHost: '127.0.0.1', smtpPort: smtp.port, smtpSecurity: 'starttls' });
    const d = await createDomain(a, { name: DOMAIN, providerId: manual.id, mailboxCapacity: 10 });
    await expect(requestCreateBatch(a, { domainId: d.id, mailboxes: [{ localPart: 'x' }] })).rejects.toThrow(/Manual providers cannot create/);

    FakeProvider.smtpUsers[`imp1@${DOMAIN}`] = 'Imported-Pass-1';
    const csv = `email,password,smtp_port\nimp1@${DOMAIN},Imported-Pass-1,${smtp.port}\nimp2@${DOMAIN},Wrong-Pass,${smtp.port}\nbad address,x,1\nimp1@${DOMAIN},dup,1\nzed@unknown-domain.example,x,1`;
    const imp = await importMailboxesCsv(a, csv, { providerId: manual.id });
    expect(imp.summary).toEqual({ total: 5, created: 2, duplicate: 1, invalid: 2 });
    await runDnsCheck(orgId, d.id, [healthyDns(DOMAIN)]);
    const v = await requestVerifyBatch(a, { mailboxIds: imp.createdIds });
    const jobs = await jobsOf(v.batchId);
    for (const j of jobs) await run(j.id, true);
    const rows = await q(`SELECT email, status, auth_status FROM mailboxes ORDER BY email`);
    expect(rows).toEqual([
      { email: `imp1@${DOMAIN}`, status: 'active', auth_status: 'ok' },
      { email: `imp2@${DOMAIN}`, status: 'failed', auth_status: 'failed' },
    ]);
    const batch = await getBatch(orgId, v.batchId);
    expect(batch).toMatchObject({ succeeded: 1, failed: 1, in_flight: 0 });
  });

  it('never exposes credentials through listings, details or CSV export', async () => {
    const { a, d } = await setupProviderAndDomain();
    const res = await requestCreateBatch(a, { domainId: d.id, mailboxes: [{ localPart: 'hal' }] });
    const [job] = await jobsOf(res.batchId);
    await run(job.id);
    const pw = FakeProvider.remote.get(`hal@${DOMAIN}`)!.password;
    const list = await listMailboxes(orgId, { page: 1, pageSize: 50, dir: 'desc' });
    const detail = await getMailbox(orgId, list.items[0].id);
    const csv = await exportMailboxesCsv(orgId, {});
    for (const blob of [JSON.stringify(list), JSON.stringify(detail), csv]) {
      expect(blob).not.toContain(pw);
      expect(blob).not.toMatch(/credential_id|ciphertext/);
    }
    expect(list.items[0].has_credential).toBe(true);
    const cred = await one(`SELECT ciphertext FROM credentials LIMIT 1`);
    expect(Buffer.from(cred!.ciphertext).toString('utf8')).not.toContain(pw);
  });

  it('processes a 300-mailbox batch through the real queue with bounded concurrency', async () => {
    const { a, d } = await setupProviderAndDomain(300);
    await updateProvider(a, (await one(`SELECT id FROM providers`))!.id, { maxMailboxesPerDomain: 300 });
    await runDnsCheck(orgId, d.id, [healthyDns(DOMAIN)]); // fresh DNS so the worker uses stored results
    const specs = Array.from({ length: 300 }, (_, i) => ({ localPart: `pilot${String(i).padStart(3, '0')}` }));
    const t0 = Date.now();
    const res = await requestCreateBatch(a, { domainId: d.id, mailboxes: specs });
    expect(res.queued).toBe(300);
    const workers = startWorkers();
    let maxRunning = 0;
    for (;;) {
      const s = await one(`SELECT count(*) FILTER (WHERE status='succeeded')::int AS ok, count(*) FILTER (WHERE status='failed')::int AS failed,
        count(*) FILTER (WHERE status='running')::int AS running FROM provisioning_jobs WHERE batch_id=$1`, [res.batchId]);
      maxRunning = Math.max(maxRunning, s!.running);
      if (s!.ok + s!.failed === 300) { expect(s!.failed).toBe(0); break; }
      if (Date.now() - t0 > 120_000) throw new Error(`timeout: ${JSON.stringify(s)}`);
      await new Promise((r) => setTimeout(r, 200));
    }
    await Promise.all(workers.map((w) => w.close()));
    expect(maxRunning).toBeLessThanOrEqual(3); // PROVISIONING_CONCURRENCY default
    expect(FakeProvider.createCalls).toBe(300);
    expect((await one(`SELECT count(*)::int AS n FROM mailboxes WHERE status='active'`))!.n).toBe(300);
    expect((await one(`SELECT provisioning_status FROM domains WHERE id=$1`, [d.id]))!.provisioning_status).toBe('complete');
    console.log(`300 mailboxes provisioned through the queue in ${((Date.now() - t0) / 1000).toFixed(1)}s (max ${maxRunning} concurrent)`);
  }, 180_000);
});
