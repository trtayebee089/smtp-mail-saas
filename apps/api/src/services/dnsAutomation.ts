import crypto from 'node:crypto';
import { isIP } from 'node:net';
import { config } from '../config.js';
import { getPool, one, q, withTx } from '../db/pool.js';
import { CloudflareClient, normTxt } from '../lib/cloudflare.js';
import { defaultDnsClientFactory, DNS_PROVIDER_KINDS, fqdn, isDnsProviderKind, parseCredential, type DnsClientFactory, type DnsProviderClient, type DnsRecord, type Zone } from '../lib/dnsProviders/index.js';
import { suggestSpf } from '../lib/dnsHealth.js';
import { badRequest, conflict, forbidden, notFound } from '../lib/errors.js';
import { detectDnsProvider, systemNsLookup, type NsLookup } from '../lib/nsDetect.js';
import { replaceSecret, reveal, storeSecret } from '../lib/vault.js';
import { audit, type Actor } from './audit.js';
import { activeDkimKey } from './dkim.js';

/**
 * DNS automation: PLAN → human review → APPLY selected changes → (optional) ROLLBACK, plus a record-level DNS manager.
 *
 * Safety rules (enforced here, not only in the UI):
 *  - Nothing is written unless the DNS account has allow_writes = true (owner decision) AND an admin approves the exact change.
 *  - The plan never deletes records. Existing DMARC and DKIM records are never overwritten.
 *  - An existing single SPF record may be UPDATED only by merging in the provider include (all existing
 *    mechanisms kept); multiple SPF records are reported for manual repair, never touched.
 *  - Missing expected MX records are added; unexpected existing MX records are reported, not removed.
 *  - The plan is recomputed at apply time; approved ids that no longer match the live zone are skipped.
 *  - The record manager only touches A/AAAA/CNAME/MX/TXT, refuses changes that would break mail auth (a second SPF
 *    or DMARC record, CNAME clashes), requires an explicit confirmation for auth records and for every deletion,
 *    and logs before/after so every manual change can be rolled back.
 */

export type PlannedChange = {
  id: string; action: 'create' | 'update'; type: 'MX' | 'TXT'; name: string; content: string; priority?: number;
  recordId?: string; previous?: string; purpose: 'mx' | 'spf' | 'dmarc' | 'dkim'; risk: 'low' | 'medium' | 'high'; reason: string;
  /** Extra guidance for the reviewer (e.g. why the DMARC policy is held at p=none). */
  note?: string;
};
export type ZoneState = { mx: DnsRecord[]; apexTxt: DnsRecord[]; dmarcTxt: DnsRecord[]; dkimTxt: DnsRecord[]; dkimCname: DnsRecord[] };
export type Desired = {
  domain: string; expectedMx: string[]; spfInclude: string | null; dmarcRua: string | null;
  dkim: { selector: string; txt: string } | null;
  /** True only when the domain's stored DKIM check status is "pass". Anything else counts as not confirmed. */
  dkimPassing?: boolean;
};

/** Shown on the proposed DMARC record while DKIM is not confirmed passing for the domain. */
export const DMARC_HOLD_NOTE = 'Policy is held at p=none because DKIM is not confirmed passing for this domain yet; it can be tightened once DKIM passes.';

/**
 * The DMARC policy the plan may propose. Without a passing DKIM check a stricter policy would make receivers
 * quarantine or reject the domain's own mail, so it is never stricter than "none" until DKIM passes.
 * With DKIM passing the plan still starts in monitoring mode: tightening is a deliberate manual edit.
 */
export function plannedDmarcPolicy(dkimPassing: boolean): 'none' {
  void dkimPassing;
  return 'none';
}

const cid = (...parts: Array<string | number | undefined>) => crypto.createHash('sha256').update(parts.join('|')).digest('hex').slice(0, 16);
const host = (h: string) => h.toLowerCase().replace(/\.$/, '');

