import type { FastifyInstance, FastifyRequest } from 'fastify';
import { z } from 'zod';
import { canGrant, createSession, destroySession, newApiToken, requireRole, resolveActor, SESSION_COOKIE, type Role } from '../auth/auth.js';
import { config } from '../config.js';
import { one, q, getPool } from '../db/pool.js';
import { badRequest, forbidden, notFound } from '../lib/errors.js';
import { pageQuery } from '../lib/paging.js';
import { hashPassword } from '../lib/passwords.js';
import { PROVIDER_KINDS } from '../providers/registry.js';
import { enqueueDnsCheck, enqueueMailboxTests, redis } from '../queue/queues.js';
import { capacityReport, dashboard, domainHealthReport } from '../services/analytics.js';
import { audit } from '../services/audit.js';
import * as domains from '../services/domains.js';
import * as mailboxes from '../services/mailboxes.js';
import * as providers from '../services/providers.js';
import * as sendingIps from '../services/sendingIps.js';
import * as provisioning from '../services/provisioning.js';
import * as suppressions from '../services/suppressions.js';
import * as volume from '../services/volume.js';
import { verifyLogin } from '../auth/auth.js';
import { autoSetupDomain } from '../services/domainSetup.js';

const actor = (req: FastifyRequest) => req.actor!;
const uuid = z.string().uuid();
const idParam = z.object({ id: uuid });
const csvBody = z.object({ csv: z.string().min(1).max(5_000_000) });

