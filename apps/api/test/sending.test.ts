import { afterAll, beforeAll, beforeEach, describe, expect, it } from 'vitest';
import { SMTPServer } from 'smtp-server';
import selfsigned from 'selfsigned';
import type { AddressInfo } from 'node:net';
import type { FastifyInstance } from 'fastify';
import { Redis } from 'ioredis';
import { buildApp } from '../src/app.js';
import { config } from '../src/config.js';
import { closePool, one, q } from '../src/db/pool.js';
import { closeQueues } from '../src/queue/queues.js';
import { createDomain } from '../src/services/domains.js';
import { registerMailbox, setMailboxPassword } from '../src/services/mailboxes.js';
import { createProvider } from '../src/services/providers.js';
import { _setSendOverrides, createCampaign, getCampaign, processMessage, setCampaignState, submitTestMessage } from '../src/services/sending.js';
import { addSuppressions } from '../src/services/suppressions.js';
import { ingestRawReport } from '../src/services/inbound.js';
import { actorFor, resetDb } from './helpers.js';

/** Decode quoted-printable soft breaks and escapes so body assertions see the text the recipient reads. */
const qpDecode = (s: string) => s.replace(/=\r?\n/g, '').replace(/=([0-9A-F]{2})/g, (_, h) => String.fromCharCode(parseInt(h, 16)));

/** Real SMTP server with scripted per-recipient responses. */
const received: Array<{ from: string; to: string[]; data: string }> = [];
const users: Record<string, string> = {};
let rcptCalls = 0;
let server: SMTPServer;
let port = 0;
async function startServer() {
  const pems = selfsigned.generate([{ name: 'commonName', value: 'localhost' }], { days: 1, keySize: 2048 });
  server = new SMTPServer({
    key: pems.private, cert: pems.cert, authMethods: ['PLAIN', 'LOGIN'], logger: false,
    onAuth(a, _s, cb) { return users[a.username!] === a.password ? cb(null, { user: a.username }) : cb(Object.assign(new Error('5.7.8 Authentication credentials invalid'), { responseCode: 535 })); },
    onRcptTo(addr, _s, cb) {
      rcptCalls++;
      const a = addr.address;
      if (a.startsWith('unknown')) return cb(Object.assign(new Error('5.1.1 <' + a + '>: Recipient address rejected: User unknown'), { responseCode: 550 }));
      if (a.startsWith('greylist')) return cb(Object.assign(new Error('4.7.1 Greylisted, try again later'), { responseCode: 451 }));
      if (a.startsWith('blocked')) return cb(Object.assign(new Error('5.7.1 Message rejected as spam'), { responseCode: 554 }));
      cb();
    },
    onData(stream, s, cb) {
      let data = ''; stream.on('data', (c) => (data += c));
      // Unfold RFC 5322 header continuation lines so assertions can match whole headers.
      stream.on('end', () => { received.push({ from: (s.envelope.mailFrom as any).address, to: s.envelope.rcptTo.map((r) => r.address), data: qpDecode(data.replace(/\r?\n[ \t]+/g, ' ')) }); cb(); });
    },
  });
  await new Promise<void>((r) => server.listen(0, '127.0.0.1', () => r()));
  port = (server.server.address() as AddressInfo).port;
}

let orgId: string;
let app: FastifyInstance;
const D = 'send-one.example';

async function setup(opts: { mailboxes?: number; dailyLimit?: number; domainLimit?: number | null } = {}) {
  const a = actorFor(orgId);
  const p = await createProvider(a, { name: 'Sandbox', kind: 'manual', config: {}, smtpHost: '127.0.0.1', smtpPort: port, smtpSecurity: 'starttls', maxMailboxesPerDomain: 20 });
  const d = await createDomain(a, { name: D, providerId: p.id, mailboxCapacity: 20 });
  if (opts.domainLimit != null) await q(`UPDATE domains SET daily_limit=$2 WHERE id=$1`, [d.id, opts.domainLimit]);
  const ids: string[] = [];
  for (let i = 0; i < (opts.mailboxes ?? 1); i++) {
    const email = `sender${i}@${D}`;
    users[email] = `Pw-${i}-correct-horse`;
    const m = await registerMailbox(a, { email, providerId: p.id, smtpPassword: users[email], dailyLimit: opts.dailyLimit ?? 100, firstName: 'Sam', lastName: `Sender${i}` });
    await q(`UPDATE mailboxes SET status='active', sending_status='enabled', auth_status='ok' WHERE id=$1`, [m.id]);
    ids.push(m.id);
  }
  return { a, mailboxIds: ids, domainId: d.id };
}

