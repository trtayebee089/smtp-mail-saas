import type { FastifyInstance, FastifyRequest } from 'fastify';
import { z } from 'zod';
import { requireRole } from '../auth/auth.js';
import { badRequest } from '../lib/errors.js';
import { queue, QUEUE_NAMES } from '../queue/queues.js';
import { audit } from '../services/audit.js';
import * as dns from '../services/dnsAutomation.js';
import * as dc from '../services/domainConnect.js';
import * as tools from '../services/toolExport.js';

const actor = (req: FastifyRequest) => req.actor!;
const uuid = z.string().uuid();
const idParam = z.object({ id: uuid });

/** DNS connection (auto-detect, Domain Connect), the DNS record manager, and pushing mailboxes to sending tools. */
export async function registerConnectRoutes(app: FastifyInstance) {
  const viewer = { preHandler: requireRole('viewer') };
  const operator = { preHandler: requireRole('operator') };
  const admin = { preHandler: requireRole('admin') };

  // ---- DNS overview, detection and linking (all read-only) ----
  app.get('/api/dns/providers', viewer, async () => ({ api: dns.dnsProviderCatalog(), domainConnect: { configured: !!dc.domainConnectConfig().config, missing: dc.domainConnectConfig().missing } }));
  app.get('/api/dns/overview', viewer, async (req) => dc.dnsOverview(actor(req).orgId));
  app.post('/api/dns/auto-link', operator, async (req) =>
    dns.autoLinkDomains(actor(req), z.object({ domainIds: z.array(uuid).max(5000).optional() }).parse(req.body ?? {}).domainIds));
  app.get('/api/domains/:id/dns/connect', operator, async (req) =>
    dc.connectOverview(actor(req).orgId, idParam.parse(req.params).id, { refresh: z.object({ refresh: z.coerce.boolean().optional() }).parse(req.query).refresh }));

  // ---- Domain Connect: the owner approves at the DNS provider; we verify via public DNS afterwards ----
  app.post('/api/domains/:id/dns/domain-connect', admin, async (req) => dc.startDomainConnect(actor(req), idParam.parse(req.params).id));
  app.post('/api/domain-connect/complete', operator, async (req) =>
    dc.completeDomainConnect(actor(req), z.object({ state: z.string().min(16).max(100), error: z.string().max(300).nullable().optional() }).parse(req.body)));
  app.get('/api/domains/:id/dns/domain-connect', viewer, async (req) => dc.domainConnectHistory(actor(req).orgId, idParam.parse(req.params).id));

  // ---- Record manager (live zone through the linked API account) ----
  const recordBody = z.object({
    type: z.enum(dns.EDITABLE_TYPES), name: z.string().trim().max(253), content: z.string().max(4096),
    priority: z.number().int().min(0).max(65535).optional(), ttl: z.number().int().min(1).max(86400).optional(), confirmSensitive: z.boolean().optional(),
  });
  const recParam = z.object({ id: uuid, recordId: z.string().min(1).max(200) });
  app.get('/api/domains/:id/dns/records', operator, async (req) => dns.listZoneRecords(actor(req).orgId, idParam.parse(req.params).id));
  app.post('/api/domains/:id/dns/records', admin, async (req) => dns.createZoneRecord(actor(req), idParam.parse(req.params).id, recordBody.parse(req.body)));
  app.put('/api/domains/:id/dns/records/:recordId', admin, async (req) => {
    const p = recParam.parse(req.params);
    return dns.updateZoneRecord(actor(req), p.id, p.recordId, recordBody.parse(req.body));
  });
  app.delete('/api/domains/:id/dns/records/:recordId', admin, async (req) => {
    const p = recParam.parse(req.params);
    return dns.deleteZoneRecord(actor(req), p.id, p.recordId, z.object({ name: z.string().max(253), confirmSensitive: z.boolean().optional() }).parse(req.body));
  });

  // ---- Sending tools (Instantly, Smartlead) ----
  app.get('/api/tool-accounts', viewer, async (req) => tools.listToolAccounts(actor(req).orgId));
  app.post('/api/tool-accounts', admin, async (req) =>
    tools.createToolAccount(actor(req), z.object({ kind: z.enum(['instantly', 'smartlead']), name: z.string().trim().min(2).max(80), apiKey: z.string().min(10).max(500) }).parse(req.body)));
  app.put('/api/tool-accounts/:id/key', admin, async (req) => {
    await tools.setToolAccountKey(actor(req), idParam.parse(req.params).id, z.object({ apiKey: z.string().min(10).max(500) }).parse(req.body).apiKey);
    return { ok: true };
  });
  app.delete('/api/tool-accounts/:id', admin, async (req) => { await tools.deleteToolAccount(actor(req), idParam.parse(req.params).id); return { ok: true }; });
  app.post('/api/tool-accounts/:id/verify', operator, async (req) => tools.verifyToolAccount(actor(req), idParam.parse(req.params).id));

  const pushBody = z.object({ toolAccountId: uuid, mailboxIds: z.array(uuid).max(5000).optional(), providerId: uuid.optional(), force: z.boolean().optional() });
  app.post('/api/tool-push/preview', operator, async (req) => tools.pushPreview(actor(req).orgId, pushBody.parse(req.body)));
  app.post('/api/tool-push', admin, async (req) => {
    const b = pushBody.extend({ confirm: z.literal(true) }).parse(req.body);
    const r = await tools.startPush(actor(req), b);
    if (r.queued <= 5) { await tools.runPush(r.runId, { spacingMs: 0 }); return { ...r, mode: 'inline' }; }
    await queue(QUEUE_NAMES.dns).add('tool-push', { runId: r.runId }, { jobId: `tool-push-${r.runId}`, attempts: 3, backoff: { type: 'exponential', delay: 30000 } });
    return { ...r, mode: 'queued' };
  });
  app.get('/api/tool-push', viewer, async (req) => tools.listPushRuns(actor(req).orgId));
  app.get('/api/tool-push/:id', viewer, async (req) => tools.getPushRun(actor(req).orgId, idParam.parse(req.params).id));

  // ---- CSV in the tools' layouts: password columns are always empty ----
  app.get('/api/mailboxes/export/:format', viewer, async (req, reply) => {
    const { format } = z.object({ format: z.enum(['instantly.csv', 'smartlead.csv']) }).parse(req.params);
    const f = z.object({ providerId: uuid.optional(), status: z.string().max(20).optional(), ids: z.string().max(200000).optional() }).parse(req.query);
    const kind = format.replace('.csv', '') as 'instantly' | 'smartlead';
    const out = await tools.exportToolCsv(actor(req).orgId, kind, { providerId: f.providerId, status: f.status, mailboxIds: f.ids?.split(',').filter((x) => uuid.safeParse(x).success) });
    await audit(actor(req), 'mailbox.export', { type: 'mailbox' }, { format: kind, rows: out.count, passwords: 'not included' });
    return reply.header('Content-Type', 'text/csv; charset=utf-8')
      .header('Content-Disposition', `attachment; filename="mailboxes-${kind}-${new Date().toISOString().slice(0, 10)}.csv"`).send(out.csv);
  });

  // Ready-to-import file WITH passwords (like Maildoso's). Owner only, typed confirmation, rate-limited, never cached.
  app.post('/api/mailboxes/export/:format', { preHandler: requireRole('owner'), config: { rateLimit: { max: 10, timeWindow: '1 hour' } } }, async (req, reply) => {
    const { format } = z.object({ format: z.enum(['instantly.csv', 'smartlead.csv']) }).parse(req.params);
    const b = z.object({
      confirm: z.string().max(100), providerId: uuid.optional(), status: z.string().max(20).optional(), ids: z.array(uuid).max(20000).optional(),
    }).parse(req.body ?? {});
    if (b.confirm !== tools.PASSWORD_EXPORT_CONFIRMATION) throw badRequest(`Type "${tools.PASSWORD_EXPORT_CONFIRMATION}" to include passwords`);
    const kind = format.replace('.csv', '') as 'instantly' | 'smartlead';
    const out = await tools.exportToolCsv(actor(req).orgId, kind, { providerId: b.providerId, status: b.status, mailboxIds: b.ids }, { includePasswords: true });
    await audit(actor(req), 'mailbox.export_with_passwords', { type: 'mailbox' }, { format: kind, rows: out.count, withPassword: out.withPassword, filter: { providerId: b.providerId ?? null, status: b.status ?? null, ids: b.ids?.length ?? 0 } });
    return reply.header('Content-Type', 'text/csv; charset=utf-8').header('Cache-Control', 'no-store')
      .header('Content-Disposition', `attachment; filename="mailboxes-${kind}-with-passwords-${new Date().toISOString().slice(0, 10)}.csv"`).send(out.csv);
  });
}
