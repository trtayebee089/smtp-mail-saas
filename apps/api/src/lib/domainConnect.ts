import crypto from 'node:crypto';
import { isIP } from 'node:net';

/**
 * Domain Connect (spec v2, github.com/Domain-Connect/spec) — synchronous flow.
 *
 *   1. Discovery: TXT _domainconnect.<root zone> → host; GET https://<host>/v2/<domain>/settings
 *      → { providerId, providerName, providerDisplayName?, urlAPI, urlSyncUX?, … }  (404 = provider doesn't host the zone)
 *   2. Template support: GET <urlAPI>/v2/domainTemplates/providers/<ourProviderId>/services/<serviceId>  (2xx = supported)
 *   3. Apply: send the operator's browser to
 *      <urlSyncUX>/v2/domainTemplates/providers/<pid>/services/<sid>/apply?domain=…&<vars>&groupId=…&redirect_uri=…&state=…&sig=…&key=…
 *      The DNS provider shows the exact changes and asks the domain owner to approve them. We never see their credentials.
 *   Signature: RS256 over the exact query string (values URL-encoded, sig/key excluded), base64, appended URL-encoded.
 *
 * Conflict rules that shape what we request (spec §conflicts):
 *   - MX replaces existing MX at the same host  → we only request the "mx" group when the domain has no MX yet.
 *   - TXT Prefix "v=DMARC1" replaces an existing DMARC → "dmarc" only when no DMARC record exists.
 *   - SPFM merges into the existing SPF record (nothing is lost) → always safe.
 *   - DKIM TXT at our own selector host (mode None) → only when that selector has no record yet.
 * The template must be onboarded with each DNS provider before step 2 succeeds (Domain-Connect/Templates PR, then provider review).
 */

export type DcSettings = {
  providerId: string; providerName: string; providerDisplayName?: string;
  urlAPI: string; urlSyncUX?: string; urlAsyncUX?: string; width?: number; height?: number;
};
export type DcGroup = 'mx' | 'spf' | 'dkim' | 'dmarc';
export type DcConfig = {
  providerId: string; providerName: string; serviceId: string;
  keyDomain: string; keyHost: string; privateKeyPem: string; redirectDomain: string;
};

/** Discovery host / API URLs come from public DNS: accept only plain https hostnames (no IPs, ports or paths tricks). */
function safeHttpsBase(raw: string): string | null {
  try {
    const u = new URL(raw.includes('://') ? raw : `https://${raw}`);
    if (u.protocol !== 'https:' || u.port || u.username || u.password || isIP(u.hostname) || !u.hostname.includes('.') || /(^|\.)localhost$/i.test(u.hostname)) return null;
    return `https://${u.hostname}${u.pathname.replace(/\/+$/, '')}`;
  } catch { return null; }
}

export type DiscoveryResult =
  | { status: 'none'; message: string }
  | { status: 'error'; message: string }
  | { status: 'found'; settings: DcSettings };

export async function discover(domain: string, txt: (name: string) => Promise<string[]>, fetchImpl: typeof fetch = fetch): Promise<DiscoveryResult> {
  let hosts: string[];
  try { hosts = await txt(`_domainconnect.${domain}`); } catch (e) { return { status: 'error', message: `DNS lookup failed: ${(e as Error).message}` }; }
  const base = hosts.map((h) => safeHttpsBase(h.trim())).find(Boolean);
  if (!base) return { status: 'none', message: hosts.length ? 'The _domainconnect record is not a valid https host' : 'This DNS provider does not advertise Domain Connect' };
  try {
    const res = await fetchImpl(`${base}/v2/${encodeURIComponent(domain)}/settings`, { headers: { Accept: 'application/json' }, signal: AbortSignal.timeout(10000) });
    if (res.status === 404) return { status: 'none', message: 'The Domain Connect provider says it does not host this zone' };
    if (!res.ok) return { status: 'error', message: `Settings request failed (HTTP ${res.status})` };
    const s = await res.json() as DcSettings;
    if (!s?.providerId || !s.providerName || !s.urlAPI) return { status: 'error', message: 'Settings response is missing providerId/providerName/urlAPI' };
    const urlAPI = safeHttpsBase(s.urlAPI); const urlSyncUX = s.urlSyncUX ? safeHttpsBase(s.urlSyncUX) : null;
    if (!urlAPI) return { status: 'error', message: 'Settings urlAPI is not a valid https URL' };
    return { status: 'found', settings: { ...s, urlAPI, urlSyncUX: urlSyncUX ?? undefined } };
  } catch (e) {
    return { status: 'error', message: `Settings request failed: ${(e as Error).name === 'TimeoutError' ? 'timeout' : (e as Error).message}` };
  }
}

