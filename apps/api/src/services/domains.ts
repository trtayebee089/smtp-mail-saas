import { parse } from 'csv-parse/sync';
import { getPool, one, q, withTx, type Db } from '../db/pool.js';
import { checkDomainHealth, systemLookups, type DnsLookup, type HealthReport, type RecordType } from '../lib/dnsHealth.js';
import { badRequest, conflict, notFound } from '../lib/errors.js';
import { orderBy, Where } from '../lib/paging.js';
import { validateDomain } from '../lib/validation.js';
import { config } from '../config.js';
import { audit, type Actor } from './audit.js';

export const DOMAIN_STATUSES = ['pending', 'configuring', 'active', 'warning', 'suspended', 'failed'] as const;

export type DomainInput = {
  name: string;
  registrar?: string | null;
  dnsProvider?: string | null;
  providerId?: string | null;
  mailboxCapacity?: number;
  dkimSelector?: string | null;
  notes?: string | null;
};

const SELECT_DOMAIN = `
  SELECT d.*, p.name AS provider_name, p.kind AS provider_kind,
    (SELECT string_agg(host(s.ip), ', ' ORDER BY x.position) FROM domain_sending_ips x JOIN sending_ips s ON s.id = x.sending_ip_id WHERE x.domain_id = d.id) AS sending_ip,
    coalesce((SELECT json_agg(json_build_object('id', s.id, 'ip', host(s.ip), 'transport', s.transport, 'paused', s.paused_at IS NOT NULL) ORDER BY x.position)
              FROM domain_sending_ips x JOIN sending_ips s ON s.id = x.sending_ip_id WHERE x.domain_id = d.id), '[]') AS sending_ips,
    (SELECT count(*) FROM mailboxes m WHERE m.domain_id = d.id AND m.status <> 'disabled')::int AS mailbox_count,
    (SELECT count(*) FROM mailboxes m WHERE m.domain_id = d.id AND m.status = 'active')::int AS active_mailbox_count
  FROM domains d LEFT JOIN providers p ON p.id = d.provider_id`;

async function assertProvider(db: Db, orgId: string, providerId: string | null | undefined) {
  if (!providerId) return null;
  const p = await one(`SELECT id, max_mailboxes_per_domain FROM providers WHERE id=$1 AND org_id=$2`, [providerId, orgId], db);
  if (!p) throw badRequest('Unknown provider');
  return p;
}

export async function createDomain(actor: Actor, input: DomainInput) {
  const v = validateDomain(input.name);
  if (!v.ok) throw badRequest(v.error);
  return withTx(async (db) => {
    const prov = await assertProvider(db, actor.orgId, input.providerId);
    const dup = await one(`SELECT id FROM domains WHERE org_id=$1 AND name=$2`, [actor.orgId, v.domain], db);
    if (dup) throw conflict(`Domain ${v.domain} already exists`, { id: dup.id });
    const capacity = input.mailboxCapacity ?? prov?.max_mailboxes_per_domain ?? 10;
    const row = await one(
      `INSERT INTO domains (org_id, name, registrar, dns_provider, provider_id, mailbox_capacity, dkim_selector, notes)
       VALUES ($1,$2,$3,$4,$5,$6,$7,$8) RETURNING id`,
      [actor.orgId, v.domain, input.registrar ?? null, input.dnsProvider ?? null, input.providerId ?? null, capacity, input.dkimSelector ?? null, input.notes ?? null],
      db,
    );
    await audit(actor, 'domain.create', { type: 'domain', id: row!.id }, { name: v.domain }, db);
    return getDomain(actor.orgId, row!.id, db);
  });
}

export type ImportRowResult = { row: number; value: string; result: 'created' | 'duplicate' | 'invalid'; message?: string; id?: string };

