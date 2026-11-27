import { Resolver } from 'node:dns/promises';

/**
 * Read-only DNS authentication checks. Nothing here ever writes DNS.
 * Each check returns what we expected, what we saw, the issues found and a recommended fix.
 * The readiness score is a transparent sum of these checks and is NOT a deliverability guarantee.
 */

export type CheckStatus = 'pass' | 'warn' | 'fail' | 'pending' | 'unknown';
export type RecordType = 'mx' | 'spf' | 'dkim' | 'dmarc';

export type RecordCheck = {
  type: RecordType;
  status: CheckStatus;
  expected: string | null;
  actual: string[];
  issues: string[];
  recommendation: string | null;
  meta?: Record<string, unknown>;
};

export type DomainExpectations = {
  expectedMx: string[];      // hostnames, e.g. ["mx1.provider.net"]
  spfInclude: string | null; // e.g. "_spf.provider.net"
  dkimSelectors: string[];   // known selectors for this domain/provider
};

export type HealthReport = {
  domain: string;
  checks: Record<RecordType, RecordCheck>;
  score: number;
  scoreBreakdown: Array<{ type: RecordType; status: CheckStatus; points: number; max: number }>;
  checkedAt: string;
  disclaimer: string;
};

/** Pluggable lookup so tests (and future providers' APIs) can supply answers. */
export interface DnsLookup {
  label: string;
  mx(name: string): Promise<Array<{ exchange: string; priority: number }>>;
  txt(name: string): Promise<string[]>;
}

class TemporaryDnsError extends Error {}
const EMPTY_CODES = new Set(['ENODATA', 'ENOTFOUND', 'NXDOMAIN']);

export function systemLookups(servers: string[], timeoutMs = 4000): DnsLookup[] {
  const list = servers.length ? servers : [''];
  return list.map((server) => {
    const r = new Resolver({ timeout: timeoutMs, tries: 2 });
    if (server) r.setServers([server]);
    const wrap = async <T>(fn: () => Promise<T>, empty: T): Promise<T> => {
      try {
        return await fn();
      } catch (e) {
        const code = (e as NodeJS.ErrnoException).code ?? '';
        if (EMPTY_CODES.has(code)) return empty;
        throw new TemporaryDnsError(`${server || 'system resolver'}: ${code || (e as Error).message}`);
      }
    };
    return {
      label: server || 'system',
      mx: (name) => wrap(() => r.resolveMx(name), []),
      txt: (name) => wrap(async () => (await r.resolveTxt(name)).map((chunks) => chunks.join('')), []),
    };
  });
}

const norm = (h: string) => h.toLowerCase().replace(/\.$/, '');
const sameSet = (a: string[], b: string[]) => a.length === b.length && [...a].sort().join('|') === [...b].sort().join('|');

/** Query all resolvers; detect disagreement (typical during propagation) and temporary failures. */
async function multi<T>(lookups: DnsLookup[], fn: (l: DnsLookup) => Promise<T[]>, key: (x: T) => string) {
  const results: Array<{ label: string; values?: T[]; error?: string }> = [];
  for (const l of lookups) {
    try {
      results.push({ label: l.label, values: await fn(l) });
    } catch (e) {
      results.push({ label: l.label, error: (e as Error).message });
    }
  }
  const ok = results.filter((r) => r.values);
  const primary = ok[0]?.values ?? [];
  const disagree = ok.some((r) => !sameSet(r.values!.map(key), primary.map(key)));
  // Prefer the richest answer when resolvers disagree (the record exists somewhere → propagating).
  const best = ok.reduce<T[]>((acc, r) => (r.values!.length > acc.length ? r.values! : acc), primary);
  return { values: best, disagree, allFailed: ok.length === 0, errors: results.filter((r) => r.error).map((r) => r.error!) };
}

