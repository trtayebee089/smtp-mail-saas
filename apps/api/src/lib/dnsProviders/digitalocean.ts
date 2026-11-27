import { jsonCall } from './http.js';
import { absName, fqdn, relName, type DnsProviderClient, type DnsRecord, type RecordInput, type Zone } from './types.js';

/**
 * DigitalOcean DNS (API v2, docs.digitalocean.com/reference/api/reference/domain-records/).
 *   GET /v2/account                     token check
 *   GET /v2/domains/{domain}            zone lookup
 *   GET /v2/domains/{d}/records?type=&name=<fqdn>&per_page=200&page=   names come back relative ("@")
 *   POST/PUT/DELETE /v2/domains/{d}/records[/{id}]
 * MX/CNAME targets are sent as FQDNs with a trailing dot.
 */
export class DigitalOceanClient implements DnsProviderClient {
  readonly kind = 'digitalocean';
  constructor(private token: string, private fetchImpl: typeof fetch = fetch, private base = 'https://api.digitalocean.com/v2') {}
  private call(path: string, init: RequestInit = {}) {
    return jsonCall(this.fetchImpl, 'DigitalOcean', `${this.base}${path}`, { ...init, headers: { Authorization: `Bearer ${this.token}`, 'Content-Type': 'application/json' } });
  }
  private norm(r: any, zone: string): DnsRecord {
    const data = String(r.data);
    const content = /^(MX|CNAME|NS)$/.test(r.type) ? (data === '@' ? zone : fqdn(data)) : data;
    return { id: String(r.id), type: r.type, name: absName(r.name, zone), content, priority: r.priority ?? undefined, ttl: r.ttl ?? 1800 };
  }
  private body(r: RecordInput, zone: string) {
    const data = /^(MX|CNAME)$/.test(r.type) ? `${fqdn(r.content)}.` : r.content;
    return { type: r.type, name: relName(r.name, zone), data, ttl: r.ttl && r.ttl >= 30 ? r.ttl : 1800, priority: r.priority ?? null };
  }
  async verify() { const d = await this.call('/account'); return `Account ${d?.account?.status ?? 'ok'}`; }
  async findZone(domain: string): Promise<Zone | null> {
    const labels = fqdn(domain).split('.');
    for (let i = 0; i < labels.length - 1; i++) {
      const name = labels.slice(i).join('.');
      try { const d = await this.call(`/domains/${name}`); return { id: d.domain.name, name: d.domain.name, status: 'active' }; }
      catch (e) { if ((e as { httpStatus?: number }).httpStatus !== 404) throw e; }
    }
    return null;
  }
  private async page(zone: Zone, qs: string) {
    const out: DnsRecord[] = [];
    for (let page = 1; page <= 50; page++) {
      const d = await this.call(`/domains/${zone.name}/records?per_page=200&page=${page}${qs}`);
      const recs = d?.domain_records ?? [];
      out.push(...recs.map((r: any) => this.norm(r, zone.name)));
      if (recs.length < 200) break;
    }
    return out;
  }
  listRecords(zone: Zone, type: string, name: string) { return this.page(zone, `&type=${type}&name=${encodeURIComponent(fqdn(name))}`); }
  listAll(zone: Zone) { return this.page(zone, ''); }
  async createRecord(zone: Zone, r: RecordInput) {
    return this.norm((await this.call(`/domains/${zone.name}/records`, { method: 'POST', body: JSON.stringify(this.body(r, zone.name)) })).domain_record, zone.name);
  }
  async updateRecord(zone: Zone, id: string, r: RecordInput) {
    return this.norm((await this.call(`/domains/${zone.name}/records/${id}`, { method: 'PUT', body: JSON.stringify(this.body(r, zone.name)) })).domain_record, zone.name);
  }
  async deleteRecord(zone: Zone, id: string) { await this.call(`/domains/${zone.name}/records/${id}`, { method: 'DELETE' }); }
}
