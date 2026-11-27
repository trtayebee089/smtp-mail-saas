import { jsonCall } from './http.js';
import { absName, fqdn, relName, type DnsProviderClient, type DnsRecord, type RecordInput, type Zone } from './types.js';

/**
 * GoDaddy DNS, API v3 with a Personal Access Token (developer.godaddy.com; v1 sso-key auth is being retired in 2026).
 *   GET    /v3/domains/zones/{zone}/dns-records?type=&name=
 *   POST   /v3/domains/zones/{zone}/dns-records            { name (relative, "@"), type, data, ttl, priority? }
 *   PUT    /v3/domains/zones/{zone}/dns-records/{recordId} (full replace)
 *   DELETE /v3/domains/zones/{zone}/dns-records/{recordId}
 * Needs scope domains.dns:update. GoDaddy limits API access by account eligibility (403 with a code).
 * NOT VERIFIED against a live account: the list wrapper and id field are parsed leniently.
 */
export class GoDaddyClient implements DnsProviderClient {
  readonly kind = 'godaddy';
  constructor(private token: string, private fetchImpl: typeof fetch = fetch, private base = 'https://api.godaddy.com') {}
  private call(path: string, init: RequestInit = {}) {
    return jsonCall(this.fetchImpl, 'GoDaddy', `${this.base}${path}`, { ...init, headers: { Authorization: `Bearer ${this.token}`, 'Content-Type': 'application/json', Accept: 'application/json' } });
  }
  private static list(d: any): any[] { return Array.isArray(d) ? d : d?.records ?? d?.items ?? d?.data ?? d?.dnsRecords ?? []; }
  private norm(r: any, zone: string): DnsRecord {
    const data = String(r.data ?? r.value ?? r.content ?? '');
    return { id: String(r.recordId ?? r.id ?? ''), type: r.type, name: absName(String(r.name ?? '@'), zone), content: /^(MX|CNAME|NS)$/.test(r.type) ? fqdn(data) : data,
      priority: r.priority ?? undefined, ttl: r.ttl ?? 3600 };
  }
  private body(r: RecordInput, zone: string) {
    return { name: relName(r.name, zone), type: r.type, data: r.content, ttl: Math.max(600, r.ttl ?? 3600), ...(r.priority !== undefined ? { priority: r.priority } : {}) };
  }
  private async records(zone: string, qs = '') { return GoDaddyClient.list(await this.call(`/v3/domains/zones/${zone}/dns-records${qs}`)).map((r) => this.norm(r, zone)); }
  async verify() { await this.call('/v3/domains/zones?limit=1'); return 'Token accepted'; }
  async findZone(domain: string): Promise<Zone | null> {
    const labels = fqdn(domain).split('.');
    for (let i = 0; i < labels.length - 1; i++) {
      const name = labels.slice(i).join('.');
      try { await this.records(name, '?type=NS'); return { id: name, name, status: 'active' }; }
      catch (e) { if ((e as { httpStatus?: number }).httpStatus !== 404) throw e; }
    }
    return null;
  }
  listRecords(zone: Zone, type: string, name: string) { return this.records(zone.name, `?type=${type}&name=${encodeURIComponent(relName(name, zone.name))}`); }
  listAll(zone: Zone) { return this.records(zone.name); }
  async createRecord(zone: Zone, r: RecordInput) {
    const d = await this.call(`/v3/domains/zones/${zone.name}/dns-records`, { method: 'POST', body: JSON.stringify(this.body(r, zone.name)) });
    const rec = Array.isArray(d) ? d[0] : d?.record ?? d;
    return this.norm({ ...this.body(r, zone.name), ...(rec ?? {}) }, zone.name);
  }
  async updateRecord(zone: Zone, id: string, r: RecordInput) {
    await this.call(`/v3/domains/zones/${zone.name}/dns-records/${id}`, { method: 'PUT', body: JSON.stringify(this.body(r, zone.name)) });
    return { id, type: r.type, name: fqdn(r.name), content: r.content, priority: r.priority, ttl: r.ttl ?? 3600 };
  }
  async deleteRecord(zone: Zone, id: string) { await this.call(`/v3/domains/zones/${zone.name}/dns-records/${id}`, { method: 'DELETE' }); }
}
