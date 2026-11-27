import { afterAll, beforeAll, beforeEach, describe, expect, it } from 'vitest';
import net from 'node:net';
import crypto from 'node:crypto';
import { ImapFlow } from 'imapflow';
import { SMTPServer } from 'smtp-server';
import selfsigned from 'selfsigned';
import type { AddressInfo } from 'node:net';
import { Redis } from 'ioredis';
import { closePool, one, q } from '../src/db/pool.js';
import { closeQueues } from '../src/queue/queues.js';
import { createDomain } from '../src/services/domains.js';
import { registerMailbox } from '../src/services/mailboxes.js';
import { createProvider } from '../src/services/providers.js';
import { _setSendOverrides, processMessage } from '../src/services/sending.js';
import { pollMailboxForReports } from '../src/services/imapPoller.js';
import { checkPlacement, checkSeedConnection, createPlacementTest, createSeed, getPlacementTest } from '../src/services/placement.js';
import { cohortChecks, pilotReport, reportMarkdown, mailboxRows, toCsv } from '../src/services/pilot.js';
import { parseAuthResults } from '../src/lib/imap.js';
import { actorFor, resetDb } from './helpers.js';

/**
 * Uses the GreenMail container from docker-compose (IMAP on 127.0.0.1:13143, any login accepted).
 * Tests are skipped when it is not running.
 */
const GM = { host: '127.0.0.1', port: 13143 };
const gmUp = await new Promise<boolean>((r) => { const s = net.connect(GM.port, GM.host, () => { s.destroy(); r(true); }); s.on('error', () => r(false)); });
const run = crypto.randomBytes(4).toString('hex'); // GreenMail keeps state between runs; isolate addresses
const gm = (user: string) => new ImapFlow({ ...GM, secure: false, auth: { user, pass: 'x' }, logger: false });

async function appendTo(user: string, folder: string, raw: string) {
  const c = gm(user);
  await c.connect();
  if (folder !== 'INBOX') { try { await c.mailboxCreate(folder); } catch { /* exists */ } }
  await c.append(folder, raw);
  await c.logout();
}

// "Receiving provider" for placement tests: files each seed probe the way that provider's filter would.
let smtp: SMTPServer; let smtpPort = 0; const users: Record<string, string> = {};
const AUTH_OK = 'Authentication-Results: mx.seed.test; spf=pass smtp.mailfrom=x; dkim=pass header.d=pilot.example; dmarc=pass header.from=pilot.example\r\n';
const AUTH_BAD = 'Authentication-Results: mx.seed.test;\r\n spf=softfail smtp.mailfrom=x; dkim=none; dmarc=fail header.from=pilot.example\r\n';

