import net from 'node:net';
import { NON_PAUSING_IP_LISTS } from '../lib/blocklists.js';
import { getPool, one, q, withTx, type Db } from '../db/pool.js';
import { badRequest, conflict, notFound } from '../lib/errors.js';
import { isValidHostname } from '../lib/validation.js';
import { config } from '../config.js';
import { adapterFor } from '../providers/registry.js';
import type { ProviderRow } from '../providers/types.js';
import { sendingIpPausedAlert } from './alerts.js';
import { audit, systemActor, type Actor } from './audit.js';

/**
 * Sending IPs of our own mail server, and which domain sends from which IP.
 *
 * Rules (deliberate, see docs/mailserver/DEPLOY.md "Several IPs"):
 * - A domain is bound to a small FIXED pool of IPs (1 to MAX_POOL, the mail server's pool size), chosen when its
 *   first mailbox is created: the active IPs with the fewest domains.
 * - Inside the pool each mailbox always leaves through the same IP (a stable hash of its address, on the mail server).
 *   There is no per-message rotation.
 * - The pool is sticky. Nothing changes it automatically, not a blocklist listing, not a limit.
 * - A blocklisted IP is PAUSED: mail of the mailboxes on it waits in the queue. It is not re-routed to the other
 *   IPs of the pool, no spare IP is swapped in, and it is never un-paused automatically.
 * - Only the platform owner changes a domain's pool, with a reason that is audited. A domain that is itself on a
 *   blocklist cannot be changed: moving listed senders to clean IPs is how filters get evaded.
 */

export const MAX_POOL = 4;

export const TRANSPORT_RE = /^[a-z][a-z0-9_-]{0,19}$/;
const RESERVED = new Set(['smtp', 'lmtp', 'local', 'virtual', 'relay', 'submission', 'error', 'retry', 'discard']);

async function ownProvider(orgId: string, providerId: string, db: Db = getPool()) {
  const p = await one<ProviderRow>(`SELECT * FROM providers WHERE id=$1 AND org_id=$2`, [providerId, orgId], db);
  if (!p) throw notFound('Provider');
  if (p.kind !== 'dovecot_sql') throw badRequest('Sending IPs apply to our own mail servers (Self-hosted Postfix + Dovecot) only');
  return p;
}

export async function listSendingIps(orgId: string, providerId: string) {
  const p = await ownProvider(orgId, providerId);
  const ips = await q(
    `SELECT s.id, host(s.ip) AS ip, s.transport, s.expected_ptr, s.ptr_actual, s.fcrdns_ok, s.last_checked_at, s.active, s.notes, s.created_at,
       s.paused_at, s.paused_reason,
       (SELECT count(*) FROM domain_sending_ips x WHERE x.sending_ip_id = s.id)::int AS domain_count,
       coalesce((SELECT json_agg(c.list ORDER BY c.list) FROM reputation_checks c
                 WHERE c.org_id = s.org_id AND c.target_type = 'ip' AND c.target = host(s.ip) AND c.status = 'listed'), '[]') AS listed_on
     FROM sending_ips s WHERE s.org_id=$1 AND s.provider_id=$2 ORDER BY s.created_at`, [orgId, providerId]);
  const unbound = (await one<{ n: number }>(
    `SELECT count(*)::int AS n FROM domains d WHERE d.org_id=$1 AND d.provider_id=$2
       AND NOT EXISTS (SELECT 1 FROM domain_sending_ips x WHERE x.domain_id = d.id)`, [orgId, providerId]))!.n;
  const usable = ips.filter((i) => i.transport);
  return {
    ips,
    poolSize: Number((p as any).sending_pool_size ?? 1),
    maxPoolSize: MAX_POOL,
    unboundDomains: unbound,
    /** Paste on the mail server (docs/mailserver/DEPLOY.md). Inactive IPs stay listed: their domains still send through them. */
    env: usable.length ? `SENDING_IPS="${usable.map((i) => `${i.transport}:${i.ip}:${i.expected_ptr ?? 'SET-PTR-HOSTNAME'}`).join(' ')}"` : null,
    /** TXT record for the provider's SPF include name, so every customer domain's `include:` covers all IPs. */
    spf: ips.length ? { name: p.spf_include ?? null, value: `v=spf1 ${ips.map((i) => `ip4:${i.ip}`).join(' ')} -all` } : null,
  };
}

