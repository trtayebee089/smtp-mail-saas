import type { FastifyInstance, FastifyRequest } from 'fastify';
import { z } from 'zod';
import { requireRole } from '../auth/auth.js';
import { one, q } from '../db/pool.js';
import { badRequest } from '../lib/errors.js';
import { queue, QUEUE_NAMES } from '../queue/queues.js';
import * as alloc from '../services/allocation.js';
import * as dkim from '../services/dkim.js';
import * as dns from '../services/dnsAutomation.js';
import * as rep from '../services/reputation.js';
import { runServerCheck } from '../services/mailServer.js';

const actor = (req: FastifyRequest) => req.actor!;
const uuid = z.string().uuid();
const idParam = z.object({ id: uuid });

export async function registerScaleRoutes(app: FastifyInstance, opts: { reputation?: boolean } = {}) {
  const viewer = { preHandler: requireRole('viewer') };
  const operator = { preHandler: requireRole('operator') };
  const admin = { preHandler: requireRole('admin') };

  // ---- DNS accounts (Cloudflare) ----
  app.get('/api/dns-accounts', viewer, async (req) => dns.listDnsAccounts(actor(req).orgId));
  const credBody = z.object({ token: z.string().min(8).max(500).optional(), credentials: z.record(z.string().max(60), z.string().max(500)).optional() });
  app.post('/api/dns-accounts', admin, async (req) =>
    dns.createDnsAccount(actor(req), credBody.extend({ name: z.string().trim().min(2).max(80), kind: z.string().max(30).default('cloudflare') }).parse(req.body)));
  app.put('/api/dns-accounts/:id/token', admin, async (req) => {
    await dns.setDnsAccountToken(actor(req), idParam.parse(req.params).id, credBody.parse(req.body));
    return { ok: true };
  });
  app.post('/api/dns-accounts/:id/verify', operator, async (req) => dns.verifyDnsAccount(actor(req), idParam.parse(req.params).id));
  app.post('/api/dns-accounts/:id/writes', admin, async (req) => {
    await dns.setDnsWrites(actor(req), idParam.parse(req.params).id, z.object({ allow: z.boolean() }).parse(req.body).allow);
    return { ok: true };
  });

  // ---- Own mail server deployment check (targets come from the saved provider config only) ----
  app.post('/api/providers/:id/server-check', { preHandler: requireRole('owner') }, async (req) => runServerCheck(actor(req), idParam.parse(req.params).id));

  // ---- Domain DNS automation ----
  app.post('/api/domains/:id/dns-link', admin, async (req) => {
    const b = z.object({ accountId: uuid, dmarcRua: z.string().email().nullable().optional() }).parse(req.body);
    return dns.linkDomain(actor(req), idParam.parse(req.params).id, b.accountId, b.dmarcRua);
  });
  app.get('/api/domains/:id/dns-plan', operator, async (req) => dns.planDomainDns(actor(req).orgId, idParam.parse(req.params).id));
  app.post('/api/domains/:id/dns-apply', admin, async (req) => {
    const b = z.object({ changeIds: z.array(z.string().regex(/^[0-9a-f]{16}$/)).min(1).max(50), confirm: z.literal(true) }).parse(req.body);
    return dns.applyDomainDns(actor(req), idParam.parse(req.params).id, b.changeIds);
  });
  app.get('/api/domains/:id/dns-history', viewer, async (req) => dns.dnsHistory(actor(req).orgId, idParam.parse(req.params).id));
  app.post('/api/dns-changes/:id/rollback', admin, async (req) => {
    z.object({ confirm: z.literal(true) }).parse(req.body);
    return dns.rollbackDnsChange(actor(req), Number(z.object({ id: z.coerce.number().int() }).parse(req.params).id));
  });

  // ---- DKIM keys (public parts only over the API; private keys are exported by CLI on the server) ----
  app.get('/api/domains/:id/dkim', viewer, async (req) => dkim.listDkimKeys(actor(req).orgId, idParam.parse(req.params).id));
  app.post('/api/domains/:id/dkim', admin, async (req) =>
    dkim.createDkimKey(actor(req), idParam.parse(req.params).id, z.object({ selector: z.string().max(63).optional() }).parse(req.body ?? {}).selector));
  app.post('/api/dkim/:id/retire', admin, async (req) => { await dkim.retireDkimKey(actor(req), idParam.parse(req.params).id); return { ok: true }; });

  // ---- Reputation ----
  if (opts.reputation !== false) {
    app.get('/api/reputation', viewer, async (req) => rep.reputationOverview(actor(req).orgId));
    app.post('/api/sending-ips', { preHandler: requireRole('owner') }, async (req) => rep.addSendingIp(actor(req), z.object({
      ip: z.string(), providerId: uuid.nullable().optional(), expectedPtr: z.string().max(253).nullable().optional(), notes: z.string().max(500).nullable().optional() }).parse(req.body)));
    app.post('/api/reputation/check', operator, async (req) => {
      const b = z.object({ domainIds: z.array(uuid).max(5000).default([]), ipIds: z.array(uuid).max(1000).default([]) }).parse(req.body ?? {});
      const orgId = actor(req).orgId;
      let domainIds = b.domainIds, ipIds = b.ipIds;
      if (!domainIds.length && !ipIds.length) {
        domainIds = (await q(`SELECT id FROM domains WHERE org_id=$1`, [orgId])).map((r) => r.id);
        ipIds = (await q(`SELECT id FROM sending_ips WHERE org_id=$1`, [orgId])).map((r) => r.id);
      }
      if (domainIds.length + ipIds.length <= 20) {
        const domains = []; const ips = [];
        for (const id of domainIds) domains.push(await rep.checkDomainReputation(orgId, id));
        for (const id of ipIds) ips.push(await rep.checkIpReputation(orgId, id));
        return { mode: 'inline', domains, ips };
      }
      await queue(QUEUE_NAMES.dns).addBulk([
        ...domainIds.map((id) => ({ name: 'rep-domain', data: { orgId, id }, opts: { jobId: `rep-d-${id}-${Math.floor(Date.now() / 60000)}` } })),
        ...ipIds.map((id) => ({ name: 'rep-ip', data: { orgId, id }, opts: { jobId: `rep-i-${id}-${Math.floor(Date.now() / 60000)}` } })),
      ]);
      return { mode: 'queued', queued: domainIds.length + ipIds.length };
    });
  }

  // ---- Bulk allocation ----
  const allocBody = z.object({
    identities: z.array(z.object({ firstName: z.string().max(100).optional(), lastName: z.string().max(100).optional(), localPart: z.string().max(64).optional() })).min(1).max(10000),
    pattern: z.enum(['first.last', 'flast', 'firstlast', 'first', 'f.last', 'firstl']).default('first.last'),
    maxPerDomain: z.number().int().min(1).max(1000).optional(), domainIds: z.array(uuid).max(5000).optional(), includeNotReady: z.boolean().default(false),
    label: z.string().max(200).optional(), dailyLimit: z.number().int().min(0).max(10000).optional(),
  });
  app.post('/api/provisioning/allocation/plan', operator, async (req) => alloc.planAllocation(actor(req).orgId, allocBody.parse(req.body)));
  app.post('/api/provisioning/allocation/apply', operator, async (req) => {
    const b = allocBody.extend({ confirm: z.literal(true) }).parse(req.body);
    if (b.identities.length > 5000) throw badRequest('Apply at most 5,000 identities at a time');
    return alloc.applyAllocation(actor(req), b);
  });
  void one;
}
