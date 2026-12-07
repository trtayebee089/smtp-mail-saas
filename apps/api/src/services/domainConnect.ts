import crypto from 'node:crypto';
import fs from 'node:fs';
import { config } from '../config.js';
import { one, q } from '../db/pool.js';
import { normTxt } from '../lib/cloudflare.js';
import { analyseSpf, systemLookups, type DnsLookup } from '../lib/dnsHealth.js';
import { buildApplyUrl, discover, templateSupported, type DcConfig, type DcGroup, type DcSettings } from '../lib/domainConnect.js';
import { badRequest, conflict, notFound } from '../lib/errors.js';
import { DNS_PROVIDER_KINDS } from '../lib/dnsProviders/index.js';
import { audit, type Actor } from './audit.js';
import { activeDkimKey } from './dkim.js';
import { detectDomainProvider } from './dnsAutomation.js';
import { runDnsCheck } from './domains.js';

/**
 * "Connect DNS" for one domain, without anyone typing a provider or registrar:
 *   1. the DNS host is detected from public NS records;
 *   2. API mode   — a linked API account (Cloudflare, GoDaddy, DigitalOcean, Porkbun) gets a reviewed plan;
 *   3. Domain Connect — the DNS host advertises Domain Connect and has onboarded our template: one click, the owner approves at the provider;
 *   4. Manual     — the exact records to paste, always available.
 * Nothing here writes DNS by itself. Domain Connect changes are approved by the domain owner on the provider's own page.
 */

type Deps = { fetch: typeof fetch; lookups: () => DnsLookup[] };
let deps: Deps = { fetch: (...a) => fetch(...a), lookups: () => systemLookups(config.dnsResolvers) };
export function _setDomainConnectDeps(d: Partial<Deps> | null) {
  deps = d ? { ...deps, ...d } : { fetch: (...a) => fetch(...a), lookups: () => systemLookups(config.dnsResolvers) };
}
/** The resolvers and fetch used here (test hooks swap them); shared with automatic domain setup. */
export const connectDeps = () => deps;
let cfgOverride: DcConfig | null | undefined;
export function _setDomainConnectConfig(c: DcConfig | null | undefined) { cfgOverride = c; }

/** Our Domain Connect identity. Returns the missing settings when it isn't configured. */
export function domainConnectConfig(): { config: DcConfig | null; missing: string[] } {
  if (cfgOverride !== undefined) return { config: cfgOverride, missing: cfgOverride ? [] : ['(disabled in test)'] };
  let key = config.DOMAIN_CONNECT_PRIVATE_KEY.replace(/\\n/g, '\n');
  if (!key && config.DOMAIN_CONNECT_PRIVATE_KEY_FILE) { try { key = fs.readFileSync(config.DOMAIN_CONNECT_PRIVATE_KEY_FILE, 'utf8'); } catch { key = ''; } }
  const missing = [
    !config.DOMAIN_CONNECT_PROVIDER_ID && 'DOMAIN_CONNECT_PROVIDER_ID',
    !config.DOMAIN_CONNECT_KEY_DOMAIN && 'DOMAIN_CONNECT_KEY_DOMAIN',
    !key && 'DOMAIN_CONNECT_PRIVATE_KEY',
  ].filter(Boolean) as string[];
  if (missing.length) return { config: null, missing };
  return { config: {
    providerId: config.DOMAIN_CONNECT_PROVIDER_ID, providerName: config.DOMAIN_CONNECT_PROVIDER_NAME, serviceId: config.DOMAIN_CONNECT_SERVICE_ID,
    keyDomain: config.DOMAIN_CONNECT_KEY_DOMAIN, keyHost: config.DOMAIN_CONNECT_KEY_HOST, privateKeyPem: key, redirectDomain: new URL(config.APP_ORIGIN).hostname,
  }, missing: [] };
}
export const redirectUri = () => `${config.APP_ORIGIN.replace(/\/$/, '')}/dns/connect-return`;

async function loadDomain(orgId: string, domainId: string) {
  const d = await one(`SELECT d.*, p.name AS provider_name, p.expected_mx, p.spf_include FROM domains d LEFT JOIN providers p ON p.id=d.provider_id WHERE d.id=$1 AND d.org_id=$2`, [domainId, orgId]);
  if (!d) throw notFound('Domain');
  return d;
}

export type RequiredRecord = { group: DcGroup; type: 'MX' | 'TXT'; host: string; value: string; priority?: number; present: boolean; note?: string };

/**
 * The records this domain needs (from its provider and DKIM key), compared with live public DNS.
 * Also decides which Domain Connect groups are safe to request (see lib/domainConnect.ts conflict notes).
 */
