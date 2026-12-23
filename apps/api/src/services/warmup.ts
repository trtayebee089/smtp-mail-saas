import { pushDailyLimits } from './serverLimits.js';
import { config } from '../config.js';
import { one, q, withTx } from '../db/pool.js';
import { badRequest } from '../lib/errors.js';
import { audit, systemActor, type Actor } from './audit.js';

/**
 * Volume ramp ("warm-up") for new mailboxes and new infrastructure.
 *
 * This only raises a mailbox's own daily_limit step by step. It sends nothing and fakes no engagement.
 * A step is taken only when the mailbox is healthy on measured data:
 *  - status active and not paused;
 *  - hard-bounce and complaint rates over the last 7 days within the pilot thresholds (once there is a sample);
 *  - the mailbox actually used at least half of its current limit on some day since the last step, so the
 *    limit never runs far ahead of real, consented volume.
 * Otherwise the mailbox is HELD at its current limit with the reason recorded. The ramp never lowers a limit on its
 * own; campaign guards and reputation monitoring already pause sending when things go wrong.
 */

export type WarmupInput = { mailboxIds: string[]; startLimit: number; increment: number; target: number; everyDays?: number };

const UTC_TODAY = `(now() AT TIME ZONE 'utc')::date`;
const MIN_SAMPLE = 20;

export async function startWarmup(actor: Actor, input: WarmupInput) {
  const { startLimit, increment, target } = input;
  const everyDays = input.everyDays ?? 1;
  if (!input.mailboxIds.length) throw badRequest('Select at least one mailbox');
  if (input.mailboxIds.length > 5000) throw badRequest('At most 5000 mailboxes at a time');
  if (!(Number.isInteger(startLimit) && startLimit >= 1)) throw badRequest('Start limit must be at least 1');
  if (!(Number.isInteger(increment) && increment >= 1)) throw badRequest('Increment must be at least 1');
  if (!(Number.isInteger(target) && target >= startLimit && target <= 2000)) throw badRequest('Target must be between the start limit and 2000');
  if (!(Number.isInteger(everyDays) && everyDays >= 1 && everyDays <= 30)) throw badRequest('Step interval must be 1–30 days');
  const res = await withTx(async (db) => {
    const rows = await q(
      `UPDATE mailboxes SET daily_limit=$3, warmup_status='ramping', warmup_increment=$4, warmup_target=$5, warmup_every_days=$6,
              warmup_started_at=now(), warmup_last_step_date=${UTC_TODAY}, warmup_note=$7, updated_at=now()
       WHERE org_id=$1 AND id = ANY($2::uuid[]) AND status <> 'disabled' RETURNING id`,
      [actor.orgId, input.mailboxIds, startLimit, increment, target, everyDays, `Started at ${startLimit}/day`], db);
    await audit(actor, 'warmup.start', { type: 'mailbox', id: null }, { mailboxes: rows.length, startLimit, increment, target, everyDays }, db);
    return { updated: rows.length, skipped: input.mailboxIds.length - rows.length, ids: rows.map((r: any) => r.id as string) };
  });
  // The mail server enforces the limit itself. One that cannot be reached keeps its old limit; limits:sync repairs it.
  const { ids, ...out } = res;
  const pushed = await pushDailyLimits(actor.orgId, ids).catch(() => ({ pushed: 0, failed: ids.length }));
  return pushed.failed ? { ...out, serverLimitFailed: pushed.failed } : out;
}

export async function stopWarmup(actor: Actor, mailboxIds: string[]) {
  const rows = await q(
    `UPDATE mailboxes SET warmup_status='stopped', warmup_note='Stopped by operator; limit kept at ' || daily_limit || '/day', updated_at=now()
     WHERE org_id=$1 AND id = ANY($2::uuid[]) AND warmup_status IN ('ramping','held') RETURNING id`, [actor.orgId, mailboxIds]);
  await audit(actor, 'warmup.stop', { type: 'mailbox', id: null }, { mailboxes: rows.length });
  return { updated: rows.length };
}

type Health = { accepted: number; hard: number; complaints: number; peakDay: number };

async function health(mailboxId: string, sinceDate: string | null): Promise<Health> {
  const r = await one<any>(
    `SELECT count(*) FILTER (WHERE type='accepted' AND occurred_at > now() - interval '7 days')::int AS accepted,
            count(*) FILTER (WHERE type='hard_bounce' AND occurred_at > now() - interval '7 days')::int AS hard,
            count(*) FILTER (WHERE type='complaint' AND occurred_at > now() - interval '7 days')::int AS complaints,
            coalesce((SELECT max(n) FROM (SELECT count(*)::int AS n FROM email_events
                       WHERE mailbox_id=$1 AND type='accepted' AND (occurred_at AT TIME ZONE 'utc')::date >= coalesce($2::date, ${UTC_TODAY} - 7)
                       GROUP BY (occurred_at AT TIME ZONE 'utc')::date) d), 0) AS peak_day
     FROM email_events WHERE mailbox_id=$1`, [mailboxId, sinceDate]);
  return { accepted: r.accepted, hard: r.hard, complaints: r.complaints, peakDay: r.peak_day };
}

