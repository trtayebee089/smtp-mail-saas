import { getPool, q, type Db } from '../db/pool.js';
import { adapterFor } from '../providers/registry.js';
import type { ProviderRow } from '../providers/types.js';

/**
 * Our own mail server enforces each mailbox's daily limit at submission (infra/mailserver/daily-limit-policy).
 * It reads the limit from its own database, so every change of mailboxes.daily_limit has to be written there too.
 * Only providers whose adapter can do that are touched (today: dovecot_sql); every other mailbox is skipped.
 *
 * strict = a failure throws (the caller's transaction rolls back, so panel and server never disagree).
 * Otherwise failures are counted and returned; `npm run limits:sync -w apps/api` repairs them later.
 */
export async function pushDailyLimits(orgId: string | null, mailboxIds: string[] | null, opts: { strict?: boolean; db?: Db } = {}) {
  const db = opts.db ?? getPool();
  const params: unknown[] = [];
  let where = `p.kind = 'dovecot_sql'`;
  if (orgId) { params.push(orgId); where += ` AND m.org_id = $${params.length}`; }
  if (mailboxIds) {
    if (!mailboxIds.length) return { pushed: 0, failed: 0 };
    params.push(mailboxIds); where += ` AND m.id = ANY($${params.length}::uuid[])`;
  }
  const rows = await q<{ email: string; daily_limit: number; provider_id: string }>(
    `SELECT m.email, m.daily_limit, m.provider_id FROM mailboxes m JOIN providers p ON p.id = m.provider_id WHERE ${where} ORDER BY m.provider_id`, params, db);
  if (!rows.length) return { pushed: 0, failed: 0 };
  const providerIds = [...new Set(rows.map((r) => r.provider_id))];
  const providers = await q<ProviderRow>(`SELECT * FROM providers WHERE id = ANY($1::uuid[])`, [providerIds], db);
  let pushed = 0, failed = 0;
  for (const provider of providers) {
    const adapter = adapterFor(provider, db);
    try {
      if (!adapter.setMailboxDailyLimit) continue;
      for (const r of rows.filter((x) => x.provider_id === provider.id)) {
        try { await adapter.setMailboxDailyLimit(r.email, r.daily_limit); pushed++; }
        catch (e) { if (opts.strict) throw e; failed++; }
      }
    } finally { await adapter.close?.(); }
  }
  return { pushed, failed };
}