describe.skipIf(!gmUp)('pilot measurement against a real IMAP server (GreenMail)', () => {
  let orgId: string;
  beforeAll(async () => {
    const pems = selfsigned.generate([{ name: 'commonName', value: 'localhost' }], { days: 1, keySize: 2048 });
    smtp = new SMTPServer({
      key: pems.private, cert: pems.cert, authMethods: ['PLAIN'], logger: false,
      onAuth(a, _s, cb) { return users[a.username!] === a.password ? cb(null, { user: a.username }) : cb(new Error('bad')); },
      onData(stream, s, cb) {
        let data = ''; stream.on('data', (c) => (data += c));
        stream.on('end', async () => {
          const to = s.envelope.rcptTo[0].address;
          if (to.startsWith('gmail-')) await appendTo(to, 'INBOX', AUTH_OK + data);
          else if (to.startsWith('outlook-')) await appendTo(to, 'Junk', AUTH_BAD + data);
          // yahoo-*: accepted but silently dropped → "missing"
          cb();
        });
      },
    });
    await new Promise<void>((r) => smtp.listen(0, '127.0.0.1', () => r()));
    smtpPort = (smtp.server.address() as AddressInfo).port;
    _setSendOverrides({ allowInvalidCerts: true });
    const rd = new Redis('redis://127.0.0.1:63799/15'); await rd.flushdb(); await rd.quit();
  });
  afterAll(async () => { await new Promise<void>((r) => smtp.close(() => r())); await closeQueues(); await closePool(); });
  beforeEach(async () => { orgId = await resetDb(); });

  async function sender(email: string) {
    const a = actorFor(orgId);
    const p = await createProvider(a, { name: 'Pilot cohort', kind: 'manual', config: {}, smtpHost: '127.0.0.1', smtpPort, smtpSecurity: 'starttls', imapHost: GM.host, imapPort: GM.port });
    const d = await createDomain(a, { name: email.split('@')[1], providerId: p.id });
    users[email] = 'Sender-Pass-123';
    const m = await registerMailbox(a, { email, providerId: p.id, smtpPassword: users[email], imapHost: GM.host, imapPort: GM.port });
    await q(`UPDATE mailboxes SET status='active', sending_status='enabled', auth_status='ok' WHERE id=$1`, [m.id]);
    return { a, mailboxId: m.id as string, domainId: d.id as string };
  }

  it('IMAP bounce polling ingests DSNs read-only, skips ordinary mail, and does not re-read old UIDs', async () => {
    const email = `bounces-${run}@pilot.example`;
    const { mailboxId } = await sender(email);
    const msg = await one(`INSERT INTO messages (org_id, mailbox_id, domain_id, recipient, status, sent_at)
      SELECT org_id, id, domain_id, 'gone@rcpt.example', 'accepted', now() FROM mailboxes WHERE id=$1 RETURNING id`, [mailboxId]);
    const dsn = ['From: MAILER-DAEMON@mx.rcpt.example', `To: ${email}`, 'Subject: Undelivered Mail Returned to Sender',
      'Content-Type: multipart/report; report-type=delivery-status; boundary="B"', '', '--B', 'Content-Type: message/delivery-status', '',
      'Reporting-MTA: dns; mx.rcpt.example', '', 'Final-Recipient: rfc822; gone@rcpt.example', 'Action: failed', 'Status: 5.1.1', 'Diagnostic-Code: smtp; 550 5.1.1 no such user', '',
      '--B', 'Content-Type: text/rfc822-headers', '', `X-MI-Message-Id: ${msg!.id}`, '', '--B--', ''].join('\r\n');
    await appendTo(email, 'INBOX', 'From: friend@x.example\r\nTo: ' + email + '\r\nSubject: Re: hello\r\n\r\nThanks, sounds good!\r\n');
    await appendTo(email, 'INBOX', dsn);

    const r1 = await pollMailboxForReports(mailboxId);
    expect(r1).toMatchObject({ scanned: 2, found: 1 });
    expect(await one(`SELECT reason FROM suppressions WHERE email='gone@rcpt.example'`)).toEqual({ reason: 'hard_bounce' });
    expect(await one(`SELECT status FROM messages WHERE id=$1`, [msg!.id])).toEqual({ status: 'bounced' });
    expect(await one(`SELECT last_uid > 0 AS ok, last_error FROM mailbox_imap_state WHERE mailbox_id=$1`, [mailboxId])).toEqual({ ok: true, last_error: null });
    expect(await pollMailboxForReports(mailboxId)).toMatchObject({ scanned: 0, found: 0 }); // nothing new

    // Read-only: both messages are still there and still unread.
    const c = gm(email); await c.connect(); const lock = await c.getMailboxLock('INBOX');
    const flags: string[][] = [];
    for await (const m of c.fetch('1:*', { flags: true })) flags.push([...(m.flags ?? [])]);
    lock.release(); await c.logout();
    expect(flags).toHaveLength(2);
    expect(flags.every((f) => !f.includes('\\Seen'))).toBe(true);
  });

  it('placement test: probes are sent through the engine, then found in INBOX / Junk / missing with receiver auth verdicts', async () => {
    const { a, mailboxId } = await sender(`pilot-${run}@pilot.example`);
    const seeds = [];
    for (const label of ['gmail', 'outlook', 'yahoo'] as const) {
      seeds.push(await createSeed(a, { email: `${label}-${run}@seed.test`, providerLabel: label, imapHost: GM.host, imapPort: GM.port, password: 'seed-pass' }));
    }
    // Pre-create Junk so the folder exists for the connection check.
    await appendTo(`outlook-${run}@seed.test`, 'Junk', 'From: x@y.z\r\nSubject: old\r\n\r\nold');
    expect(await checkSeedConnection(a, seeds[1].id)).toMatchObject({ ok: true, spamFolders: ['Junk'] });

    const t = await createPlacementTest(a, { name: 'Pilot seed run', mailboxIds: [mailboxId], seedIds: seeds.map((s) => s.id), fromName: 'Pilot',
      subject: 'Quick question', text: 'Hi,\nPlacement probe.\n', physicalAddress: '12 Example Street, Rajshahi', waitMinutes: 0, timeoutMinutes: 5 });
    expect(t.results).toHaveLength(3);
    for (const r of await q(`SELECT message_ref FROM placement_results WHERE test_id=$1`, [t.id])) {
      expect((await processMessage(r.message_ref)).outcome).toBe('accepted');
    }
    const first = await checkPlacement(t.id);
    expect(first).toMatchObject({ pending: 1, done: false });
    const later = await checkPlacement(t.id, new Date(Date.now() + 10 * 60_000)); // after the 5-minute timeout
    expect(later).toMatchObject({ pending: 0, done: true, timedOut: true });

    const res = await getPlacementTest(orgId, t.id);
    expect(res.status).toBe('completed');
    const by = Object.fromEntries(res.results.map((r: any) => [r.provider_label, r]));
    expect(by.gmail).toMatchObject({ placement: 'inbox', folder: 'INBOX', auth_spf: 'pass', auth_dkim: 'pass', auth_dmarc: 'pass' });
    expect(by.outlook).toMatchObject({ placement: 'spam', folder: 'Junk', auth_spf: 'softfail', auth_dkim: 'none', auth_dmarc: 'fail' });
    expect(by.yahoo).toMatchObject({ placement: 'missing', note: expect.stringMatching(/not found/) });
    expect(res.bySeedLabel).toMatchObject({ gmail: { inbox: 1 }, outlook: { spam: 1 }, yahoo: { missing: 1 } });

    // The pilot report reflects these measurements and refuses a verdict on too little data.
    const report = await pilotReport(orgId, { from: new Date(Date.now() - 3600_000), to: new Date(Date.now() + 60_000) });
    const cohort = report.cohorts[0];
    expect(cohort.placement).toMatchObject({ resolved: 3, inbox: 1, spam: 1, missing: 1 });
    expect(cohort.placement.authAtReceivers.dmarcPass).toBe(0.5);
    expect(cohort.verdict).toBe('insufficient_data');
    expect(cohort.checks.find((c) => c.key === 'inbox')).toMatchObject({ status: 'insufficient_data', sample: 3, minSample: 30 });
    expect(report.comparison.status).toBe('insufficient_data');
    expect(report.scaling.recommendations.join(' ')).toMatch(/not enough data/);
    const md = reportMarkdown(report);
    expect(md).toContain('## Go / no-go checks');
    expect(md).toContain('| Seed inbox placement | ≥ 80% | 33.3% | 3 (min 30) | insufficient data |');
    const csv = toCsv(await mailboxRows(orgId, { from: new Date(Date.now() - 3600_000), to: new Date(Date.now() + 60_000) }));
    expect(csv.split('\n')[1]).toContain(`pilot-${run}@pilot.example`);
  });
});

