import { ProviderError } from './errors.js';

/**
 * Minimal Cloudflare DNS client (API v4).
 *   GET  /user/tokens/verify
 *   GET  /zones?name=<domain>
 *   GET  /zones/:zone/dns_records?type=&name=&per_page=
 *   POST /zones/:zone/dns_records          { type, name, content, ttl, priority? }
 *   PUT  /zones/:zone/dns_records/:id      { type, name, content, ttl, priority? }
 *   DELETE /zones/:zone/dns_records/:id     (only used to roll back a record WE created)
 * Use an API token scoped to "Zone → DNS → Edit" for the zones you want automated (and "Zone → Read").
 */

export type CfRecord = { id: string; type: string; name: string; content: string; priority?: number; ttl: number };

export class CloudflareClient {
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

  verifyToken() { return this.call<{ id: string; status: string }>('GET', '/user/tokens/verify'); }

  async findZone(domain: string): Promise<{ id: string; name: string; status: string } | null> {
    const r = await this.call<any[]>('GET', `/zones?name=${encodeURIComponent(domain)}`);
    return r[0] ? { id: r[0].id, name: r[0].name, status: r[0].status } : null;
  }

  listRecords(zoneId: string, type: string, name: string) {
    return this.call<CfRecord[]>('GET', `/zones/${zoneId}/dns_records?type=${type}&name=${encodeURIComponent(name)}&per_page=100`);
  }

  createRecord(zoneId: string, r: { type: string; name: string; content: string; priority?: number }) {
    return this.call<CfRecord>('POST', `/zones/${zoneId}/dns_records`, { ...r, ttl: 1 });
  }

  updateRecord(zoneId: string, id: string, r: { type: string; name: string; content: string; priority?: number }) {
    return this.call<CfRecord>('PUT', `/zones/${zoneId}/dns_records/${id}`, { ...r, ttl: 1 });
  }

  deleteRecord(zoneId: string, id: string) {
    return this.call<{ id: string }>('DELETE', `/zones/${zoneId}/dns_records/${id}`);
  }
}

/** Cloudflare returns TXT content sometimes quoted / split into "..." "..." chunks; normalise for comparison. */
export function normTxt(s: string) {
  const t = s.trim();
  if (!t.startsWith('"')) return t;
  return [...t.matchAll(/"((?:[^"\\]|\\.)*)"/g)].map((m) => m[1]).join('');
}