export function computePlan(d: Desired, z: ZoneState): { changes: PlannedChange[]; warnings: string[] } {
  const changes: PlannedChange[] = [];
  const warnings: string[] = [];

  // MX
  const have = z.mx.map((r) => host(r.content));
  d.expectedMx.map(host).forEach((mx, i) => {
    if (!have.includes(mx)) {
      const priority = (i + 1) * 10;
      changes.push({ id: cid('create', 'MX', d.domain, mx, priority), action: 'create', type: 'MX', name: d.domain, content: mx, priority, purpose: 'mx',
        risk: z.mx.length ? 'high' : 'medium', reason: z.mx.length ? 'Expected MX missing; existing MX records stay in place (review: mail may split between servers)' : 'Domain has no MX record' });
    }
  });
  if (d.expectedMx.length) {
    const extra = have.filter((h) => !d.expectedMx.map(host).includes(h));
    if (extra.length) warnings.push(`MX records not belonging to the provider are left untouched: ${extra.join(', ')}. Remove them manually only if this domain should not receive mail there.`);
  }

  // SPF (apex TXT)
  const spf = z.apexTxt.filter((r) => /^v=spf1(\s|$)/i.test(normTxt(r.content)));
  if (d.spfInclude) {
    if (spf.length === 0) {
      const content = `v=spf1 include:${d.spfInclude} ~all`;
      changes.push({ id: cid('create', 'TXT', d.domain, content), action: 'create', type: 'TXT', name: d.domain, content, purpose: 'spf', risk: 'low', reason: 'No SPF record' });
    } else if (spf.length > 1) {
      warnings.push(`${spf.length} SPF records exist (SPF PermError). Merge them by hand; automation will not touch them.`);
    } else {
      const current = normTxt(spf[0].content);
      const merged = suggestSpf(current, d.spfInclude);
      if (merged && merged !== current) {
        changes.push({ id: cid('update', 'TXT', d.domain, spf[0].id, merged), action: 'update', type: 'TXT', name: d.domain, content: merged, recordId: spf[0].id, previous: current,
          purpose: 'spf', risk: 'medium', reason: 'Add the provider include to the existing SPF record (all existing mechanisms kept)' });
      }
    }
  }

  // DMARC
  const dmarcName = `_dmarc.${d.domain}`;
  const dmarc = z.dmarcTxt.filter((r) => /^v=DMARC1/i.test(normTxt(r.content)));
  if (!dmarc.length) {
    const dkimPassing = d.dkimPassing === true;
    const content = `v=DMARC1; p=${plannedDmarcPolicy(dkimPassing)}; ${d.dmarcRua ? `rua=mailto:${d.dmarcRua}; ` : ''}adkim=r; aspf=r`;
    changes.push({ id: cid('create', 'TXT', dmarcName, content), action: 'create', type: 'TXT', name: dmarcName, content, purpose: 'dmarc', risk: 'low',
      reason: 'No DMARC record. Starts in monitoring mode (p=none); tighten after reviewing reports.', ...(dkimPassing ? {} : { note: DMARC_HOLD_NOTE }) });
  } else if (dmarc.length > 1) warnings.push('Multiple DMARC records exist; receivers ignore DMARC. Fix manually.');

  // DKIM (own-MTA keys only)
  if (d.dkim) {
    const name = `${d.dkim.selector}._domainkey.${d.domain}`;
    const existing = z.dkimTxt.map((r) => normTxt(r.content).replace(/\s+/g, ''));
    if (z.dkimCname.length) warnings.push(`${name} is a CNAME; DKIM for this selector is managed elsewhere and was not changed.`);
    else if (!existing.length) {
      changes.push({ id: cid('create', 'TXT', name, d.dkim.txt), action: 'create', type: 'TXT', name, content: d.dkim.txt, purpose: 'dkim', risk: 'low', reason: `Publish DKIM public key for selector ${d.dkim.selector}` });
    } else if (!existing.includes(d.dkim.txt.replace(/\s+/g, ''))) {
      warnings.push(`${name} already holds a different key. It was NOT overwritten; use a new selector to rotate.`);
    }
  }
  return { changes, warnings };
}

// ---------------- Accounts ----------------

export async function listDnsAccounts(orgId: string) {
  return q(`SELECT a.id, a.name, a.kind, a.allow_writes, (a.credential_id IS NOT NULL) AS has_token, a.last_verified_at, a.last_verify_ok, a.last_verify_message,
              (SELECT count(*) FROM domains d WHERE d.dns_account_id=a.id)::int AS domains
            FROM dns_accounts a WHERE a.org_id=$1 ORDER BY a.created_at`, [orgId]);
}

export function dnsProviderCatalog() {
  return Object.entries(DNS_PROVIDER_KINDS).map(([kind, v]) => ({ kind, ...v }));
}

