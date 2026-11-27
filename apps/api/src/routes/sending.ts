import type { FastifyInstance, FastifyRequest } from 'fastify';
import { z } from 'zod';
import { requireRole } from '../auth/auth.js';
import { one, q, withTx } from '../db/pool.js';
import { pageQuery } from '../lib/paging.js';
import { verifyUnsubscribe } from '../lib/unsubscribe.js';
import { audit } from '../services/audit.js';
import { pollMailboxForReports } from '../services/imapPoller.js';
import { ingestRawReport } from '../services/inbound.js';
import * as sending from '../services/sending.js';

const actor = (req: FastifyRequest) => req.actor!;
const uuid = z.string().uuid();
const idParam = z.object({ id: uuid });
const recipient = z.object({ email: z.string().max(320), name: z.string().max(200).nullable().optional(), vars: z.record(z.string().max(500)).optional() });

/**
 * Internal campaign API (v1). Authenticate with a session (panel) or `Authorization: Bearer mi_…` (campaign tools).
 * Public unsubscribe endpoints live under /u/:token and need no authentication (the signed token is the credential).
 */
export async function registerSendingRoutes(app: FastifyInstance) {
  const viewer = { preHandler: requireRole('viewer') };
  const operator = { preHandler: requireRole('operator') };

  app.get('/api/v1/mailboxes/sendable', viewer, async (req) => {
    const rows = await sending.sendingLimits(actor(req).orgId);
    return rows.filter((r) => r.status === 'active' && ['enabled', 'limited'].includes(r.sending_status));
  });
  app.get('/api/v1/limits', viewer, async (req) => {
    const { mailboxIds } = z.object({ mailboxIds: z.string().optional() }).parse(req.query);
    const ids = mailboxIds?.split(',').filter(Boolean);
    if (ids?.some((i) => !uuid.safeParse(i).success)) return { error: 'mailboxIds must be UUIDs' };
    return sending.sendingLimits(actor(req).orgId, ids);
  });
  app.post('/api/v1/recipients/validate', viewer, async (req) => {
    const { recipients } = z.object({ recipients: z.array(recipient).min(1).max(50_000) }).parse(req.body);
    const v = await sending.validateRecipients(actor(req).orgId, recipients);
    return { summary: v.summary, invalid: v.invalid, suppressed: v.suppressed };
  });

  const campaignBody = z.object({
    name: z.string().trim().min(2).max(200),
    fromName: z.string().trim().min(1).max(120),
    replyTo: z.string().email().nullable().optional(),
    subject: z.string().trim().min(1).max(250),
    text: z.string().min(1).max(100_000),
    html: z.string().max(500_000).nullable().optional(),
    physicalAddress: z.string().trim().min(10, 'A real postal address is required (sender identification)').max(300),
    consentBasis: z.string().trim().min(10, 'Describe how recipients consented').max(500),
    consentConfirmed: z.literal(true, { errorMap: () => ({ message: 'You must confirm recipient consent' }) }),
    mailboxIds: z.array(uuid).min(1).max(1000),
    recipients: z.array(recipient).min(1).max(50_000),
    externalRef: z.string().max(200).nullable().optional(),
    start: z.boolean().default(false),
  });
  app.post('/api/v1/campaigns', { ...operator, bodyLimit: 30 * 1024 * 1024 }, async (req) => sending.createCampaign(actor(req), campaignBody.parse(req.body)));
  app.get('/api/v1/campaigns', viewer, async (req) => sending.listCampaigns(actor(req).orgId));
  app.get('/api/v1/campaigns/:id', viewer, async (req) => sending.getCampaign(actor(req).orgId, idParam.parse(req.params).id));
  app.get('/api/v1/campaigns/:id/messages', viewer, async (req) =>
    sending.listCampaignMessages(actor(req).orgId, idParam.parse(req.params).id, pageQuery.extend({ status: z.string().optional() }).parse(req.query)));
  for (const action of ['start', 'pause', 'resume', 'cancel'] as const) {
    app.post(`/api/v1/campaigns/:id/${action}`, operator, async (req) =>
      sending.setCampaignState(actor(req), idParam.parse(req.params).id, action, z.object({ reason: z.string().max(500).optional() }).parse(req.body ?? {}).reason));
  }

  app.post('/api/v1/send', operator, async (req) => {
    const b = z.object({ mailboxId: uuid, to: z.string().email(), subject: z.string().min(1).max(250), text: z.string().min(1).max(50_000), idempotencyKey: z.string().max(200).optional() }).parse(req.body);
    return sending.submitTestMessage(actor(req), b);
  });
  app.get('/api/v1/messages/:id', viewer, async (req) => sending.getMessage(actor(req).orgId, idParam.parse(req.params).id));

  // Bounce / complaint ingestion (an MTA pipe, a provider webhook relay, or a manual upload).
  app.post('/api/v1/inbound/raw', { ...operator, bodyLimit: 10 * 1024 * 1024 }, async (req) => {
    const b = z.object({ raw: z.string().min(20).max(8_000_000), mailboxId: uuid.nullable().optional() }).parse(req.body);
    return ingestRawReport(actor(req).orgId, b.raw, { mailboxId: b.mailboxId ?? null, source: 'api' });
  });
  app.post('/api/v1/mailboxes/:id/poll-bounces', operator, async (req) => {
    const id = idParam.parse(req.params).id;
    const m = await one(`SELECT id FROM mailboxes WHERE id=$1 AND org_id=$2`, [id, actor(req).orgId]);
    if (!m) return { error: 'not found' };
    return pollMailboxForReports(id);
  });
  app.get('/api/v1/inbound/reports', viewer, async (req) =>
    q(`SELECT r.id, r.kind, r.parsed, r.applied, r.source, r.created_at, m.email AS mailbox FROM inbound_reports r LEFT JOIN mailboxes m ON m.id=r.mailbox_id
       WHERE r.org_id=$1 ORDER BY r.created_at DESC LIMIT 100`, [actor(req).orgId]));

  // ---------- Public unsubscribe (RFC 8058 one-click + human confirmation page) ----------
  const page = (title: string, body: string) => `<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>${title}</title>
<style>body{font:16px/1.5 system-ui,sans-serif;background:#f5f6fa;color:#151826;display:grid;place-items:center;min-height:100vh;margin:0;padding:16px}
main{background:#fff;border:1px solid #e3e6ee;border-radius:12px;padding:28px;max-width:440px;width:100%}h1{font-size:20px;margin:0 0 8px}
button{background:#4f5ff0;color:#fff;border:0;border-radius:8px;padding:10px 16px;font-size:15px;cursor:pointer}p{color:#3d4459}</style></head><body><main>${body}</main></body></html>`;
  const unsubRate = { config: { rateLimit: { max: 30, timeWindow: '1 minute' } } };

  app.get('/u/:token', unsubRate, async (req, reply) => {
    const { token } = req.params as { token: string };
    const p = verifyUnsubscribe(token);
    reply.header('Content-Type', 'text/html; charset=utf-8').header('Cache-Control', 'no-store');
    if (!p) return reply.code(400).send(page('Invalid link', '<h1>This unsubscribe link is invalid</h1><p>Please reply to the email and ask to be removed; we will honour it.</p>'));
    const email = p.e.replace(/[<>&"]/g, '');
    // GET never unsubscribes by itself (link scanners pre-fetch URLs); the button POSTs.
    return page('Unsubscribe', `<h1>Unsubscribe</h1><p>Stop all further emails to <b>${email}</b>?</p><form method="post"><input type="hidden" name="List-Unsubscribe" value="One-Click"><button type="submit">Unsubscribe</button></form>`);
  });

  app.post('/u/:token', unsubRate, async (req, reply) => {
    const { token } = req.params as { token: string };
    const p = verifyUnsubscribe(token);
    reply.header('Content-Type', 'text/html; charset=utf-8').header('Cache-Control', 'no-store');
    if (!p) return reply.code(400).send(page('Invalid link', '<h1>This unsubscribe link is invalid</h1>'));
    const email = p.e.toLowerCase();
    await withTx(async (db) => {
      const ins = await one(`INSERT INTO suppressions (org_id, email, reason, source) VALUES ($1,$2,'unsubscribe',$3) ON CONFLICT (org_id, email) DO NOTHING RETURNING id`,
        [p.o, email, p.c ? `campaign:${p.c}` : 'unsubscribe_link'], db);
      if (ins) {
        const msg = p.m ? await one(`SELECT mailbox_id, domain_id FROM messages WHERE id=$1 AND org_id=$2`, [p.m, p.o], db) : null;
        await q(`INSERT INTO email_events (org_id, mailbox_id, domain_id, message_ref, campaign_id, recipient, type, source)
                 VALUES ($1,$2,$3,$4,$5,$6,'unsubscribe','unsubscribe_endpoint')`,
          [p.o, msg?.mailbox_id ?? null, msg?.domain_id ?? null, msg ? p.m : null, p.c ?? null, email], db);
      }
      // Anything still waiting for this recipient is stopped immediately.
      await q(`UPDATE messages SET status='suppressed', hold_reason='Recipient unsubscribed', updated_at=now()
               WHERE org_id=$1 AND recipient=$2 AND status IN ('queued','deferred')`, [p.o, email], db);
      if (ins) await audit({ orgId: p.o, label: 'recipient', role: 'viewer', ip: req.ip }, 'suppression.unsubscribe', { type: 'suppression' }, { email, campaign: p.c });
    });
    return page('Unsubscribed', `<h1>You have been unsubscribed</h1><p>${email.replace(/[<>&"]/g, '')} will not receive further emails from us.</p>`);
  });
}
