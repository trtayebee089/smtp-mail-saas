import crypto from 'node:crypto';
import nodemailer from 'nodemailer';
import { config } from '../config.js';
import { getPool, one, q, withTx, type Db } from '../db/pool.js';
import { composeMessage } from '../lib/compose.js';
import { badRequest, conflict, forbidden, notFound } from '../lib/errors.js';
import { backoffMs, classifySmtpError } from '../lib/smtpClassify.js';
import { signUnsubscribe, unsubscribeUrl } from '../lib/unsubscribe.js';
import { reveal } from '../lib/vault.js';
import { enqueueMessages } from '../queue/queues.js';
import { audit, type Actor } from './audit.js';
import { isSuppressed } from './suppressions.js';

/**
 * Sending engine.
 *
 * What it guarantees:
 *  - Suppression is checked immediately before every SMTP submission (not only at campaign creation).
 *  - Per-mailbox daily limit, per-domain daily limit and per-mailbox spacing are reserved atomically in Postgres
 *    before connecting, so concurrent workers can never overshoot.
 *  - A message is bound to the mailbox it was assigned to. When that mailbox is at its limit, paused or
 *    unhealthy, the message WAITS (deferred) — it is never moved to another mailbox or domain to get around a limit.
 *  - Temporary failures retry with backoff up to SEND_MAX_ATTEMPTS; permanent failures, complaints and
 *    unsubscribes are never retried.
 *  - Campaigns need a consent basis, an explicit consent confirmation, a physical address, and they always
 *    include List-Unsubscribe (one-click) and a visible unsubscribe footer.
 */

