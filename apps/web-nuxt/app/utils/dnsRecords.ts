export type DnsRec = { id: string; type: string; name: string; content: string; priority?: number; ttl: number; editable: boolean; sensitive: boolean };

/** True for records that authenticate or route mail (MX, SPF, DKIM, DMARC). */
export const isMailAuthRecord = (t: string, name: string, content: string) =>
  t === 'MX' || /\._domainkey\./.test(name) || /^v=spf1/i.test(content) || /^_dmarc/.test(name);

/** Record name relative to the zone ("@" for the apex). */
export const relName = (name: string, zone: string) => (name === zone ? '@' : name.slice(0, -(zone.length + 1)));
