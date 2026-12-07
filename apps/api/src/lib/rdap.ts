/**
 * Registrar lookup over RDAP (the structured successor of WHOIS), without third-party services:
 *   1. IANA's bootstrap file (data.iana.org/rdap/dns.json) maps each TLD to its registry's RDAP server;
 *   2. the registry answers `GET {server}domain/{name}` with the sponsoring registrar as an entity with role "registrar".
 * Some TLDs (e.g. .io) publish no RDAP server; then the result says so and nothing is guessed.
 */

export type RegistrarResult =
  | { status: 'found'; registrar: string; ianaId: string | null; server: string }
  | { status: 'unsupported' | 'not_found' | 'error'; message: string };

const BOOTSTRAP_URL = 'https://data.iana.org/rdap/dns.json';
const BOOTSTRAP_TTL_MS = 24 * 3600 * 1000;
let bootstrap: { at: number; map: Map<string, string> } | null = null;

export function _resetRdapCache() { bootstrap = null; }

async function getJson(fetchImpl: typeof fetch, url: string, timeoutMs: number): Promise<{ status: number; body: any }> {
  const ctrl = new AbortController();
  const t = setTimeout(() => ctrl.abort(), timeoutMs);
  try {
    const res = await fetchImpl(url, { headers: { Accept: 'application/rdap+json, application/json' }, signal: ctrl.signal, redirect: 'follow' });
    const text = await res.text();
    let body: any = null;
    try { body = text ? JSON.parse(text) : null; } catch { body = null; }
    return { status: res.status, body };
  } finally { clearTimeout(t); }
}

async function serverFor(tld: string, fetchImpl: typeof fetch, timeoutMs: number): Promise<string | null> {
  if (!bootstrap || Date.now() - bootstrap.at > BOOTSTRAP_TTL_MS) {
    const { status, body } = await getJson(fetchImpl, BOOTSTRAP_URL, timeoutMs);
    if (status !== 200 || !Array.isArray(body?.services)) throw new Error(`IANA RDAP bootstrap answered HTTP ${status}`);
    const map = new Map<string, string>();
    for (const [tlds, urls] of body.services as Array<[string[], string[]]>) {
      const url = urls.find((u) => u.startsWith('https://')) ?? null;
      if (url) for (const t of tlds) map.set(t.toLowerCase(), url.endsWith('/') ? url : `${url}/`);
    }
    bootstrap = { at: Date.now(), map };
  }
  return bootstrap.map.get(tld) ?? null;
}

/** The registrable name to ask the registry about: walks up from subdomains (mail.example.com → example.com). */
function candidates(domain: string): string[] {
  const labels = domain.toLowerCase().replace(/\.$/, '').split('.');
  const out: string[] = [];
  for (let i = 0; i <= labels.length - 2 && out.length < 3; i++) out.push(labels.slice(i).join('.'));
  return out;
}

function registrarOf(body: any): { name: string; ianaId: string | null } | null {
  const walk = (entities: any[] | undefined): any => {
    for (const e of entities ?? []) {
      if ((e.roles ?? []).includes('registrar')) return e;
      const inner = walk(e.entities);
      if (inner) return inner;
    }
    return null;
  };
  const e = walk(body?.entities);
  if (!e) return null;
  const fn = (e.vcardArray?.[1] ?? []).find((v: any[]) => v[0] === 'fn')?.[3];
  const name = typeof fn === 'string' && fn.trim() ? fn.trim() : (typeof e.handle === 'string' ? e.handle : null);
  if (!name) return null;
  const iana = (e.publicIds ?? []).find((p: any) => /iana/i.test(p.type ?? ''))?.identifier ?? null;
  return { name: name.slice(0, 200), ianaId: iana ? String(iana) : null };
}

export async function lookupRegistrar(domain: string, fetchImpl: typeof fetch = fetch, timeoutMs = 6000): Promise<RegistrarResult> {
  const names = candidates(domain);
  if (!names.length) return { status: 'not_found', message: 'Not a registrable domain name' };
  const tld = names[0].split('.').pop()!;
  let server: string | null;
  try { server = await serverFor(tld, fetchImpl, timeoutMs); }
  catch (e) { return { status: 'error', message: `RDAP bootstrap unavailable: ${(e as Error).name === 'AbortError' ? 'timeout' : (e as Error).message}` }; }
  if (!server) return { status: 'unsupported', message: `The .${tld} registry publishes no RDAP service, so the registrar can't be looked up automatically` };
  for (const name of names) {
    try {
      const { status, body } = await getJson(fetchImpl, `${server}domain/${encodeURIComponent(name)}`, timeoutMs);
      if (status === 404) continue;
      if (status !== 200) return { status: 'error', message: `RDAP server answered HTTP ${status}` };
      const r = registrarOf(body);
      return r ? { status: 'found', registrar: r.name, ianaId: r.ianaId, server } : { status: 'not_found', message: 'The registry record names no registrar' };
    } catch (e) {
      return { status: 'error', message: `RDAP lookup failed: ${(e as Error).name === 'AbortError' ? 'timeout' : (e as Error).message}` };
    }
  }
  return { status: 'not_found', message: 'The registry has no record of this domain (not registered?)' };
}