export async function requiredRecords(d: any): Promise<{ records: RequiredRecord[]; groups: DcGroup[]; skipped: Array<{ group: DcGroup; reason: string }>; variables: Record<string, string> }> {
  const name = String(d.name);
  const lookups = deps.lookups();
  const first = async <T>(fn: (l: DnsLookup) => Promise<T[]>) => { for (const l of lookups) { try { return await fn(l); } catch { /* next resolver */ } } return [] as T[]; };
  const [mx, apex, dmarc] = await Promise.all([first((l) => l.mx(name)), first((l) => l.txt(name)), first((l) => l.txt(`_dmarc.${name}`))]);
  const key = await activeDkimKey(d.id);
  const dkimHost = key ? `${key.selector}._domainkey` : null;
  const dkimTxt = key ? await first((l) => l.txt(`${dkimHost}.${name}`)) : [];

  const records: RequiredRecord[] = []; const groups: DcGroup[] = []; const skipped: Array<{ group: DcGroup; reason: string }> = []; const variables: Record<string, string> = {};
  const have = mx.map((m) => m.exchange.toLowerCase().replace(/\.$/, ''));
  const expected: string[] = (d.expected_mx ?? []).map((h: string) => h.toLowerCase().replace(/\.$/, ''));
  expected.forEach((h, i) => records.push({ group: 'mx', type: 'MX', host: '@', value: h, priority: (i + 1) * 10, present: have.includes(h) }));
  if (expected.length) {
    variables.mx = expected[0];
    if (expected.every((h) => have.includes(h))) { /* already right */ }
    else if (have.length) skipped.push({ group: 'mx', reason: `The domain already has MX records (${have.join(', ')}). Domain Connect would replace them, so MX is left out: change it deliberately if mail should move.` });
    else if (expected.length > 1) skipped.push({ group: 'mx', reason: 'The provider needs more than one MX record; Domain Connect sets one. Add them by API or by hand.' });
    else groups.push('mx');
  }

  const spf = apex.map(normTxt).filter((t) => /^v=spf1(\s|$)/i.test(t));
  if (d.spf_include) {
    variables.spfinclude = d.spf_include;
    const ok = spf.length === 1 && !analyseSpf(spf[0], d.spf_include).issues.some((i) => i.startsWith('Missing provider include'));
    records.push({ group: 'spf', type: 'TXT', host: '@', value: spf.length === 1 && !ok ? `merge include:${d.spf_include} into: ${spf[0]}` : `v=spf1 include:${d.spf_include} ~all`, present: ok,
      note: spf.length > 1 ? `${spf.length} SPF records exist: merge them into one first` : spf.length === 1 && !ok ? 'Add the include to the existing SPF record (one SPF record per domain)' : undefined });
    if (spf.length > 1) skipped.push({ group: 'spf', reason: 'Several SPF records exist; fix them by hand first' });
    else if (!ok) groups.push('spf');
  }

  if (key && dkimHost) {
    const present = dkimTxt.map(normTxt).some((t) => t.replace(/\s+/g, '') === String(key.public_txt).replace(/\s+/g, ''));
    records.push({ group: 'dkim', type: 'TXT', host: dkimHost, value: key.public_txt, present });
    variables.dkimhost = dkimHost; variables.dkimvalue = key.public_txt;
    if (!present && dkimTxt.length) skipped.push({ group: 'dkim', reason: `${dkimHost} already holds a different key; it is never overwritten. Use a new selector.` });
    else if (!present) groups.push('dkim');
  } else if (d.dkim_selector) {
    records.push({ group: 'dkim', type: 'TXT', host: `${d.dkim_selector}._domainkey`, value: '(value from your mail provider)', present: d.dkim_status === 'pass', note: `DKIM for ${d.provider_name ?? 'this provider'} is published with the value the provider gives you` });
  }

  const dmarcRecs = dmarc.map(normTxt).filter((t) => /^v=DMARC1/i.test(t));
  const dmarcValue = `v=DMARC1; p=none; ${d.dmarc_rua ? `rua=mailto:${d.dmarc_rua}; ` : ''}adkim=r; aspf=r`;
  records.push({ group: 'dmarc', type: 'TXT', host: '_dmarc', value: dmarcRecs[0] ?? dmarcValue, present: dmarcRecs.length > 0,
    note: dmarcRecs.length ? 'Existing DMARC record is kept as is' : 'Starts in monitoring mode (p=none)' });
  if (!dmarcRecs.length) { groups.push('dmarc'); variables.dmarc = dmarcValue; }
  return { records, groups, skipped, variables };
}