/** Credentials are stored as one encrypted JSON blob; every field the provider needs must be present. */
function credentialBlob(kind: string, input: { token?: string; credentials?: Record<string, string> }) {
  if (!isDnsProviderKind(kind)) throw badRequest(`No API adapter for "${kind}". Supported: ${Object.keys(DNS_PROVIDER_KINDS).join(', ')}`);
  const creds = { ...(input.credentials ?? {}), ...(input.token ? { token: input.token } : {}) };
  for (const f of DNS_PROVIDER_KINDS[kind].fields) {
    const v = (creds as Record<string, string>)[f.key]?.trim();
    if (!v || v.length < 8) throw badRequest(`${DNS_PROVIDER_KINDS[kind].label}: ${f.label} is required`);
  }
  return JSON.stringify(Object.fromEntries(DNS_PROVIDER_KINDS[kind].fields.map((f) => [f.key, (creds as Record<string, string>)[f.key].trim()])));
}

export async function createDnsAccount(actor: Actor, input: { name: string; kind?: string; token?: string; credentials?: Record<string, string> }) {
  const kind = input.kind ?? 'cloudflare';
  const blob = credentialBlob(kind, input);
  return withTx(async (db) => {
    const cred = await storeSecret(db, actor.orgId, 'dns_api_token', blob);
    const a = await one(`INSERT INTO dns_accounts (org_id, name, kind, credential_id) VALUES ($1,$2,$3,$4) RETURNING id`, [actor.orgId, input.name, kind, cred], db);
    await audit(actor, 'dns_account.create', { type: 'dns_account', id: a!.id }, { name: input.name, kind }, db);
    return a!;
  });
}

export async function setDnsAccountToken(actor: Actor, id: string, input: { token?: string; credentials?: Record<string, string> }) {
  const a = await one(`SELECT credential_id, kind FROM dns_accounts WHERE id=$1 AND org_id=$2`, [id, actor.orgId]);
  if (!a) throw notFound('DNS account');
  await replaceSecret(getPool(), a.credential_id, credentialBlob(a.kind, input));
  await audit(actor, 'dns_account.token_rotate', { type: 'dns_account', id });
}

/** Enabling writes is an explicit, owner-only, audited decision. */
export async function setDnsWrites(actor: Actor, id: string, allow: boolean) {
  if (allow && actor.role !== 'owner') throw forbidden('Only an owner can enable DNS writes');
  const a = await one(`UPDATE dns_accounts SET allow_writes=$3 WHERE id=$1 AND org_id=$2 RETURNING id`, [id, actor.orgId, allow]);
  if (!a) throw notFound('DNS account');
  await audit(actor, allow ? 'dns_account.writes_enabled' : 'dns_account.writes_disabled', { type: 'dns_account', id });
}

let factory: DnsClientFactory = defaultDnsClientFactory;
export function _setDnsClientFactory(f: DnsClientFactory | null) { factory = f ?? defaultDnsClientFactory; }
/** Back-compat for tests written against the Cloudflare-only version. */
export function _setCloudflareFactory(f: (token: string) => CloudflareClient) {
  factory = (kind, secret) => (kind === 'cloudflare' ? f(parseCredential(secret).token) : defaultDnsClientFactory(kind, secret));
}

async function clientFor(accountId: string, orgId?: string): Promise<{ account: any; client: DnsProviderClient }> {
  const a = await one(`SELECT * FROM dns_accounts WHERE id=$1 ${orgId ? 'AND org_id=$2' : ''}`, orgId ? [accountId, orgId] : [accountId]);
  if (!a) throw notFound('DNS account');
  return { account: a, client: factory(a.kind, await reveal(getPool(), a.credential_id)) };
}

/** Zone handle for a linked domain. Rows linked before dns_zone_name existed were Cloudflare-only and used the domain as apex. */
const zoneOf = (d: { name: string; dns_zone_id: string; dns_zone_name?: string | null }): Zone => ({ id: d.dns_zone_id, name: d.dns_zone_name || d.name, status: 'active' });

export async function verifyDnsAccount(actor: Actor, id: string) {
  const { client } = await clientFor(id, actor.orgId);
  try {
    const status = await client.verify();
    await q(`UPDATE dns_accounts SET last_verified_at=now(), last_verify_ok=true, last_verify_message=$2 WHERE id=$1 AND org_id=$3`, [id, status, actor.orgId]);
    return { ok: true, status };
  } catch (e) {
    await q(`UPDATE dns_accounts SET last_verified_at=now(), last_verify_ok=false, last_verify_message=$2 WHERE id=$1 AND org_id=$3`, [id, (e as Error).message.slice(0, 300), actor.orgId]);
    return { ok: false, error: (e as Error).message };
  }
}

