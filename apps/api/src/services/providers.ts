import { z } from 'zod';
import { getPool, one, q, withTx } from '../db/pool.js';
import { badRequest, conflict, notFound, NotSupportedError } from '../lib/errors.js';
import { isValidDnsName, isValidHostname, validateDomain } from '../lib/validation.js';
import { replaceSecret, storeSecret } from '../lib/vault.js';
import { adapterFor, loadProvider } from '../providers/registry.js';
import type { ProviderRow } from '../providers/types.js';
import { audit, type Actor } from './audit.js';
import { requestVerifyBatch } from './provisioning.js';

const hostOrNull = z.string().trim().min(1).refine(isValidHostname, 'Invalid hostname').nullable().optional();
const portOrNull = z.number().int().min(1).max(65535).nullable().optional();

export const providerSchema = z.object({
  name: z.string().trim().min(2).max(80),
  kind: z.enum(['manual', 'maildoso', 'dovecot_sql']),
  config: z.record(z.any()).default({}),
  smtpHost: hostOrNull,
  smtpPort: portOrNull,
  smtpSecurity: z.enum(['ssl', 'starttls', 'none']).nullable().optional(),
  imapHost: hostOrNull,
  imapPort: portOrNull,
  connectTimeoutMs: z.number().int().min(1000).max(60000).optional(),
  authTimeoutMs: z.number().int().min(1000).max(60000).optional(),
  defaultDailyLimit: z.number().int().min(0).max(10000).optional(),
  domainDailyLimit: z.number().int().min(0).max(1000000).nullable().optional(),
  maxMailboxesPerDomain: z.number().int().min(1).max(1000).optional(),
  expectedMx: z.array(z.string().trim().refine(isValidHostname, 'Invalid MX hostname')).max(10).optional(),
  spfInclude: z.string().trim().refine(isValidDnsName, 'Invalid SPF include host').nullable().optional(),
  dkimSelectors: z.array(z.string().trim().regex(/^[a-z0-9._-]{1,63}$/i)).max(10).optional(),
  enabled: z.boolean().optional(),
  /** The provider new domains use unless their MX already points at another one. One per organization. */
  isDefault: z.boolean().optional(),
});
export type ProviderInput = z.infer<typeof providerSchema>;

/** Validates provider-specific non-secret config. Secrets are set separately (write-only). */
function validateKindConfig(kind: string, cfg: Record<string, any>) {
  const out: Record<string, any> = {};
  if (kind === 'maildoso') {
    if (cfg.baseUrl != null && cfg.baseUrl !== '') {
      let u: URL;
      try { u = new URL(String(cfg.baseUrl)); } catch { throw badRequest('config.baseUrl must be a valid URL'); }
      if (u.protocol !== 'https:') throw badRequest('config.baseUrl must use https');
      out.baseUrl = u.toString().replace(/\/+$/, '');
    }
    out.allowCreate = cfg.allowCreate === true;
  } else if (kind === 'dovecot_sql') {
    for (const k of ['usersTable', 'domainsTable']) if (cfg[k] != null) {
      if (!/^[a-z_][a-z0-9_]{0,62}$/.test(String(cfg[k]))) throw badRequest(`config.${k} is not a valid table name`);
      out[k] = cfg[k];
    }
    out.passwordScheme = 'BLF-CRYPT';
    if (cfg.quotaMb != null) out.quotaMb = Math.max(1, Math.min(102400, Number(cfg.quotaMb) || 1024));
    // Used by the deployment check: the FQDN the server presents (banner/cert/PTR) and the inbound MX port.
    if (cfg.mailHostname != null && cfg.mailHostname !== '') {
      if (!isValidHostname(String(cfg.mailHostname))) throw badRequest('config.mailHostname must be a hostname');
      out.mailHostname = String(cfg.mailHostname).toLowerCase();
    }
    if (cfg.mxPort != null && cfg.mxPort !== '') {
      const p = Number(cfg.mxPort);
      if (!Number.isInteger(p) || p < 1 || p > 65535) throw badRequest('config.mxPort must be a port number');
      out.mxPort = p;
    }
  }
  return out;
}

export function publicProvider(p: ProviderRow & Record<string, any>) {
  const { secret_credential_id, ...rest } = p;
  const adapter = adapterFor(p);
  return {
    ...rest,
    has_secret: !!secret_credential_id,
    capabilities: adapter.capabilities,
    create_blocked_reason: adapter.createBlockedReason(),
  };
}

