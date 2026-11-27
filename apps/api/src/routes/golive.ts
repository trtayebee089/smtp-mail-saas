import type { FastifyInstance, FastifyRequest } from 'fastify';
import { z } from 'zod';
import { requireRole } from '../auth/auth.js';
import { q } from '../db/pool.js';
import { badRequest } from '../lib/errors.js';
import { goLiveReadiness } from '../services/readiness.js';
import { startWarmup, stopWarmup, warmupOverview } from '../services/warmup.js';

const actor = (req: FastifyRequest) => req.actor!;
const ids = z.array(z.string().uuid()).min(1).max(5000);

export async function registerGoLiveRoutes(app: FastifyInstance) {
  const viewer = { preHandler: requireRole('viewer') };
  const operator = { preHandler: requireRole('operator') };

  app.get('/api/golive', viewer, async (req) => goLiveReadiness(actor(req).orgId));

  app.get('/api/warmup', viewer, async (req) => warmupOverview(actor(req).orgId));
  app.post('/api/warmup/start', operator, async (req) => {
    const b = z.object({
      mailboxIds: ids.optional(), providerId: z.string().uuid().optional(), startLimit: z.number().int().min(1).max(2000), increment: z.number().int().min(1).max(500),
      target: z.number().int().min(1).max(2000), everyDays: z.number().int().min(1).max(30).default(1),
    }).parse(req.body);
    // Either explicit mailboxes, or every active mailbox of a provider that has no ramp yet.
    let mailboxIds = b.mailboxIds ?? [];
    if (!mailboxIds.length && b.providerId) {
      mailboxIds = (await q(`SELECT id FROM mailboxes WHERE org_id=$1 AND provider_id=$2 AND status='active' AND warmup_status IN ('none','stopped')`,
        [actor(req).orgId, b.providerId])).map((r) => r.id);
      if (!mailboxIds.length) throw badRequest('This provider has no active mailboxes without a ramp');
    }
    return startWarmup(actor(req), { ...b, mailboxIds });
  });
  app.post('/api/warmup/stop', operator, async (req) => stopWarmup(actor(req), z.object({ mailboxIds: ids }).parse(req.body).mailboxIds));
}