describe('pilot go/no-go logic', () => {
  const base = { authAttempted: 100, authOk: 100, accepted: 1000, hardBounces: 5, complaints: 0, rejected: 3, placementResolved: 60, inbox: 54, found: 58, dmarcPass: 58, readiness: 95, domains: 30 };
  it('passes a healthy cohort', () => {
    expect(cohortChecks(base).verdict).toBe('go');
  });
  it('fails on any breached threshold, even with other checks passing', () => {
    const r = cohortChecks({ ...base, complaints: 2 }); // 0.2% > 0.1%
    expect(r.verdict).toBe('no_go');
    expect(r.checks.find((c) => c.key === 'complaint')!.status).toBe('fail');
  });
  it('refuses to decide below the minimum sample', () => {
    const r = cohortChecks({ ...base, accepted: 50, hardBounces: 0, rejected: 0 });
    expect(r.verdict).toBe('insufficient_data');
    expect(r.checks.find((c) => c.key === 'hard_bounce')).toMatchObject({ status: 'insufficient_data', sample: 50, minSample: 200 });
  });
  it('parses Authentication-Results (folded, first header wins)', () => {
    expect(parseAuthResults('Authentication-Results: mx.google.com;\r\n dkim=pass header.i=@a.b;\r\n spf=pass (google.com: domain) smtp.mailfrom=a.b;\r\n dmarc=fail (p=NONE)\r\nAuthentication-Results: other; spf=fail'))
      .toMatchObject({ spf: 'pass', dkim: 'pass', dmarc: 'fail' });
    expect(parseAuthResults('Subject: x').spf).toBeNull();
  });
});
