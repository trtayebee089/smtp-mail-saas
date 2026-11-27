import { CloudflareClient } from '../cloudflare.js';
import { DigitalOceanClient } from './digitalocean.js';
import { GoDaddyClient } from './godaddy.js';
import { PorkbunClient } from './porkbun.js';
import { parseCredential, type DnsProviderClient } from './types.js';

export * from './types.js';

/**
 * DNS providers we can write to through their API. Detection covers many more (lib/nsDetect.ts).
 * `liveTested` is false for adapters built from documentation only: they are unit-tested against
 * the documented request/response shapes but have not run against a real account yet.
 */
export const DNS_PROVIDER_KINDS = {
  cloudflare: { label: 'Cloudflare', liveTested: false, fields: [{ key: 'token', label: 'API token', hint: 'Scoped token with Zone → DNS → Edit and Zone → Read' }] },
  godaddy: { label: 'GoDaddy', liveTested: false, fields: [{ key: 'token', label: 'Personal access token', hint: 'Scope domains.dns:update. GoDaddy limits API access to eligible accounts.' }] },
  digitalocean: { label: 'DigitalOcean', liveTested: false, fields: [{ key: 'token', label: 'Personal access token', hint: 'Scopes domain:read/create/update/delete and account:read' }] },
  porkbun: { label: 'Porkbun', liveTested: false, fields: [{ key: 'apiKey', label: 'API key' }, { key: 'secretKey', label: 'Secret API key', hint: 'Turn on API Access for each domain in your Porkbun account' }] },
} as const;
export type DnsProviderKind = keyof typeof DNS_PROVIDER_KINDS;
export const isDnsProviderKind = (k: string): k is DnsProviderKind => Object.prototype.hasOwnProperty.call(DNS_PROVIDER_KINDS, k);

export type DnsClientFactory = (kind: string, secret: string) => DnsProviderClient;
export const defaultDnsClientFactory: DnsClientFactory = (kind, secret) => {
  const c = parseCredential(secret);
  switch (kind) {
    case 'cloudflare': return new CloudflareClient(c.token);
    case 'godaddy': return new GoDaddyClient(c.token);
    case 'digitalocean': return new DigitalOceanClient(c.token);
    case 'porkbun': return new PorkbunClient(c.apiKey, c.secretKey);
    default: throw new Error(`No API adapter for DNS provider "${kind}"`);
  }
};
