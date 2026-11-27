import { afterAll, beforeEach, describe, expect, it } from 'vitest';
import { closePool, one, q } from '../src/db/pool.js';
import { closeQueues } from '../src/queue/queues.js';
import { createDomain } from '../src/services/domains.js';
import { importMailboxesCsv, registerMailbox } from '../src/services/mailboxes.js';
import { createProvider } from '../src/services/providers.js';
import { goLiveReadiness } from '../src/services/readiness.js';
import { decideStep, runWarmupSweep, startWarmup, stopWarmup, warmupOverview } from '../src/services/warmup.js';
import { actorFor, resetDb } from './helpers.js';

let orgId: string;
beforeEach(async () => { orgId = await resetDb(); });
afterAll(async () => { await closeQueues(); await closePool(); });

async function setup(n = 2) {
  const a = actorFor(orgId);
  const p = await createProvider(a, { name: 'Existing', kind: 'manual', config: {}, smtpHost: 'smtp.p.example', smtpPort: 587, smtpSecurity: 'starttls' });
  const d = await createDomain(a, { name: 'ramp.example', providerId: p.id, mailboxCapacity: 50 });
  const ids: string[] = [];
  for (let i = 0; i < n; i++) {
    const m = await registerMailbox(a, { email: `s${i}@ramp.example`, providerId: p.id, smtpPassword: 'Secret-pass-1' });
    ids.push(m.id);
  }
  await q(`UPDATE mailboxes SET status='active', sending_status='enabled', auth_status='ok' WHERE id = ANY($1::uuid[])`, [ids]);
  return { a, p, d, ids };
}
const events = async (orgIdV: string, mailboxId: string, type: string, n: number, daysAgo = 1) => {
  for (let i = 0; i < n; i++) {
    await q(`INSERT INTO email_events (org_id, mailbox_id, type, source, occurred_at) VALUES ($1,$2,$3,'smtp_session', now() - make_interval(days => $4))`, [orgIdV, mailboxId, type, daysAgo]);
  }
};
const makeDue = (ids: string[]) => q(`UPDATE mailboxes SET warmup_last_step_date = (now() AT TIME ZONE 'utc')::date - 1 WHERE id = ANY($1::uuid[])`, [ids]);

describe('warm-up decision rules', () => {
  const m = { status: 'active', sending_status: 'enabled', daily_limit: 10, warmup_increment: 5, warmup_target: 30 };
  const h = (o: Partial<{ accepted: number; hard: number; complaints: number; peakDay: number }> = {}) => ({ accepted: 40, hard: 0, complaints: 0, peakDay: 8, ...o });
  it('steps up when healthy and used', () => expect(decideStep(m, h())).toMatchObject({ action: 'step', next: 15 }));
  it('completes at the target and never overshoots', () => expect(decideStep({ ...m, daily_limit: 28 }, h({ peakDay: 20 }))).toMatchObject({ action: 'complete', next: 30 }));
  it('holds on hard bounces above the pilot threshold', () => expect(decideStep(m, h({ hard: 3 })).note).toMatch(/hard bounces 7\.5%/));
  it('holds on complaints above the pilot threshold', () => expect(decideStep(m, h({ complaints: 1 })).note).toMatch(/complaints/));
  it('ignores rates until there is a sample, but still needs real use', () => {
    expect(decideStep(m, h({ accepted: 5, hard: 2, peakDay: 5 })).action).toBe('step');
    expect(decideStep(m, h({ peakDay: 4 })).note).toMatch(/under half/);
  });
  it('holds paused or inactive mailboxes', () => {
    expect(decideStep({ ...m, sending_status: 'paused' }, h()).action).toBe('hold');
    expect(decideStep({ ...m, status: 'warning' }, h()).action).toBe('hold');
  });
});