export async function listProviders(orgId: string) {
  const rows = await q<ProviderRow & Record<string, any>>(
    `SELECT p.*, (SELECT count(*) FROM mailboxes m WHERE m.provider_id=p.id)::int AS mailbox_count,
            (SELECT count(*) FROM domains d WHERE d.provider_id=p.id)::int AS domain_count
     FROM providers p WHERE org_id=$1 ORDER BY created_at`, [orgId]);
  return rows.map(publicProvider);
}

/**
 * Keeps exactly one default provider per organization. `true` moves the default here, `false` clears it here.
 * A new enabled provider with no explicit choice becomes the default when the organization has none yet.
 * Returns the provider's new is_default, or undefined when nothing changed.
 */
async function applyDefault(orgId: string, id: string, want: boolean | undefined, isNew: boolean): Promise<boolean | undefined> {
  if (want === undefined) {
    if (!isNew || await one(`SELECT 1 FROM providers WHERE org_id=$1 AND is_default`, [orgId])) return undefined;
    if (!(await one(`SELECT 1 FROM providers WHERE id=$1 AND enabled`, [id]))) return undefined;
    want = true;
  }
  if (want) {
    await withTx(async (c) => {
      await c.query(`UPDATE providers SET is_default=false WHERE org_id=$1 AND is_default AND id<>$2`, [orgId, id]);
      await c.query(`UPDATE providers SET is_default=true WHERE id=$1 AND org_id=$2`, [id, orgId]);
    });
    return true;
  }
  await q(`UPDATE providers SET is_default=false WHERE id=$1 AND org_id=$2`, [id, orgId]);
  return false;
}

export async function createProvider(actor: Actor, input: ProviderInput) {
  const cfg = validateKindConfig(input.kind, input.config ?? {});
  const dup = await one(`SELECT id FROM providers WHERE org_id=$1 AND name=$2`, [actor.orgId, input.name]);
  if (dup) throw conflict('A provider with that name already exists');
  const row = await one(
    `INSERT INTO providers (org_id, name, kind, config, smtp_host, smtp_port, smtp_security, imap_host, imap_port, connect_timeout_ms, auth_timeout_ms,
       default_daily_limit, domain_daily_limit, max_mailboxes_per_domain, expected_mx, spf_include, dkim_selectors, enabled)
     VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9,COALESCE($10,10000),COALESCE($11,10000),COALESCE($12,30),$13,COALESCE($14,10),COALESCE($15::text[],'{}'),$16,COALESCE($17::text[],'{}'),COALESCE($18,true))
     RETURNING *`,
    [actor.orgId, input.name, input.kind, JSON.stringify(cfg), input.smtpHost ?? null, input.smtpPort ?? null, input.smtpSecurity ?? null,
      input.imapHost ?? null, input.imapPort ?? null, input.connectTimeoutMs ?? null, input.authTimeoutMs ?? null, input.defaultDailyLimit ?? null,
      input.domainDailyLimit ?? null, input.maxMailboxesPerDomain ?? null, input.expectedMx?.map((h) => h.toLowerCase()) ?? null,
      input.spfInclude?.toLowerCase() ?? null, input.dkimSelectors ?? null, input.enabled ?? null],
  );
  await audit(actor, 'provider.create', { type: 'provider', id: row!.id }, { name: input.name, kind: input.kind, config: cfg });
  const def = await applyDefault(actor.orgId, row!.id, input.isDefault, true);
  if (def !== undefined) row!.is_default = def;
  return publicProvider(row!);
}

