/** Common shape every DNS provider adapter implements. Names are always FQDNs without a trailing dot. */
export type DnsRecord = { id: string; type: string; name: string; content: string; priority?: number; ttl: number };
export type RecordInput = { type: string; name: string; content: string; priority?: number; ttl?: number };
export type Zone = { id: string; name: string; status: string };

export interface DnsProviderClient {
  readonly kind: string;
  /** Cheap authenticated call; resolves to a short status text or throws ProviderError. */
  verify(): Promise<string>;
  /** The zone holding this domain, or null when the account can't see it. */
  findZone(domain: string): Promise<Zone | null>;
  listRecords(zone: Zone, type: string, name: string): Promise<DnsRecord[]>;
  listAll(zone: Zone): Promise<DnsRecord[]>;
  createRecord(zone: Zone, r: RecordInput): Promise<DnsRecord>;
  updateRecord(zone: Zone, id: string, r: RecordInput): Promise<DnsRecord>;
  deleteRecord(zone: Zone, id: string): Promise<void>;
}

export const fqdn = (name: string) => name.toLowerCase().replace(/\.$/, '');

/** Relative host for providers that want "@" / "sub" instead of a FQDN. */
export function relName(name: string, zone: string, apex = '@') {
  const n = fqdn(name), z = fqdn(zone);
  if (n === z) return apex;
  if (!n.endsWith(`.${z}`)) throw new Error(`${name} is not inside zone ${zone}`);
  return n.slice(0, -(z.length + 1));
}
export const absName = (rel: string, zone: string) => (!rel || rel === '@' ? fqdn(zone) : rel.endsWith('.') ? fqdn(rel) : fqdn(rel.endsWith(`.${zone}`) || rel === zone ? rel : `${rel}.${zone}`));

/** Accounts store either a bare token (legacy Cloudflare) or a JSON object of credential fields. */
export function parseCredential(secret: string): Record<string, string> {
  const t = secret.trim();
  if (t.startsWith('{')) { try { return JSON.parse(t); } catch { /* fall through */ } }
  return { token: t };
}