describe('warm-up ramp against the database', () => {
  it('starts low, steps once per day on healthy use, holds on bounces, and stops', async () => {
    const { a, ids: [good, bad] } = await setup();
    expect(await startWarmup(a, { mailboxIds: [good, bad], startLimit: 5, increment: 5, target: 12 })).toEqual({ updated: 2, skipped: 0 });
    expect((await one(`SELECT daily_limit, warmup_status FROM mailboxes WHERE id=$1`, [good]))).toEqual({ daily_limit: 5, warmup_status: 'ramping' });

    // Started today → not due yet.
    expect(await runWarmupSweep()).toEqual({ stepped: 0, completed: 0, held: 0 });

    await makeDue([good, bad]);
    await events(orgId, good, 'accepted', 3);                 // 3 ≥ half of 5
    await events(orgId, bad, 'accepted', 25);
    await events(orgId, bad, 'hard_bounce', 3);               // 12% > 2%
    expect(await runWarmupSweep()).toEqual({ stepped: 1, completed: 0, held: 1 });
    expect(await one(`SELECT daily_limit, warmup_status FROM mailboxes WHERE id=$1`, [good])).toEqual({ daily_limit: 10, warmup_status: 'ramping' });
    const b = await one(`SELECT daily_limit, warmup_status, warmup_note FROM mailboxes WHERE id=$1`, [bad]);
    expect(b).toMatchObject({ daily_limit: 5, warmup_status: 'held' });
    expect(b!.warmup_note).toMatch(/hard bounces 12\.0%/);

    // Same day again: idempotent.
    expect(await runWarmupSweep()).toEqual({ stepped: 0, completed: 0, held: 0 });

    // Next day: good reaches the target (10 + 5 capped at 12).
    await makeDue([good]);
    await events(orgId, good, 'accepted', 6, 0);
    expect(await runWarmupSweep()).toMatchObject({ completed: 1 });
    expect(await one(`SELECT daily_limit, warmup_status FROM mailboxes WHERE id=$1`, [good])).toEqual({ daily_limit: 12, warmup_status: 'complete' });
    expect(await one(`SELECT count(*)::int AS n FROM audit_logs WHERE action='warmup.step'`)).toEqual({ n: 2 });

    expect(await stopWarmup(a, [bad])).toEqual({ updated: 1 });
    const o = await warmupOverview(orgId);
    expect(o.counts).toMatchObject({ complete: 1, stopped: 1 });
  });

  it('validates the plan', async () => {
    const { a, ids } = await setup(1);
    await expect(startWarmup(a, { mailboxIds: ids, startLimit: 20, increment: 5, target: 10 })).rejects.toThrow(/Target/);
    await expect(startWarmup(a, { mailboxIds: ids, startLimit: 0, increment: 5, target: 10 })).rejects.toThrow(/Start limit/);
  });
});

describe('credentials CSV import: dry run and column mapping', () => {
  const CSV = 'Email Account,Password,SMTP Host,SMTP Port,IMAP Host,IMAP Port,Warmup Score\n' +
    'anna@ramp.example,Pass-word-111,smtp.p.example,465,imap.p.example,993,88\n' +
    'ben@ramp.example,Pass-word-222,smtp.p.example,587,imap.p.example,993,90\n' +
    'bad-address,x,smtp.p.example,587,,,\n';

  it('previews without writing anything, then imports with TLS mode inferred from the port', async () => {
    const { a, p } = await setup(0);
    const dry = await importMailboxesCsv(a, CSV, { providerId: p.id, dryRun: true });
    expect(dry.dryRun).toBe(true);
    expect(dry.summary).toMatchObject({ total: 3, created: 2, invalid: 1 });
    expect(dry.columns.mapped).toMatchObject({ email: 'email_account', smtpPassword: 'password', smtpHost: 'smtp_host', smtpPort: 'smtp_port' });
    expect(dry.columns.ignored).toEqual(['warmup_score']);
    expect(dry.columns.missingRequired).toEqual([]);
    expect(await one(`SELECT count(*)::int AS n FROM mailboxes`)).toEqual({ n: 0 });
    expect(await one(`SELECT count(*)::int AS n FROM credentials WHERE kind='smtp_password'`)).toEqual({ n: 0 });
    expect(await one(`SELECT count(*)::int AS n FROM audit_logs WHERE action='mailbox.import_csv'`)).toEqual({ n: 0 });

    const real = await importMailboxesCsv(a, CSV, { providerId: p.id });
    expect(real.summary.created).toBe(2);
    const rows = await q(`SELECT email, smtp_port, smtp_security FROM mailboxes ORDER BY email`);
    expect(rows).toEqual([{ email: 'anna@ramp.example', smtp_port: 465, smtp_security: 'ssl' }, { email: 'ben@ramp.example', smtp_port: 587, smtp_security: 'starttls' }]);
  });

  it('reports a file without passwords before anything is imported', async () => {
    const { a, p } = await setup(0);
    const dry = await importMailboxesCsv(a, 'email\nzoe@ramp.example\n', { providerId: p.id, dryRun: true });
    expect(dry.columns.missingRequired).toEqual(['smtpPassword']);
  });
});