export async function addSendingIp(actor: Actor, providerId: string, input: { ip: string; transport: string; expectedPtr: string; notes?: string | null }) {
  await ownProvider(actor.orgId, providerId);
  if (!net.isIPv4(input.ip)) throw badRequest('Enter a public IPv4 address');
  const transport = input.transport.trim().toLowerCase();
  if (!TRANSPORT_RE.test(transport) || RESERVED.has(transport)) throw badRequest('Name: start with a letter; letters, digits, - and _ only (for example ip1); not a Postfix service name');
  const ptr = input.expectedPtr.trim().toLowerCase().replace(/\.$/, '');
  if (!isValidHostname(ptr)) throw badRequest('Enter the hostname this IP\'s reverse DNS (PTR) points to, for example mail2.example.com');
  if (await one(`SELECT 1 FROM sending_ips WHERE org_id=$1 AND ip=$2`, [actor.orgId, input.ip])) throw conflict('This IP is already registered');
  if (await one(`SELECT 1 FROM sending_ips WHERE provider_id=$1 AND transport=$2`, [providerId, transport])) throw conflict(`The name "${transport}" is already used on this mail server`);
  const r = await one(`INSERT INTO sending_ips (org_id, ip, provider_id, transport, expected_ptr, notes) VALUES ($1,$2,$3,$4,$5,$6) RETURNING id`,
    [actor.orgId, input.ip, providerId, transport, ptr, input.notes ?? null]);
  await audit(actor, 'sending_ip.create', { type: 'sending_ip', id: r!.id }, { ip: input.ip, transport, expectedPtr: ptr, providerId });
  return r!;
}

/** Deactivating an IP only stops NEW domains from being bound to it; domains already on it keep sending through it. */
export async function updateSendingIp(actor: Actor, id: string, input: { active?: boolean; expectedPtr?: string; notes?: string | null }) {
  const cur = await one(`SELECT * FROM sending_ips WHERE id=$1 AND org_id=$2`, [id, actor.orgId]);
  if (!cur) throw notFound('Sending IP');
  let ptr: string | undefined;
  if (input.expectedPtr !== undefined) {
    ptr = input.expectedPtr.trim().toLowerCase().replace(/\.$/, '');
    if (!isValidHostname(ptr)) throw badRequest('Enter a hostname');
  }
  await q(`UPDATE sending_ips SET active=COALESCE($2, active), expected_ptr=COALESCE($3, expected_ptr),
             notes=CASE WHEN $4::boolean THEN $5 ELSE notes END WHERE id=$1`,
    [id, input.active ?? null, ptr ?? null, input.notes !== undefined, input.notes ?? null]);
  await audit(actor, 'sending_ip.update', { type: 'sending_ip', id }, { ...input, ...(ptr ? { expectedPtr: ptr } : {}) });
}

type PoolMember = { id: string; transport: string | null; ip: string; paused: boolean };

async function poolOf(db: Db, domainId: string) {
  return q<PoolMember>(
    `SELECT s.id, s.transport, host(s.ip) AS ip, (s.paused_at IS NOT NULL) AS paused
     FROM domain_sending_ips x JOIN sending_ips s ON s.id = x.sending_ip_id WHERE x.domain_id=$1 ORDER BY x.position`, [domainId], db);
}
const names = (pool: PoolMember[]) => pool.map((m) => m.transport).filter((t): t is string => !!t);