// ---------------- MX ----------------
export async function checkMx(domain: string, exp: DomainExpectations, lookups: DnsLookup[]): Promise<RecordCheck> {
  const res = await multi(lookups, (l) => l.mx(domain), (m) => `${m.priority} ${norm(m.exchange)}`);
  const actual = res.values.sort((a, b) => a.priority - b.priority).map((m) => `${m.priority} ${norm(m.exchange)}`);
  const expectedHosts = exp.expectedMx.map(norm);
  const expected = expectedHosts.length ? expectedHosts.map((h, i) => `${(i + 1) * 10} ${h}`).join(', ') : null;
  const issues: string[] = [];
  if (res.allFailed) return { type: 'mx', status: 'pending', expected, actual: [], issues: [`DNS lookup failed: ${res.errors.join('; ')}`], recommendation: 'Retry later; the resolvers could not be reached or returned SERVFAIL.' };
  if (!actual.length) {
    return { type: 'mx', status: 'fail', expected, actual, issues: ['Missing MX record: the domain cannot receive bounces or replies'],
      recommendation: expected ? `Create MX record(s): ${expected}` : 'Create the MX records given by your mailbox provider.' };
  }
  if (res.values.some((m) => norm(m.exchange) === '' || m.exchange === '.')) issues.push('Null MX ("." ) published: the domain explicitly refuses mail');
  let status: CheckStatus = 'pass';
  if (expectedHosts.length) {
    const actualHosts = res.values.map((m) => norm(m.exchange));
    const matching = actualHosts.filter((h) => expectedHosts.includes(h));
    if (!matching.length) { status = 'fail'; issues.push(`Incorrect MX: none of [${actualHosts.join(', ')}] match the provider's expected [${expectedHosts.join(', ')}]`); }
    else if (matching.length < actualHosts.length) { status = 'warn'; issues.push(`Extra MX hosts not belonging to the provider: ${actualHosts.filter((h) => !expectedHosts.includes(h)).join(', ')}`); }
  }
  if (issues.some((i) => i.startsWith('Null MX'))) status = 'fail';
  if (res.disagree) { issues.push('Resolvers return different MX answers: a recent change is probably still propagating'); if (status === 'pass') status = 'pending'; }
  return { type: 'mx', status, expected, actual, issues, recommendation: status === 'pass' ? null : expected ? `Set MX to: ${expected}` : 'Verify MX against the provider documentation.' };
}

// ---------------- SPF ----------------
const SPF_LOOKUP_MECHS = /^(?:[+~?-])?(include:|a(?::|\/|$)|mx(?::|\/|$)|ptr|exists:|redirect=)/i;

export function analyseSpf(record: string, spfInclude: string | null) {
  const terms = record.trim().split(/\s+/).slice(1);
  const issues: string[] = [];
  let status: CheckStatus = 'pass';
  const all = terms.find((t) => /^[+~?-]?all$/i.test(t));
  if (!all && !terms.some((t) => /^redirect=/i.test(t))) { issues.push('No "all" mechanism: receivers will treat unmatched senders as neutral'); status = 'warn'; }
  if (all && /^\+?all$/i.test(all)) { issues.push('"+all" lets anyone send as this domain'); status = 'fail'; }
  if (all && /^\?all$/i.test(all)) { issues.push('"?all" (neutral) gives no protection; prefer "~all" or "-all"'); if (status === 'pass') status = 'warn'; }
  if (terms.some((t) => /^[+~?-]?ptr/i.test(t))) { issues.push('"ptr" mechanism is deprecated (RFC 7208) and slow'); if (status === 'pass') status = 'warn'; }
  const lookups = terms.filter((t) => SPF_LOOKUP_MECHS.test(t)).length;
  if (lookups > 10) { issues.push(`${lookups} DNS-lookup mechanisms at the top level (limit 10, nested includes not counted)`); status = 'fail'; }
  if (spfInclude && !terms.some((t) => t.toLowerCase().replace(/^\+/, '') === `include:${spfInclude.toLowerCase()}`)) {
    issues.push(`Missing provider include "include:${spfInclude}"`);
    if (status === 'pass') status = 'warn';
  }
  return { status, issues, lookups };
}

/** Builds a merged SPF suggestion that keeps existing mechanisms (never applied automatically). */
export function suggestSpf(existing: string | null, spfInclude: string | null): string | null {
  if (!spfInclude) return existing ? null : 'v=spf1 include:<provider-spf-host> ~all';
  if (!existing) return `v=spf1 include:${spfInclude} ~all`;
  const terms = existing.trim().split(/\s+/);
  if (terms.some((t) => t.toLowerCase() === `include:${spfInclude.toLowerCase()}`)) return existing;
  const allIdx = terms.findIndex((t) => /^[+~?-]?all$/i.test(t));
  const out = [...terms];
  out.splice(allIdx >= 0 ? allIdx : out.length, 0, `include:${spfInclude}`);
  if (allIdx < 0) out.push('~all');
  return out.join(' ');
}