/** Decides one step. Pure, so the rules are unit-testable. */
export function decideStep(m: { status: string; sending_status: string | null; daily_limit: number; warmup_increment: number; warmup_target: number }, h: Health) {
  if (m.status !== 'active') return { action: 'hold' as const, note: `Held: mailbox is ${m.status}` };
  if (m.sending_status === 'paused') return { action: 'hold' as const, note: 'Held: sending is paused' };
  if (h.accepted >= MIN_SAMPLE) {
    const bounce = h.hard / h.accepted, complaint = h.complaints / h.accepted;
    if (bounce > config.PILOT_MAX_HARD_BOUNCE) return { action: 'hold' as const, note: `Held: hard bounces ${(bounce * 100).toFixed(1)}% over 7 days (limit ${(config.PILOT_MAX_HARD_BOUNCE * 100).toFixed(1)}%)` };
    if (complaint > config.PILOT_MAX_COMPLAINT) return { action: 'hold' as const, note: `Held: complaints ${(complaint * 100).toFixed(2)}% over 7 days (limit ${(config.PILOT_MAX_COMPLAINT * 100).toFixed(2)}%)` };
  }
  if (h.peakDay < Math.ceil(m.daily_limit / 2)) return { action: 'hold' as const, note: `Held: busiest day since last step was ${h.peakDay}, under half of the ${m.daily_limit}/day limit` };
  const next = Math.min(m.warmup_target, m.daily_limit + m.warmup_increment);
  return { action: next >= m.warmup_target ? ('complete' as const) : ('step' as const), next, note: `Raised ${m.daily_limit} → ${next}/day (7d: ${h.accepted} accepted, ${h.hard} hard bounces, ${h.complaints} complaints)` };
}

/** Runs from the worker (hourly). Idempotent per UTC day: each mailbox is evaluated at most once per interval. */
export async function runWarmupSweep() {
  const due = await q<any>(
    `SELECT id, org_id, status, sending_status, daily_limit, warmup_increment, warmup_target, warmup_last_step_date::text AS last
     FROM mailboxes WHERE warmup_status IN ('ramping','held')
       AND (warmup_last_step_date IS NULL OR warmup_last_step_date <= ${UTC_TODAY} - warmup_every_days)`);
  const counts = { stepped: 0, completed: 0, held: 0 };
  for (const m of due) {
    const d = decideStep(m, await health(m.id, m.last));
    // Conditional update on the date we read, so two workers can never step the same mailbox twice.
    const ok = await one(
      `UPDATE mailboxes SET daily_limit=CASE WHEN $3 IN ('step','complete') THEN $4::int ELSE daily_limit END,
              warmup_status=CASE $3 WHEN 'complete' THEN 'complete' WHEN 'step' THEN 'ramping' ELSE 'held' END,
              warmup_last_step_date=${UTC_TODAY}, warmup_note=$5, updated_at=now()
       WHERE id=$1 AND warmup_last_step_date IS NOT DISTINCT FROM $2::date RETURNING id`,
      [m.id, m.last, d.action, 'next' in d ? d.next : null, d.note]);
    if (!ok) continue;
    if (d.action === 'hold') counts.held++; else if (d.action === 'complete') counts.completed++; else counts.stepped++;
    if (d.action !== 'hold') await audit(systemActor(m.org_id), 'warmup.step', { type: 'mailbox', id: m.id }, { to: d.next, note: d.note });
    if (d.action !== 'hold') await pushDailyLimits(m.org_id, [m.id]).catch(() => undefined);
  }
  return counts;
}

export async function warmupOverview(orgId: string) {
  const [counts, rows] = await Promise.all([
    q(`SELECT warmup_status AS status, count(*)::int AS n FROM mailboxes WHERE org_id=$1 AND status <> 'disabled' GROUP BY 1`, [orgId]),
    q(`SELECT m.id, m.email, m.status, m.daily_limit, m.warmup_status, m.warmup_target, m.warmup_increment, m.warmup_every_days,
              m.warmup_started_at, m.warmup_last_step_date, m.warmup_note, p.name AS provider
       FROM mailboxes m JOIN providers p ON p.id=m.provider_id
       WHERE m.org_id=$1 AND m.warmup_status IN ('ramping','held','complete')
       ORDER BY (m.warmup_status='held') DESC, m.warmup_started_at DESC NULLS LAST, m.email LIMIT 500`, [orgId]),
  ]);
  return { counts: Object.fromEntries(counts.map((c) => [c.status, c.n])), mailboxes: rows };
}