export async function registerRoutes(app: FastifyInstance) {
  const viewer = { preHandler: requireRole('viewer') };
  const operator = { preHandler: requireRole('operator') };
  const admin = { preHandler: requireRole('admin') };
  const owner = { preHandler: requireRole('owner') };

  // ---------- Health ----------
  app.get('/health/live', async () => ({ ok: true }));
  app.get('/health/ready', async (_req, reply) => {
    const checks: Record<string, string> = {};
    try { await getPool().query('SELECT 1'); checks.database = 'ok'; } catch (e) { checks.database = (e as Error).message; }
    try { await redis().ping(); checks.redis = 'ok'; } catch (e) { checks.redis = (e as Error).message; }
    const ok = Object.values(checks).every((v) => v === 'ok');
    return reply.code(ok ? 200 : 503).send({ ok, checks });
  });

  // ---------- Auth ----------
  app.post('/api/auth/login', { config: { rateLimit: { max: 10, timeWindow: '1 minute' } } }, async (req, reply) => {
    const body = z.object({ email: z.string().email(), password: z.string().min(1).max(500) }).parse(req.body);
    const user = await verifyLogin(body.email, body.password);
    if (!user) {
      req.log.warn({ email: body.email }, 'login failed');
      return reply.code(401).send({ error: 'invalid_credentials', message: 'Invalid email or password' });
    }
    const s = await createSession(user.id, req.ip, req.headers['user-agent'] ?? null);
    reply.setCookie(SESSION_COOKIE, s.token, { httpOnly: true, secure: config.COOKIE_SECURE, sameSite: 'strict', path: '/', expires: s.expires });
    await audit({ orgId: user.org_id, userId: user.id, label: user.email, role: user.role, ip: req.ip }, 'auth.login');
    return { user: { id: user.id, email: user.email, name: user.name, role: user.role }, csrfToken: s.csrf, mode: config.PRODUCT_MODE };
  });
  app.post('/api/auth/logout', async (req, reply) => {
    const token = req.cookies?.[SESSION_COOKIE];
    if (token) await destroySession(token);
    reply.clearCookie(SESSION_COOKIE, { path: '/' });
    return { ok: true };
  });
  app.get('/api/auth/me', async (req) => {
    const a = await resolveActor(req);
    return { user: { id: a.userId, email: a.label, name: a.name, role: a.role }, csrfToken: a.csrfToken ?? null, mode: config.PRODUCT_MODE };
  });

  // ---------- Dashboard / analytics ----------
  const analyticsQuery = z.object({
    from: z.coerce.date().optional(), to: z.coerce.date().optional(), domainId: uuid.optional(), providerId: uuid.optional(),
    mailboxStatus: z.enum(mailboxes.MAILBOX_STATUSES).optional(),
  });
  app.get('/api/dashboard', viewer, async (req) => {
    const f = analyticsQuery.parse(req.query);
    const to = f.to ?? new Date(Date.now() + 60_000);
    const from = f.from ?? new Date(to.getTime() - 30 * 86400_000);
    const a = actor(req);
    // Paused sending IPs are an owner matter (mail servers are platform-only); nobody else sees them.
    const pausedIps = a.role === 'owner' ? await sendingIps.pausedSendingIps(a.orgId) : [];
    return { ...(await dashboard(a.orgId, { ...f, from, to })), pausedSendingIps: pausedIps };
  });
  app.get('/api/capacity', viewer, async (req) => capacityReport(actor(req).orgId));

  // ---------- Providers ----------
  app.get('/api/provider-kinds', viewer, async () => PROVIDER_KINDS);
  app.get('/api/providers', viewer, async (req) => providers.listProviders(actor(req).orgId));
  app.get('/api/providers/:id', viewer, async (req) => providers.getProvider(actor(req).orgId, idParam.parse(req.params).id));
  app.post('/api/providers', owner, async (req) => providers.createProvider(actor(req), providers.providerSchema.parse(req.body)));
  app.patch('/api/providers/:id', owner, async (req) => providers.updateProvider(actor(req), idParam.parse(req.params).id, providers.providerSchema.partial().parse(req.body)));
  app.delete('/api/providers/:id', owner, async (req) => { await providers.deleteProvider(actor(req), idParam.parse(req.params).id); return { ok: true }; });
  app.put('/api/providers/:id/secret', owner, async (req) =>
    providers.setProviderSecret(actor(req), idParam.parse(req.params).id, z.object({ secret: z.string().min(1).max(4000) }).parse(req.body).secret));
  // Sending IPs of our own mail server and the domain → IP binding (owner only; see services/sendingIps.ts for the rules).
  app.get('/api/providers/:id/sending-ips', owner, async (req) => sendingIps.listSendingIps(actor(req).orgId, idParam.parse(req.params).id));
  app.post('/api/providers/:id/sending-ips', owner, async (req) => sendingIps.addSendingIp(actor(req), idParam.parse(req.params).id, z.object({
    ip: z.string().trim().max(45), transport: z.string().max(20), expectedPtr: z.string().max(253), notes: z.string().max(500).nullable().optional() }).parse(req.body)));
  app.patch('/api/sending-ips/:id', owner, async (req) => {
    await sendingIps.updateSendingIp(actor(req), idParam.parse(req.params).id, z.object({
      active: z.boolean().optional(), expectedPtr: z.string().max(253).optional(), notes: z.string().max(500).nullable().optional() }).parse(req.body));
    return { ok: true };
  });
  app.patch('/api/providers/:id/sending-pool', owner, async (req) =>
    sendingIps.setSendingPoolSize(actor(req), idParam.parse(req.params).id, z.object({ size: z.number().int().min(1).max(sendingIps.MAX_POOL) }).parse(req.body).size));
  app.post('/api/sending-ips/:id/pause', owner, async (req) =>
    sendingIps.setSendingIpPaused(actor(req), idParam.parse(req.params).id, true, z.object({ reason: z.string().max(500) }).parse(req.body).reason));
  app.post('/api/sending-ips/:id/resume', owner, async (req) => sendingIps.setSendingIpPaused(actor(req), idParam.parse(req.params).id, false, ''));
  app.post('/api/domains/:id/sending-ip', owner, async (req) => {
    const b = z.object({ sendingIpIds: z.array(uuid).max(sendingIps.MAX_POOL).optional(), sendingIpId: uuid.nullable().optional(), reason: z.string().max(500) }).parse(req.body);
    return sendingIps.setDomainSendingIps(actor(req), idParam.parse(req.params).id, b.sendingIpIds ?? (b.sendingIpId ? [b.sendingIpId] : []), b.reason);
  });
  app.post('/api/providers/:id/health', operator, async (req) => providers.providerHealth(actor(req), idParam.parse(req.params).id));
  app.post('/api/providers/:id/sync', owner, async (req) =>
    providers.syncFromProvider(actor(req), idParam.parse(req.params).id, z.object({ verify: z.boolean().default(false), dryRun: z.boolean().default(false), includeNotActive: z.boolean().default(false) }).parse(req.body ?? {})));

  // ---------- Domains ----------
  const domainBody = z.object({
    name: z.string().min(1).max(260), registrar: z.string().max(120).nullable().optional(), dnsProvider: z.string().max(120).nullable().optional(),
    providerId: uuid.nullable().optional(), mailboxCapacity: z.number().int().min(0).max(1000).optional(),
    dkimSelector: z.string().regex(/^[a-z0-9._-]{1,63}$/i).nullable().optional().or(z.literal('')), notes: z.string().max(2000).nullable().optional(),
  });
  app.get('/api/domains', viewer, async (req) => {
    const f = pageQuery.extend({ search: z.string().max(200).optional(), status: z.enum(domains.DOMAIN_STATUSES).optional(), providerId: uuid.optional() }).parse(req.query);
    return domains.listDomains(actor(req).orgId, f);
  });
  app.get('/api/domains/:id', viewer, async (req) => domains.getDomain(actor(req).orgId, idParam.parse(req.params).id));
  app.get('/api/domains/:id/health', viewer, async (req) => domainHealthReport(actor(req).orgId, idParam.parse(req.params).id));
  app.post('/api/domains', operator, async (req) => {
    const b = domainBody.extend({ autoSetup: z.boolean().default(true) }).parse(req.body);
    const d = await domains.createDomain(actor(req), { ...b, dkimSelector: b.dkimSelector || null });
    if (!b.autoSetup) return d;
    // Detection never blocks the domain from being added: a failure is reported, the domain stays.
    const setup = await autoSetupDomain(actor(req), d.id, { capacityGiven: b.mailboxCapacity != null }).catch((e) => ({ error: (e as Error).message }));
    return { ...(await domains.getDomain(actor(req).orgId, d.id)), setup };
  });
  app.post('/api/domains/:id/auto-setup', operator, async (req) => autoSetupDomain(actor(req), idParam.parse(req.params).id, { capacityGiven: true }));
  app.post('/api/domains/import', operator, async (req) => {
    const b = csvBody.extend({ providerId: uuid.nullable().optional(), autoSetup: z.boolean().default(true) }).parse(req.body);
    const res = await domains.importDomainsCsv(actor(req), b.csv, { providerId: b.providerId });
    const created = res.results.filter((r: any) => r.result === 'created' && r.id).map((r: any) => r.id as string);
    // Small imports get the same automatic setup as a single domain; large ones use "Detect & link all" on the DNS page.
    if (!b.autoSetup || !created.length || created.length > 25) return { ...res, autoSetup: { ran: 0, skipped: created.length } };
    const a = actor(req);
    const queue = [...created];
    let ran = 0;
    await Promise.all(Array.from({ length: 4 }, async () => {
      for (let id = queue.shift(); id; id = queue.shift()) { await autoSetupDomain(a, id, { capacityGiven: true }).then(() => { ran++; }).catch(() => undefined); }
    }));
    return { ...res, autoSetup: { ran, skipped: 0 } };
  });
  app.patch('/api/domains/:id', operator, async (req) => {
    const b = domainBody.partial().extend({ status: z.enum(['suspended', 'pending']).optional() }).parse(req.body);
    if (b.status === 'suspended' && !['admin', 'owner'].includes(actor(req).role)) throw forbidden('Suspending a domain requires admin');
    return domains.updateDomain(actor(req), idParam.parse(req.params).id, { ...b, dkimSelector: b.dkimSelector === '' ? null : b.dkimSelector });
  });
  app.delete('/api/domains/:id', admin, async (req) => { await domains.deleteDomain(actor(req), idParam.parse(req.params).id); return { ok: true }; });
  app.post('/api/domains/:id/dns-check', operator, async (req) => domains.runDnsCheck(actor(req).orgId, idParam.parse(req.params).id));
  app.post('/api/domains/dns-check', operator, async (req) => {
    const { ids } = z.object({ ids: z.array(uuid).min(1).max(5000) }).parse(req.body);
    const rows = await q(`SELECT id FROM domains WHERE org_id=$1 AND id = ANY($2)`, [actor(req).orgId, ids]);
    for (const r of rows) await enqueueDnsCheck(actor(req).orgId, r.id);
    return { queued: rows.length };
  });

  // ---------- Mailboxes ----------
  const mbFilters = pageQuery.extend({
    search: z.string().max(200).optional(), status: z.enum(mailboxes.MAILBOX_STATUSES).optional(), domainId: uuid.optional(),
    providerId: uuid.optional(), authStatus: z.enum(['unknown', 'ok', 'failed']).optional(),
  });
  app.get('/api/mailboxes', viewer, async (req) => mailboxes.listMailboxes(actor(req).orgId, mbFilters.parse(req.query)));
  app.get('/api/mailboxes/export.csv', viewer, async (req, reply) => {
    const f = mbFilters.partial().parse(req.query);
    const csv = await mailboxes.exportMailboxesCsv(actor(req).orgId, f);
    await audit(actor(req), 'mailbox.export', { type: 'mailbox' }, { filters: f });
    return reply.header('Content-Type', 'text/csv; charset=utf-8')
      .header('Content-Disposition', `attachment; filename="mailboxes-${new Date().toISOString().slice(0, 10)}.csv"`).send(csv);
  });
  app.get('/api/mailboxes/:id', viewer, async (req) => mailboxes.getMailbox(actor(req).orgId, idParam.parse(req.params).id));
  // Sending volume per UTC day, as counted by our own mail server. Available in Mailbox mode and full mode.
  app.get('/api/mailboxes/:id/volume', viewer, async (req) =>
    volume.mailboxVolume(actor(req).orgId, idParam.parse(req.params).id, z.object({ days: z.coerce.number().int().min(1).max(90).default(14) }).parse(req.query).days));
  app.get('/api/volume', viewer, async (req) => {
    const f = z.object({
      days: z.coerce.number().int().refine((n) => [7, 14, 30].includes(n), 'days must be 7, 14 or 30').default(7),
      search: z.string().max(200).optional(), domainId: z.union([uuid, z.literal('')]).optional(),
      page: z.coerce.number().int().min(1).default(1), pageSize: z.coerce.number().int().min(1).max(200).default(50),
    }).parse(req.query);
    return volume.volumeTable(actor(req).orgId, { ...f, domainId: f.domainId || undefined });
  });
  // Forwarding: a copy of every incoming message goes to one other address; the mailbox keeps its own copy.
  const forwardTo = z.string().max(254).nullable();
  app.put('/api/mailboxes/:id/forwarding', admin, async (req) =>
    mailboxes.setMailboxForwarding(actor(req), idParam.parse(req.params).id, z.object({ forwardTo }).parse(req.body).forwardTo));
  app.post('/api/mailboxes/forwarding', admin, async (req) => {
    const b = z.object({ ids: z.array(uuid).min(1).max(500), forwardTo }).parse(req.body);
    return mailboxes.setMailboxesForwarding(actor(req), b.ids, b.forwardTo);
  });
  const registerBody = z.object({
    email: z.string().min(3).max(320), providerId: uuid, firstName: z.string().max(100).nullable().optional(), lastName: z.string().max(100).nullable().optional(),
    externalId: z.string().max(200).nullable().optional(), smtpHost: z.string().max(253).nullable().optional(), smtpPort: z.number().int().min(1).max(65535).nullable().optional(),
    smtpSecurity: z.enum(['ssl', 'starttls', 'none']).nullable().optional(), smtpUsername: z.string().max(320).nullable().optional(),
    smtpPassword: z.string().min(1).max(500), imapHost: z.string().max(253).nullable().optional(), imapPort: z.number().int().min(1).max(65535).nullable().optional(),
    dailyLimit: z.number().int().min(0).max(10000).nullable().optional(), verify: z.boolean().default(true),
  });
  app.post('/api/mailboxes', operator, async (req) => {
    const b = registerBody.parse(req.body);
    const m = await mailboxes.registerMailbox(actor(req), b);
    const verify = b.verify ? await provisioning.requestVerifyBatch(actor(req), { mailboxIds: [m.id], label: `Verify ${m.email}` }) : null;
    return { mailbox: m, verifyBatch: verify };
  });
  app.post('/api/mailboxes/import', operator, async (req) => {
    const b = csvBody.extend({ providerId: uuid, createMissingDomains: z.boolean().default(false), verify: z.boolean().default(true), dryRun: z.boolean().default(false) }).parse(req.body);
    const res = await mailboxes.importMailboxesCsv(actor(req), b.csv, b);
    const verify = !b.dryRun && b.verify && res.createdIds.length ? await provisioning.requestVerifyBatch(actor(req), { mailboxIds: res.createdIds, label: 'Verify CSV import' }) : null;
    return { dryRun: res.dryRun, columns: res.columns, summary: res.summary, results: res.results, verifyBatch: verify };
  });
  app.patch('/api/mailboxes/:id', operator, async (req) => {
    const b = z.object({
      firstName: z.string().max(100).nullable().optional(), lastName: z.string().max(100).nullable().optional(), dailyLimit: z.number().int().min(0).max(10000).optional(),
      smtpHost: z.string().max(253).optional(), smtpPort: z.number().int().min(1).max(65535).optional(), smtpSecurity: z.enum(['ssl', 'starttls', 'none']).optional(),
      smtpUsername: z.string().max(320).optional(), imapHost: z.string().max(253).nullable().optional(), imapPort: z.number().int().min(1).max(65535).nullable().optional(),
      externalId: z.string().max(200).nullable().optional(),
    }).parse(req.body);
    return mailboxes.updateMailbox(actor(req), idParam.parse(req.params).id, b);
  });
  app.put('/api/mailboxes/:id/password', admin, async (req) => {
    await mailboxes.setMailboxPassword(actor(req), idParam.parse(req.params).id, z.object({ password: z.string().min(8).max(500) }).parse(req.body).password);
    return { ok: true };
  });
  // SMTP/IMAP settings for pasting into Instantly, Smartlead or any other tool. The password is decrypted for this response
  // only, never cached or logged; each reveal is audited and rate-limited.
  app.post('/api/mailboxes/:id/reveal-password', { preHandler: requireRole('admin'), config: { rateLimit: { max: 60, timeWindow: '1 hour' } } }, async (req) =>
    mailboxes.revealMailboxPassword(actor(req), idParam.parse(req.params).id));
  app.post('/api/mailboxes/:id/test', operator, async (req) => mailboxes.testMailbox(actor(req), idParam.parse(req.params).id));
  app.post('/api/mailboxes/:id/test-send', admin, async (req) =>
    mailboxes.testMailbox(actor(req), idParam.parse(req.params).id, { sendTo: z.object({ recipient: z.string().email() }).parse(req.body).recipient }));
  app.get('/api/test-recipients', viewer, async () => config.authorizedTestRecipients);
  app.post('/api/mailboxes/:id/retry', operator, async (req) => provisioning.retryMailbox(actor(req), idParam.parse(req.params).id));
  app.post('/api/mailboxes/bulk', operator, async (req) => {
    const b = z.object({ ids: z.array(uuid).min(1).max(1000), action: z.enum(['pause', 'resume', 'disable', 'test', 'verify']), reason: z.string().max(500).optional() }).parse(req.body);
    const a = actor(req);
    if (b.action === 'disable' && !['admin', 'owner'].includes(a.role)) throw forbidden('Disabling mailboxes requires admin');
    if (b.action === 'test') {
      const rows = await q(`SELECT id FROM mailboxes WHERE org_id=$1 AND id = ANY($2) AND credential_id IS NOT NULL`, [a.orgId, b.ids]);
      await enqueueMailboxTests(a.orgId, rows.map((r) => r.id));
      await audit(a, 'mailbox.bulk_test', { type: 'mailbox' }, { queued: rows.length });
      return { queued: rows.length };
    }
    if (b.action === 'verify') return provisioning.requestVerifyBatch(a, { mailboxIds: b.ids });
    return mailboxes.applyStatusAction(a, b.ids, b.action, b.reason);
  });

  // ---------- Provisioning ----------
  app.get('/api/provisioning/batches', viewer, async (req) => provisioning.listBatches(actor(req).orgId));
  app.get('/api/provisioning/batches/:id', viewer, async (req) => provisioning.getBatch(actor(req).orgId, idParam.parse(req.params).id));
  app.post('/api/provisioning/batches', operator, async (req) => {
    const b = z.object({
      domainId: uuid, label: z.string().max(200).optional(), dailyLimit: z.number().int().min(0).max(10000).optional(),
      mailboxes: z.array(z.object({ localPart: z.string().min(1).max(64), firstName: z.string().max(100).optional(), lastName: z.string().max(100).optional() })).min(1).max(1000),
    }).parse(req.body);
    return provisioning.requestCreateBatch(actor(req), b);
  });
  app.post('/api/provisioning/jobs/:id/retry', operator, async (req) => provisioning.retryJob(actor(req), idParam.parse(req.params).id));
  app.post('/api/provisioning/jobs/:id/cancel', operator, async (req) => provisioning.cancelJob(actor(req), idParam.parse(req.params).id));

  // ---------- Suppressions (sending only; hidden in Mailbox mode) ----------
  if (config.PRODUCT_MODE === 'full') {
    app.get('/api/suppressions', viewer, async (req) =>
      suppressions.listSuppressions(actor(req).orgId, pageQuery.extend({ search: z.string().max(200).optional(), reason: z.string().optional() }).parse(req.query)));
    app.post('/api/suppressions', operator, async (req) =>
      suppressions.addSuppressions(actor(req), z.object({ entries: z.array(z.object({ email: z.string().max(320), reason: z.string().optional() })).min(1).max(10000) }).parse(req.body).entries));
    app.post('/api/suppressions/import', operator, async (req) => suppressions.importSuppressionsCsv(actor(req), csvBody.parse(req.body).csv));
    app.get('/api/suppressions/export.csv', viewer, async (req, reply) =>
      reply.header('Content-Type', 'text/csv; charset=utf-8').header('Content-Disposition', 'attachment; filename="suppressions.csv"')
        .send(await suppressions.exportSuppressionsCsv(actor(req).orgId)));
    app.delete('/api/suppressions/:id', admin, async (req) =>
      suppressions.removeSuppression(actor(req), Number(z.object({ id: z.coerce.number().int() }).parse(req.params).id), z.object({ justification: z.string() }).parse(req.body).justification));
    app.post('/api/suppressions/check', viewer, async (req) => {
      const { emails } = z.object({ emails: z.array(z.string().max(320)).min(1).max(10000) }).parse(req.body);
      const hit = await suppressions.isSuppressed(actor(req).orgId, emails);
      return { suppressed: Object.fromEntries(hit) };
    });
  }

  // ---------- Activity log ----------
  app.get('/api/audit-logs', viewer, async (req) => {
    const f = pageQuery.extend({ action: z.string().max(100).optional(), actor: z.string().max(200).optional() }).parse(req.query);
    const params: unknown[] = [actor(req).orgId];
    let where = 'WHERE org_id=$1';
    if (f.action) { params.push(`${f.action}%`); where += ` AND action LIKE $${params.length}`; }
    if (f.actor) { params.push(`%${f.actor}%`); where += ` AND actor_label ILIKE $${params.length}`; }
    const [items, total] = await Promise.all([
      q(`SELECT id, actor_label, action, target_type, target_id, metadata, ip, created_at FROM audit_logs ${where} ORDER BY created_at DESC LIMIT ${f.pageSize} OFFSET ${(f.page - 1) * f.pageSize}`, params),
      one(`SELECT count(*)::int AS n FROM audit_logs ${where}`, params),
    ]);
    return { items, total: total!.n, page: f.page, pageSize: f.pageSize };
  });

  // ---------- Settings: users & API tokens ----------
  const roleEnum = z.enum(['owner', 'admin', 'operator', 'viewer']);
  app.get('/api/users', admin, async (req) =>
    q(`SELECT id, email, name, role, disabled_at, last_login_at, created_at FROM users WHERE org_id=$1 ORDER BY created_at`, [actor(req).orgId]));
  app.post('/api/users', admin, async (req) => {
    const b = z.object({ email: z.string().email(), name: z.string().min(1).max(120), role: roleEnum, password: z.string().min(12).max(200) }).parse(req.body);
    if (!canGrant(actor(req).role as Role, b.role)) throw forbidden('Only owners can create admins or owners');
    const exists = await one(`SELECT 1 FROM users WHERE email=$1`, [b.email.toLowerCase()]);
    if (exists) throw badRequest('A user with that email exists');
    const u = await one(`INSERT INTO users (org_id, email, name, role, password_hash) VALUES ($1,$2,$3,$4,$5) RETURNING id, email, name, role`,
      [actor(req).orgId, b.email.toLowerCase(), b.name, b.role, await hashPassword(b.password)]);
    await audit(actor(req), 'user.create', { type: 'user', id: u!.id }, { email: u!.email, role: u!.role });
    return u;
  });
  app.patch('/api/users/:id', admin, async (req) => {
    const id = idParam.parse(req.params).id;
    const b = z.object({ role: roleEnum.optional(), disabled: z.boolean().optional(), password: z.string().min(12).max(200).optional() }).parse(req.body);
    const target = await one(`SELECT * FROM users WHERE id=$1 AND org_id=$2`, [id, actor(req).orgId]);
    if (!target) throw notFound('User');
    if (!canGrant(actor(req).role as Role, target.role) || (b.role && !canGrant(actor(req).role as Role, b.role))) throw forbidden('Only owners can modify admins or owners');
    if (id === actor(req).userId && (b.disabled || (b.role && b.role !== target.role))) throw badRequest('You cannot disable yourself or change your own role');
    await q(`UPDATE users SET role=COALESCE($2, role), disabled_at = CASE WHEN $3::boolean IS NULL THEN disabled_at WHEN $3 THEN now() ELSE NULL END,
             password_hash = COALESCE($4, password_hash) WHERE id=$1`, [id, b.role ?? null, b.disabled ?? null, b.password ? await hashPassword(b.password) : null]);
    if (b.disabled || b.password) await q(`DELETE FROM sessions WHERE user_id=$1`, [id]);
    await audit(actor(req), 'user.update', { type: 'user', id }, { role: b.role, disabled: b.disabled, passwordReset: !!b.password });
    return { ok: true };
  });
  app.get('/api/api-tokens', admin, async (req) =>
    q(`SELECT id, name, token_prefix, role, last_used_at, revoked_at, created_at FROM api_tokens WHERE org_id=$1 ORDER BY created_at DESC`, [actor(req).orgId]));
  app.post('/api/api-tokens', admin, async (req) => {
    const b = z.object({ name: z.string().min(2).max(80), role: z.enum(['operator', 'viewer', 'admin']) }).parse(req.body);
    if (!canGrant(actor(req).role as Role, b.role)) throw forbidden('Only owners can create admin tokens');
    const t = newApiToken();
    const row = await one(`INSERT INTO api_tokens (org_id, name, token_prefix, token_hash, role, created_by) VALUES ($1,$2,$3,$4,$5,$6) RETURNING id`,
      [actor(req).orgId, b.name, t.prefix, t.hash, b.role, actor(req).userId ?? null]);
    await audit(actor(req), 'api_token.create', { type: 'api_token', id: row!.id }, { name: b.name, role: b.role });
    return { id: row!.id, token: t.raw, note: 'Shown once. Store it in your secrets manager.' };
  });
  app.delete('/api/api-tokens/:id', admin, async (req) => {
    const id = idParam.parse(req.params).id;
    await q(`UPDATE api_tokens SET revoked_at=now() WHERE id=$1 AND org_id=$2 AND revoked_at IS NULL`, [id, actor(req).orgId]);
    await audit(actor(req), 'api_token.revoke', { type: 'api_token', id });
    return { ok: true };
  });
  app.get('/api/system', viewer, async () => ({
    requiredDnsChecks: config.requiredDnsChecks,
    provisioning: { concurrency: config.PROVISIONING_CONCURRENCY, ratePerMinute: config.PROVISIONING_RATE_PER_MINUTE, maxAttempts: config.PROVISIONING_MAX_ATTEMPTS, asyncTimeoutMinutes: config.PROVISIONING_ASYNC_TIMEOUT_MINUTES },
    smtp: { connectTimeoutMs: config.SMTP_CONNECT_TIMEOUT_MS, authTimeoutMs: config.SMTP_AUTH_TIMEOUT_MS, testConcurrency: config.SMTP_TEST_CONCURRENCY },
    dns: { resolvers: config.dnsResolvers, intervalMinutes: config.DNS_CHECK_INTERVAL_MINUTES },
    authorizedTestRecipients: config.authorizedTestRecipients.length,
  }));
  void owner;
}