export async function checkSpf(domain: string, exp: DomainExpectations, lookups: DnsLookup[]): Promise<RecordCheck> {
  const res = await multi(lookups, (l) => l.txt(domain), (t) => t);
  const spf = res.values.filter((t) => /^v=spf1(\s|$)/i.test(t.trim()));
  const expected = suggestSpf(null, exp.spfInclude);
  if (res.allFailed) return { type: 'spf', status: 'pending', expected, actual: [], issues: [`DNS lookup failed: ${res.errors.join('; ')}`], recommendation: 'Retry later.' };
  if (!spf.length) return { type: 'spf', status: 'fail', expected, actual: [], issues: ['Missing SPF record'], recommendation: `Create a TXT record on ${domain}: ${expected}` };
  if (spf.length > 1) {
    return { type: 'spf', status: 'fail', expected, actual: spf,
      issues: [`${spf.length} SPF records found: multiple SPF records are a PermError and SPF fails for every message`],
      recommendation: `Merge into a single TXT record, e.g.: ${suggestSpf(spf[0], exp.spfInclude) ?? spf[0]}` };
  }
  const a = analyseSpf(spf[0], exp.spfInclude);
  const issues = [...a.issues];
  let status: CheckStatus = a.status;
  if (res.disagree) { issues.push('Resolvers disagree on TXT records: a recent change may still be propagating'); if (status === 'pass') status = 'pending'; }
  const suggestion = suggestSpf(spf[0], exp.spfInclude);
  return { type: 'spf', status, expected, actual: spf, issues,
    recommendation: status === 'pass' ? null : suggestion && suggestion !== spf[0] ? `Update the existing record (do not add a second one) to: ${suggestion}` : 'Review the issues above.',
    meta: { lookups: a.lookups } };
}

// ---------------- DKIM ----------------
export const COMMON_DKIM_SELECTORS = ['default', 'mail', 'dkim', 'selector1', 'selector2', 'google', 's1', 's2', 'k1', 'smtp'];

export function analyseDkim(txt: string) {
  const tags = Object.fromEntries(
    txt.split(';').map((p) => p.trim()).filter(Boolean).map((p) => { const i = p.indexOf('='); return [p.slice(0, i).trim().toLowerCase(), p.slice(i + 1).trim()]; }),
  );
  const issues: string[] = [];
  let status: CheckStatus = 'pass';
  if (tags.v && tags.v !== 'DKIM1') { issues.push(`Unexpected version v=${tags.v}`); status = 'fail'; }
  if (!('p' in tags)) { issues.push('No public key (p=) in DKIM record'); status = 'fail'; }
  else if (!tags.p) { issues.push('Empty p= means this DKIM key has been revoked'); status = 'fail'; }
  else {
    const keyBytes = Buffer.from(tags.p.replace(/\s/g, ''), 'base64').length;
    if ((tags.k ?? 'rsa') === 'rsa' && keyBytes < 200) { issues.push('RSA key appears shorter than 1024 bits; use 2048-bit keys'); status = 'warn'; }
  }
  if (tags.t?.split(':').includes('y')) { issues.push('t=y testing flag set: receivers may ignore DKIM results'); if (status === 'pass') status = 'warn'; }
  return { status, issues };
}

export async function checkDkim(domain: string, exp: DomainExpectations, lookups: DnsLookup[], probeCommon = true): Promise<RecordCheck> {
  const configured = exp.dkimSelectors.filter(Boolean);
  const tryList = configured.length ? configured : probeCommon ? COMMON_DKIM_SELECTORS : [];
  const found: Array<{ selector: string; record: string; status: CheckStatus; issues: string[] }> = [];
  const missing: string[] = [];
  let lookupErrors = 0;
  for (const sel of tryList) {
    const res = await multi(lookups, (l) => l.txt(`${sel}._domainkey.${domain}`), (t) => t);
    if (res.allFailed) { lookupErrors++; continue; }
    const rec = res.values.find((t) => /(^|;)\s*(v=DKIM1|k=|p=)/i.test(t));
    if (rec) found.push({ selector: sel, record: rec, ...analyseDkim(rec) });
    else missing.push(sel);
  }
  const expected = configured.length ? configured.map((s) => `TXT/CNAME at ${s}._domainkey.${domain} (public key from provider)`).join('; ') : null;
  if (!configured.length && !found.length) {
    return { type: 'dkim', status: lookupErrors ? 'pending' : 'unknown', expected,
      actual: [], issues: ['No DKIM selector configured for this domain or provider, and none of the common selectors resolved'],
      recommendation: 'Ask the mailbox provider for the DKIM selector and public key, then set the selector on the domain or provider.' };
  }
  const actual = found.map((f) => `${f.selector}: ${f.record.length > 120 ? f.record.slice(0, 117) + '...' : f.record}`);
  const issues: string[] = [];
  if (configured.length) for (const m of missing) issues.push(`Missing DKIM selector "${m}" (${m}._domainkey.${domain})`);
  if (!configured.length) issues.push(`Selector discovered by probing common names (${found.map((f) => f.selector).join(', ')}); confirm it with the provider and save it on the domain`);
  for (const f of found) for (const i of f.issues) issues.push(`${f.selector}: ${i}`);
  let status: CheckStatus;
  if (!found.length) status = 'fail';
  else if (found.some((f) => f.status === 'fail')) status = 'fail';
  else if (missing.length && configured.length) status = 'warn';
  else if (found.some((f) => f.status === 'warn')) status = 'warn';
  else status = configured.length ? 'pass' : 'warn';
  return { type: 'dkim', status, expected, actual, issues,
    recommendation: status === 'pass' ? null : 'Publish the provider\'s DKIM public key at each selector; keep 2048-bit keys.',
    meta: { selectorsFound: found.map((f) => f.selector) } };
}