export async function templateSupported(s: DcSettings, providerId: string, serviceId: string, fetchImpl: typeof fetch = fetch): Promise<boolean | null> {
  try {
    const res = await fetchImpl(`${s.urlAPI}/v2/domainTemplates/providers/${encodeURIComponent(providerId)}/services/${encodeURIComponent(serviceId)}`, { signal: AbortSignal.timeout(10000) });
    if (res.status === 404) return false;
    return res.ok ? true : null;
  } catch { return null; }
}

/** Encode like the spec examples: encodeURIComponent for every value. */
const enc = (v: string) => encodeURIComponent(v);

export function signQuery(query: string, privateKeyPem: string) {
  return crypto.sign('sha256', Buffer.from(query, 'utf8'), privateKeyPem).toString('base64');
}

export function buildApplyUrl(s: DcSettings, cfg: DcConfig, p: { domain: string; groups: DcGroup[]; variables: Record<string, string>; redirectUri: string; state: string }) {
  if (!s.urlSyncUX) throw new Error('This provider does not support the synchronous Domain Connect flow');
  const pairs: Array<[string, string]> = [['domain', p.domain]];
  for (const [k, v] of Object.entries(p.variables)) pairs.push([k, v]);
  pairs.push(['groupId', p.groups.join(',')], ['redirect_uri', p.redirectUri], ['state', p.state]);
  const query = pairs.map(([k, v]) => `${k}=${enc(v)}`).join('&');
  const sig = signQuery(query, cfg.privateKeyPem);
  return `${s.urlSyncUX}/v2/domainTemplates/providers/${enc(cfg.providerId)}/services/${enc(cfg.serviceId)}/apply?${query}&sig=${enc(sig)}&key=${enc(cfg.keyHost)}`;
}

/** The template we submit to the Domain-Connect/Templates repository (file name: <providerId>.<serviceId>.json). */
export function buildTemplate(cfg: Omit<DcConfig, 'privateKeyPem'>) {
  return {
    providerId: cfg.providerId,
    providerName: cfg.providerName,
    serviceId: cfg.serviceId,
    serviceName: 'Mailbox authentication (MX, SPF, DKIM, DMARC)',
    version: 1,
    syncBlock: false,
    syncPubKeyDomain: cfg.keyDomain,
    syncRedirectDomain: cfg.redirectDomain,
    warnPhishing: true,
    hostRequired: false,
    description: 'Publishes the mail records needed to send from mailboxes on this domain. SPF is merged into any existing SPF record.',
    variableDescription: 'mx: mail exchanger host; spfinclude: SPF include domain; dkimhost: <selector>._domainkey; dkimvalue: DKIM public key record; dmarc: full DMARC record',
    records: [
      { groupId: 'mx', type: 'MX', host: '@', pointsTo: '%mx%', priority: 10, ttl: 3600 },
      { groupId: 'spf', type: 'SPFM', host: '@', spfRules: 'include:%spfinclude%' },
      { groupId: 'dkim', type: 'TXT', host: '%dkimhost%', data: '%dkimvalue%', ttl: 3600, txtConflictMatchingMode: 'None' },
      { groupId: 'dmarc', type: 'TXT', host: '_dmarc', data: '%dmarc%', ttl: 3600, txtConflictMatchingMode: 'Prefix', txtConflictMatchingPrefix: 'v=DMARC1' },
    ],
  };
}

/** Public key TXT records to publish at <keyHost>.<keyDomain>: "p=<n>,a=RS256,d=<base64 DER chunk>". */
export function publicKeyRecords(publicKeyPem: string, chunk = 200) {
  const der = crypto.createPublicKey(publicKeyPem).export({ type: 'spki', format: 'der' }).toString('base64');
  const out: string[] = [];
  for (let i = 0; i * chunk < der.length; i++) out.push(`p=${i + 1},a=RS256,d=${der.slice(i * chunk, (i + 1) * chunk)}`);
  return out;
}

export function generateSigningKey() {
  const { privateKey, publicKey } = crypto.generateKeyPairSync('rsa', { modulusLength: 2048 });
  return { privateKeyPem: privateKey.export({ type: 'pkcs8', format: 'pem' }).toString(), publicKeyPem: publicKey.export({ type: 'spki', format: 'pem' }).toString() };
}
