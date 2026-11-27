import { Resolver } from 'node:dns/promises';

/**
 * Work out who hosts a domain's DNS from its public NS records, so nobody has to type the provider or registrar.
 * Detection is read-only: it only names the provider. Whether we can *write* depends on an API account being
 * linked (see dnsProviders) or on Domain Connect.
 */

export type DetectedProvider = { kind: string | null; label: string; nameservers: string[]; apiSupported: boolean };

/** Pattern → provider. `kind` matches an API adapter in dnsProviders when apiSupported. */
const KNOWN: Array<{ re: RegExp; kind: string; label: string; api?: boolean }> = [
  { re: /\.ns\.cloudflare\.com$/, kind: 'cloudflare', label: 'Cloudflare', api: true },
  { re: /\.domaincontrol\.com$/, kind: 'godaddy', label: 'GoDaddy', api: true },
  { re: /^ns[1-3]\.digitalocean\.com$/, kind: 'digitalocean', label: 'DigitalOcean', api: true },
  { re: /(^|\.)porkbun\.com$/, kind: 'porkbun', label: 'Porkbun', api: true },
  { re: /\.registrar-servers\.com$/, kind: 'namecheap', label: 'Namecheap' },
  { re: /\.awsdns-\d+\.(com|net|org|co\.uk)$/, kind: 'route53', label: 'Amazon Route 53' },
  { re: /^ns-cloud-[a-e]\d\.googledomains\.com$/, kind: 'google', label: 'Google Cloud DNS / Squarespace' },
  { re: /\.ui-dns\.(com|de|org|biz)$/, kind: 'ionos', label: 'IONOS' },
  { re: /\.dns-parking\.com$/, kind: 'hostinger', label: 'Hostinger' },
  { re: /\.name\.com$/, kind: 'namecom', label: 'Name.com' },
  { re: /\.gandi\.net$/, kind: 'gandi', label: 'Gandi' },
  { re: /\.ns\.hetzner\.(com|de)$/, kind: 'hetzner', label: 'Hetzner' },
  { re: /\.vercel-dns\.com$/, kind: 'vercel', label: 'Vercel' },
  { re: /\.azure-dns\.(com|net|org|info)$/, kind: 'azure', label: 'Azure DNS' },
  { re: /\.hover\.com$/, kind: 'hover', label: 'Hover' },
  { re: /\.dyna-ns\.net$/, kind: 'dynadot', label: 'Dynadot' },
  { re: /\.dnsowl\.com$/, kind: 'namesilo', label: 'NameSilo' },
  { re: /\.spaceship\.net$/, kind: 'spaceship', label: 'Spaceship' },
];

export function classifyNameservers(ns: string[]): DetectedProvider {
  const nameservers = [...new Set(ns.map((n) => n.toLowerCase().replace(/\.$/, '')))].sort();
  for (const k of KNOWN) {
    if (nameservers.length && nameservers.every((n) => k.re.test(n))) return { kind: k.kind, label: k.label, nameservers, apiSupported: !!k.api };
  }
  // Mixed or unknown nameservers: report the first match if any, otherwise the NS domain itself.
  const any = KNOWN.find((k) => nameservers.some((n) => k.re.test(n)));
  if (any) return { kind: any.kind, label: `${any.label} (mixed nameservers)`, nameservers, apiSupported: false };
  const base = nameservers[0]?.split('.').slice(-2).join('.');
  return { kind: null, label: base ? `Unknown (${base})` : 'No nameservers found', nameservers, apiSupported: false };
}

export interface NsLookup { ns(name: string): Promise<string[]>; txt(name: string): Promise<string[]> }

export function systemNsLookup(servers: string[], timeoutMs = 4000): NsLookup {
  const r = new Resolver({ timeout: timeoutMs, tries: 2 });
  if (servers.length) r.setServers(servers);
  const empty = new Set(['ENODATA', 'ENOTFOUND', 'NXDOMAIN']);
  const wrap = async <T>(fn: () => Promise<T>, fallback: T) => {
    try { return await fn(); } catch (e) { if (empty.has((e as NodeJS.ErrnoException).code ?? '')) return fallback; throw e; }
  };
  return {
    ns: (name) => wrap(() => r.resolveNs(name), [] as string[]),
    txt: (name) => wrap(async () => (await r.resolveTxt(name)).map((c) => c.join('')), [] as string[]),
  };
}

/** NS lookup walking up to the registered zone (a subdomain may have no NS of its own). */
export async function detectDnsProvider(domain: string, lookup: NsLookup): Promise<DetectedProvider> {
  const labels = domain.toLowerCase().replace(/\.$/, '').split('.');
  for (let i = 0; i < labels.length - 1; i++) {
    const ns = await lookup.ns(labels.slice(i).join('.'));
    if (ns.length) return classifyNameservers(ns);
  }
  return classifyNameservers([]);
}