describe('go-live checklist', () => {
  const ids = (r: Awaited<ReturnType<typeof goLiveReadiness>>) => Object.fromEntries(r.groups.flatMap((g) => g.items).map((i) => [i.id, i.status]));

  it('an empty setup is not ready and says why, from real data only', async () => {
    const r = await goLiveReadiness(orgId, { sendWorkers: async () => 0 });
    expect(r.ready).toBe(false);
    expect(ids(r)).toMatchObject({ public_url: 'fail', cohort_existing: 'fail', cohort_own: 'fail', auth: 'fail', dns: 'fail', seeds: 'fail', worker: 'fail', suppressions: 'warn' });
  });

  it('checks the public host answers and does not expose the admin API', async () => {
    const calls: string[] = [];
    const ok = await goLiveReadiness(orgId, { publicBaseUrl: 'https://unsub.example.com', sendWorkers: async () => 2,
      httpStatus: async (u) => { calls.push(u); return u.endsWith('/health/live') ? 200 : 404; } });
    expect(ids(ok)).toMatchObject({ public_url: 'pass', public_admin_hidden: 'pass', worker: 'pass' });
    expect(calls).toEqual(['https://unsub.example.com/health/live', 'https://unsub.example.com/api/auth/me']);

    const exposed = await goLiveReadiness(orgId, { publicBaseUrl: 'https://unsub.example.com', sendWorkers: async () => 1, httpStatus: async (u) => (u.endsWith('/health/live') ? 200 : 401) });
    expect(ids(exposed).public_admin_hidden).toBe('warn');
    const down = await goLiveReadiness(orgId, { publicBaseUrl: 'https://unsub.example.com', sendWorkers: async () => 1, httpStatus: async () => { throw new Error('ECONNREFUSED'); } });
    expect(ids(down).public_url).toBe('fail');
  });

  it('reflects cohorts, the own mail server check, and blocklist listings', async () => {
    const { a } = await setup(2);
    const own = await createProvider(a, { name: 'Own MTA', kind: 'dovecot_sql', config: {}, smtpHost: 'mail1.example.com', smtpPort: 587, smtpSecurity: 'starttls' });
    await q(`UPDATE providers SET server_check=$2, server_checked_at=now() WHERE id=$1`, [own.id, JSON.stringify({ ready: false, checks: [{ id: 'open_relay', label: 'Not an open relay', status: 'fail' }] })]);
    await q(`INSERT INTO reputation_checks (org_id, target_type, target, list, status, response, checked_at) VALUES ($1,'domain','ramp.example','dbl.spamhaus.org','listed','x',now())`, [orgId]);
    const r = await goLiveReadiness(orgId, { sendWorkers: async () => 1 });
    const s = ids(r);
    expect(s.cohort_existing).toBe('warn'); // 2 active, below the pilot minimum
    expect(s[`mta_${own.id}`]).toBe('fail');
    expect(r.groups.flatMap((g) => g.items).find((i) => i.id === `mta_${own.id}`)!.detail).toMatch(/Not an open relay/);
    expect(s.ptr).toBe('fail');
    expect(s.blocklists).toBe('fail');
    expect(s.warmup).toBe('warn');
  });
});
