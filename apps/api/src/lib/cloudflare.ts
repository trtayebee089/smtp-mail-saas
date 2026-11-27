import { ProviderError } from './errors.js';
import { fqdn, type DnsProviderClient, type DnsRecord, type RecordInput, type Zone } from './dnsProviders/types.js';

/**
 * Cloudflare DNS client (API v4).
 *   GET  /user/tokens/verify
 *   GET  /zones?name=<domain>
 *   GET  /zones/:zone/dns_records?type=&name=&per_page=&page=
 *   POST /zones/:zone/dns_records          { type, name, content, ttl, priority? }
 *   PUT  /zones/:zone/dns_records/:id      { type, name, content, ttl, priority? }
 *   DELETE /zones/:zone/dns_records/:id
 * Use an API token scoped to "Zone → DNS → Edit" for the zones you want automated (and "Zone → Read").
 */

export type CfRecord = DnsRecord;

export class CloudflareClient implements DnsProviderClient {
  readonly kind = 'cloudflare';
  constructor(private token: string, private fetchImpl: typeof fetch = fetch, private base = 'https://api.cloudflare.com/client/v4') {}

  private async call<T>(method: string, path: string, body?: unknown): Promise<T> {
    const ctrl = new AbortController();
    const timer = setTimeout(() => ctrl.abort(), 20000);
    let res: Response;
    try {
      res = await this.fetchImpl(`${this.base}${path}`, {
        method, signal: ctrl.signal,
        headers: { Authorization: `Bearer ${this.token}`, 'Content-Type': 'application/json' },
        body: body ? JSON.stringify(body) : undefined,
      });
    } catch (e) {
      throw new ProviderError(`Cloudflare request failed: ${(e as Error).name === 'AbortError' ? 'timeout' : (e as Error).message}`, false);
    } finally {
      clearTimeout(timer);
    }
    const data: any = await res.json().catch(() => null);
    if (!res.ok || !data?.success) {
      const msg = data?.errors?.map((e: any) => `${e.code}: ${e.message}`).join('; ') || `HTTP ${res.status}`;
      throw new ProviderError(`Cloudflare ${method} ${path.split('?')[0]} failed: ${msg}`, res.status < 500 && res.status !== 429, res.status);
    }
    return data.result as T;
  }

  private static norm(r: any): DnsRecord {
    return { id: r.id, type: r.type, name: fqdn(r.name), content: r.content, priority: r.priority ?? undefined, ttl: r.ttl ?? 1 };
  }

  async verify() { return `Token ${(await this.call<{ status: string }>('GET', '/user/tokens/verify')).status}`; }
  verifyToken() { return this.call<{ id: string; status: string }>('GET', '/user/tokens/verify'); }

  async findZone(domain: string): Promise<Zone | null> {
    // Walk up so a subdomain finds its parent zone.
    const labels = fqdn(domain).split('.');
    for (let i = 0; i < labels.length - 1; i++) {
      const r = await this.call<any[]>('GET', `/zones?name=${encodeURIComponent(labels.slice(i).join('.'))}`);
      if (r[0]) return { id: r[0].id, name: r[0].name, status: r[0].status };
    }
    return null;
  }

  async listRecords(zone: Zone, type: string, name: string) {
    return (await this.call<any[]>('GET', `/zones/${zone.id}/dns_records?type=${type}&name=${encodeURIComponent(fqdn(name))}&per_page=100`)).map(CloudflareClient.norm);
  }

  async listAll(zone: Zone) {
    const out: DnsRecord[] = [];
    for (let page = 1; page <= 50; page++) {
      const r = await this.call<any[]>('GET', `/zones/${zone.id}/dns_records?per_page=500&page=${page}`);
      out.push(...r.map(CloudflareClient.norm));
      if (r.length < 500) break;
    }
    return out;
  }

  private body(r: RecordInput) {
    return { type: r.type, name: fqdn(r.name), content: r.content, ttl: r.ttl ?? 1, ...(r.priority !== undefined ? { priority: r.priority } : {}) };
  }
  async createRecord(zone: Zone, r: RecordInput) { return CloudflareClient.norm(await this.call('POST', `/zones/${zone.id}/dns_records`, this.body(r))); }
  async updateRecord(zone: Zone, id: string, r: RecordInput) { return CloudflareClient.norm(await this.call('PUT', `/zones/${zone.id}/dns_records/${id}`, this.body(r))); }
  async deleteRecord(zone: Zone, id: string) { await this.call('DELETE', `/zones/${zone.id}/dns_records/${id}`); }
}

/** Cloudflare returns TXT content sometimes quoted / split into "..." "..." chunks; normalise for comparison. */
export function normTxt(s: string) {
  const t = s.trim();
  if (!t.startsWith('"')) return t;
  return [...t.matchAll(/"((?:[^"\\]|\\.)*)"/g)].map((m) => m[1]).join('');
}