const UTC_TODAY = `(now() AT TIME ZONE 'utc')::date`;
const EMAIL = /^[^\s@<>()[\]\\,;:"]+@[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+$/i;

// ---------------- Recipient validation ----------------

export type RecipientInput = { email: string; name?: string | null; vars?: Record<string, string> };

export async function validateRecipients(orgId: string, list: RecipientInput[]) {
  const seen = new Set<string>();
  const valid: Array<RecipientInput & { email: string }> = [];
  const invalid: string[] = [];
  let duplicates = 0;
  for (const r of list) {
    const email = String(r.email ?? '').trim().toLowerCase();
    if (!EMAIL.test(email) || email.length > 254) { invalid.push(r.email); continue; }
    if (seen.has(email)) { duplicates++; continue; }
    seen.add(email);
    valid.push({ ...r, email });
  }
  const suppressedMap = new Map<string, string>();
  for (let i = 0; i < valid.length; i += 5000) {
    for (const [k, v] of await isSuppressed(orgId, valid.slice(i, i + 5000).map((r) => r.email))) suppressedMap.set(k, v);
  }
  const sendable = valid.filter((r) => !suppressedMap.has(r.email));
  return {
    sendable,
    summary: { submitted: list.length, sendable: sendable.length, invalid: invalid.length, duplicates, suppressed: suppressedMap.size },
    invalid: invalid.slice(0, 500),
    suppressed: [...suppressedMap].slice(0, 500).map(([email, reason]) => ({ email, reason })),
  };
}

// ---------------- Campaigns ----------------

export type CampaignInput = {
  name: string; fromName: string; replyTo?: string | null; subject: string; text: string; html?: string | null;
  physicalAddress: string; consentBasis: string; consentConfirmed: true; mailboxIds: string[];
  recipients: RecipientInput[]; externalRef?: string | null; start?: boolean;
};

async function sendableMailboxes(db: Db, orgId: string, ids: string[]) {
  const rows = await q(
    `SELECT m.id, m.email, m.domain_id, m.status, m.sending_status, m.daily_limit, d.status AS domain_status
     FROM mailboxes m JOIN domains d ON d.id=m.domain_id WHERE m.org_id=$1 AND m.id = ANY($2)`, [orgId, ids], db);
  const problems: string[] = [];
  for (const id of ids) {
    const m = rows.find((r) => r.id === id);
    if (!m) problems.push(`${id}: not found`);
    else if (m.status !== 'active' || !['enabled', 'limited'].includes(m.sending_status)) problems.push(`${m.email}: not active for sending (status ${m.status}, sending ${m.sending_status})`);
    else if (m.domain_status === 'suspended') problems.push(`${m.email}: domain suspended`);
  }
  if (problems.length) throw badRequest(`Some mailboxes cannot send: ${problems.join('; ')}`);
  return rows;
}

export async function createCampaign(actor: Actor, input: CampaignInput) {
  if (input.consentConfirmed !== true) throw badRequest('You must confirm that every recipient has consented to receive this campaign');
  if (!input.mailboxIds?.length) throw badRequest('Select at least one authorised sending mailbox');
  if (!input.recipients?.length) throw badRequest('No recipients');
  if (input.recipients.length > 50_000) throw badRequest('At most 50,000 recipients per campaign');
  if (/[\r\n]/.test(input.subject)) throw badRequest('Subject must be a single line');
  if (!input.text?.trim()) throw badRequest('Text body is required');
  const v = await validateRecipients(actor.orgId, input.recipients);
  if (!v.sendable.length) throw badRequest('No sendable recipients after validation and suppression checks', v.summary);

  const result = await withTx(async (db) => {
    const boxes = await sendableMailboxes(db, actor.orgId, [...new Set(input.mailboxIds)]);
    const c = await one(
      `INSERT INTO campaigns (org_id, name, status, from_name, reply_to, subject, text_body, html_body, physical_address, consent_basis,
         consent_confirmed_by, consent_confirmed_token, external_ref, total_recipients, created_by_label)
       VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9,$10,$11,$12,$13,$14,$15) RETURNING *`,
      [actor.orgId, input.name, input.start ? 'queued' : 'draft', input.fromName, input.replyTo ?? null, input.subject, input.text, input.html ?? null,
        input.physicalAddress, input.consentBasis, actor.userId ?? null, actor.tokenId ?? null, input.externalRef ?? null, v.sendable.length, actor.label], db);
    for (const b of boxes) await q(`INSERT INTO campaign_mailboxes (campaign_id, mailbox_id) VALUES ($1,$2)`, [c!.id, b.id], db);
    // Assignment is fixed at creation (round-robin over the authorised mailboxes) and never changes afterwards.
    const chunk = 1000;
    for (let i = 0; i < v.sendable.length; i += chunk) {
      const part = v.sendable.slice(i, i + chunk);
      const ids: string[] = [], mbx: string[] = [], dom: string[] = [], rcpt: string[] = [], names: (string | null)[] = [], vars: string[] = [];
      part.forEach((r, j) => {
        const b = boxes[(i + j) % boxes.length];
        ids.push(crypto.randomUUID()); mbx.push(b.id); dom.push(b.domain_id); rcpt.push(r.email); names.push(r.name ?? null);
        vars.push(JSON.stringify(Object.fromEntries(Object.entries(r.vars ?? {}).map(([k, val]) => [k.toLowerCase(), String(val)]))));
      });
      await q(
        `INSERT INTO messages (id, org_id, campaign_id, mailbox_id, domain_id, recipient, recipient_name, variables, status)
         SELECT u.id, $1, $2, u.mbx, u.dom, u.rcpt, u.name, u.vars::jsonb, 'queued'
         FROM unnest($3::uuid[], $4::uuid[], $5::uuid[], $6::text[], $7::text[], $8::text[]) AS u(id, mbx, dom, rcpt, name, vars)
         ON CONFLICT DO NOTHING`,
        [actor.orgId, c!.id, ids, mbx, dom, rcpt, names, vars], db);
    }
    await audit(actor, 'campaign.create', { type: 'campaign', id: c!.id }, { name: input.name, recipients: v.sendable.length, mailboxes: boxes.length, consentBasis: input.consentBasis, started: !!input.start }, db);
    return c!;
  });
  if (input.start) await enqueueCampaign(result.id);
  return { campaign: await getCampaign(actor.orgId, result.id), validation: { summary: v.summary, invalid: v.invalid, suppressed: v.suppressed } };
}

/**
 * Schedules a campaign: due messages get staggered send slots per mailbox (rank × SEND_MIN_INTERVAL_SECONDS),
 * so workers do not wake thousands of jobs that would only wait for the same mailbox.
 */
async function enqueueCampaign(campaignId: string) {
  await q(
    `UPDATE messages x SET next_attempt_at = now() + make_interval(secs => s.rn * $2), updated_at = now()
     FROM (SELECT id, row_number() OVER (PARTITION BY mailbox_id ORDER BY created_at, id) - 1 AS rn
           FROM messages WHERE campaign_id=$1 AND status IN ('queued','deferred') AND next_attempt_at <= now()) s
     WHERE x.id = s.id`, [campaignId, config.SEND_MIN_INTERVAL_SECONDS]);
  const rows = await q(`SELECT id, attempts, next_attempt_at FROM messages WHERE campaign_id=$1 AND status IN ('queued','deferred')`, [campaignId]);
  await enqueueMessages(rows.map((r) => ({ id: r.id, attempt: r.attempts, at: new Date(r.next_attempt_at) })));
}

export async function setCampaignState(actor: Actor, id: string, action: 'start' | 'pause' | 'resume' | 'cancel', reason?: string) {
  const c = await one(`SELECT * FROM campaigns WHERE id=$1 AND org_id=$2`, [id, actor.orgId]);
  if (!c) throw notFound('Campaign');
  const allowed: Record<string, string[]> = { start: ['draft'], pause: ['queued', 'sending'], resume: ['paused'], cancel: ['draft', 'queued', 'sending', 'paused'] };
  if (!allowed[action].includes(c.status)) throw conflict(`Cannot ${action} a ${c.status} campaign`);
  if (action === 'start' || action === 'resume') {
    // Re-check that the authorised mailboxes can still send.
    const boxes = await q(`SELECT mailbox_id FROM campaign_mailboxes WHERE campaign_id=$1`, [id]);
    await sendableMailboxes(getPool(), actor.orgId, boxes.map((b) => b.mailbox_id)).catch((e) => {
      if (action === 'start') throw e; // resume is allowed: messages on unavailable mailboxes simply wait
    });
    await q(`UPDATE campaigns SET status='queued', paused_reason=NULL, updated_at=now() WHERE id=$1`, [id]);
    await enqueueCampaign(id);
  } else if (action === 'pause') {
    await q(`UPDATE campaigns SET status='paused', paused_reason=$2, updated_at=now() WHERE id=$1`, [id, reason ?? 'Paused by operator']);
  } else {
    await withTx(async (db) => {
      await q(`UPDATE campaigns SET status='cancelled', completed_at=now(), updated_at=now() WHERE id=$1`, [id], db);
      await q(`UPDATE messages SET status='cancelled', hold_reason='Campaign cancelled', updated_at=now() WHERE campaign_id=$1 AND status IN ('queued','deferred')`, [id], db);
    });
  }
  await audit(actor, `campaign.${action}`, { type: 'campaign', id }, { reason });
  return getCampaign(actor.orgId, id);
}

export async function getCampaign(orgId: string, id: string) {
  const c = await one(`SELECT * FROM campaigns WHERE id=$1 AND org_id=$2`, [id, orgId]);
  if (!c) throw notFound('Campaign');
  const counts = Object.fromEntries((await q(`SELECT status, count(*)::int AS n FROM messages WHERE campaign_id=$1 GROUP BY status`, [id])).map((r) => [r.status, r.n]));
  const events = Object.fromEntries((await q(`SELECT type, count(*)::int AS n FROM email_events WHERE campaign_id=$1 GROUP BY type`, [id])).map((r) => [r.type, r.n]));
  const mailboxes = await q(
    `SELECT m.id, m.email, m.status, m.sending_status, m.daily_limit,
       CASE WHEN m.sent_today_date = ${UTC_TODAY} THEN m.sent_today ELSE 0 END AS sent_today,
       count(x.*) FILTER (WHERE x.status IN ('queued','deferred','sending'))::int AS pending,
       count(x.*) FILTER (WHERE x.status = 'accepted')::int AS accepted
     FROM campaign_mailboxes cm JOIN mailboxes m ON m.id=cm.mailbox_id LEFT JOIN messages x ON x.mailbox_id=m.id AND x.campaign_id=cm.campaign_id
     WHERE cm.campaign_id=$1 GROUP BY m.id ORDER BY m.email`, [id]);
  const accepted = counts.accepted ?? 0;
  const rate = (n: number) => (accepted ? Math.round((n / accepted) * 10000) / 100 : null);
  return {
    ...c, counts, events, mailboxes,
    rates: { hardBounce: rate(events.hard_bounce ?? 0), complaint: rate(events.complaint ?? 0), unsubscribe: rate(events.unsubscribe ?? 0) },
    note: '"accepted" = accepted by our SMTP submission server. Delivery and inbox placement are not measured here.',
  };
}

export async function listCampaigns(orgId: string, limit = 50) {
  return q(
    `SELECT c.id, c.name, c.status, c.total_recipients, c.created_at, c.started_at, c.completed_at, c.paused_reason, c.created_by_label,
       count(m.*) FILTER (WHERE m.status='accepted')::int AS accepted,
       count(m.*) FILTER (WHERE m.status IN ('queued','deferred','sending'))::int AS pending,
       count(m.*) FILTER (WHERE m.status IN ('rejected','bounced','failed'))::int AS failed,
       count(m.*) FILTER (WHERE m.status='suppressed')::int AS suppressed
     FROM campaigns c LEFT JOIN messages m ON m.campaign_id=c.id WHERE c.org_id=$1 GROUP BY c.id ORDER BY c.created_at DESC LIMIT $2`, [orgId, limit]);
}

export async function listCampaignMessages(orgId: string, id: string, f: { page: number; pageSize: number; status?: string }) {
  const params: unknown[] = [id, orgId];
  let where = 'WHERE x.campaign_id=$1 AND x.org_id=$2';
  if (f.status) { params.push(f.status); where += ` AND x.status = $${params.length}::message_status`; }
  const [items, total] = await Promise.all([
    q(`SELECT x.id, x.recipient, x.status, x.attempts, x.next_attempt_at, x.hold_reason, x.last_smtp_code, x.last_response, x.sent_at, m.email AS mailbox
       FROM messages x JOIN mailboxes m ON m.id=x.mailbox_id ${where} ORDER BY x.updated_at DESC LIMIT ${f.pageSize} OFFSET ${(f.page - 1) * f.pageSize}`, params),
    one(`SELECT count(*)::int AS n FROM messages x ${where}`, params),
  ]);
  return { items, total: total!.n, page: f.page, pageSize: f.pageSize };
}

// ---------------- Test messages ----------------

/** Single test message, only to AUTHORIZED_TEST_RECIPIENTS. Real recipients go through campaigns (consent + unsubscribe). */
export async function submitTestMessage(actor: Actor, input: { mailboxId: string; to: string; subject: string; text: string; idempotencyKey?: string | null }) {
  const to = input.to.trim().toLowerCase();
  if (!config.authorizedTestRecipients.includes(to)) throw forbidden('Test messages may only go to AUTHORIZED_TEST_RECIPIENTS. Use a campaign for real recipients.');
  if (input.idempotencyKey) {
    const ex = await one(`SELECT id, status FROM messages WHERE org_id=$1 AND idempotency_key=$2`, [actor.orgId, input.idempotencyKey]);
    if (ex) return { messageId: ex.id, status: ex.status, duplicate: true };
  }
  const m = await one(`SELECT id, domain_id, status, sending_status FROM mailboxes WHERE id=$1 AND org_id=$2`, [input.mailboxId, actor.orgId]);
  if (!m) throw notFound('Mailbox');
  if (m.status !== 'active' || !['enabled', 'limited'].includes(m.sending_status)) throw badRequest(`Mailbox is not active for sending (status ${m.status})`);
  const row = await one(
    `INSERT INTO messages (org_id, mailbox_id, domain_id, recipient, kind, subject, text_body, idempotency_key)
     VALUES ($1,$2,$3,$4,'test',$5,$6,$7) ON CONFLICT (org_id, idempotency_key) WHERE idempotency_key IS NOT NULL DO NOTHING RETURNING id`,
    [actor.orgId, m.id, m.domain_id, to, input.subject.replace(/[\r\n]+/g, ' '), input.text, input.idempotencyKey ?? null]);
  if (!row) {
    const ex = await one(`SELECT id, status FROM messages WHERE org_id=$1 AND idempotency_key=$2`, [actor.orgId, input.idempotencyKey]);
    return { messageId: ex!.id, status: ex!.status, duplicate: true };
  }
  await enqueueMessages([{ id: row.id, attempt: 0, at: new Date() }]);
  await audit(actor, 'message.test_submit', { type: 'message', id: row.id }, { mailbox: input.mailboxId, to });
  return { messageId: row.id, status: 'queued', duplicate: false };
}

export async function getMessage(orgId: string, id: string) {
  const m = await one(`SELECT x.id, x.campaign_id, x.kind, x.recipient, x.status, x.attempts, x.next_attempt_at, x.hold_reason, x.last_smtp_code, x.last_response,
     x.message_id_header, x.sent_at, x.created_at, mb.email AS mailbox FROM messages x JOIN mailboxes mb ON mb.id=x.mailbox_id WHERE x.id=$1 AND x.org_id=$2`, [id, orgId]);
  if (!m) throw notFound('Message');
  const events = await q(`SELECT type, smtp_code, detail, source, occurred_at FROM email_events WHERE message_ref=$1 ORDER BY occurred_at`, [id]);
  return { ...m, events };
}

/** Remaining capacity today (UTC) per mailbox and its domain. */
export async function sendingLimits(orgId: string, mailboxIds?: string[]) {
  const params: unknown[] = [orgId];
  let filter = '';
  if (mailboxIds?.length) { params.push(mailboxIds); filter = 'AND m.id = ANY($2)'; }
  return q(
    `SELECT m.id, m.email, m.status, m.sending_status, m.daily_limit,
       CASE WHEN m.sent_today_date = ${UTC_TODAY} THEN m.sent_today ELSE 0 END AS mailbox_sent_today,
       d.name AS domain, COALESCE(d.daily_limit, p.domain_daily_limit) AS domain_daily_limit,
       CASE WHEN d.sent_today_date = ${UTC_TODAY} THEN d.sent_today ELSE 0 END AS domain_sent_today,
       GREATEST(0, LEAST(
         m.daily_limit - CASE WHEN m.sent_today_date = ${UTC_TODAY} THEN m.sent_today ELSE 0 END,
         COALESCE(COALESCE(d.daily_limit, p.domain_daily_limit) - CASE WHEN d.sent_today_date = ${UTC_TODAY} THEN d.sent_today ELSE 0 END, 2147483647)
       )) AS remaining_today,
       m.next_send_at
     FROM mailboxes m JOIN domains d ON d.id=m.domain_id JOIN providers p ON p.id=m.provider_id
     WHERE m.org_id=$1 ${filter} ORDER BY m.email LIMIT 5000`, params);
}

// ---------------- Worker: process one message ----------------

export type SendOutcome =
  | { outcome: 'accepted' } | { outcome: 'skipped'; reason: string } | { outcome: 'held'; until: Date; reason: string }
  | { outcome: 'retry'; until: Date; reason: string } | { outcome: 'final'; status: string; reason: string };

type SendOverrides = { allowInvalidCerts?: boolean; now?: () => Date };
let overrides: SendOverrides = {};
export function _setSendOverrides(o: SendOverrides) { overrides = o; }

const nextUtcMidnight = () => { const d = new Date(); d.setUTCHours(24, 1, 0, 0); return d; };

/** Next free send slot for a mailbox: after its next_send_at and after every message already waiting for spacing. */
async function spacingSlot(mailboxId: string, nextSendAt: Date): Promise<Date> {
  const r = await one(`SELECT max(next_attempt_at) AS last FROM messages WHERE mailbox_id=$1 AND status='deferred' AND hold_reason='Mailbox spacing interval'`, [mailboxId]);
  const last = r?.last ? new Date(r.last) : null;
  if (!last || last < nextSendAt) return nextSendAt;
  return new Date(last.getTime() + config.SEND_MIN_INTERVAL_SECONDS * 1000);
}

async function hold(id: string, until: Date, reason: string, attemptsBack = true): Promise<SendOutcome> {
  await q(`UPDATE messages SET status='deferred', next_attempt_at=$2, hold_reason=$3, attempts = attempts - $4::int, updated_at=now() WHERE id=$1`,
    [id, until, reason, attemptsBack ? 1 : 0]);
  return { outcome: 'held', until, reason };
}

async function recordEvent(db: Db, msg: any, type: string, code: number | null, detail: string | null, source: string) {
  await q(`INSERT INTO email_events (org_id, mailbox_id, domain_id, message_ref, campaign_id, recipient, type, smtp_code, detail, source, message_id)
           VALUES ($1,$2,$3,$4,$5,$6,$7::email_event_type,$8,$9,$10,$11)`,
    [msg.org_id, msg.mailbox_id, msg.domain_id, msg.id, msg.campaign_id, msg.recipient, type, code, detail?.slice(0, 1000) ?? null, source, msg.message_id_header ?? null], db);
}

async function releaseQuota(db: Db, msg: any) {
  await q(`UPDATE mailboxes SET sent_today = GREATEST(sent_today - 1, 0) WHERE id=$1 AND sent_today_date = ${UTC_TODAY}`, [msg.mailbox_id], db);
  await q(`UPDATE domains SET sent_today = GREATEST(sent_today - 1, 0) WHERE id=$1 AND sent_today_date = ${UTC_TODAY}`, [msg.domain_id], db);
}

export async function maybeCompleteCampaign(campaignId: string | null, db: Db = getPool()) {
  if (!campaignId) return;
  await q(`UPDATE campaigns SET status='completed', completed_at=now(), updated_at=now()
           WHERE id=$1 AND status IN ('queued','sending')
             AND NOT EXISTS (SELECT 1 FROM messages WHERE campaign_id=$1 AND status IN ('queued','deferred','sending'))`, [campaignId], db);
}

/** Auto-pause a campaign whose bounce or complaint rate crosses the configured guard. */
export async function evaluateCampaignGuards(campaignId: string | null) {
  if (!campaignId) return null;
  const r = await one(
    `SELECT (SELECT count(*) FROM messages WHERE campaign_id=$1 AND status IN ('accepted','bounced'))::int AS attempted,
            count(*) FILTER (WHERE type='hard_bounce')::int AS hard, count(*) FILTER (WHERE type='complaint')::int AS complaints
     FROM email_events WHERE campaign_id=$1`, [campaignId]);
  if (!r || r.attempted < config.CAMPAIGN_GUARD_MIN_SAMPLE) return null;
  let reason: string | null = null;
  if (r.hard / r.attempted > config.CAMPAIGN_MAX_HARD_BOUNCE_RATE) reason = `Hard-bounce rate ${(100 * r.hard / r.attempted).toFixed(2)}% exceeds ${(100 * config.CAMPAIGN_MAX_HARD_BOUNCE_RATE).toFixed(2)}%: clean the list before resuming`;
  else if (r.complaints / r.attempted > config.CAMPAIGN_MAX_COMPLAINT_RATE) reason = `Complaint rate ${(100 * r.complaints / r.attempted).toFixed(2)}% exceeds ${(100 * config.CAMPAIGN_MAX_COMPLAINT_RATE).toFixed(2)}%: review consent and content before resuming`;
  if (!reason) return null;
  const upd = await one(`UPDATE campaigns SET status='paused', paused_reason=$2, updated_at=now() WHERE id=$1 AND status IN ('queued','sending') RETURNING org_id`, [campaignId, reason]);
  if (upd) await audit({ orgId: upd.org_id, label: 'system', role: 'owner' }, 'campaign.auto_pause', { type: 'campaign', id: campaignId }, { reason });
  return reason;
}

export async function processMessage(messageId: string): Promise<SendOutcome> {
  const db = getPool();
  const msg = await one(
    `UPDATE messages SET status='sending', attempts=attempts+1, updated_at=now()
     WHERE id=$1 AND (status IN ('queued','deferred') OR (status='sending' AND updated_at < now() - interval '10 minutes'))
       AND next_attempt_at <= now() + interval '2 seconds' RETURNING *`, [messageId]);
  if (!msg) return { outcome: 'skipped', reason: 'not due or already handled' };

  // Campaign gate
  let campaign: any = null;
  if (msg.campaign_id) {
    campaign = await one(`SELECT * FROM campaigns WHERE id=$1`, [msg.campaign_id]);
    if (!campaign || campaign.status === 'cancelled') {
      await q(`UPDATE messages SET status='cancelled', hold_reason='Campaign cancelled', updated_at=now() WHERE id=$1`, [msg.id]);
      return { outcome: 'final', status: 'cancelled', reason: 'campaign cancelled' };
    }
    if (campaign.status === 'paused' || campaign.status === 'draft') {
      await q(`UPDATE messages SET status='queued', attempts=attempts-1, hold_reason=$2, updated_at=now() WHERE id=$1`, [msg.id, `Campaign ${campaign.status}`]);
      return { outcome: 'skipped', reason: `campaign ${campaign.status}` };
    }
    if (campaign.status === 'queued') await q(`UPDATE campaigns SET status='sending', started_at=COALESCE(started_at, now()), updated_at=now() WHERE id=$1 AND status='queued'`, [campaign.id]);
  }

  // Suppression gate — checked at send time, every time.
  const sup = await isSuppressed(msg.org_id, [msg.recipient]);
  if (sup.size) {
    await q(`UPDATE messages SET status='suppressed', hold_reason=$2, updated_at=now() WHERE id=$1`, [msg.id, `Recipient suppressed (${[...sup.values()][0]})`]);
    await maybeCompleteCampaign(msg.campaign_id);
    return { outcome: 'final', status: 'suppressed', reason: 'recipient suppressed' };
  }

  const mb = await one(
    `SELECT m.*, d.name AS domain_name, d.status AS domain_status, COALESCE(d.daily_limit, p.domain_daily_limit) AS domain_limit,
            p.connect_timeout_ms, p.auth_timeout_ms
     FROM mailboxes m JOIN domains d ON d.id=m.domain_id JOIN providers p ON p.id=m.provider_id WHERE m.id=$1`, [msg.mailbox_id]);
  // Health gate: the message waits for ITS mailbox; it is never reassigned.
  if (mb.status !== 'active' || !['enabled', 'limited'].includes(mb.sending_status) || !mb.credential_id) {
    return hold(msg.id, new Date(Date.now() + 3600_000), `Mailbox not available for sending (status ${mb.status}, sending ${mb.sending_status})`);
  }
  if (mb.domain_status === 'suspended') return hold(msg.id, new Date(Date.now() + 3600_000), 'Domain suspended');
  if (mb.next_send_at && new Date(mb.next_send_at) > new Date()) {
    return hold(msg.id, await spacingSlot(mb.id, new Date(mb.next_send_at)), 'Mailbox spacing interval');
  }

  // Atomic reservation of mailbox + domain quota and spacing.
  const reserved = await withTx(async (tx) => {
    const m2 = await one(
      `UPDATE mailboxes SET
         sent_today = CASE WHEN sent_today_date = ${UTC_TODAY} THEN sent_today + 1 ELSE 1 END, sent_today_date = ${UTC_TODAY},
         next_send_at = now() + make_interval(secs => $2), sending_status = 'enabled'
       WHERE id=$1 AND (next_send_at IS NULL OR next_send_at <= now())
         AND (sent_today_date IS DISTINCT FROM ${UTC_TODAY} OR sent_today < daily_limit) RETURNING id`,
      [mb.id, config.SEND_MIN_INTERVAL_SECONDS], tx);
    if (!m2) return 'mailbox';
    if (mb.domain_limit != null) {
      const d2 = await one(
        `UPDATE domains SET sent_today = CASE WHEN sent_today_date = ${UTC_TODAY} THEN sent_today + 1 ELSE 1 END, sent_today_date = ${UTC_TODAY}
         WHERE id=$1 AND (sent_today_date IS DISTINCT FROM ${UTC_TODAY} OR sent_today < $2) RETURNING id`, [mb.domain_id, mb.domain_limit], tx);
      if (!d2) throw Object.assign(new Error('domain limit'), { limit: 'domain' });
    } else {
      await q(`UPDATE domains SET sent_today = CASE WHEN sent_today_date = ${UTC_TODAY} THEN sent_today + 1 ELSE 1 END, sent_today_date = ${UTC_TODAY} WHERE id=$1`, [mb.domain_id], tx);
    }
    return 'ok';
  }).catch((e) => (e.limit === 'domain' ? 'domain' : Promise.reject(e)));

  if (reserved !== 'ok') {
    const fresh = await one(`SELECT next_send_at, sent_today, sent_today_date = ${UTC_TODAY} AS today FROM mailboxes WHERE id=$1`, [mb.id]);
    if (reserved === 'mailbox' && fresh.next_send_at && new Date(fresh.next_send_at) > new Date() && (!fresh.today || fresh.sent_today < mb.daily_limit)) {
      return hold(msg.id, await spacingSlot(mb.id, new Date(fresh.next_send_at)), 'Mailbox spacing interval');
    }
    if (reserved === 'mailbox') await q(`UPDATE mailboxes SET sending_status='limited' WHERE id=$1 AND sending_status='enabled'`, [mb.id]);
    return hold(msg.id, nextUtcMidnight(), reserved === 'mailbox' ? `Mailbox daily limit reached (${mb.daily_limit}/day)` : `Domain daily limit reached (${mb.domain_limit}/day)`);
  }

  // Compose
  const vars: Record<string, string> = { ...(msg.variables ?? {}) };
  let mail;
  if (msg.kind === 'seed') {
    // Inbox-placement probe to one of OUR seed inboxes. Mirrors real campaign mail (unsubscribe + footer) when requested.
    const meta = msg.meta ?? {};
    const url = meta.includeUnsubscribe ? unsubscribeUrl(signUnsubscribe({ o: msg.org_id, e: msg.recipient, c: null, m: msg.id })) : null;
    if (url) vars.unsubscribe_url = url;
    mail = composeMessage({ messageId: msg.id, from: { name: meta.fromName ?? mb.email, address: mb.email }, to: { address: msg.recipient },
      subject: msg.subject, text: msg.text_body, vars, unsubscribeUrl: url, physicalAddress: meta.physicalAddress ?? null,
      extraHeaders: { 'X-MI-Seed-Token': String(meta.seedToken ?? '') } });
  } else if (msg.kind === 'test') {
    mail = composeMessage({ messageId: msg.id, from: { name: mb.first_name ? `${mb.first_name} ${mb.last_name ?? ''}`.trim() : mb.email, address: mb.email },
      to: { address: msg.recipient }, subject: msg.subject, text: msg.text_body, vars });
  } else {
    const token = signUnsubscribe({ o: msg.org_id, e: msg.recipient, c: msg.campaign_id, m: msg.id });
    const url = unsubscribeUrl(token);
    vars.unsubscribe_url = url;
    mail = composeMessage({ messageId: msg.id, from: { name: campaign.from_name, address: mb.email }, to: { name: msg.recipient_name, address: msg.recipient },
      replyTo: campaign.reply_to, subject: campaign.subject, text: campaign.text_body, html: campaign.html_body, vars,
      unsubscribeUrl: url, physicalAddress: campaign.physical_address });
  }
  const messageIdHeader = String(mail.messageId);
  await q(`UPDATE messages SET message_id_header=$2 WHERE id=$1`, [msg.id, messageIdHeader]);
  msg.message_id_header = messageIdHeader;

  // Submit
  const password = await reveal(db, mb.credential_id);
  const allowInvalid = overrides.allowInvalidCerts ?? (config.SMTP_PROBE_ALLOW_INVALID_CERTS && !config.isProd);
  const transport = nodemailer.createTransport({
    host: mb.smtp_host, port: mb.smtp_port, secure: mb.smtp_security === 'ssl', requireTLS: mb.smtp_security === 'starttls',
    ignoreTLS: false, auth: { user: mb.smtp_username || mb.email, pass: password }, name: config.SMTP_PROBE_EHLO_NAME,
    connectionTimeout: mb.connect_timeout_ms, greetingTimeout: mb.connect_timeout_ms, socketTimeout: Math.max(mb.auth_timeout_ms, 30000),
    tls: { rejectUnauthorized: !allowInvalid, servername: /^\d+\.\d+\.\d+\.\d+$/.test(mb.smtp_host) ? undefined : mb.smtp_host },
  });
  try {
    if (mb.smtp_security === 'none') throw Object.assign(new Error('Unencrypted SMTP is not allowed'), { code: 'ECONFIG' });
    const info = await transport.sendMail(mail);
    const code = Number(/^\d{3}/.exec(info.response ?? '')?.[0] ?? 250);
    await withTx(async (tx) => {
      await q(`UPDATE messages SET status='accepted', sent_at=now(), last_smtp_code=$2, last_response=$3, hold_reason=NULL, updated_at=now() WHERE id=$1`,
        [msg.id, code, info.response?.slice(0, 1000) ?? null], tx);
      await q(`UPDATE mailboxes SET consecutive_rejections=0 WHERE id=$1`, [mb.id], tx);
      await recordEvent(tx, msg, 'accepted', code, info.response ?? null, 'smtp_session');
    });
    await maybeCompleteCampaign(msg.campaign_id);
    return { outcome: 'accepted' };
  } catch (err: any) {
    const o = classifySmtpError(err);
    if (o.kind === 'auth') {
      await withTx(async (tx) => {
        await releaseQuota(tx, msg);
        await q(`UPDATE mailboxes SET auth_status='failed', status='warning', sending_status='paused', paused_reason=$2, last_error=$2, updated_at=now() WHERE id=$1`,
          [mb.id, `SMTP authentication failed while sending: ${o.text.slice(0, 300)}`], tx);
      });
      return hold(msg.id, new Date(Date.now() + 3600_000), 'Mailbox authentication failed; mailbox paused for investigation');
    }
    if (o.kind === 'temporary') {
      await releaseQuota(db, msg);
      if (o.code) await recordEvent(db, msg, 'deferred', o.code, o.text, 'smtp_session');
      if (msg.attempts >= config.SEND_MAX_ATTEMPTS) {
        await q(`UPDATE messages SET status='failed', last_smtp_code=$2, last_response=$3, hold_reason='Max attempts reached', updated_at=now() WHERE id=$1`, [msg.id, o.code, o.text]);
        await maybeCompleteCampaign(msg.campaign_id);
        return { outcome: 'final', status: 'failed', reason: `gave up after ${msg.attempts} attempts: ${o.text}` };
      }
      const until = new Date(Date.now() + backoffMs(msg.attempts));
      await q(`UPDATE messages SET status='deferred', next_attempt_at=$2, last_smtp_code=$3, last_response=$4, hold_reason='Temporary failure; retrying', updated_at=now() WHERE id=$1`,
        [msg.id, until, o.code, o.text]);
      return { outcome: 'retry', until, reason: o.text };
    }
    // Permanent: never retried.
    await withTx(async (tx) => {
      await releaseQuota(tx, msg);
      if (o.kind === 'hard_bounce') {
        await q(`UPDATE messages SET status='bounced', last_smtp_code=$2, last_response=$3, hold_reason=NULL, updated_at=now() WHERE id=$1`, [msg.id, o.code, o.text], tx);
        await recordEvent(tx, msg, 'hard_bounce', o.code, o.text, 'smtp_session');
        await q(`INSERT INTO suppressions (org_id, email, reason, source) VALUES ($1,$2,'hard_bounce',$3) ON CONFLICT (org_id, email) DO NOTHING`,
          [msg.org_id, msg.recipient, `smtp ${o.code} ${o.enhanced ?? ''}`.trim()], tx);
      } else {
        await q(`UPDATE messages SET status='rejected', last_smtp_code=$2, last_response=$3, hold_reason=NULL, updated_at=now() WHERE id=$1`, [msg.id, o.code, o.text], tx);
        await recordEvent(tx, msg, 'rejected', o.code, o.text, 'smtp_session');
        const r = await one(`UPDATE mailboxes SET consecutive_rejections = consecutive_rejections + 1 WHERE id=$1 RETURNING consecutive_rejections`, [mb.id], tx);
        if (r!.consecutive_rejections >= config.MAILBOX_PAUSE_AFTER_REJECTIONS) {
          await q(`UPDATE mailboxes SET sending_status='paused', status='paused', paused_reason=$2, updated_at=now() WHERE id=$1`,
            [mb.id, `Auto-paused after ${r!.consecutive_rejections} consecutive policy rejections (last: ${o.text.slice(0, 200)})`], tx);
        }
      }
    });
    await evaluateCampaignGuards(msg.campaign_id);
    await maybeCompleteCampaign(msg.campaign_id);
    return { outcome: 'final', status: o.kind === 'hard_bounce' ? 'bounced' : 'rejected', reason: o.text };
  } finally {
    transport.close();
  }
}