/** Link a domain to a DNS account by looking up its zone (read-only). */
export async function linkDomain(actor: Actor, domainId: string, accountId: string, dmarcRua?: string | null) {
  const d = await one(`SELECT id, name FROM domains WHERE id=$1 AND org_id=$2`, [domainId, actor.orgId]);
  if (!d) throw notFound('Domain');
  const { account, client } = await clientFor(accountId, actor.orgId);
  const zone = await client.findZone(d.name);
  if (!zone) throw badRequest(`Zone ${d.name} not found in this ${DNS_PROVIDER_KINDS[account.kind as keyof typeof DNS_PROVIDER_KINDS]?.label ?? account.kind} account (or the credentials cannot read it)`);
  await saveLink(actor, domainId, account, zone, dmarcRua ?? null, 'dns.link');
  return { zoneId: zone.id, zoneStatus: zone.status };
}

async function saveLink(actor: Actor, domainId: string, account: any, zone: Zone, dmarcRua: string | null, action: string) {
  const label = DNS_PROVIDER_KINDS[account.kind as keyof typeof DNS_PROVIDER_KINDS]?.label ?? account.kind;
  await q(`UPDATE domains SET dns_account_id=$2, dns_zone_id=$3, dns_zone_name=$6, dns_provider=$4, dmarc_rua=COALESCE($5, dmarc_rua), updated_at=now() WHERE id=$1`,
    [domainId, account.id, zone.id, label, dmarcRua, fqdn(zone.name)]);
  await audit(actor, action, { type: 'domain', id: domainId }, { zone: zone.id, account: account.id, kind: account.kind });
}

// ---------------- Automatic provider detection and linking (read-only) ----------------

let nsLookup: NsLookup | null = null;
export function _setNsLookup(l: NsLookup | null) { nsLookup = l; }
export const nsResolver = () => nsLookup ?? systemNsLookup(config.dnsResolvers);

export async function detectDomainProvider(orgId: string, domainId: string) {
  const d = await one(`SELECT id, name FROM domains WHERE id=$1 AND org_id=$2`, [domainId, orgId]);
  if (!d) throw notFound('Domain');
  const det = await detectDnsProvider(String(d.name), nsResolver());
  await q(`UPDATE domains SET nameservers=$2, dns_detected_kind=$3, dns_detected_label=$4, dns_detected_at=now(),
             dns_provider=CASE WHEN dns_account_id IS NULL THEN $4 ELSE dns_provider END WHERE id=$1`,
    [domainId, det.nameservers, det.kind, det.label]);
  return det;
}

/**
 * Detect every (selected) domain's DNS host from its nameservers and, where an API account of that provider exists,
 * find the zone in it and link the domain. Reads only: no record is written.
 */
export async function autoLinkDomains(actor: Actor, domainIds?: string[]) {
  const domains = await q(`SELECT id, name, dns_account_id FROM domains WHERE org_id=$1 ${domainIds?.length ? 'AND id = ANY($2::uuid[])' : ''} ORDER BY name`,
    domainIds?.length ? [actor.orgId, domainIds] : [actor.orgId]);
  const accounts = await q(`SELECT * FROM dns_accounts WHERE org_id=$1 ORDER BY created_at`, [actor.orgId]);
  const clients = new Map<string, DnsProviderClient>();
  const clientOf = async (a: any) => {
    if (!clients.has(a.id)) clients.set(a.id, factory(a.kind, await reveal(getPool(), a.credential_id)));
    return clients.get(a.id)!;
  };
  const results: Array<{ domainId: string; domain: string; detected: string; result: 'linked' | 'already_linked' | 'no_account' | 'not_found' | 'no_api' | 'error'; account?: string; message?: string }> = [];
  for (const d of domains) {
    let det;
    try { det = await detectDomainProvider(actor.orgId, d.id); }
    catch (e) { results.push({ domainId: d.id, domain: d.name, detected: 'unknown', result: 'error', message: `Nameserver lookup failed: ${(e as Error).message}` }); continue; }
    if (d.dns_account_id) { results.push({ domainId: d.id, domain: d.name, detected: det.label, result: 'already_linked' }); continue; }
    if (!det.kind || !det.apiSupported) { results.push({ domainId: d.id, domain: d.name, detected: det.label, result: 'no_api', message: 'No API adapter for this DNS host: use Domain Connect or the copy-paste records' }); continue; }
    const candidates = accounts.filter((a) => a.kind === det.kind);
    if (!candidates.length) { results.push({ domainId: d.id, domain: d.name, detected: det.label, result: 'no_account', message: `Add a ${det.label} API account to automate this domain` }); continue; }
    let linked = false; let lastErr: string | undefined;
    for (const a of candidates) {
      try {
        const zone = await (await clientOf(a)).findZone(d.name);
        if (zone) { await saveLink(actor, d.id, a, zone, null, 'dns.auto_link'); results.push({ domainId: d.id, domain: d.name, detected: det.label, result: 'linked', account: a.name }); linked = true; break; }
      } catch (e) { lastErr = (e as Error).message; }
    }
    if (!linked) results.push({ domainId: d.id, domain: d.name, detected: det.label, result: lastErr ? 'error' : 'not_found', message: lastErr ?? `Not found in any linked ${det.label} account` });
  }
  const summary = results.reduce<Record<string, number>>((acc, r) => ({ ...acc, [r.result]: (acc[r.result] ?? 0) + 1 }), {});
  await audit(actor, 'dns.auto_link', { type: 'domain' }, { summary });
  return { summary, results };
}