// ---------------- DMARC ----------------
export async function checkDmarc(domain: string, _exp: DomainExpectations, lookups: DnsLookup[]): Promise<RecordCheck> {
  const name = `_dmarc.${domain}`;
  const res = await multi(lookups, (l) => l.txt(name), (t) => t);
  const recs = res.values.filter((t) => /^v=DMARC1/i.test(t.trim()));
  const expected = `v=DMARC1; p=none; rua=mailto:dmarc-reports@${domain}; adkim=r; aspf=r`;
  if (res.allFailed) return { type: 'dmarc', status: 'pending', expected, actual: [], issues: [`DNS lookup failed: ${res.errors.join('; ')}`], recommendation: 'Retry later.' };
  if (!recs.length) return { type: 'dmarc', status: 'fail', expected, actual: res.values.filter((t) => /dmarc/i.test(t)),
    issues: ['Missing DMARC record (required by Google and Yahoo for bulk senders)'],
    recommendation: `Create TXT ${name}: ${expected}. Start with p=none, then move to quarantine after reviewing reports.` };
  if (recs.length > 1) return { type: 'dmarc', status: 'fail', expected, actual: recs, issues: ['Multiple DMARC records: receivers ignore DMARC entirely'], recommendation: 'Keep exactly one DMARC TXT record.' };
  const tags = Object.fromEntries(recs[0].split(';').map((p) => p.trim()).filter(Boolean).map((p) => { const i = p.indexOf('='); return [p.slice(0, i).trim().toLowerCase(), p.slice(i + 1).trim().toLowerCase()]; }));
  const issues: string[] = [];
  let status: CheckStatus = 'pass';
  if (!tags.p || !['none', 'quarantine', 'reject'].includes(tags.p)) { issues.push('Invalid or missing policy (p=)'); status = 'fail'; }
  else if (tags.p === 'none') { issues.push('Policy p=none is monitoring only. Fine while warming up; move to quarantine once reports are clean.'); status = 'warn'; }
  if (!tags.rua) { issues.push('No aggregate report address (rua=): you will not see authentication reports'); if (status === 'pass') status = 'warn'; }
  if (tags.pct && Number(tags.pct) < 100) { issues.push(`pct=${tags.pct}: policy applies to only part of the mail`); if (status === 'pass') status = 'warn'; }
  if (res.disagree) { issues.push('Resolvers disagree: change may still be propagating'); if (status === 'pass') status = 'pending'; }
  return { type: 'dmarc', status, expected, actual: recs, issues, recommendation: status === 'pass' ? null : status === 'fail' ? `Replace with: ${expected}` : 'See issues; no change is strictly required.' };
}

// ---------------- Score ----------------
export const SCORE_WEIGHTS: Record<RecordType, number> = { mx: 30, spf: 25, dkim: 25, dmarc: 20 };
const FACTOR: Record<CheckStatus, number> = { pass: 1, warn: 0.5, pending: 0.25, fail: 0, unknown: 0 };

export function scoreChecks(checks: Record<RecordType, RecordCheck>) {
  const breakdown = (Object.keys(SCORE_WEIGHTS) as RecordType[]).map((t) => ({
    type: t, status: checks[t].status, max: SCORE_WEIGHTS[t], points: Math.round(SCORE_WEIGHTS[t] * FACTOR[checks[t].status]),
  }));
  return { score: breakdown.reduce((s, b) => s + b.points, 0), breakdown };
}

export async function checkDomainHealth(domain: string, exp: DomainExpectations, lookups: DnsLookup[]): Promise<HealthReport> {
  const [mx, spf, dkim, dmarc] = await Promise.all([
    checkMx(domain, exp, lookups), checkSpf(domain, exp, lookups), checkDkim(domain, exp, lookups), checkDmarc(domain, exp, lookups),
  ]);
  const checks = { mx, spf, dkim, dmarc };
  const { score, breakdown } = scoreChecks(checks);
  return {
    domain, checks, score, scoreBreakdown: breakdown, checkedAt: new Date().toISOString(),
    disclaimer: 'Readiness reflects DNS authentication checks only. It does not measure IP reputation, content, engagement or inbox placement, and is not a deliverability guarantee.',
  };
}