const base = { name: 'Nov newsletter', fromName: 'Acme Updates', subject: 'Hello {{first_name}}', text: 'Hi {{first_name}},\nNews inside.',
  physicalAddress: '12 Example Street, Rajshahi 6000, Bangladesh', consentBasis: 'Opted in via website newsletter form', consentConfirmed: true as const };

async function drain(max = 200) {
  const outcomes: string[] = [];
  for (let i = 0; i < max; i++) {
    const due = await one(`SELECT id FROM messages WHERE status IN ('queued','deferred') AND next_attempt_at <= now() ORDER BY next_attempt_at, recipient LIMIT 1`);
    if (!due) break;
    const o = await processMessage(due.id);
    outcomes.push(o.outcome);
    if (o.outcome === 'skipped') break;
  }
  return outcomes;
}

// The sending routes (and /u/:token) are only registered in full mode. A developer's repo-root .env may say
// PRODUCT_MODE=mailboxes, so this file builds its app in full mode explicitly (as productMode.test.ts does).
const originalMode = config.PRODUCT_MODE;
beforeAll(async () => {
  await startServer();
  _setSendOverrides({ allowInvalidCerts: true });
  const r = new Redis('redis://127.0.0.1:63799/15'); await r.flushdb(); await r.quit();
  (config as any).PRODUCT_MODE = 'full';
  app = await buildApp({ logger: false });
});
afterAll(async () => {
  (config as any).PRODUCT_MODE = originalMode;
  await app.close(); await new Promise<void>((r) => server.close(() => r())); await closeQueues(); await closePool();
});
beforeEach(async () => {
  orgId = await resetDb();
  received.length = 0; rcptCalls = 0;
  for (const k of Object.keys(users)) delete users[k];
  Object.assign(config, { SEND_MIN_INTERVAL_SECONDS: 0, CAMPAIGN_GUARD_MIN_SAMPLE: 50 });
});