/** Domain Connect discovery for the domain, cached on the domain row. */
async function discoverFor(d: any, refresh: boolean): Promise<{ status: string; message?: string; settings?: DcSettings }> {
  const fresh = d.domain_connect_checked_at && Date.now() - new Date(d.domain_connect_checked_at).getTime() < 6 * 3600_000;
  if (!refresh && fresh && d.domain_connect) return d.domain_connect;
  const txt = async (n: string) => { for (const l of deps.lookups()) { try { return await l.txt(n); } catch { /* next */ } } return []; };
  const r = await discover(String(d.name), txt, deps.fetch);
  const out = r.status === 'found' ? { status: 'found', settings: r.settings } : { status: r.status, message: r.message };
  await q(`UPDATE domains SET domain_connect=$2, domain_connect_checked_at=now() WHERE id=$1`, [d.id, JSON.stringify(out)]);
  return out;
}

export async function connectOverview(orgId: string, domainId: string, opts: { refresh?: boolean } = {}) {
  let d = await loadDomain(orgId, domainId);
  let detectError: string | null = null;
  if (opts.refresh || !d.dns_detected_at) {
    // A failed NS lookup leaves the host unknown; the records to add are still worked out.
    try { await detectDomainProvider(orgId, domainId); } catch (e) { detectError = `Nameserver lookup failed: ${(e as Error).message}`; }
    d = await loadDomain(orgId, domainId);
  }
  const accounts = d.dns_detected_kind ? await q(`SELECT id, name, kind, allow_writes FROM dns_accounts WHERE org_id=$1 AND kind=$2 ORDER BY created_at`, [orgId, d.dns_detected_kind]) : [];
  const linked = d.dns_account_id ? await one(`SELECT id, name, kind, allow_writes FROM dns_accounts WHERE id=$1`, [d.dns_account_id]) : null;
  const req = await requiredRecords(d);
  const dc = await discoverFor(d, !!opts.refresh);
  const { config: cfg, missing } = domainConnectConfig();

  let dcState: { status: string; message: string; providerName?: string; groups?: DcGroup[] };
  if (dc.status !== 'found') dcState = { status: dc.status === 'error' ? 'error' : 'unsupported', message: dc.message ?? 'Not available' };
  else if (!dc.settings!.urlSyncUX) dcState = { status: 'unsupported', message: `${dc.settings!.providerDisplayName ?? dc.settings!.providerName} supports Domain Connect, but not the one-click (synchronous) flow`, providerName: dc.settings!.providerName };
  else if (!cfg) dcState = { status: 'not_configured', message: `Domain Connect is available at ${dc.settings!.providerDisplayName ?? dc.settings!.providerName}, but this panel is not set up for it yet (missing ${missing.join(', ')})`, providerName: dc.settings!.providerName };
  else {
    const sup = await templateSupported(dc.settings!, cfg.providerId, cfg.serviceId, deps.fetch);
    const pname = dc.settings!.providerDisplayName ?? dc.settings!.providerName;
    dcState = sup === true ? { status: 'available', message: `One click: ${pname} shows the changes and the domain owner approves them there`, providerName: pname, groups: req.groups }
      : sup === false ? { status: 'template_missing', message: `${pname} supports Domain Connect but has not onboarded our template yet (${cfg.providerId}/${cfg.serviceId})`, providerName: pname }
      : { status: 'error', message: `Could not ask ${pname} whether our template is supported`, providerName: pname };
  }

  const apiSupported = !!d.dns_detected_kind && d.dns_detected_kind in DNS_PROVIDER_KINDS;
  const missingCount = req.records.filter((r) => !r.present).length;
  const recommended = linked ? 'api' : dcState.status === 'available' ? 'domain_connect' : apiSupported && accounts.length ? 'api' : 'manual';
  return {
    domain: { id: d.id, name: d.name, provider: d.provider_name },
    detected: { kind: d.dns_detected_kind, label: d.dns_detected_label, nameservers: d.nameservers ?? [], checkedAt: d.dns_detected_at, apiSupported, error: detectError },
    api: { linked, candidates: accounts, zoneId: d.dns_zone_id },
    domainConnect: dcState,
    manual: { records: req.records, missing: missingCount },
    skippedGroups: req.skipped,
    recommended,
    upToDate: missingCount === 0,
  };
}