// ---------------- Plan / apply / rollback ----------------

async function loadDomainLink(orgId: string, domainId: string) {
  const d = await one(
    `SELECT d.*, p.expected_mx, p.spf_include FROM domains d LEFT JOIN providers p ON p.id=d.provider_id WHERE d.id=$1 AND d.org_id=$2`, [domainId, orgId]);
  if (!d) throw notFound('Domain');
  if (!d.dns_account_id || !d.dns_zone_id) throw badRequest('Domain is not linked to a DNS account yet');
  const { account, client } = await clientFor(d.dns_account_id);
  return { d, account, client, zone: zoneOf({ name: String(d.name), dns_zone_id: d.dns_zone_id, dns_zone_name: d.dns_zone_name }) };
}

async function loadContext(orgId: string, domainId: string) {
  const { d, account, client, zone } = await loadDomainLink(orgId, domainId);
  const key = await activeDkimKey(domainId);
  const desired: Desired = {
    domain: String(d.name), expectedMx: d.expected_mx ?? [], spfInclude: d.spf_include ?? null, dmarcRua: d.dmarc_rua ?? null,
    dkim: key ? { selector: key.selector, txt: key.public_txt } : null,
    dkimPassing: d.dkim_status === 'pass',
  };
  const name = String(d.name);
  const [mx, apexTxt, dmarcTxt, dkimTxt, dkimCname] = await Promise.all([
    client.listRecords(zone, 'MX', name), client.listRecords(zone, 'TXT', name), client.listRecords(zone, 'TXT', `_dmarc.${name}`),
    key ? client.listRecords(zone, 'TXT', `${key.selector}._domainkey.${name}`) : Promise.resolve([]),
    key ? client.listRecords(zone, 'CNAME', `${key.selector}._domainkey.${name}`) : Promise.resolve([]),
  ]);
  return { d, account, client, zone, desired, state: { mx, apexTxt, dmarcTxt, dkimTxt, dkimCname } };
}

export async function planDomainDns(orgId: string, domainId: string) {
  const { account, desired, state } = await loadContext(orgId, domainId);
  const plan = computePlan(desired, state);
  return { ...plan, writesEnabled: account.allow_writes, providerKind: account.kind,
    current: { mx: state.mx.map((r) => `${r.priority} ${r.content}`), apexTxt: state.apexTxt.map((r) => normTxt(r.content)), dmarc: state.dmarcTxt.map((r) => normTxt(r.content)) } };
}

type ChangeLog = {
  action: string; type: string; name: string; recordId: string | null; previous?: string | null; content?: string | null; priority?: number | null; ttl?: number | null;
  previousPriority?: number | null; previousTtl?: number | null; status: 'applied' | 'failed'; error?: string | null; source: 'plan' | 'manual';
};
async function logChange(actor: Actor, domainId: string, accountId: string, c: ChangeLog) {
  return one(`INSERT INTO dns_changes (org_id, domain_id, dns_account_id, action, record_type, record_name, record_id, previous_content, new_content, priority, ttl,
              previous_priority, previous_ttl, status, error, applied_by, source)
            VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9,$10,$11,$12,$13,$14,$15,$16,$17) RETURNING id`,
    [actor.orgId, domainId, accountId, c.action, c.type, c.name, c.recordId, c.previous ?? null, c.content ?? null, c.priority ?? null, c.ttl ?? null,
      c.previousPriority ?? null, c.previousTtl ?? null, c.status, c.error?.slice(0, 500) ?? null, actor.label, c.source]);
}