/** CSV columns (header row required, case-insensitive): domain, registrar, dns_provider, provider, mailbox_capacity, dkim_selector, notes */
export async function importDomainsCsv(actor: Actor, csvText: string, defaults: { providerId?: string | null } = {}) {
  let records: Record<string, string>[];
  try {
    records = parse(csvText, { columns: (h: string[]) => h.map((c) => c.trim().toLowerCase().replace(/\s+/g, '_')), skip_empty_lines: true, trim: true, bom: true });
  } catch (e) {
    throw badRequest(`CSV could not be parsed: ${(e as Error).message}`);
  }
  if (records.length > 5000) throw badRequest('At most 5000 domains per import');
  const providers = await q(`SELECT id, name, max_mailboxes_per_domain FROM providers WHERE org_id=$1`, [actor.orgId]);
  const byName = new Map(providers.map((p) => [String(p.name).toLowerCase(), p]));
  const results: ImportRowResult[] = [];
  const seen = new Set<string>();

  await withTx(async (db) => {
    for (const [i, r] of records.entries()) {
      const raw = r.domain ?? r.domain_name ?? r.name ?? '';
      const v = validateDomain(raw);
      if (!v.ok) { results.push({ row: i + 2, value: raw, result: 'invalid', message: v.error }); continue; }
      if (seen.has(v.domain)) { results.push({ row: i + 2, value: v.domain, result: 'duplicate', message: 'Duplicate within this file' }); continue; }
      seen.add(v.domain);
      let providerId = defaults.providerId ?? null;
      if (r.provider) {
        const p = byName.get(r.provider.toLowerCase());
        if (!p) { results.push({ row: i + 2, value: v.domain, result: 'invalid', message: `Unknown provider "${r.provider}"` }); continue; }
        providerId = p.id;
      }
      const capRaw = r.mailbox_capacity ?? r.capacity;
      const cap = capRaw ? Number(capRaw) : (providerId ? providers.find((p) => p.id === providerId)?.max_mailboxes_per_domain : 10) ?? 10;
      if (!Number.isInteger(cap) || cap < 0 || cap > 1000) { results.push({ row: i + 2, value: v.domain, result: 'invalid', message: 'mailbox_capacity must be an integer 0-1000' }); continue; }
      const ins = await one(
        `INSERT INTO domains (org_id, name, registrar, dns_provider, provider_id, mailbox_capacity, dkim_selector, notes)
         VALUES ($1,$2,$3,$4,$5,$6,$7,$8) ON CONFLICT (org_id, name) DO NOTHING RETURNING id`,
        [actor.orgId, v.domain, r.registrar || null, r.dns_provider || null, providerId, cap, r.dkim_selector || null, r.notes || null],
        db,
      );
      results.push(ins ? { row: i + 2, value: v.domain, result: 'created', id: ins.id } : { row: i + 2, value: v.domain, result: 'duplicate', message: 'Already in inventory' });
    }
    await audit(actor, 'domain.import_csv', { type: 'domain' }, summarize(results), db);
  });
  return { summary: summarize(results), results };
}

export function summarize(results: ImportRowResult[]) {
  return {
    total: results.length,
    created: results.filter((r) => r.result === 'created').length,
    duplicate: results.filter((r) => r.result === 'duplicate').length,
    invalid: results.filter((r) => r.result === 'invalid').length,
  };
}

export async function listDomains(orgId: string, f: { page: number; pageSize: number; sort?: string; dir: 'asc' | 'desc'; search?: string; status?: string; providerId?: string }) {
  const w = new Where().add('d.org_id = ?', orgId);
  if (f.search) w.add('d.name ILIKE ?', `%${f.search}%`);
  if (f.status) w.add('d.status = ?::domain_status', f.status);
  if (f.providerId) w.add('d.provider_id = ?', f.providerId);
  const order = orderBy(f.sort, f.dir, { name: 'd.name', created_at: 'd.created_at', status: 'd.status', readiness_score: 'd.readiness_score', dns_checked_at: 'd.dns_checked_at' }, 'd.created_at');
  const offset = (f.page - 1) * f.pageSize;
  const [rows, total] = await Promise.all([
    q(`${SELECT_DOMAIN} ${w.sql} ${order} LIMIT ${f.pageSize} OFFSET ${offset}`, w.params),
    one(`SELECT count(*)::int AS n FROM domains d ${w.sql}`, w.params),
  ]);
  return { items: rows, total: total!.n, page: f.page, pageSize: f.pageSize };
}

export async function getDomain(orgId: string, id: string, db: Db = getPool()) {
  const d = await one(`${SELECT_DOMAIN} WHERE d.id=$1 AND d.org_id=$2`, [id, orgId], db);
  if (!d) throw notFound('Domain');
  const records = await q(`SELECT * FROM domain_dns_records WHERE domain_id=$1 ORDER BY record_type`, [id], db);
  const lastRun = await one(`SELECT score, summary, checked_at FROM dns_check_runs WHERE domain_id=$1 ORDER BY checked_at DESC LIMIT 1`, [id], db);
  return { ...d, dns_records: records, last_dns_run: lastRun };
}

export async function updateDomain(actor: Actor, id: string, patch: Partial<DomainInput> & { status?: string }) {
  return withTx(async (db) => {
    const cur = await one(`SELECT * FROM domains WHERE id=$1 AND org_id=$2 FOR UPDATE`, [id, actor.orgId], db);
    if (!cur) throw notFound('Domain');
    if (patch.providerId !== undefined) await assertProvider(db, actor.orgId, patch.providerId);
    if (patch.mailboxCapacity !== undefined) {
      const { n } = (await one(`SELECT count(*)::int AS n FROM mailboxes WHERE domain_id=$1 AND status <> 'disabled'`, [id], db))!;
      if (patch.mailboxCapacity < n) throw badRequest(`Capacity cannot be lower than the ${n} mailboxes already on this domain`);
    }
    if (patch.status && !DOMAIN_STATUSES.includes(patch.status as any)) throw badRequest('Invalid status');
    // Only suspend/unsuspend is a manual status change; other statuses are derived from checks.
    if (patch.status && !['suspended', 'pending'].includes(patch.status)) throw badRequest('Only "suspended" (or "pending" to resume) can be set manually; other statuses come from DNS checks and provisioning');
    await q(
      `UPDATE domains SET
         registrar = COALESCE($3, registrar), dns_provider = COALESCE($4, dns_provider),
         provider_id = CASE WHEN $5::boolean THEN $6::uuid ELSE provider_id END,
         mailbox_capacity = COALESCE($7, mailbox_capacity), dkim_selector = CASE WHEN $8::boolean THEN $9 ELSE dkim_selector END,
         notes = CASE WHEN $10::boolean THEN $11 ELSE notes END, status = COALESCE($12::domain_status, status), updated_at = now()
       WHERE id=$1 AND org_id=$2`,
      [id, actor.orgId, patch.registrar ?? null, patch.dnsProvider ?? null, patch.providerId !== undefined, patch.providerId ?? null,
        patch.mailboxCapacity ?? null, patch.dkimSelector !== undefined, patch.dkimSelector || null, patch.notes !== undefined, patch.notes ?? null, patch.status ?? null],
      db,
    );
    await audit(actor, 'domain.update', { type: 'domain', id }, { ...patch }, db);
    return getDomain(actor.orgId, id, db);
  });
}

