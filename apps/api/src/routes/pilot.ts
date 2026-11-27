import type { FastifyInstance, FastifyRequest } from 'fastify';
import { z } from 'zod';
import { requireRole } from '../auth/auth.js';
import * as pilot from '../services/pilot.js';
import * as placement from '../services/placement.js';

const actor = (req: FastifyRequest) => req.actor!;
const uuid = z.string().uuid();
const idParam = z.object({ id: uuid });
const rangeQuery = z.object({ from: z.coerce.date().optional(), to: z.coerce.date().optional() });
const range = (raw: unknown) => {
  const r = rangeQuery.parse(raw);
  const to = r.to ?? new Date(Date.now() + 60_000);
  return { from: r.from ?? new Date(to.getTime() - 30 * 86400_000), to };
};

export async function registerPilotRoutes(app: FastifyInstance) {
  const viewer = { preHandler: requireRole('viewer') };
  const operator = { preHandler: requireRole('operator') };
  const admin = { preHandler: requireRole('admin') };

  // Seed inboxes (credentials are write-only)
  app.get('/api/pilot/seeds', viewer, async (req) => placement.listSeeds(actor(req).orgId));
  app.post('/api/pilot/seeds', admin, async (req) => placement.createSeed(actor(req), z.object({
    email: z.string().email(), providerLabel: z.enum(['gmail', 'outlook', 'yahoo', 'other']), imapHost: z.string().min(1).max(253),
    imapPort: z.number().int().min(1).max(65535).default(993), imapUsername: z.string().max(320).nullable().optional(),
    password: z.string().min(1).max(500), spamFolders: z.array(z.string().max(200)).max(10).optional(),
  }).parse(req.body)));
  app.patch('/api/pilot/seeds/:id', admin, async (req) => {
    await placement.updateSeed(actor(req), idParam.parse(req.params).id, z.object({
      enabled: z.boolean().optional(), spamFolders: z.array(z.string().max(200)).max(10).optional(), password: z.string().min(1).max(500).optional(),
      providerLabel: z.enum(['gmail', 'outlook', 'yahoo', 'other']).optional() }).parse(req.body));
    return { ok: true };
  });
  app.post('/api/pilot/seeds/:id/check', operator, async (req) => placement.checkSeedConnection(actor(req), idParam.parse(req.params).id));

  // Placement tests
  app.get('/api/pilot/placement-tests', viewer, async (req) => placement.listPlacementTests(actor(req).orgId));
  app.get('/api/pilot/placement-tests/:id', viewer, async (req) => placement.getPlacementTest(actor(req).orgId, idParam.parse(req.params).id));
  app.post('/api/pilot/placement-tests', operator, async (req) => placement.createPlacementTest(actor(req), z.object({
    name: z.string().trim().min(2).max(200), mailboxIds: z.array(uuid).min(1).max(1000), seedIds: z.array(uuid).min(1).max(50),
    fromName: z.string().trim().min(1).max(120), subject: z.string().trim().min(1).max(250), text: z.string().min(1).max(50_000),
    includeUnsubscribe: z.boolean().default(true), physicalAddress: z.string().max(300).nullable().optional(),
    waitMinutes: z.number().int().min(0).max(120).default(5), timeoutMinutes: z.number().int().min(5).max(1440).default(60),
  }).parse(req.body)));
  app.post('/api/pilot/placement-tests/:id/check', operator, async (req) => {
    const id = idParam.parse(req.params).id;
    await placement.getPlacementTest(actor(req).orgId, id); // ownership check
    return placement.checkPlacement(id);
  });
  app.post('/api/pilot/placement-tests/:id/cancel', operator, async (req) => {
    await placement.cancelPlacementTest(actor(req), idParam.parse(req.params).id);
    return { ok: true };
  });

  // Report
  app.get('/api/pilot/report', viewer, async (req) => pilot.pilotReport(actor(req).orgId, range(req.query)));
  app.get('/api/pilot/report.md', viewer, async (req, reply) => {
    const md = pilot.reportMarkdown(await pilot.pilotReport(actor(req).orgId, range(req.query)));
    return reply.header('Content-Type', 'text/markdown; charset=utf-8').header('Content-Disposition', `attachment; filename="pilot-report-${new Date().toISOString().slice(0, 10)}.md"`).send(md);
  });
  app.get('/api/pilot/report.csv', viewer, async (req, reply) => {
    const { level } = z.object({ level: z.enum(['mailbox', 'domain']).default('mailbox') }).parse(req.query);
    const r = range(req.query);
    const rows = level === 'mailbox' ? await pilot.mailboxRows(actor(req).orgId, r) : await pilot.domainRows(actor(req).orgId, r);
    return reply.header('Content-Type', 'text/csv; charset=utf-8').header('Content-Disposition', `attachment; filename="pilot-${level}s-${new Date().toISOString().slice(0, 10)}.csv"`).send(pilot.toCsv(rows));
  });
}