export async function applyDomainDns(actor: Actor, domainId: string, approvedIds: string[]) {
  if (!approvedIds.length) throw badRequest('Approve at least one change');
  const { account, client, zone, desired, state } = await loadContext(actor.orgId, domainId);
  if (!account.allow_writes) throw forbidden('DNS writes are disabled for this account. An owner must enable them explicitly.');
  const plan = computePlan(desired, state);
  const results: Array<{ id: string; status: 'applied' | 'failed' | 'stale'; error?: string }> = [];
  for (const id of approvedIds) {
    const c = plan.changes.find((x) => x.id === id);
    if (!c) { results.push({ id, status: 'stale', error: 'Change no longer in the plan (zone changed since review); re-plan and approve again' }); continue; }
    try {
      const rec = c.action === 'create'
        ? await client.createRecord(zone, { type: c.type, name: c.name, content: c.content, priority: c.priority })
        : await client.updateRecord(zone, c.recordId!, { type: c.type, name: c.name, content: c.content });
      await logChange(actor, domainId, account.id, { action: c.action, type: c.type, name: c.name, recordId: rec.id, previous: c.previous, content: c.content, priority: c.priority, status: 'applied', source: 'plan' });
      results.push({ id, status: 'applied' });
    } catch (e) {
      await logChange(actor, domainId, account.id, { action: c.action, type: c.type, name: c.name, recordId: c.recordId ?? null, previous: c.previous, content: c.content, status: 'failed', error: (e as Error).message, source: 'plan' });
      results.push({ id, status: 'failed', error: (e as Error).message });
    }
  }
  await audit(actor, 'dns.apply', { type: 'domain', id: domainId }, { results });
  return { results };
}

export async function dnsHistory(orgId: string, domainId: string) {
  return q(`SELECT id, action, record_type, record_name, previous_content, new_content, priority, status, error, applied_by, rolled_back_by, created_at, rolled_back_at, source
            FROM dns_changes WHERE org_id=$1 AND domain_id=$2 ORDER BY created_at DESC LIMIT 100`, [orgId, domainId]);
}

/**
 * Rollback: a created record is deleted (we made it); an updated record gets its previous content back;
 * a deleted record is recreated with its previous content.
 */
export async function rollbackDnsChange(actor: Actor, changeId: number) {
  const ch = await one(`SELECT c.*, d.dns_zone_id, d.dns_zone_name, d.name AS domain_name FROM dns_changes c JOIN domains d ON d.id=c.domain_id WHERE c.id=$1 AND c.org_id=$2`, [changeId, actor.orgId]);
  if (!ch) throw notFound('DNS change');
  if (ch.status !== 'applied' || !['create', 'update', 'delete'].includes(ch.action)) throw conflict('Only applied create/update/delete changes can be rolled back');
  const { account, client } = await clientFor(ch.dns_account_id);
  if (!account.allow_writes) throw forbidden('DNS writes are disabled for this account');
  const zone = zoneOf({ name: String(ch.domain_name), dns_zone_id: ch.dns_zone_id, dns_zone_name: ch.dns_zone_name });
  let newId = ch.record_id;
  if (ch.action === 'create') await client.deleteRecord(zone, ch.record_id);
  else if (ch.action === 'update') {
    await client.updateRecord(zone, ch.record_id, { type: ch.record_type, name: ch.record_name, content: ch.previous_content,
      priority: ch.previous_priority ?? (ch.record_type === 'MX' ? ch.priority ?? undefined : undefined), ttl: ch.previous_ttl ?? undefined });
  } else {
    newId = (await client.createRecord(zone, { type: ch.record_type, name: ch.record_name, content: ch.previous_content, priority: ch.previous_priority ?? undefined, ttl: ch.previous_ttl ?? undefined })).id;
  }
  await withTx(async (db) => {
    await q(`UPDATE dns_changes SET status='rolled_back', rolled_back_by=$2, rolled_back_at=now() WHERE id=$1`, [changeId, actor.label], db);
    await q(`INSERT INTO dns_changes (org_id, domain_id, dns_account_id, action, record_type, record_name, record_id, previous_content, new_content, status, applied_by, source)
             VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9,'applied',$10,$11)`,
      [actor.orgId, ch.domain_id, ch.dns_account_id, `rollback_${ch.action}`, ch.record_type, ch.record_name, newId,
        ch.action === 'delete' ? null : ch.new_content, ch.action === 'create' ? null : ch.previous_content, actor.label, ch.source ?? 'plan'], db);
    await audit(actor, 'dns.rollback', { type: 'domain', id: ch.domain_id }, { change: changeId, record: ch.record_name }, db);
  });
  return { ok: true };
}

// ---------------- Record manager ----------------

export const EDITABLE_TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'TXT'] as const;
export type RecordEdit = { type: (typeof EDITABLE_TYPES)[number]; name: string; content: string; priority?: number; ttl?: number };

