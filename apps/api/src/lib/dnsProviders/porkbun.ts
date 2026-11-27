import { ProviderError } from '../errors.js';
import { jsonCall } from './http.js';
import { absName, fqdn, relName, type DnsProviderClient, type DnsRecord, type RecordInput, type Zone } from './types.js';

/**
 * Porkbun (API v3, porkbun.com/api/json/v3/documentation). Auth via X-API-Key / X-Secret-API-Key headers.
 *   POST /ping                             key check
 *   POST /dns/retrieve/{domain}            → { status, records:[{id,name,type,content,ttl,prio}] }  (id/ttl/prio are strings)
 *   POST /dns/create/{domain}              { name (subdomain, "" = apex), type, content, ttl, prio } → { id }
 *   POST /dns/edit/{domain}/{id}           POST /dns/delete/{domain}/{id}
 * "API Access" must be switched on per domain in the Porkbun account (API_ACCESS_DISABLED otherwise).
 */
export class PorkbunClient implements DnsProviderClient {
  readonly kind = 'porkbun';
  constructor(private apiKey: string, private secretKey: string, private fetchImpl: typeof fetch = fetch, private base = 'https://api.porkbun.com/api/json/v3') {}
  private async call(path: string, body: Record<string, unknown> = {}) {
    let d: any;
    try {
      d = await jsonCall(this.fetchImpl, 'Porkbun', `${this.base}${path}`, {
        method: 'POST', headers: { 'Content-Type': 'application/json', 'X-API-Key': this.apiKey, 'X-Secret-API-Key': this.secretKey }, body: JSON.stringify(body),
      });
    } catch (e) {
      if (/API_ACCESS_DISABLED/i.test((e as Error).message)) throw new ProviderError('Porkbun: API access is off for this domain. Turn it on for the domain in your Porkbun account.', true, 403);
      throw e;
    }
    if (d?.status && d.status !== 'SUCCESS') throw new ProviderError(`Porkbun ${path.split('/').slice(0, 3).join('/')}: ${d.message ?? d.code ?? d.status}`, true);
    return d;
  }
  private norm(r: any, zone: string): DnsRecord {
    const content = String(r.content);
    const hasPrio = r.type === 'MX' || (r.prio != null && r.prio !== '' && r.prio !== '0');
    return { id: String(r.id), type: r.type, name: absName(String(r.name ?? ''), zone), content: /^(MX|CNAME|NS)$/.test(r.type) ? fqdn(content) : content,
      priority: hasPrio ? Number(r.prio ?? 0) : undefined, ttl: Number(r.ttl ?? 600) };
  }
  private body(r: RecordInput, zone: string) {
    return { name: relName(r.name, zone, ''), type: r.type, content: r.content, ttl: String(Math.max(600, r.ttl ?? 600)), ...(r.priority !== undefined ? { prio: String(r.priority) } : {}) };
  }
  async verify() { await this.call('/ping'); return 'API key accepted'; }
  async findZone(domain: string): Promise<Zone | null> {
    const labels = fqdn(domain).split('.');
    for (let i = 0; i < labels.length - 1; i++) {
      const name = labels.slice(i).join('.');
      try { await this.call(`/dns/retrieve/${name}`); return { id: name, name, status: 'active' }; }
      catch (e) { if ((e as { httpStatus?: number }).httpStatus === 403) throw e; }
    }
    return null;
  }
  async listAll(zone: Zone) { return ((await this.call(`/dns/retrieve/${zone.name}`)).records ?? []).map((r: any) => this.norm(r, zone.name)); }
  async listRecords(zone: Zone, type: string, name: string) { return (await this.listAll(zone)).filter((r: DnsRecord) => r.type === type && r.name === fqdn(name)); }
  async createRecord(zone: Zone, r: RecordInput) {
    const d = await this.call(`/dns/create/${zone.name}`, this.body(r, zone.name));
    return { id: String(d.id), type: r.type, name: fqdn(r.name), content: r.content, priority: r.priority, ttl: Math.max(600, r.ttl ?? 600) };
  }
  async updateRecord(zone: Zone, id: string, r: RecordInput) {
    await this.call(`/dns/edit/${zone.name}/${id}`, this.body(r, zone.name));
    return { id, type: r.type, name: fqdn(r.name), content: r.content, priority: r.priority, ttl: Math.max(600, r.ttl ?? 600) };
  }
  async deleteRecord(zone: Zone, id: string) { await this.call(`/dns/delete/${zone.name}/${id}`); }
}