export async function deleteDomain(actor: Actor, id: string) {
  return withTx(async (db) => {
    const d = await one(`SELECT name FROM domains WHERE id=$1 AND org_id=$2`, [id, actor.orgId], db);
    if (!d) throw notFound('Domain');
    const { n } = (await one(`SELECT count(*)::int AS n FROM mailboxes WHERE domain_id=$1`, [id], db))!;
    if (n > 0) throw conflict(`Domain has ${n} mailbox record(s); disable them instead. Deleting inventory never touches the provider or DNS.`);
    await q(`DELETE FROM domains WHERE id=$1`, [id], db);
    await audit(actor, 'domain.delete', { type: 'domain', id }, { name: d.name }, db);
  });
}

/** Derive domain status from DNS results without overriding manual suspension or provisioning failure. */
export function deriveDomainStatus(current: string, report: HealthReport, required: RecordType[]): string {
  if (current === 'suspended') return current;
  const ok = (t: RecordType) => ['pass', 'warn'].includes(report.checks[t].status);
  const requiredOk = required.every(ok);
  const anyFail = (Object.keys(report.checks) as RecordType[]).some((t) => report.checks[t].status === 'fail');
  if (requiredOk && !anyFail) return 'active';
  if (requiredOk && anyFail) return 'warning';
  return current === 'active' || current === 'warning' ? 'warning' : 'configuring';
}

/** Runs the DNS checks for one domain and persists them. Safe to call concurrently (last write wins). */
export async function runDnsCheck(orgId: string, domainId: string, lookups: DnsLookup[] = systemLookups(config.dnsResolvers)) {
  const d = await one(
    `SELECT d.*, p.expected_mx, p.spf_include, p.dkim_selectors FROM domains d LEFT JOIN providers p ON p.id=d.provider_id
     WHERE d.id=$1 AND d.org_id=$2`, [domainId, orgId]);
  if (!d) throw notFound('Domain');
  const selectors = [d.dkim_selector, ...(d.dkim_selectors ?? [])].filter(Boolean) as string[];
  const report = await checkDomainHealth(d.name, { expectedMx: d.expected_mx ?? [], spfInclude: d.spf_include ?? null, dkimSelectors: [...new Set(selectors)] }, lookups);
  const status = deriveDomainStatus(d.status, report, config.requiredDnsChecks);
  await withTx(async (db) => {
    for (const c of Object.values(report.checks)) {
      await q(
        `INSERT INTO domain_dns_records (domain_id, record_type, status, expected, actual, issues, recommendation, checked_at)
         VALUES ($1,$2,$3,$4,$5,$6,$7,now())
         ON CONFLICT (domain_id, record_type) DO UPDATE SET status=EXCLUDED.status, expected=EXCLUDED.expected, actual=EXCLUDED.actual,
           issues=EXCLUDED.issues, recommendation=EXCLUDED.recommendation, checked_at=now()`,
        [domainId, c.type, c.status, c.expected, JSON.stringify(c.actual), JSON.stringify(c.issues), c.recommendation], db);
    }
    await q(`INSERT INTO dns_check_runs (domain_id, score, summary) VALUES ($1,$2,$3)`,
      [domainId, report.score, JSON.stringify({ breakdown: report.scoreBreakdown, disclaimer: report.disclaimer })], db);
    const allPass = (Object.values(report.checks)).every((c) => c.status === 'pass');
    await q(
      `UPDATE domains SET mx_status=$2, spf_status=$3, dkim_status=$4, dmarc_status=$5, readiness_score=$6, status=$7::domain_status,
         dns_checked_at=now(), dns_verified_at = CASE WHEN $8::boolean THEN now() ELSE dns_verified_at END, updated_at=now()
       WHERE id=$1`,
      [domainId, report.checks.mx.status, report.checks.spf.status, report.checks.dkim.status, report.checks.dmarc.status, report.score, status, allPass], db);
  });
  return { ...report, domainStatus: status };
}