const isSpf = (r: { type: string; content: string }) => r.type === 'TXT' && /^v=spf1(\s|$)/i.test(normTxt(r.content));
const isDmarc = (r: { type: string; name: string; content: string }) => r.type === 'TXT' && /^_dmarc\./.test(r.name) && /^v=DMARC1/i.test(normTxt(r.content));
const isDkim = (r: { type: string; name: string }) => /\._domainkey\./.test(r.name);
/** Records whose change can break sending or receiving for the whole domain. */
export function isSensitive(r: { type: string; name: string; content: string }) {
  return r.type === 'MX' || isSpf(r) || isDmarc(r) || isDkim(r);
}

const HOST_RE = /^(?=.{1,253}$)(\*\.)?([a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9])?\.)*[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/i;

function validateEdit(e: RecordEdit, zoneName: string): RecordEdit {
  // Like a zone file: "@", a relative label ("mail", "_dmarc"), the full name, or an absolute name ending in ".".
  const trimmed = e.name.trim() || '@';
  const raw = fqdn(trimmed);
  const name = raw === '@' ? zoneName : raw === zoneName || raw.endsWith(`.${zoneName}`) || trimmed.endsWith('.') ? raw : `${raw}.${zoneName}`;
  if (!HOST_RE.test(name) || !(name === zoneName || name.endsWith(`.${zoneName}`))) throw badRequest(`Name must be inside ${zoneName}`);
  let content = e.content.trim();
  if (e.type === 'A' && isIP(content) !== 4) throw badRequest('A record needs an IPv4 address');
  if (e.type === 'AAAA' && isIP(content) !== 6) throw badRequest('AAAA record needs an IPv6 address');
  if (e.type === 'CNAME' || e.type === 'MX') {
    content = fqdn(content);
    if (!HOST_RE.test(content) || isIP(content)) throw badRequest(`${e.type} target must be a hostname`);
  }
  if (e.type === 'CNAME' && name === zoneName) throw badRequest('A CNAME cannot be placed at the zone apex');
  if (e.type === 'TXT') {
    content = normTxt(content);
    if (!content || content.length > 2048) throw badRequest('TXT value must be 1–2048 characters');
  }
  if (e.type === 'MX' && (e.priority === undefined || e.priority < 0 || e.priority > 65535)) throw badRequest('MX needs a priority between 0 and 65535');
  if (e.ttl !== undefined && (e.ttl < 1 || e.ttl > 86400)) throw badRequest('TTL must be between 1 and 86400 seconds');
  return { type: e.type, name, content, priority: e.type === 'MX' ? e.priority : undefined, ttl: e.ttl };
}

/** Refuse edits that would leave the zone in a state receivers treat as broken. */
function checkConflicts(next: RecordEdit, all: DnsRecord[], replacingId?: string) {
  const others = all.filter((r) => r.id !== replacingId && r.name === next.name);
  if (next.type === 'CNAME' && others.length) throw conflict(`${next.name} already has other records; a CNAME must be the only record at its name`);
  if (next.type !== 'CNAME' && others.some((r) => r.type === 'CNAME')) throw conflict(`${next.name} is a CNAME; other records cannot share its name`);
  if (isSpf(next) && others.some(isSpf)) throw conflict(`${next.name} already has an SPF record. Two SPF records make SPF fail: edit the existing one instead`);
  if (isDmarc(next) && others.some(isDmarc)) throw conflict(`${next.name} already has a DMARC record: edit the existing one instead`);
  if (others.some((r) => r.type === next.type && r.content === next.content && (r.priority ?? null) === (next.priority ?? null))) throw conflict('That exact record already exists');
}

export async function listZoneRecords(orgId: string, domainId: string) {
  const { account, client, zone } = await loadDomainLink(orgId, domainId);
  const records = await client.listAll(zone);
  const order = ['SOA', 'NS', 'A', 'AAAA', 'CNAME', 'MX', 'TXT'];
  records.sort((a, b) => a.name.length - b.name.length || a.name.localeCompare(b.name) || order.indexOf(a.type) - order.indexOf(b.type));
  return {
    zone: zone.name, providerKind: account.kind, accountName: account.name, writesEnabled: account.allow_writes,
    records: records.map((r) => ({ ...r, content: r.type === 'TXT' ? normTxt(r.content) : r.content, editable: (EDITABLE_TYPES as readonly string[]).includes(r.type), sensitive: isSensitive(r) })),
  };
}

async function writable(actor: Actor, domainId: string) {
  const ctx = await loadDomainLink(actor.orgId, domainId);
  if (!ctx.account.allow_writes) throw forbidden('DNS writes are disabled for this account. An owner must enable them (Settings → DNS accounts).');
  return ctx;
}

export async function createZoneRecord(actor: Actor, domainId: string, input: RecordEdit & { confirmSensitive?: boolean }) {
  const { account, client, zone } = await writable(actor, domainId);
  const e = validateEdit(input, zone.name);
  if (isSensitive(e) && !input.confirmSensitive) throw badRequest('This is a mail-authentication record (MX/SPF/DKIM/DMARC). Confirm it explicitly.');
  const all = await client.listAll(zone);
  checkConflicts(e, all.map((r) => ({ ...r, content: r.type === 'TXT' ? normTxt(r.content) : r.content })));
  try {
    const rec = await client.createRecord(zone, e);
    await logChange(actor, domainId, account.id, { action: 'create', type: e.type, name: e.name, recordId: rec.id, content: e.content, priority: e.priority, ttl: e.ttl, status: 'applied', source: 'manual' });
    await audit(actor, 'dns.record_create', { type: 'domain', id: domainId }, { type: e.type, name: e.name });
    return rec;
  } catch (err) {
    await logChange(actor, domainId, account.id, { action: 'create', type: e.type, name: e.name, recordId: null, content: e.content, status: 'failed', error: (err as Error).message, source: 'manual' });
    throw err;
  }
}

async function findLive(client: DnsProviderClient, zone: Zone, recordId: string) {
  const all = (await client.listAll(zone)).map((r) => ({ ...r, content: r.type === 'TXT' ? normTxt(r.content) : r.content }));
  const cur = all.find((r) => r.id === recordId);
  if (!cur) throw notFound('DNS record (it may have been changed at the provider; reload)');
  if (!(EDITABLE_TYPES as readonly string[]).includes(cur.type)) throw forbidden(`${cur.type} records are not editable here`);
  return { cur, all };
}

export async function updateZoneRecord(actor: Actor, domainId: string, recordId: string, input: RecordEdit & { confirmSensitive?: boolean }) {
  const { account, client, zone } = await writable(actor, domainId);
  const { cur, all } = await findLive(client, zone, recordId);
  const e = validateEdit(input, zone.name);
  if (e.type !== cur.type) throw badRequest('Changing the record type is not allowed: create a new record and delete the old one');
  if ((isSensitive(cur) || isSensitive(e)) && !input.confirmSensitive) throw badRequest('This is a mail-authentication record (MX/SPF/DKIM/DMARC). Confirm the change explicitly.');
  checkConflicts(e, all, recordId);
  try {
    const rec = await client.updateRecord(zone, recordId, e);
    await logChange(actor, domainId, account.id, { action: 'update', type: e.type, name: e.name, recordId: rec.id || recordId, previous: cur.content, content: e.content,
      priority: e.priority, ttl: e.ttl, previousPriority: cur.priority ?? null, previousTtl: cur.ttl ?? null, status: 'applied', source: 'manual' });
    await audit(actor, 'dns.record_update', { type: 'domain', id: domainId }, { type: e.type, name: e.name });
    return rec;
  } catch (err) {
    await logChange(actor, domainId, account.id, { action: 'update', type: e.type, name: e.name, recordId, previous: cur.content, content: e.content, status: 'failed', error: (err as Error).message, source: 'manual' });
    throw err;
  }
}

/** Deleting requires the caller to type back the record name; auth records also need confirmSensitive. */
export async function deleteZoneRecord(actor: Actor, domainId: string, recordId: string, confirm: { name: string; confirmSensitive?: boolean }) {
  const { account, client, zone } = await writable(actor, domainId);
  const { cur } = await findLive(client, zone, recordId);
  if (fqdn(confirm.name) !== cur.name) throw badRequest(`Type the record name (${cur.name}) to confirm the deletion`);
  if (isSensitive(cur) && !confirm.confirmSensitive) throw badRequest('This is a mail-authentication record (MX/SPF/DKIM/DMARC). Deleting it can stop mail: confirm explicitly.');
  try {
    await client.deleteRecord(zone, recordId);
  } catch (err) {
    await logChange(actor, domainId, account.id, { action: 'delete', type: cur.type, name: cur.name, recordId, previous: cur.content, status: 'failed', error: (err as Error).message, source: 'manual' });
    throw err;
  }
  await logChange(actor, domainId, account.id, { action: 'delete', type: cur.type, name: cur.name, recordId, previous: cur.content, previousPriority: cur.priority ?? null, previousTtl: cur.ttl ?? null, status: 'applied', source: 'manual' });
  await audit(actor, 'dns.record_delete', { type: 'domain', id: domainId }, { type: cur.type, name: cur.name });
  return { ok: true };
}