/**
 * The transports a domain's mail leaves through, binding the domain to the least-loaded active IPs (as many as the
 * mail server's pool size) if it has none yet. Called by provisioning before a mailbox is created on our own mail
 * server. Returns no transports when the mail server has no named IPs (single-IP setup: its default address is used).
 */
export async function bindDomainSendingIps(db: Db, domainId: string, providerId: string): Promise<{ transports: string[]; ips: string[]; newlyBound: boolean }> {
  const cur = await poolOf(db, domainId);
  if (cur.length) return { transports: names(cur), ips: cur.map((m) => m.ip), newlyBound: false };
  return withTx(async (c) => {
    // Lock the domain row so two concurrent jobs for the same domain bind it once.
    const d = await one<{ org_id: string }>(`SELECT org_id FROM domains WHERE id=$1 FOR UPDATE`, [domainId], c);
    if (!d) throw notFound('Domain');
    const again = await poolOf(c, domainId);
    if (again.length) return { transports: names(again), ips: again.map((m) => m.ip), newlyBound: false };
    const size = (await one<{ n: number }>(`SELECT sending_pool_size::int AS n FROM providers WHERE id=$1`, [providerId], c))?.n ?? 1;
    const pick = await q<{ id: string; transport: string; ip: string }>(
      `SELECT s.id, s.transport, host(s.ip) AS ip FROM sending_ips s
       WHERE s.org_id=$1 AND s.provider_id=$2 AND s.active AND s.paused_at IS NULL AND s.transport IS NOT NULL
       ORDER BY (SELECT count(*) FROM domain_sending_ips x WHERE x.sending_ip_id = s.id), s.created_at LIMIT $3`,
      [d.org_id, providerId, Math.min(Math.max(size, 1), MAX_POOL)], c);
    for (const [i, s] of pick.entries()) {
      await q(`INSERT INTO domain_sending_ips (domain_id, sending_ip_id, position) VALUES ($1,$2,$3)`, [domainId, s.id, i], c);
    }
    return { transports: pick.map((s) => s.transport), ips: pick.map((s) => s.ip), newlyBound: pick.length > 0 };
  });
}

/** Owner-only: how many IPs each NEW domain on this mail server gets. Domains already bound keep their pool. */
export async function setSendingPoolSize(actor: Actor, providerId: string, size: number) {
  await ownProvider(actor.orgId, providerId);
  if (!Number.isInteger(size) || size < 1 || size > MAX_POOL) throw badRequest(`Choose a pool size from 1 to ${MAX_POOL}`);
  await q(`UPDATE providers SET sending_pool_size=$2, updated_at=now() WHERE id=$1`, [providerId, size]);
  await audit(actor, 'provider.sending_pool_size', { type: 'provider', id: providerId }, { size });
  return { poolSize: size };
}

