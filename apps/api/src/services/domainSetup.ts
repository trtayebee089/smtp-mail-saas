import { one, q } from '../db/pool.js';
import { notFound } from '../lib/errors.js';
import { lookupRegistrar, type RegistrarResult } from '../lib/rdap.js';
import { audit, type Actor } from './audit.js';
import { autoLinkDomains } from './dnsAutomation.js';
import { connectDeps, connectOverview } from './domainConnect.js';

/**
 * Automatic setup right after a domain is added, so nobody types a DNS host, registrar or provider:
 *   - DNS host: from the domain's public NS records (and, if an API account of that host holds the zone, it is linked, read-only);
 *   - registrar: from the registry over RDAP;
 *   - mail provider: the provider whose expected MX hosts the domain already points at, else the default provider, else the only enabled one;
 *     with several candidates and no MX match, the operator picks one (nothing is guessed).
 * Values the operator entered are never replaced. Nothing writes DNS. The result includes the records still to add.
 */

export type ProviderPick =
  | { status: 'kept' | 'mx_match' | 'default' | 'only_provider'; id: string; name: string; message: string }
  | { status: 'choose'; candidates: Array<{ id: string; name: string }>; message: string }
  | { status: 'none'; message: string };

const bare = (h: string) => h.toLowerCase().replace(/\.$/, '');
const parent = (h: string) => bare(h).split('.').slice(1).join('.');

export async function pickProvider(orgId: string, domain: { name: string; provider_id: string | null }): Promise<ProviderPick> {
  const providers = await q<{ id: string; name: string; expected_mx: string[] | null; is_default: boolean }>(
    `SELECT id, name, expected_mx, is_default FROM providers WHERE org_id=$1 AND enabled ORDER BY created_at`, [orgId]);
  if (domain.provider_id) {
    const p = await one(`SELECT id, name FROM providers WHERE id=$1`, [domain.provider_id]);
    return { status: 'kept', id: p!.id, name: p!.name, message: 'Chosen when the domain was added' };
  }
  if (!providers.length) return { status: 'none', message: 'No mail server is set up yet. The platform owner adds one under Mail providers.' };

  let mx: string[] = [];
  for (const l of connectDeps().lookups()) {
    try { mx = (await l.mx(domain.name)).map((m) => bare(m.exchange)); break; } catch { /* next resolver */ }
  }
  if (mx.length) {
    const exact = providers.filter((p) => (p.expected_mx ?? []).some((e) => mx.includes(bare(e))));
    const near = exact.length ? exact : providers.filter((p) => (p.expected_mx ?? []).some((e) => parent(e) && mx.some((h) => parent(h) === parent(e))));
    if (near.length === 1) return { status: 'mx_match', id: near[0].id, name: near[0].name, message: `The domain's MX (${mx.join(', ')}) already points at ${near[0].name}` };
  }
  const def = providers.find((p) => p.is_default);
  if (def) return { status: 'default', id: def.id, name: def.name, message: `${def.name} is the default mail server` };
  if (providers.length === 1) return { status: 'only_provider', id: providers[0].id, name: providers[0].name, message: `${providers[0].name} is the only mail provider configured` };
  return { status: 'choose', candidates: providers.map((p) => ({ id: p.id, name: p.name })), message: 'Several mail providers are configured; pick the one this domain will use' };
}

export async function autoSetupDomain(actor: Actor, domainId: string, opts: { capacityGiven?: boolean } = {}) {
  const d = await one(`SELECT id, name, registrar, provider_id FROM domains WHERE id=$1 AND org_id=$2`, [domainId, actor.orgId]);
  if (!d) throw notFound('Domain');

  // DNS host (NS) + read-only auto-link, and the registrar, in parallel.
  const [link, registrar, provider] = await Promise.all([
    autoLinkDomains(actor, [domainId]).then((r) => r.results?.[0] ?? null).catch((e) => ({ result: 'error', message: (e as Error).message } as any)),
    d.registrar ? Promise.resolve<RegistrarResult | { status: 'kept'; registrar: string }>({ status: 'kept', registrar: d.registrar })
      : lookupRegistrar(d.name, connectDeps().fetch),
    pickProvider(actor.orgId, d),
  ]);

  if (registrar.status === 'found') await q(`UPDATE domains SET registrar=$2 WHERE id=$1 AND registrar IS NULL`, [domainId, registrar.registrar]);
  if (provider.status === 'mx_match' || provider.status === 'default' || provider.status === 'only_provider') {
    await q(`UPDATE domains d SET provider_id=$2,
               mailbox_capacity = CASE WHEN $3 THEN d.mailbox_capacity ELSE p.max_mailboxes_per_domain END
             FROM providers p WHERE d.id=$1 AND p.id=$2 AND d.provider_id IS NULL`, [domainId, provider.id, !!opts.capacityGiven]);
  }
  const summary = {
    dnsHost: link ? { detected: link.detected ?? null, link: link.result, account: link.account ?? null, message: link.message ?? null } : null,
    registrar: registrar.status === 'found' || registrar.status === 'kept' ? { status: registrar.status, value: registrar.registrar } : { status: registrar.status, message: (registrar as any).message },
    provider: provider.status === 'choose' ? { status: provider.status, message: provider.message, candidates: provider.candidates }
      : provider.status === 'none' ? { status: 'none', message: provider.message } : { status: provider.status, id: provider.id, name: provider.name, message: provider.message },
  };
  await q(`UPDATE domains SET auto_setup=$2, auto_setup_at=now() WHERE id=$1`, [domainId, JSON.stringify(summary)]);
  await audit(actor, 'domain.auto_setup', { type: 'domain', id: domainId }, {
    dnsHost: summary.dnsHost?.detected, link: summary.dnsHost?.link, registrar: summary.registrar.status, provider: summary.provider.status,
  });

  const overview = await connectOverview(actor.orgId, domainId);
  return { ...summary, connect: overview };
}
