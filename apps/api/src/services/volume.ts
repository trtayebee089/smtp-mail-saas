import { one, q } from '../db/pool.js';
import { notFound } from '../lib/errors.js';
import { adapterFor } from '../providers/registry.js';
import type { ProviderRow } from '../providers/types.js';
import { mailboxWhere } from './mailboxes.js';

/**
 * Sending volume per mailbox and UTC day, as counted by our own mail server at submission (mail_send_counters).
 * Only mail servers whose adapter can report counts are asked (today: dovecot_sql). When the counts cannot be
 * read, the answer says so; it never shows zeros that were not counted.
 */

const NOT_AVAILABLE = 'Sending counts are not available for this mailbox.';
const UNREACHABLE = 'The mail server could not be reached.';

/** The last `days` UTC days, oldest first, ending today. */
export function utcDays(days: number, now = new Date()): string[] {
  const today = Date.UTC(now.getUTCFullYear(), now.getUTCMonth(), now.getUTCDate());
  return Array.from({ length: days }, (_, i) => new Date(today - (days - 1 - i) * 86400_000).toISOString().slice(0, 10));
}

type History = Map<string, Map<string, number>>;

/** One query to the mail server for all these addresses. null = this mail server cannot report counts. Throws when it cannot be reached. */
async function history(provider: ProviderRow, emails: string[], days: number): Promise<History | null> {
  const adapter = adapterFor(provider);
  try {
    if (!adapter.mailboxSendingHistory) return null;
    const out: History = new Map();
    for (const r of await adapter.mailboxSendingHistory(emails, days)) {
      if (!out.has(r.email)) out.set(r.email, new Map());
      out.get(r.email)!.set(r.day, Number(r.sent));
    }
    return out;
  } finally { await adapter.close?.().catch(() => undefined); }
}

export async function mailboxVolume(orgId: string, id: string, days: number) {
  const m = await one<{ email: string; daily_limit: number; provider_id: string }>(`SELECT email, daily_limit, provider_id FROM mailboxes WHERE id=$1 AND org_id=$2`, [id, orgId]);
  if (!m) throw notFound('Mailbox');
  const provider = (await one<ProviderRow>(`SELECT * FROM providers WHERE id=$1`, [m.provider_id]))!;
  const off = (reason: string) => ({ available: false, reason, dailyLimit: m.daily_limit, days: [] as Array<{ day: string; sent: number }> });
  let h: History | null;
  try { h = await history(provider, [m.email], days); } catch { return off(UNREACHABLE); }
  if (!h) return off(NOT_AVAILABLE);
  const mine = h.get(m.email.toLowerCase());
  return { available: true, reason: null, dailyLimit: m.daily_limit, days: utcDays(days).map((day) => ({ day, sent: mine?.get(day) ?? 0 })) };
}

export async function volumeTable(orgId: string, f: { days: number; search?: string; domainId?: string; page: number; pageSize: number }) {
  const w = mailboxWhere(orgId, { search: f.search, domainId: f.domainId });
  const from = `FROM mailboxes m JOIN domains d ON d.id = m.domain_id`;
  const [rows, total] = await Promise.all([
    q<{ id: string; email: string; domain_name: string; daily_limit: number; provider_id: string }>(
      `SELECT m.id, m.email, d.name AS domain_name, m.daily_limit, m.provider_id ${from} ${w.sql} ORDER BY m.email ASC LIMIT ${f.pageSize} OFFSET ${(f.page - 1) * f.pageSize}`, w.params),
    one(`SELECT count(*)::int AS n ${from} ${w.sql}`, w.params),
  ]);
  const days = utcDays(f.days);
  // One mail-server query per mail server for the whole page.
  const byProvider = new Map<string, History | null>();
  const providerIds = [...new Set(rows.map((r) => r.provider_id))];
  const providers = providerIds.length ? await q<ProviderRow>(`SELECT * FROM providers WHERE id = ANY($1::uuid[])`, [providerIds]) : [];
  await Promise.all(providers.map(async (p) => {
    const emails = rows.filter((r) => r.provider_id === p.id).map((r) => r.email);
    byProvider.set(p.id, await history(p, emails, f.days).catch(() => null));
  }));
  const items = rows.map((r) => {
    const h = byProvider.get(r.provider_id) ?? null;
    const mine = h?.get(r.email.toLowerCase());
    const counts = h ? days.map((d) => mine?.get(d) ?? 0) : null;
    return { id: r.id, email: r.email, domain_name: r.domain_name, daily_limit: r.daily_limit, available: !!h, counts, total: counts ? counts.reduce((a, b) => a + b, 0) : null };
  });
  return { days, items, total: total!.n as number, page: f.page, pageSize: f.pageSize };
}