export async function updateProvider(actor: Actor, id: string, input: Partial<ProviderInput>) {
  const cur = await loadProvider(id, actor.orgId);
  if (input.kind && input.kind !== cur.kind) throw badRequest('Provider kind cannot be changed; create a new provider instead');
  const cfg = input.config ? validateKindConfig(cur.kind, { ...cur.config, ...input.config }) : cur.config;
  const set = (v: unknown) => v !== undefined;
  const row = await one(
    `UPDATE providers SET
       name = COALESCE($3, name), config = $4,
       smtp_host = CASE WHEN $5::boolean THEN $6 ELSE smtp_host END, smtp_port = CASE WHEN $7::boolean THEN $8::int ELSE smtp_port END,
       smtp_security = CASE WHEN $9::boolean THEN $10::smtp_security ELSE smtp_security END,
       imap_host = CASE WHEN $11::boolean THEN $12 ELSE imap_host END, imap_port = CASE WHEN $13::boolean THEN $14::int ELSE imap_port END,
       connect_timeout_ms = COALESCE($15, connect_timeout_ms), auth_timeout_ms = COALESCE($16, auth_timeout_ms),
       default_daily_limit = COALESCE($17, default_daily_limit), domain_daily_limit = CASE WHEN $18::boolean THEN $19::int ELSE domain_daily_limit END,
       max_mailboxes_per_domain = COALESCE($20, max_mailboxes_per_domain), expected_mx = COALESCE($21::text[], expected_mx),
       spf_include = CASE WHEN $22::boolean THEN $23 ELSE spf_include END, dkim_selectors = COALESCE($24::text[], dkim_selectors),
       enabled = COALESCE($25, enabled), updated_at = now()
     WHERE id=$1 AND org_id=$2 RETURNING *`,
    [id, actor.orgId, input.name ?? null, JSON.stringify(cfg), set(input.smtpHost), input.smtpHost ?? null, set(input.smtpPort), input.smtpPort ?? null,
      set(input.smtpSecurity), input.smtpSecurity ?? null, set(input.imapHost), input.imapHost ?? null, set(input.imapPort), input.imapPort ?? null,
      input.connectTimeoutMs ?? null, input.authTimeoutMs ?? null, input.defaultDailyLimit ?? null, set(input.domainDailyLimit), input.domainDailyLimit ?? null,
      input.maxMailboxesPerDomain ?? null, input.expectedMx?.map((h) => h.toLowerCase()) ?? null, set(input.spfInclude), input.spfInclude?.toLowerCase() ?? null,
      input.dkimSelectors ?? null, input.enabled ?? null],
  );
  await audit(actor, 'provider.update', { type: 'provider', id }, { ...input, config: cfg });
  const def = await applyDefault(actor.orgId, id, input.isDefault, false);
  if (def !== undefined) row!.is_default = def;
  return publicProvider(row!);
}