/** Owner-only, audited, with a reason. Pushes the new pool to the mail server right away. An empty list = the server's default IP. */
export async function setDomainSendingIps(actor: Actor, domainId: string, sendingIpIds: string[], reason: string) {
  if (reason.trim().length < 5) throw badRequest('Give a reason for the change (it is kept in the activity log)');
  const ids = [...new Set(sendingIpIds)];
  if (ids.length > MAX_POOL) throw badRequest(`A domain can use at most ${MAX_POOL} sending IPs`);
  const d = await one(`SELECT d.*, p.kind AS provider_kind FROM domains d LEFT JOIN providers p ON p.id = d.provider_id WHERE d.id=$1 AND d.org_id=$2`, [domainId, actor.orgId]);
  if (!d) throw notFound('Domain');
  if (d.provider_kind !== 'dovecot_sql') throw badRequest('Only domains on our own mail server have sending IPs');
  const listed = await q(`SELECT list FROM reputation_checks WHERE org_id=$1 AND target_type='domain' AND target=$2 AND status='listed'`, [actor.orgId, d.name]);
  if (listed.length) {
    throw badRequest(`${d.name} is listed on ${listed.map((l) => l.list).join(', ')}. A listed domain cannot be moved to another IP: fix the cause and get it delisted first.`);
  }
  const from = await poolOf(getPool(), domainId);
  const keep = new Set(from.map((m) => m.id));
  const targets: Array<{ id: string; transport: string | null; ip: string; paused: boolean }> = [];
  for (const id of ids) {
    const t = await one<{ id: string; transport: string | null; ip: string; paused: boolean }>(
      `SELECT id, transport, host(ip) AS ip, (paused_at IS NOT NULL) AS paused FROM sending_ips WHERE id=$1 AND org_id=$2 AND provider_id=$3`, [id, actor.orgId, d.provider_id]);
    if (!t) throw badRequest('That IP does not belong to this domain\'s mail server');
    if (!t.transport) throw badRequest(`${t.ip} has no name on the mail server yet`);
    if (t.paused && !keep.has(t.id)) throw badRequest(`${t.ip} is paused and cannot take a domain`);
    targets.push(t);
  }
  const provider = await one<ProviderRow>(`SELECT * FROM providers WHERE id=$1`, [d.provider_id]);
  const adapter = adapterFor(provider!);
  // Mail server first: if it cannot be reached, nothing changes in the panel either.
  await adapter.setDomainTransports?.(d.name, targets.map((t) => t.transport!));
  await withTx(async (c) => {
    await q(`DELETE FROM domain_sending_ips WHERE domain_id=$1`, [domainId], c);
    for (const [i, t] of targets.entries()) await q(`INSERT INTO domain_sending_ips (domain_id, sending_ip_id, position) VALUES ($1,$2,$3)`, [domainId, t.id, i], c);
    await q(`UPDATE domains SET updated_at=now() WHERE id=$1`, [domainId], c);
  });
  const label = (l: Array<{ ip: string }>) => (l.length ? l.map((x) => x.ip).join(', ') : 'default');
  await audit(actor, 'domain.sending_ip_move', { type: 'domain', id: domainId }, {
    domain: d.name, from: label(from), to: label(targets), reason: reason.trim(),
  });
  return { domain: d.name, from: from.map((m) => m.ip), to: targets.map((t) => t.ip) };
}

/**
 * Pause or resume one sending IP. While paused, mail of the mailboxes that leave through it waits in the mail
 * server's queue; it is NOT sent from another IP. Resuming is always a manual owner decision and is refused while
 * the IP is still on a blocklist.
 * `bestEffort` (automatic pause from the blocklist check): the panel state is saved even if the mail server cannot
 * be reached; the returned `pushed` says whether the mail server already holds the mail.
 */
export async function setSendingIpPaused(actor: Actor, id: string, paused: boolean, reason: string, opts: { bestEffort?: boolean } = {}) {
  const r = await applyPaused(actor, id, paused, reason, opts);
  return { ip: r.ip, paused: r.paused, pushed: r.pushed };
}

/**
 * setSendingIpPaused plus `changed` (false when the IP already was in that state, also when another process got
 * there first) and, for a pause, the stored time.
 */