describe('campaign sending', () => {
  it('validates recipients, sends with unsubscribe headers + sender identification, and completes', async () => {
    const { a, mailboxIds } = await setup();
    await addSuppressions(a, [{ email: 'gone@rcpt.example', reason: 'unsubscribe' }]);
    const res = await createCampaign(a, { ...base, mailboxIds, start: true, recipients: [
      { email: 'Ana@Rcpt.example', vars: { first_name: 'Ana' } }, { email: 'bo@rcpt.example', vars: { first_name: 'Bo' } }, { email: 'ana@rcpt.example' },
      { email: 'gone@rcpt.example' }, { email: 'not-an-email' }, { email: 'cy@rcpt.example', name: 'Cy' }] });
    expect(res.validation.summary).toEqual({ submitted: 6, sendable: 3, invalid: 1, duplicates: 1, suppressed: 1 });
    await drain();
    const c = await getCampaign(orgId, res.campaign.id);
    expect(c.status).toBe('completed');
    expect(c.counts).toEqual({ accepted: 3 });
    expect(c.events).toEqual({ accepted: 3 });
    expect(received).toHaveLength(3);
    const ana = received.find((r) => r.to[0] === 'ana@rcpt.example')!;
    expect(ana.from).toBe(`sender0@${D}`);
    expect(ana.data).toMatch(/^Subject: Hello Ana/m);
    expect(ana.data).toMatch(/^List-Unsubscribe: <https:\/\/unsub\.test\.example\/u\/[\w-]+\.[\w-]+>/m);
    expect(ana.data).toMatch(/^List-Unsubscribe-Post: List-Unsubscribe=One-Click/m);
    expect(ana.data).toMatch(/^X-MI-Message-Id: [0-9a-f-]{36}/im);
    expect(ana.data).toContain('12 Example Street, Rajshahi 6000');
    expect(ana.data).toMatch(/From: Acme Updates <sender0@send-one\.example>/);
  });

  it('enforces the per-mailbox daily limit and never moves messages to another mailbox', async () => {
    const { a, mailboxIds } = await setup({ mailboxes: 2, dailyLimit: 2 });
    const res = await createCampaign(a, { ...base, mailboxIds: [mailboxIds[0]], start: true, recipients: ['a', 'b', 'c', 'd'].map((x) => ({ email: `${x}@rcpt.example` })) });
    await drain();
    const c = await getCampaign(orgId, res.campaign.id);
    expect(c.counts).toEqual({ accepted: 2, deferred: 2 });
    const held = await q(`SELECT mailbox_id, hold_reason, next_attempt_at FROM messages WHERE status='deferred'`);
    for (const h of held) {
      expect(h.mailbox_id).toBe(mailboxIds[0]);
      expect(h.hold_reason).toMatch(/Mailbox daily limit reached \(2\/day\)/);
      expect(new Date(h.next_attempt_at).getUTCDate()).not.toBe(new Date().getUTCDate());
    }
    expect((await one(`SELECT sending_status, sent_today FROM mailboxes WHERE id=$1`, [mailboxIds[0]]))).toEqual({ sending_status: 'limited', sent_today: 2 });
    expect((await one(`SELECT sent_today FROM mailboxes WHERE id=$1`, [mailboxIds[1]]))!.sent_today).toBe(0);
  });

  it('enforces the per-domain daily limit across mailboxes', async () => {
    const { a, mailboxIds } = await setup({ mailboxes: 2, domainLimit: 1 });
    const res = await createCampaign(a, { ...base, mailboxIds, start: true, recipients: [{ email: 'a@rcpt.example' }, { email: 'b@rcpt.example' }] });
    await drain();
    const c = await getCampaign(orgId, res.campaign.id);
    expect(c.counts).toEqual({ accepted: 1, deferred: 1 });
    expect((await one(`SELECT hold_reason FROM messages WHERE status='deferred'`))!.hold_reason).toMatch(/Domain daily limit reached \(1\/day\)/);
  });

  it('spaces sends from one mailbox and gives waiting messages sequential slots', async () => {
    Object.assign(config, { SEND_MIN_INTERVAL_SECONDS: 30 });
    const { a, mailboxIds } = await setup();
    const res = await createCampaign(a, { ...base, mailboxIds, start: true, recipients: ['a', 'b', 'c'].map((x) => ({ email: `${x}@rcpt.example` })) });
    const slots = (await q(`SELECT next_attempt_at FROM messages WHERE campaign_id=$1 ORDER BY next_attempt_at`, [res.campaign.id])).map((r) => new Date(r.next_attempt_at).getTime());
    expect(Math.round((slots[1] - slots[0]) / 1000)).toBe(30);
    expect(Math.round((slots[2] - slots[1]) / 1000)).toBe(30);
    await drain();
    expect(received).toHaveLength(1); // the others are not due yet
  });

  it('hard bounce (550 5.1.1) suppresses the recipient and is never retried', async () => {
    const { a, mailboxIds } = await setup();
    const res = await createCampaign(a, { ...base, mailboxIds, start: true, recipients: [{ email: 'unknown@rcpt.example' }] });
    expect(await drain()).toEqual(['final']);
    expect((await one(`SELECT status, last_smtp_code FROM messages`))).toEqual({ status: 'bounced', last_smtp_code: 550 });
    expect((await one(`SELECT reason FROM suppressions WHERE email='unknown@rcpt.example'`))!.reason).toBe('hard_bounce');
    expect((await getCampaign(orgId, res.campaign.id)).events).toEqual({ hard_bounce: 1 });
    await expect(createCampaign(a, { ...base, mailboxIds, recipients: [{ email: 'unknown@rcpt.example' }] })).rejects.toThrow(/No sendable recipients/);
  });

  it('retries temporary failures with backoff and gives up at the attempt cap', async () => {
    const { a, mailboxIds } = await setup();
    await createCampaign(a, { ...base, mailboxIds, start: true, recipients: [{ email: 'greylist@rcpt.example' }] });
    expect(await drain()).toEqual(['retry']);
    const m = await one(`SELECT status, attempts, next_attempt_at FROM messages`);
    expect(m!.status).toBe('deferred');
    expect(Math.round((new Date(m!.next_attempt_at).getTime() - Date.now()) / 60000)).toBe(5);
    for (let i = 0; i < 5; i++) { await q(`UPDATE messages SET next_attempt_at=now()`); await drain(1); }
    expect(await one(`SELECT status, attempts FROM messages`)).toEqual({ status: 'failed', attempts: 3 });
    expect(rcptCalls).toBe(3); // no uncontrolled retry loop
  });

  it('policy rejections are not retried and trip the mailbox circuit breaker', async () => {
    const { a, mailboxIds } = await setup();
    await createCampaign(a, { ...base, mailboxIds, start: true, recipients: ['blocked1', 'blocked2', 'blocked3', 'ok'].map((x) => ({ email: `${x}@rcpt.example` })) });
    await drain();
    const statuses = await q(`SELECT recipient, status FROM messages ORDER BY recipient`);
    expect(statuses.filter((s) => s.status === 'rejected')).toHaveLength(3);
    expect((await one(`SELECT status, sending_status, paused_reason FROM mailboxes`))).toMatchObject({ status: 'paused', sending_status: 'paused' });
    expect(statuses.find((s) => s.recipient === 'ok@rcpt.example')!.status).toBe('deferred'); // held, not reassigned
    expect(await one(`SELECT count(*)::int AS n FROM suppressions`)).toEqual({ n: 0 }); // policy blocks do not suppress the recipient
  });

  it('auth failure pauses the mailbox and holds the message instead of failing it', async () => {
    const { a, mailboxIds } = await setup();
    await setMailboxPassword(a, mailboxIds[0], 'stale-password-123');
    await q(`UPDATE mailboxes SET auth_status='ok'`);
    await createCampaign(a, { ...base, mailboxIds, start: true, recipients: [{ email: 'x@rcpt.example' }] });
    expect(await drain()).toEqual(['held']);
    expect(await one(`SELECT status, attempts, hold_reason FROM messages`)).toMatchObject({ status: 'deferred', attempts: 0, hold_reason: expect.stringMatching(/authentication failed/) });
    expect(await one(`SELECT auth_status, sending_status FROM mailboxes`)).toEqual({ auth_status: 'failed', sending_status: 'paused' });
    expect((await one(`SELECT sent_today FROM mailboxes`))!.sent_today).toBe(0); // quota released
  });

  it('checks suppression again at send time and honours pause/resume/cancel', async () => {
    const { a, mailboxIds } = await setup();
    const res = await createCampaign(a, { ...base, mailboxIds, start: false, recipients: ['a', 'b', 'c'].map((x) => ({ email: `${x}@rcpt.example` })) });
    expect(await drain()).toEqual(['skipped']); // draft: nothing sent
    await setCampaignState(a, res.campaign.id, 'start');
    await addSuppressions(a, [{ email: 'b@rcpt.example', reason: 'unsubscribe' }]); // after queuing
    await setCampaignState(a, res.campaign.id, 'pause');
    expect(await drain()).toEqual(['skipped']);
    expect(received).toHaveLength(0);
    await setCampaignState(a, res.campaign.id, 'resume');
    await drain();
    const c = await getCampaign(orgId, res.campaign.id);
    expect(c.counts).toEqual({ accepted: 2, suppressed: 1 });
    expect(received.map((r) => r.to[0]).sort()).toEqual(['a@rcpt.example', 'c@rcpt.example']);
    await expect(setCampaignState(a, res.campaign.id, 'pause')).rejects.toThrow(/Cannot pause a completed/);
  });

  it('auto-pauses a campaign whose hard-bounce rate crosses the guard', async () => {
    Object.assign(config, { CAMPAIGN_GUARD_MIN_SAMPLE: 2 });
    const { a, mailboxIds } = await setup();
    const res = await createCampaign(a, { ...base, mailboxIds, start: true, recipients: ['unknown1', 'unknown2', 'zok1', 'zok2', 'zok3'].map((x) => ({ email: `${x}@rcpt.example` })) });
    await drain();
    const c = await getCampaign(orgId, res.campaign.id);
    expect(c.status).toBe('paused');
    expect(c.paused_reason).toMatch(/Hard-bounce rate/);
    expect(c.counts.queued ?? 0).toBeGreaterThan(0);
  });

  it('only sends test messages to authorized recipients, idempotently', async () => {
    const { a, mailboxIds } = await setup();
    await expect(submitTestMessage(a, { mailboxId: mailboxIds[0], to: 'stranger@rcpt.example', subject: 'x', text: 'y' })).rejects.toThrow(/AUTHORIZED_TEST_RECIPIENTS/);
    const one1 = await submitTestMessage(a, { mailboxId: mailboxIds[0], to: 'seed@test.example', subject: 'Seed', text: 'hi', idempotencyKey: 'k-1' });
    const one2 = await submitTestMessage(a, { mailboxId: mailboxIds[0], to: 'seed@test.example', subject: 'Seed', text: 'hi', idempotencyKey: 'k-1' });
    expect(one2).toMatchObject({ messageId: one1.messageId, duplicate: true });
    await drain();
    expect(received).toHaveLength(1);
    expect(received[0].data).not.toMatch(/List-Unsubscribe/);
  });
});

