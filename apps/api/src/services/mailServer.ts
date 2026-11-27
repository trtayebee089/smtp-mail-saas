import { config } from '../config.js';
import { one, q } from '../db/pool.js';
import { badRequest, notFound } from '../lib/errors.js';
import { checkMailServer } from '../lib/mtaCheck.js';
import { audit, type Actor } from './audit.js';
import { systemLookup, type Lookup } from './reputation.js';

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
  const ip = await one(`SELECT host(ip) AS ip FROM sending_ips WHERE org_id=$1 AND provider_id=$2 ORDER BY created_at LIMIT 1`, [actor.orgId, providerId]);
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
  const stored = { ...result, ip: ip?.ip ?? null, checkedAt: new Date().toISOString() };
  await q(`UPDATE providers SET server_check=$2, server_checked_at=now() WHERE id=$1`, [providerId, JSON.stringify(stored)]);
  await audit(actor, 'provider.server_check', { type: 'provider', id: providerId }, {
    ready: result.ready, failed: result.checks.filter((c) => c.status === 'fail').map((c) => c.id),
  });
  return stored;
}
