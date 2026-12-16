import net from 'node:net';
import { getPool, one, q, withTx, type Db } from '../db/pool.js';
import { badRequest, conflict, notFound } from '../lib/errors.js';
import { isValidHostname } from '../lib/validation.js';
import { adapterFor } from '../providers/registry.js';
import type { ProviderRow } from '../providers/types.js';
import { audit, type Actor } from './audit.js';

/**
 * Sending IPs of our own mail server, and which domain sends from which IP.
 *
 * Rules (deliberate, see docs/mailserver/DEPLOY.md "Several IPs"):
 * - A domain is bound to ONE IP, chosen when its first mailbox is created: the active IP with the fewest domains.
 * - The binding is sticky. Nothing moves a domain automatically, not a blocklist listing, not a limit.
 * - Only the platform owner moves a domain, with a reason that is audited. A domain that is itself on a
 *   blocklist cannot be moved: moving listed senders to clean IPs is how filters get evaded.
 * - Per-message or per-mailbox IP rotation is not offered.
 */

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
       (SELECT count(*) FROM domains d WHERE d.sending_ip_id = s.id)::int AS domain_count,
       coalesce((SELECT json_agg(c.list ORDER BY c.list) FROM reputation_checks c
                 WHERE c.org_id = s.org_id AND c.target_type = 'ip' AND c.target = host(s.ip) AND c.status = 'listed'), '[]') AS listed_on
     FROM sending_ips s WHERE s.org_id=$1 AND s.provider_id=$2 ORDER BY s.created_at`, [orgId, providerId]);
  const unbound = (await one<{ n: number }>(
    `SELECT count(*)::int AS n FROM domains WHERE org_id=$1 AND provider_id=$2 AND sending_ip_id IS NULL`, [orgId, providerId]))!.n;
  const usable = ips.filter((i) => i.transport);
  return {
    ips,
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

/**
 * The transport a domain's mail leaves through, binding the domain to the least-loaded active IP if it has none yet.
 * Called by provisioning before a mailbox is created on our own mail server. Returns null when the mail server has
 * no named IPs (single-IP setup: the server's default address is used).
 */
export async function bindDomainSendingIp(db: Db, domainId: string, providerId: string): Promise<{ transport: string | null; ip: string | null; newlyBound: boolean }> {
  const cur = await one<{ transport: string | null; ip: string | null }>(
    `SELECT s.transport, host(s.ip) AS ip FROM domains d JOIN sending_ips s ON s.id = d.sending_ip_id WHERE d.id=$1`, [domainId], db);
  if (cur) return { ...cur, newlyBound: false };
  return withTx(async (c) => {
    // Lock the domain row so two concurrent jobs for the same domain bind it once.
    const d = await one<{ org_id: string; sending_ip_id: string | null }>(`SELECT org_id, sending_ip_id FROM domains WHERE id=$1 FOR UPDATE`, [domainId], c);
    if (!d) throw notFound('Domain');
    if (d.sending_ip_id) {
      const s = await one<{ transport: string | null; ip: string }>(`SELECT transport, host(ip) AS ip FROM sending_ips WHERE id=$1`, [d.sending_ip_id], c);
      return { transport: s?.transport ?? null, ip: s?.ip ?? null, newlyBound: false };
    }
    const pick = await one<{ id: string; transport: string; ip: string }>(
      `SELECT s.id, s.transport, host(s.ip) AS ip FROM sending_ips s
       WHERE s.org_id=$1 AND s.provider_id=$2 AND s.active AND s.transport IS NOT NULL
       ORDER BY (SELECT count(*) FROM domains x WHERE x.sending_ip_id = s.id), s.created_at LIMIT 1`, [d.org_id, providerId], c);
    if (!pick) return { transport: null, ip: null, newlyBound: false };
    await q(`UPDATE domains SET sending_ip_id=$2, updated_at=now() WHERE id=$1`, [domainId, pick.id], c);
    return { transport: pick.transport, ip: pick.ip, newlyBound: true };
  });
}

/** Owner-only, audited, with a reason. Pushes the new binding to the mail server right away. */
export async function moveDomainSendingIp(actor: Actor, domainId: string, sendingIpId: string | null, reason: string) {
  if (reason.trim().length < 5) throw badRequest('Give a reason for the move (it is kept in the activity log)');
  const d = await one(`SELECT d.*, p.kind AS provider_kind FROM domains d LEFT JOIN providers p ON p.id = d.provider_id WHERE d.id=$1 AND d.org_id=$2`, [domainId, actor.orgId]);
  if (!d) throw notFound('Domain');
  if (d.provider_kind !== 'dovecot_sql') throw badRequest('Only domains on our own mail server have a sending IP');
  const listed = await q(`SELECT list FROM reputation_checks WHERE org_id=$1 AND target_type='domain' AND target=$2 AND status='listed'`, [actor.orgId, d.name]);
  if (listed.length) {
    throw badRequest(`${d.name} is listed on ${listed.map((l) => l.list).join(', ')}. A listed domain cannot be moved to another IP: fix the cause and get it delisted first.`);
  }
  let target: { id: string; transport: string | null; ip: string } | null = null;
  if (sendingIpId) {
    target = await one(`SELECT id, transport, host(ip) AS ip FROM sending_ips WHERE id=$1 AND org_id=$2 AND provider_id=$3`, [sendingIpId, actor.orgId, d.provider_id]);
    if (!target) throw badRequest('That IP does not belong to this domain\'s mail server');
    if (!target.transport) throw badRequest('That IP has no name on the mail server yet');
  }
  const from = d.sending_ip_id ? await one(`SELECT host(ip) AS ip, transport FROM sending_ips WHERE id=$1`, [d.sending_ip_id]) : null;
  const provider = await one<ProviderRow>(`SELECT * FROM providers WHERE id=$1`, [d.provider_id]);
  const adapter = adapterFor(provider!);
  // Mail server first: if it cannot be reached, nothing changes in the panel either.
  await adapter.setDomainTransport?.(d.name, target?.transport ?? null);
  await q(`UPDATE domains SET sending_ip_id=$2, updated_at=now() WHERE id=$1`, [domainId, target?.id ?? null]);
  await audit(actor, 'domain.sending_ip_move', { type: 'domain', id: domainId }, {
    domain: d.name, from: from?.ip ?? 'default', to: target?.ip ?? 'default', reason: reason.trim(),
  });
  return { domain: d.name, from: from?.ip ?? null, to: target?.ip ?? null };
}