/** Build the signed apply URL for the operator's browser. The DNS provider asks the owner to approve. */
export async function startDomainConnect(actor: Actor, domainId: string) {
  const { config: cfg, missing } = domainConnectConfig();
  if (!cfg) throw badRequest(`Domain Connect is not configured (missing ${missing.join(', ')}). See docs/DNS_CONNECT.md.`);
  const d = await loadDomain(actor.orgId, domainId);
  const dc = await discoverFor(d, true);
  if (dc.status !== 'found' || !dc.settings?.urlSyncUX) throw badRequest(dc.message ?? 'This DNS provider does not offer one-click Domain Connect');
  const sup = await templateSupported(dc.settings, cfg.providerId, cfg.serviceId, deps.fetch);
  if (sup !== true) throw conflict(`${dc.settings.providerName} has not onboarded our Domain Connect template yet. Use the API or the copy-paste records.`);
  const req = await requiredRecords(d);
  if (!req.groups.length) throw conflict('Nothing to add: the records Domain Connect can set are already in place (or deliberately left out, see notes)');
  const state = crypto.randomBytes(24).toString('base64url');
  const vars = Object.fromEntries(Object.entries(req.variables).filter(([k]) => (
    (k === 'mx' && req.groups.includes('mx')) || (k === 'spfinclude' && req.groups.includes('spf')) || (k.startsWith('dkim') && req.groups.includes('dkim')) || (k === 'dmarc' && req.groups.includes('dmarc')))));
  const url = buildApplyUrl(dc.settings, cfg, { domain: String(d.name), groups: req.groups, variables: vars, redirectUri: redirectUri(), state });
  await q(`INSERT INTO domain_connect_sessions (org_id, domain_id, state, provider_name, groups, variables, started_by) VALUES ($1,$2,$3,$4,$5,$6,$7)`,
    [actor.orgId, domainId, state, dc.settings.providerName, req.groups, JSON.stringify(vars), actor.label]);
  await audit(actor, 'dns.domain_connect_start', { type: 'domain', id: domainId }, { provider: dc.settings.providerName, groups: req.groups });
  return { url, groups: req.groups, providerName: dc.settings.providerName };
}

/**
 * The provider redirects the browser back with ?state=…[&error=…]. We never trust that alone:
 * the result is whatever public DNS shows afterwards.
 */
export async function completeDomainConnect(actor: Actor, input: { state: string; error?: string | null }) {
  const s = await one(`SELECT * FROM domain_connect_sessions WHERE state=$1 AND org_id=$2`, [input.state, actor.orgId]);
  if (!s) throw notFound('Domain Connect session');
  if (s.status !== 'started') return { status: s.status, domainId: s.domain_id, message: s.message };
  if (Date.now() - new Date(s.created_at).getTime() > 3600_000) {
    await q(`UPDATE domain_connect_sessions SET status='expired', returned_at=now() WHERE id=$1`, [s.id]);
    return { status: 'expired', domainId: s.domain_id, message: 'This link is older than an hour. Start again.' };
  }
  if (input.error) {
    const msg = input.error === 'access_denied' ? 'The change was cancelled at the DNS provider' : `The DNS provider returned: ${input.error.slice(0, 200)}`;
    await q(`UPDATE domain_connect_sessions SET status='error', message=$2, returned_at=now() WHERE id=$1`, [s.id, msg]);
    await audit(actor, 'dns.domain_connect_error', { type: 'domain', id: s.domain_id }, { error: input.error.slice(0, 200) });
    return { status: 'error', domainId: s.domain_id, message: msg };
  }
  let remaining: DcGroup[] = s.groups;
  try {
    await runDnsCheck(actor.orgId, s.domain_id, deps.lookups());
    const req = await requiredRecords(await loadDomain(actor.orgId, s.domain_id));
    remaining = (s.groups as DcGroup[]).filter((g) => req.groups.includes(g));
  } catch { /* keep remaining = all; message below says so */ }
  const status = remaining.length ? 'incomplete' : 'verified';
  const message = remaining.length ? `Approved at the provider. Still not visible in public DNS: ${remaining.join(', ')} (propagation can take a few minutes; re-check later)` : 'All requested records are now visible in public DNS';
  await q(`UPDATE domain_connect_sessions SET status=$2, message=$3, returned_at=now() WHERE id=$1`, [s.id, status, message]);
  await audit(actor, 'dns.domain_connect_return', { type: 'domain', id: s.domain_id }, { status, remaining });
  return { status, domainId: s.domain_id, message };
}

export async function domainConnectHistory(orgId: string, domainId: string) {
  return q(`SELECT id, provider_name, groups, status, message, started_by, created_at, returned_at FROM domain_connect_sessions WHERE org_id=$1 AND domain_id=$2 ORDER BY created_at DESC LIMIT 20`, [orgId, domainId]);
}

/** One row per domain for the DNS page: detection, connection mode and record status. */
export async function dnsOverview(orgId: string) {
  return q(`SELECT d.id, d.name, d.dns_provider, d.dns_detected_kind, d.dns_detected_label, d.dns_detected_at, d.nameservers,
              d.dns_account_id, a.name AS dns_account_name, a.allow_writes, d.domain_connect->>'status' AS dc_status,
              d.domain_connect->'settings'->>'providerName' AS dc_provider,
              d.mx_status, d.spf_status, d.dkim_status, d.dmarc_status, d.readiness_score, d.dns_checked_at, p.name AS provider_name
            FROM domains d LEFT JOIN dns_accounts a ON a.id=d.dns_account_id LEFT JOIN providers p ON p.id=d.provider_id
            WHERE d.org_id=$1 ORDER BY d.name`, [orgId]);
}