describe('unsubscribe endpoint', () => {
  it('GET shows a confirmation (no side effect); one-click POST suppresses and stops pending mail', async () => {
    Object.assign(config, { SEND_MIN_INTERVAL_SECONDS: 3600 });
    const { a, mailboxIds } = await setup();
    await createCampaign(a, { ...base, mailboxIds, start: true, recipients: [{ email: 'first@rcpt.example' }] });
    await drain();
    const path = /List-Unsubscribe: <https:\/\/unsub\.test\.example(\/u\/[^>]+)>/.exec(received[0].data)![1];
    // A second campaign queued for the same recipient (still waiting on spacing)
    await createCampaign(a, { ...base, name: 'Second', mailboxIds, start: true, recipients: [{ email: 'first@rcpt.example' }] });
    const get = await app.inject({ method: 'GET', url: path });
    expect(get.statusCode).toBe(200);
    expect(get.body).toContain('Stop all further emails to <b>first@rcpt.example</b>');
    expect(await one(`SELECT count(*)::int AS n FROM suppressions`)).toEqual({ n: 0 });
    const post = await app.inject({ method: 'POST', url: path, headers: { 'content-type': 'application/x-www-form-urlencoded' }, payload: 'List-Unsubscribe=One-Click' });
    expect(post.statusCode).toBe(200);
    expect(post.body).toContain('You have been unsubscribed');
    expect(await one(`SELECT reason FROM suppressions WHERE email='first@rcpt.example'`)).toEqual({ reason: 'unsubscribe' });
    expect(await one(`SELECT status FROM messages WHERE status <> 'accepted'`)).toEqual({ status: 'suppressed' });
    expect(await one(`SELECT count(*)::int AS n FROM email_events WHERE type='unsubscribe'`)).toEqual({ n: 1 });
    await app.inject({ method: 'POST', url: path, headers: { 'content-type': 'application/x-www-form-urlencoded' }, payload: 'List-Unsubscribe=One-Click' });
    expect(await one(`SELECT count(*)::int AS n FROM email_events WHERE type='unsubscribe'`)).toEqual({ n: 1 }); // idempotent
    const bad = await app.inject({ method: 'POST', url: path.slice(0, -3) + 'abc', headers: { 'content-type': 'application/x-www-form-urlencoded' }, payload: 'x' });
    expect(bad.statusCode).toBe(400);
  });
});