/** Write-only secret (API token or DB URL). It can be replaced but never read back through the API. */
export async function setProviderSecret(actor: Actor, id: string, secret: string) {
  if (!secret || secret.length < 8) throw badRequest('Secret looks too short');
  const p = await loadProvider(id, actor.orgId);
  if (p.kind === 'manual') throw badRequest('Manual providers have no API secret');
  const kind = p.kind === 'dovecot_sql' ? 'provider_db_url' : 'provider_api_token';
  if (kind === 'provider_db_url' && !/^postgres(ql)?:\/\//.test(secret)) throw badRequest('Expected a postgres:// connection URL');
  await withTx(async (db) => {
    if (p.secret_credential_id) await replaceSecret(db, p.secret_credential_id, secret);
    else {
      const cred = await storeSecret(db, actor.orgId, kind, secret);
      await q(`UPDATE providers SET secret_credential_id=$2, updated_at=now() WHERE id=$1`, [id, cred], db);
    }
    await audit(actor, 'provider.secret_set', { type: 'provider', id }, { rotated: !!p.secret_credential_id }, db);
  });
  const adapter = adapterFor(p);
  await adapter.close?.(); // drop pooled connections that used the old secret
  return { ok: true };
}

export async function providerHealth(actor: Actor, id: string) {
  const p = await loadProvider(id, actor.orgId);
  const adapter = adapterFor(p);
  const res = await adapter.healthCheck();
  await q(`UPDATE providers SET last_health_at=now(), last_health_ok=$2, last_health_message=$3 WHERE id=$1`, [id, res.ok, res.message.slice(0, 500)]);
  return res;
}

export type SyncOptions = { verify?: boolean; dryRun?: boolean; includeNotActive?: boolean };
export type SyncMailboxRow = {
  email: string; domain: string; remoteStatus: string | null; smtp: string | null; name: string | null;
  action: 'create' | 'existing' | 'skip'; reason: string | null;
};
export type SyncDomainRow = { name: string; action: 'create' | 'existing' | 'skip'; remoteStatus: string | null; mailboxes: number; reason: string | null };

/**
 * Read-only import of a provider's existing inventory (e.g. our 300 Maildoso mailboxes).
 * Creates nothing at the provider. `dryRun` returns the per-row plan and writes nothing.
 * By default only mailboxes the provider reports as active are imported: setup-pending, failed, suspended or
 * deletion-scheduled accounts are listed with the reason instead. New mailboxes land as `pending`; pass verify=true
 * to queue SMTP verification. Existing mailboxes are never changed, except that empty first/last names are filled.
 * Passwords are only ever written to the vault; they never appear in the plan, the response or the audit log.
 */
export async function syncFromProvider(actor: Actor, id: string, opts: SyncOptions = {}) {
  const p = await loadProvider(id, actor.orgId);
  const adapter = adapterFor(p);
  if (!adapter.capabilities.listMailboxes) throw new NotSupportedError(`${p.kind} providers have no remote inventory to sync`);
  const [remoteDomains, remoteMailboxes] = [await adapter.listDomains(), await adapter.listMailboxes()];

  const existingDomains = new Map((await q<{ id: string; name: string }>(`SELECT id, name FROM domains WHERE org_id=$1`, [actor.orgId])).map((d) => [d.name, d.id] as [string, string]));
  const existingMb = new Map((await q<{ id: string; email: string; provider_id: string; provider_name: string; first_name: string | null; last_name: string | null }>(
    `SELECT m.id, m.email, m.provider_id, pr.name AS provider_name, m.first_name, m.last_name
       FROM mailboxes m JOIN providers pr ON pr.id = m.provider_id WHERE m.org_id=$1`,
    [actor.orgId])).map((m) => [m.email, m] as const));

  const rows: SyncMailboxRow[] = [];
  const seen = new Set<string>();
  for (const mb of remoteMailboxes) {
    const email = mb.email.toLowerCase();
    const domain = email.split('@')[1] ?? '';
    const name = [mb.firstName, mb.lastName].filter(Boolean).join(' ') || null;
    const row: SyncMailboxRow = { email, domain, remoteStatus: mb.rawStatus ?? null, smtp: mb.smtp ? `${mb.smtp.host}:${mb.smtp.port}` : null, name, action: 'create', reason: null };
    const ex = existingMb.get(email);
    if (seen.has(email)) { row.action = 'skip'; row.reason = 'Listed twice by the provider'; }
    else if (!validateDomain(domain).ok) { row.action = 'skip'; row.reason = 'Invalid domain'; }
    else if (ex) {
      row.action = 'existing';
      row.reason = ex.provider_id === p.id ? 'Already in the inventory; left unchanged' : `Already in the inventory under ${ex.provider_name}; left unchanged`;
    }
    else if (!opts.includeNotActive && mb.state !== 'active') { row.action = 'skip'; row.reason = `Not active at the provider (${mb.rawStatus ?? 'unknown'})`; }
    else if (!mb.password) { row.action = 'skip'; row.reason = 'The provider returned no password'; }
    else if (!mb.smtp) { row.action = 'skip'; row.reason = 'The provider returned no SMTP host'; }
    seen.add(email);
    rows.push(row);
  }

  const perDomain = new Map<string, number>();
  for (const r of rows) if (r.action === 'create') perDomain.set(r.domain, (perDomain.get(r.domain) ?? 0) + 1);
  const domainRows: SyncDomainRow[] = [];
  const domainNames = new Set([...remoteDomains.map((d) => d.name), ...rows.filter((r) => r.action === 'create').map((r) => r.domain)]);
  for (const raw of domainNames) {
    const v = validateDomain(raw);
    const remote = remoteDomains.find((d) => d.name === raw);
    if (!v.ok) { domainRows.push({ name: raw, action: 'skip', remoteStatus: remote?.rawStatus ?? null, mailboxes: 0, reason: 'Invalid domain' }); continue; }
    domainRows.push({ name: v.domain, action: existingDomains.has(v.domain) ? 'existing' : 'create', remoteStatus: remote?.rawStatus ?? null, mailboxes: perDomain.get(v.domain) ?? 0, reason: null });
  }

  const count = (list: { action: string }[], a: string) => list.filter((r) => r.action === a).length;
  const summary = {
    remoteDomains: remoteDomains.length, remoteMailboxes: remoteMailboxes.length,
    domainsCreated: count(domainRows, 'create'), domainsExisting: count(domainRows, 'existing'),
    mailboxesCreated: count(rows, 'create'), mailboxesExisting: count(rows, 'existing'), mailboxesSkipped: count(rows, 'skip'),
    namesFilled: 0,
  };
  const order = { create: 0, skip: 1, existing: 2 } as const;
  const sorted = () => [...rows].sort((a, b) => order[a.action] - order[b.action] || a.email.localeCompare(b.email)).slice(0, 5000);
  if (opts.dryRun) return { dryRun: true as const, ...summary, mailboxes: sorted(), domains: domainRows, verifyBatch: null };

  const byEmail = new Map(remoteMailboxes.map((m) => [m.email.toLowerCase(), m] as const));
  const created: string[] = [];
  await withTx(async (db) => {
    const domainIds = new Map(existingDomains);
    for (const d of domainRows) {
      if (d.action !== 'create') continue;
      const remote = remoteDomains.find((r) => r.name === d.name);
      const cap = Math.max(p.max_mailboxes_per_domain, remote?.accountsLimit ?? 0, d.mailboxes);
      const ins = await one(
        `INSERT INTO domains (org_id, name, provider_id, external_id, mailbox_capacity, notes) VALUES ($1,$2,$3,$4,$5,$6)
         ON CONFLICT (org_id, name) DO NOTHING RETURNING id`,
        [actor.orgId, d.name, p.id, remote?.externalId ?? null, cap, remote ? `Synced from ${p.name}; remote status ${remote.rawStatus}` : `Synced from ${p.name}`], db);
      if (ins) domainIds.set(d.name, ins.id);
      else { // added concurrently since the plan was built
        d.action = 'existing'; summary.domainsCreated--; summary.domainsExisting++;
        domainIds.set(d.name, (await one(`SELECT id FROM domains WHERE org_id=$1 AND name=$2`, [actor.orgId, d.name], db))!.id);
      }
    }
    for (const r of rows) {
      const mb = byEmail.get(r.email)!;
      if (r.action === 'existing') {
        const ex = existingMb.get(r.email);
        if (ex && ex.provider_id === p.id && ((!ex.first_name && mb.firstName) || (!ex.last_name && mb.lastName))) {
          await q(`UPDATE mailboxes SET first_name=COALESCE(first_name,$2), last_name=COALESCE(last_name,$3) WHERE id=$1`, [ex.id, mb.firstName ?? null, mb.lastName ?? null], db);
          summary.namesFilled++;
        }
        continue;
      }
      if (r.action !== 'create') continue;
      const domainId = domainIds.get(r.domain);
      if (!domainId) { r.action = 'skip'; r.reason = 'Domain not imported'; summary.mailboxesCreated--; summary.mailboxesSkipped++; continue; }
      const ins = await one(
        `INSERT INTO mailboxes (org_id, domain_id, provider_id, email, local_part, external_id, first_name, last_name, smtp_host, smtp_port, smtp_security, smtp_username,
           imap_host, imap_port, daily_limit, status)
         VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9,$10,$11,$12,$13,$14,$15,'pending') ON CONFLICT (org_id, email) DO NOTHING RETURNING id`,
        [actor.orgId, domainId, p.id, r.email, r.email.split('@')[0], mb.externalId, mb.firstName ?? null, mb.lastName ?? null, mb.smtp!.host, mb.smtp!.port, mb.smtp!.security,
          mb.username ?? r.email, mb.imap?.host ?? null, mb.imap?.port ?? null, p.default_daily_limit], db);
      if (!ins) { r.action = 'existing'; r.reason = 'Added concurrently; left unchanged'; summary.mailboxesCreated--; summary.mailboxesExisting++; continue; }
      const cred = await storeSecret(db, actor.orgId, 'smtp_password', mb.password!);
      await q(`UPDATE mailboxes SET credential_id=$2 WHERE id=$1`, [ins.id, cred], db);
      created.push(ins.id);
    }
    await audit(actor, 'provider.sync', { type: 'provider', id }, { ...summary, includeNotActive: !!opts.includeNotActive }, db);
  });
  const verify = opts.verify && created.length ? await requestVerifyBatch(actor, { mailboxIds: created, label: `Verify synced from ${p.name}` }) : null;
  return { dryRun: false as const, ...summary, mailboxes: sorted(), domains: domainRows, verifyBatch: verify };
}

export async function deleteProvider(actor: Actor, id: string) {
  const p = await loadProvider(id, actor.orgId);
  const { n } = (await one(`SELECT (SELECT count(*) FROM mailboxes WHERE provider_id=$1) + (SELECT count(*) FROM domains WHERE provider_id=$1) AS n`, [id]))!;
  if (Number(n) > 0) throw conflict('Provider still has domains or mailboxes; disable it instead');
  await q(`DELETE FROM providers WHERE id=$1`, [id]);
  await audit(actor, 'provider.delete', { type: 'provider', id }, { name: p.name });
}

export async function getProvider(orgId: string, id: string) {
  const p = await one(`SELECT * FROM providers WHERE id=$1 AND org_id=$2`, [id, orgId], getPool());
  if (!p) throw notFound('Provider');
  return publicProvider(p);
}