async function applyPaused(actor: Actor, id: string, paused: boolean, reason: string, opts: { bestEffort?: boolean } = {}):
  Promise<{ ip: string; paused: boolean; pushed: boolean; changed: boolean; pausedAt: Date | null }> {
  const ip = await one(`SELECT s.*, host(s.ip) AS addr FROM sending_ips s WHERE s.id=$1 AND s.org_id=$2`, [id, actor.orgId]);
  if (!ip) throw notFound('Sending IP');
  if (!ip.transport || !ip.provider_id) throw badRequest('This IP is not a named sending IP of a mail server');
  if (paused && reason.trim().length < 5) throw badRequest('Give a reason for the pause (it is kept in the activity log)');
  if (!paused) {
    const listed = await q(`SELECT list FROM reputation_checks WHERE org_id=$1 AND target_type='ip' AND target=$2 AND status='listed' AND list <> ALL($3::text[])`, [actor.orgId, ip.addr, NON_PAUSING_IP_LISTS]);
    if (listed.length) throw badRequest(`${ip.addr} is still listed on ${listed.map((l) => l.list).join(', ')}. Fix the cause and get it delisted before resuming.`);
  }
  const same = { ip: ip.addr as string, paused, pushed: true, changed: false, pausedAt: null };
  if (!!ip.paused_at === paused) return same;
  const provider = await one<ProviderRow>(`SELECT * FROM providers WHERE id=$1`, [ip.provider_id]);
  let pushed = true;
  try {
    await adapterFor(provider!).setTransportPaused?.(ip.transport, paused);
  } catch (e) {
    if (!opts.bestEffort) throw e;
    pushed = false;
  }
  const at = new Date();
  // Conditional on the old state: of two processes pausing at once, one changes the row (and alerts).
  const changed = await q(`UPDATE sending_ips SET paused_at=$2, paused_reason=$3 WHERE id=$1 AND (paused_at IS NOT NULL) <> $4 RETURNING id`,
    [id, paused ? at : null, paused ? reason.trim() : null, paused]);
  if (!changed.length) return same;
  await audit(actor, paused ? 'sending_ip.pause' : 'sending_ip.resume', { type: 'sending_ip', id }, { ip: ip.addr, reason: reason.trim() || undefined, pushed });
  return { ip: ip.addr, paused, pushed, changed: true, pausedAt: paused ? at : null };
}

/**
 * Called by the blocklist check when an IP is newly listed. Returns what was done, for the reputation event.
 * When it really pauses the IP (not when it was already paused) the owner is alerted once (ALERT_WEBHOOK_URL).
 */
export async function autoPauseListedIp(orgId: string, id: string, list: string): Promise<string> {
  if (!config.REPUTATION_AUTO_PAUSE) return 'alert only';
  const ip = await one(`SELECT host(ip) AS addr, transport, provider_id, paused_at FROM sending_ips WHERE id=$1 AND org_id=$2`, [id, orgId]);
  if (!ip?.transport || !ip.provider_id) return 'alert only';
  if (ip.paused_at) return 'already paused';
  const r = await applyPaused(systemActor(orgId), id, true, `Listed on ${list}: investigate and request delisting before resuming`, { bestEffort: true });
  if (!r.changed) return 'already paused';
  const lists = (await q<{ list: string }>(`SELECT list FROM reputation_checks WHERE org_id=$1 AND target_type='ip' AND target=$2 AND status='listed' AND list <> ALL($3::text[]) ORDER BY list`, [orgId, ip.addr, NON_PAUSING_IP_LISTS])).map((l) => l.list);
  if (!lists.includes(list)) { lists.push(list); lists.sort(); }
  const provider = await one<{ name: string }>(`SELECT name FROM providers WHERE id=$1`, [ip.provider_id]);
  await sendingIpPausedAlert(orgId, { id, ip: ip.addr, provider: provider?.name ?? null, listedOn: lists, pausedAt: r.pausedAt!.toISOString(), pushed: r.pushed });
  return r.pushed ? 'paused this IP (its mail waits in the queue)' : 'paused in the panel; the mail server could not be reached, pause it again from the panel';
}

/** Paused sending IPs of the organisation, for the Dashboard alert. */
export async function pausedSendingIps(orgId: string) {
  return q<{ ip: string; paused_reason: string | null; domains: number }>(
    `SELECT host(s.ip) AS ip, s.paused_reason, (SELECT count(*) FROM domain_sending_ips x WHERE x.sending_ip_id = s.id)::int AS domains
     FROM sending_ips s WHERE s.org_id=$1 AND s.paused_at IS NOT NULL ORDER BY s.paused_at`, [orgId]);
}
