import { parse } from 'csv-parse/sync';
import { stringify } from 'csv-stringify/sync';
import { one, q, withTx } from '../db/pool.js';
import { badRequest } from '../lib/errors.js';
import { audit, type Actor } from './audit.js';

const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
const REASONS = ['unsubscribe', 'hard_bounce', 'complaint', 'manual'] as const;
type Reason = (typeof REASONS)[number];

/** The send path (M2) calls this before every message. Exposed now so the internal API can pre-validate lists. */
export async function isSuppressed(orgId: string, emails: string[]) {
  const rows = await q(`SELECT email, reason FROM suppressions WHERE org_id=$1 AND email = ANY($2::citext[])`, [orgId, emails.map((e) => e.toLowerCase())]);
  return new Map(rows.map((r) => [String(r.email).toLowerCase(), r.reason as Reason]));
}

export async function listSuppressions(orgId: string, f: { page: number; pageSize: number; search?: string; reason?: string }) {
  const params: unknown[] = [orgId];
  let where = 'WHERE org_id=$1';
  if (f.search) { params.push(`%${f.search}%`); where += ` AND email ILIKE $${params.length}`; }
  if (f.reason) { params.push(f.reason); where += ` AND reason = $${params.length}::suppression_reason`; }
  const [items, total] = await Promise.all([
    q(`SELECT id, email, reason, source, created_at FROM suppressions ${where} ORDER BY created_at DESC LIMIT ${f.pageSize} OFFSET ${(f.page - 1) * f.pageSize}`, params),
    one(`SELECT count(*)::int AS n FROM suppressions ${where}`, params),
  ]);
  return { items, total: total!.n, page: f.page, pageSize: f.pageSize };
}

export async function addSuppressions(actor: Actor, entries: Array<{ email: string; reason?: string; source?: string }>) {
  let added = 0, invalid = 0, existing = 0;
  await withTx(async (db) => {
    for (const e of entries) {
      const email = (e.email ?? '').trim().toLowerCase();
      const reason = (REASONS as readonly string[]).includes(e.reason ?? '') ? e.reason : 'manual';
      if (!EMAIL.test(email)) { invalid++; continue; }
      const r = await one(`INSERT INTO suppressions (org_id, email, reason, source, created_by) VALUES ($1,$2,$3,$4,$5)
        ON CONFLICT (org_id, email) DO NOTHING RETURNING id`, [actor.orgId, email, reason, e.source ?? 'manual', actor.userId ?? null], db);
      r ? added++ : existing++;
    }
    await audit(actor, 'suppression.add', { type: 'suppression' }, { added, existing, invalid }, db);
  });
  return { added, existing, invalid };
}

export async function importSuppressionsCsv(actor: Actor, csv: string) {
  let rows: Record<string, string>[];
  try { rows = parse(csv, { columns: (h: string[]) => h.map((c) => c.trim().toLowerCase()), skip_empty_lines: true, trim: true, bom: true }); }
  catch (e) { throw badRequest(`CSV could not be parsed: ${(e as Error).message}`); }
  if (rows.length > 100000) throw badRequest('At most 100000 rows per import');
  return addSuppressions(actor, rows.map((r) => ({ email: r.email ?? r.email_address ?? '', reason: r.reason, source: r.source ?? 'csv_import' })));
}

export async function exportSuppressionsCsv(orgId: string) {
  const rows = await q(`SELECT email, reason, source, created_at FROM suppressions WHERE org_id=$1 ORDER BY created_at`, [orgId]);
  return stringify(rows.map((r) => ({ ...r, created_at: r.created_at.toISOString() })), { header: true, columns: ['email', 'reason', 'source', 'created_at'] });
}

/** Removing a suppression is an exceptional, audited action (admin only). Complaints should almost never be removed. */
export async function removeSuppression(actor: Actor, id: number, justification: string) {
  if (!justification || justification.trim().length < 10) throw badRequest('A justification of at least 10 characters is required');
  const r = await one(`DELETE FROM suppressions WHERE id=$1 AND org_id=$2 RETURNING email, reason`, [id, actor.orgId]);
  if (r) await audit(actor, 'suppression.remove', { type: 'suppression', id: String(id) }, { email: r.email, reason: r.reason, justification });
  return { removed: !!r };
}
