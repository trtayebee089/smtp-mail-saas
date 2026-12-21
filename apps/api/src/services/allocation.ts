import { q } from '../db/pool.js';
import { badRequest } from '../lib/errors.js';
import { validateMailboxAddress } from '../lib/validation.js';
import { adapterFor } from '../providers/registry.js';
import type { ProviderRow } from '../providers/types.js';
import type { Actor } from './audit.js';
import { requestCreateBatch } from './provisioning.js';

/**
 * Bulk provisioning planner for large rollouts (1,000+ mailboxes).
 * Spreads a list of REAL sender identities across domains that have free capacity, preferring the
 * emptiest domains so mailbox density stays even (the audit recommends ~4–10 per domain).
 * It never invents identities; you supply the names. Applying the plan creates one normal provisioning
 * batch per domain, so every safeguard (idempotency, capacity lock, queue limits) still applies.
 */

export type Identity = { firstName?: string; lastName?: string; localPart?: string };
export type Pattern = 'first.last' | 'flast' | 'firstlast' | 'first' | 'f.last' | 'firstl';

const clean = (s: string) => s.toLowerCase().normalize('NFKD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9]/g, '');

export function localPartFor(id: Identity, pattern: Pattern): string | null {
  if (id.localPart) return id.localPart.toLowerCase().trim();
  const f = clean(id.firstName ?? ''), l = clean(id.lastName ?? '');
  if (!f) return null;
  if (!l || pattern === 'first') return f;
  if (pattern === 'flast') return `${f[0]}${l}`;
  if (pattern === 'firstlast') return `${f}${l}`;
  return pattern === 'f.last' ? `${f[0]}.${l}` : pattern === 'firstl' ? `${f}${l[0]}` : `${f}.${l}`;
}

export type AllocationInput = { identities: Identity[]; pattern?: Pattern; maxPerDomain?: number; domainIds?: string[]; includeNotReady?: boolean };

export async function planAllocation(orgId: string, input: AllocationInput) {
  if (!input.identities.length) throw badRequest('No identities supplied');
  if (input.identities.length > 10000) throw badRequest('At most 10,000 identities per plan');
  const pattern = input.pattern ?? 'first.last';
  const domains = await q<any>(
    `SELECT d.id, d.name, d.status, d.mailbox_capacity, p.id AS provider_id,
       (SELECT count(*) FROM mailboxes m WHERE m.domain_id=d.id AND m.status <> 'disabled')::int AS used,
       (SELECT coalesce(array_agg(m.local_part::text), '{}') FROM mailboxes m WHERE m.domain_id=d.id) AS existing
     FROM domains d JOIN providers p ON p.id=d.provider_id
     WHERE d.org_id=$1 AND p.enabled AND d.status NOT IN ('suspended','failed') ${input.domainIds?.length ? 'AND d.id = ANY($2)' : ''}
     ORDER BY d.name`, input.domainIds?.length ? [orgId, input.domainIds] : [orgId]);
  const providers = new Map((await q<ProviderRow>(`SELECT * FROM providers WHERE org_id=$1`, [orgId])).map((p) => [p.id, p]));

  const excluded: Array<{ domain: string; reason: string }> = [];
  const pool = domains.flatMap((d) => {
    const p = providers.get(d.provider_id)!;
    const blocked = adapterFor(p).createBlockedReason();
    if (blocked) { excluded.push({ domain: d.name, reason: blocked }); return []; }
    if (!input.includeNotReady && d.status !== 'active') { excluded.push({ domain: d.name, reason: `DNS not ready (status ${d.status})` }); return []; }
    const cap = Math.min(d.mailbox_capacity, p.max_mailboxes_per_domain);
    const free = Math.max(0, Math.min(cap - d.used, input.maxPerDomain ?? Infinity));
    if (!free) { excluded.push({ domain: d.name, reason: `No free capacity (${d.used}/${cap})` }); return []; }
    return [{ id: d.id as string, name: d.name as string, free, taken: new Set<string>(d.existing), assigned: [] as Array<{ localPart: string; firstName?: string; lastName?: string }> }];
  });

  const unallocated: Array<{ identity: Identity; reason: string }> = [];
  for (const id of input.identities) {
    const lp = localPartFor(id, pattern);
    if (!lp) { unallocated.push({ identity: id, reason: 'No usable name' }); continue; }
    // Emptiest domain first (most free slots relative to what we have already assigned), skipping domains where the address exists.
    const target = pool.filter((d) => d.assigned.length < d.free && !d.taken.has(lp) && validateMailboxAddress(`${lp}@${d.name}`).ok)
      .sort((a, b) => (b.free - b.assigned.length) - (a.free - a.assigned.length) || a.assigned.length - b.assigned.length || a.name.localeCompare(b.name))[0];
    if (!target) {
      const v = pool[0] ? validateMailboxAddress(`${lp}@${pool[0].name}`) : null;
      unallocated.push({ identity: id, reason: !pool.length ? 'No eligible domains (see the excluded list for why)' : v && !v.ok ? v.error : 'No domain with free capacity where this address is still available' });
      continue;
    }
    target.taken.add(lp);
    target.assigned.push({ localPart: lp, firstName: id.firstName, lastName: id.lastName });
  }
  const allocation = pool.filter((d) => d.assigned.length).map((d) => ({ domainId: d.id, domain: d.name, freeBefore: d.free, mailboxes: d.assigned }));
  return {
    allocation, unallocated, excluded,
    summary: { requested: input.identities.length, allocated: allocation.reduce((s, a) => s + a.mailboxes.length, 0), domainsUsed: allocation.length,
      unallocated: unallocated.length, freeSlots: pool.reduce((s, d) => s + d.free, 0) },
  };
}

export async function applyAllocation(actor: Actor, input: AllocationInput & { label?: string; dailyLimit?: number }) {
  const plan = await planAllocation(actor.orgId, input);
  const batches = [];
  for (const a of plan.allocation) {
    try {
      const r = await requestCreateBatch(actor, { domainId: a.domainId, mailboxes: a.mailboxes, label: `${input.label ?? 'Bulk allocation'} · ${a.domain}`, dailyLimit: input.dailyLimit });
      batches.push({ domain: a.domain, batchId: r.batchId, queued: r.queued, rejected: r.rejected.length });
    } catch (e) {
      batches.push({ domain: a.domain, error: (e as Error).message });
    }
  }
  return { summary: plan.summary, batches, unallocated: plan.unallocated };
}
