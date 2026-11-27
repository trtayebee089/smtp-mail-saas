import crypto from 'node:crypto';
import { one, q, withTx } from '../db/pool.js';
import { parseReport, type ParsedReport } from '../lib/bounceParser.js';
import { evaluateCampaignGuards } from './sending.js';

/**
 * Applies a parsed DSN/ARF report:
 *  - hard bounce on a bad address (5.1.x, or 5.0.0 from a plain-text notice) → hard_bounce event + suppression
 *  - other permanent failures (5.7.x policy, …) → rejected event (recipient NOT suppressed)
 *  - delayed / 4.x.x                       → soft_bounce event (no suppression)
 *  - ARF complaint                         → complaint event + suppression, then campaign guard evaluation
 * Re-ingesting the same raw message is a no-op (deduplicated by SHA-256).
 */
export async function ingestRawReport(orgId: string, raw: string, opts: { mailboxId?: string | null; source: 'imap' | 'api' }) {
  const sha = crypto.createHash('sha256').update(raw).digest('hex');
  const parsed = parseReport(raw);
  const inserted = await one(
    `INSERT INTO inbound_reports (org_id, mailbox_id, raw_sha256, kind, parsed, source) VALUES ($1,$2,$3,$4,$5,$6)
     ON CONFLICT (org_id, raw_sha256) DO NOTHING RETURNING id`,
    [orgId, opts.mailboxId ?? null, sha, parsed.kind, JSON.stringify(parsed), opts.source]);
  if (!inserted) return { duplicate: true, kind: parsed.kind, applied: [] as string[] };
  const applied = parsed.kind === 'unrecognised' ? [] : await apply(orgId, parsed, opts.mailboxId ?? null);
  await q(`UPDATE inbound_reports SET applied=$2 WHERE id=$1`, [inserted.id, JSON.stringify(applied)]);
  return { duplicate: false, kind: parsed.kind, applied };
}

async function findMessage(orgId: string, refs: string[], recipient: string | null, mailboxId: string | null) {
  if (refs.length) {
    const m = await one(`SELECT * FROM messages WHERE org_id=$1 AND id = ANY($2::uuid[]) ${recipient ? 'AND recipient=$3' : ''} LIMIT 1`,
      recipient ? [orgId, refs, recipient] : [orgId, refs]);
    if (m) return m;
  }
  if (recipient) {
    // Fallback: most recent accepted message to this recipient (from this mailbox, when known) in the last 30 days.
    return one(`SELECT * FROM messages WHERE org_id=$1 AND recipient=$2 AND status IN ('accepted','bounced') AND sent_at > now() - interval '30 days'
                ${mailboxId ? 'AND mailbox_id=$3' : ''} ORDER BY sent_at DESC LIMIT 1`, mailboxId ? [orgId, recipient, mailboxId] : [orgId, recipient]);
  }
  return null;
}

async function apply(orgId: string, p: Exclude<ParsedReport, { kind: 'unrecognised' }>, mailboxId: string | null): Promise<string[]> {
  const applied: string[] = [];
  const campaigns = new Set<string>();
  if (p.kind === 'arf') {
    const msg = await findMessage(orgId, p.messageRefs, p.recipient, mailboxId);
    const rcpt = p.recipient ?? msg?.recipient ?? null;
    if (!rcpt) return ['complaint without identifiable recipient: not applied'];
    await withTx(async (tx) => {
      await q(`INSERT INTO email_events (org_id, mailbox_id, domain_id, message_ref, campaign_id, recipient, type, detail, source)
               VALUES ($1,$2,$3,$4,$5,$6,'complaint',$7,'fbl')`,
        [orgId, msg?.mailbox_id ?? mailboxId, msg?.domain_id ?? null, msg?.id ?? null, msg?.campaign_id ?? null, rcpt, `Feedback-Type: ${p.feedbackType}`], tx);
      await q(`INSERT INTO suppressions (org_id, email, reason, source) VALUES ($1,$2,'complaint','fbl')
               ON CONFLICT (org_id, email) DO UPDATE SET reason='complaint', source='fbl'`, [orgId, rcpt], tx);
    });
    applied.push(`complaint ${rcpt} → suppressed`);
    if (msg?.campaign_id) campaigns.add(msg.campaign_id);
  } else {
    for (const r of p.recipients) {
      if (r.severity === 'success' || r.severity === 'unknown') continue;
      const msg = await findMessage(orgId, p.messageRefs, r.recipient, mailboxId);
      const badAddress = r.severity === 'hard' && (!!r.status && /^5\.1\.(1|2|3|6|10)$/.test(r.status)
        || (r.status === '5.0.0' && /(user unknown|no such|does not exist|not found|invalid)/i.test(r.diagnostic ?? '')));
      const type = r.severity === 'soft' ? 'soft_bounce' : badAddress ? 'hard_bounce' : 'rejected';
      await withTx(async (tx) => {
        await q(`INSERT INTO email_events (org_id, mailbox_id, domain_id, message_ref, campaign_id, recipient, type, smtp_code, detail, source)
                 VALUES ($1,$2,$3,$4,$5,$6,$7::email_event_type,$8,$9,'bounce_parser')`,
          [orgId, msg?.mailbox_id ?? mailboxId, msg?.domain_id ?? null, msg?.id ?? null, msg?.campaign_id ?? null, r.recipient, type,
            Number(/\b([45]\d\d)\b/.exec(r.diagnostic ?? '')?.[1] ?? (r.status?.startsWith('5') ? 550 : 450)), `${r.status ?? ''} ${r.diagnostic ?? ''}`.trim().slice(0, 1000)], tx);
        if (type === 'hard_bounce') {
          await q(`INSERT INTO suppressions (org_id, email, reason, source) VALUES ($1,$2,'hard_bounce','dsn') ON CONFLICT (org_id, email) DO NOTHING`, [orgId, r.recipient], tx);
          if (msg) await q(`UPDATE messages SET status='bounced', last_response=$2, updated_at=now() WHERE id=$1 AND status='accepted'`, [msg.id, `Async bounce ${r.status}`], tx);
        }
      });
      applied.push(`${type} ${r.recipient}${type === 'hard_bounce' ? ' → suppressed' : ''}`);
      if (msg?.campaign_id) campaigns.add(msg.campaign_id);
    }
  }
  for (const c of campaigns) {
    const paused = await evaluateCampaignGuards(c);
    if (paused) applied.push(`campaign ${c} auto-paused: ${paused}`);
  }
  return applied;
}