describe('bounce and complaint ingestion', () => {
  async function sentMessage() {
    const { a, mailboxIds } = await setup();
    await createCampaign(a, { ...base, mailboxIds, start: true, recipients: [{ email: 'later@rcpt.example' }] });
    await drain();
    return (await one(`SELECT * FROM messages WHERE status='accepted'`))!;
  }
  const dsn = (msgId: string, status: string, action = 'failed', diag = 'smtp; 550 5.1.1 User unknown') => [
    'From: MAILER-DAEMON@mx.rcpt.example', 'To: sender0@send-one.example', 'Subject: Undelivered Mail Returned to Sender',
    'MIME-Version: 1.0', 'Content-Type: multipart/report; report-type=delivery-status; boundary="B"', '',
    '--B', 'Content-Type: text/plain', '', 'I could not deliver your message.', '',
    '--B', 'Content-Type: message/delivery-status', '', 'Reporting-MTA: dns; mx.rcpt.example', '',
    'Final-Recipient: rfc822; later@rcpt.example', `Action: ${action}`, `Status: ${status}`, `Diagnostic-Code: ${diag}`, '',
    '--B', 'Content-Type: text/rfc822-headers', '', 'From: Acme Updates <sender0@send-one.example>', 'To: later@rcpt.example', `X-MI-Message-Id: ${msgId}`, '',
    '--B--', ''].join('\r\n');

  it('async hard bounce DSN → hard_bounce + suppression; re-ingest is a no-op', async () => {
    const m = await sentMessage();
    const r1 = await ingestRawReport(orgId, dsn(m.id, '5.1.1'), { source: 'api' });
    expect(r1).toMatchObject({ duplicate: false, kind: 'dsn', applied: ['hard_bounce later@rcpt.example → suppressed'] });
    expect(await one(`SELECT status FROM messages WHERE id=$1`, [m.id])).toEqual({ status: 'bounced' });
    expect(await one(`SELECT reason FROM suppressions`)).toEqual({ reason: 'hard_bounce' });
    expect(await one(`SELECT campaign_id, message_ref FROM email_events WHERE type='hard_bounce'`)).toEqual({ campaign_id: m.campaign_id, message_ref: m.id });
    expect((await ingestRawReport(orgId, dsn(m.id, '5.1.1'), { source: 'api' })).duplicate).toBe(true);
  });

  it('delayed (4.x) is a soft bounce and 5.7.x is a rejection; neither suppresses', async () => {
    const m = await sentMessage();
    expect((await ingestRawReport(orgId, dsn(m.id, '4.4.7', 'delayed', 'smtp; 451 try later'), { source: 'api' })).applied).toEqual(['soft_bounce later@rcpt.example']);
    expect((await ingestRawReport(orgId, dsn(m.id, '5.7.1', 'failed', 'smtp; 550 5.7.1 blocked by policy'), { source: 'api' })).applied).toEqual(['rejected later@rcpt.example']);
    expect(await one(`SELECT count(*)::int AS n FROM suppressions`)).toEqual({ n: 0 });
  });

  it('ARF complaint → complaint event + suppression', async () => {
    const m = await sentMessage();
    const arf = ['From: fbl@isp.example', 'Subject: complaint', 'Content-Type: multipart/report; report-type=feedback-report; boundary="F"', '',
      '--F', 'Content-Type: text/plain', '', 'This is an abuse report', '', '--F', 'Content-Type: message/feedback-report', '',
      'Feedback-Type: abuse', 'User-Agent: ISP-FBL/1.0', 'Version: 1', 'Source-IP: 192.0.2.1', '',
      '--F', 'Content-Type: message/rfc822', '', 'From: sender0@send-one.example', 'To: later@rcpt.example', `Message-ID: <${m.id}@send-one.example>`, '', 'body', '--F--'].join('\r\n');
    const r = await ingestRawReport(orgId, arf, { source: 'api' });
    expect(r.applied).toEqual(['complaint later@rcpt.example → suppressed']);
    expect(await one(`SELECT reason, source FROM suppressions`)).toEqual({ reason: 'complaint', source: 'fbl' });
  });
});
