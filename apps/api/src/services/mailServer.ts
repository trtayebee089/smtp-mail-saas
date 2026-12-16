import { config } from '../config.js';
import { one, q } from '../db/pool.js';
import { badRequest, notFound } from '../lib/errors.js';
import { checkMailServer } from '../lib/mtaCheck.js';
import { audit, type Actor } from './audit.js';
import { checkPtr, systemLookup, type Lookup } from './reputation.js';

/**
 * Deployment checks for our own mail server (dovecot_sql providers). Targets come only from the provider's
 * saved configuration, never from the request, so this cannot be pointed at arbitrary hosts.
 *
 * Provider config keys used here: mailHostname (FQDN in banner/cert/PTR; defaults to smtp_host) and
 * mxPort (default 25). The sending IP for the PTR check is the first sending IP linked to the provider.
 */
export async function runServerCheck(actor: Actor, providerId: string, lookup: Lookup = systemLookup()) {
  const p = await one(`SELECT * FROM providers WHERE id=$1 AND org_id=$2`, [providerId, actor.orgId]);
  if (!p) throw notFound('Provider');
  if (p.kind !== 'dovecot_sql') throw badRequest('Server checks are for our own mail servers (dovecot_sql providers)');
  if (!p.smtp_host || !p.smtp_port) throw badRequest('Set the provider SMTP host and submission port first');
  const ips = await q<{ ip: string; expected_ptr: string | null; transport: string | null }>(
    `SELECT host(ip) AS ip, expected_ptr, transport FROM sending_ips WHERE org_id=$1 AND provider_id=$2 ORDER BY created_at`, [actor.orgId, providerId]);
  const ip = ips[0] ?? null;
  const cfg = p.config ?? {};
  const result = await checkMailServer({
    host: p.smtp_host,
    hostname: cfg.mailHostname || p.smtp_host,
    mxPort: Number(cfg.mxPort ?? 25),
    submissionPort: p.smtp_port,
    imapHost: p.imap_host, imapPort: p.imap_port ?? null,
    ip: ip?.ip ?? null,
    heloName: config.SMTP_PROBE_EHLO_NAME,
    lookup,
  });
  // Every further IP sends with its own HELO name, which must be its forward-confirmed PTR.
  for (const extra of ips.slice(1)) {
    const ptr = await checkPtr(extra.ip, lookup, extra.expected_ptr);
    const label = `Reverse DNS for ${extra.ip}${extra.transport ? ` (${extra.transport})` : ''}`;
    if (!ptr.names.length) result.checks.push({ id: `ptr:${extra.ip}`, label, status: 'fail', detail: 'No PTR record. Set it at the IP owner, to the HELO name used for this IP.' });
    else if (!ptr.fcrdns) result.checks.push({ id: `ptr:${extra.ip}`, label, status: 'fail', detail: `PTR ${ptr.names.join(', ')} does not resolve back to ${extra.ip}.` });
    else if (extra.expected_ptr && !ptr.names.includes(extra.expected_ptr)) result.checks.push({ id: `ptr:${extra.ip}`, label, status: 'warn', detail: `PTR is ${ptr.names.join(', ')}, expected ${extra.expected_ptr}.` });
    else result.checks.push({ id: `ptr:${extra.ip}`, label, status: 'pass', detail: `${extra.ip} ↔ ${ptr.names[0]} (forward-confirmed)` });
  }
  result.ready = !result.checks.some((c) => c.status === 'fail');
  const stored = { ...result, ip: ip?.ip ?? null, ips: ips.map((i) => i.ip), checkedAt: new Date().toISOString() };
  await q(`UPDATE providers SET server_check=$2, server_checked_at=now() WHERE id=$1`, [providerId, JSON.stringify(stored)]);
  await audit(actor, 'provider.server_check', { type: 'provider', id: providerId }, {
    ready: result.ready, failed: result.checks.filter((c) => c.status === 'fail').map((c) => c.id),
  });
  return stored;
}
