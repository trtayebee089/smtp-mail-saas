import crypto from 'node:crypto';
import { getPool, one, q, withTx } from '../db/pool.js';
import { CloudflareClient, normTxt, type CfRecord } from '../lib/cloudflare.js';
import { suggestSpf } from '../lib/dnsHealth.js';
import { badRequest, conflict, forbidden, notFound } from '../lib/errors.js';
import { replaceSecret, reveal, storeSecret } from '../lib/vault.js';
import { audit, type Actor } from './audit.js';
import { activeDkimKey } from './dkim.js';

/**
 * DNS automation: PLAN → human review → APPLY selected changes → (optional) ROLLBACK.
 *
 * Safety rules (enforced in computePlan and again at apply time):
 *  - Nothing is written unless the DNS account has allow_writes = true AND an admin approves the exact change ids.
 *  - Records are never deleted (rollback may delete only a record this system created).
 *  - Existing DMARC and DKIM records are never overwritten.
 *  - An existing single SPF record may be UPDATED only by merging in the provider include (all existing
 *    mechanisms kept); multiple SPF records are reported for manual repair, never touched.
 *  - Missing expected MX records are added; unexpected existing MX records are reported, not removed.
 *  - The plan is recomputed at apply time; approved ids that no longer match the live zone are skipped.
 */

export type PlannedChange = {
  id: string; action: 'create' | 'update'; type: 'MX' | 'TXT'; name: string; content: string; priority?: number;
  recordId?: string; previous?: string; purpose: 'mx' | 'spf' | 'dmarc' | 'dkim'; risk: 'low' | 'medium' | 'high'; reason: string;
};
export type ZoneState = { mx: CfRecord[]; apexTxt: CfRecord[]; dmarcTxt: CfRecord[]; dkimTxt: CfRecord[]; dkimCname: CfRecord[] };
export type Desired = {
  domain: string; expectedMx: string[]; spfInclude: string | null; dmarcRua: string | null;
  dkim: { selector: string; txt: string } | null;
};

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
    const content = `v=DMARC1; p=none; ${d.dmarcRua ? `rua=mailto:${d.dmarcRua}; ` : ''}adkim=r; aspf=r`;
    changes.push({ id: cid('create', 'TXT', dmarcName, content), action: 'create', type: 'TXT', name: dmarcName, content, purpose: 'dmarc', risk: 'low',
      reason: 'No DMARC record. Starts in monitoring mode (p=none); tighten after reviewing reports.' });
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

export async function createDnsAccount(actor: Actor, input: { name: string; token: string }) {
  if (input.token.length < 20) throw badRequest('That does not look like a Cloudflare API token');
  return withTx(async (db) => {
    const cred = await storeSecret(db, actor.orgId, 'dns_api_token', input.token);
    const a = await one(`INSERT INTO dns_accounts (org_id, name, credential_id) VALUES ($1,$2,$3) RETURNING id`, [actor.orgId, input.name, cred], db);
    await audit(actor, 'dns_account.create', { type: 'dns_account', id: a!.id }, { name: input.name }, db);
    return a!;
  });
}

export async function setDnsAccountToken(actor: Actor, id: string, token: string) {
  const a = await one(`SELECT credential_id FROM dns_accounts WHERE id=$1 AND org_id=$2`, [id, actor.orgId]);
  if (!a) throw notFound('DNS account');
  await replaceSecret(getPool(), a.credential_id, token);
  await audit(actor, 'dns_account.token_rotate', { type: 'dns_account', id });
}

/** Enabling writes is an explicit, owner-only, audited decision. */
export async function setDnsWrites(actor: Actor, id: string, allow: boolean) {
  if (allow && actor.role !== 'owner') throw forbidden('Only an owner can enable DNS writes');
  const a = await one(`UPDATE dns_accounts SET allow_writes=$3 WHERE id=$1 AND org_id=$2 RETURNING id`, [id, actor.orgId, allow]);
  if (!a) throw notFound('DNS account');
  await audit(actor, allow ? 'dns_account.writes_enabled' : 'dns_account.writes_disabled', { type: 'dns_account', id });
}

export type CfFactory = (token: string) => CloudflareClient;
let factory: CfFactory = (t) => new CloudflareClient(t);
export function _setCloudflareFactory(f: CfFactory) { factory = f; }

async function clientFor(accountId: string) {
  const a = await one(`SELECT * FROM dns_accounts WHERE id=$1`, [accountId]);
  if (!a) throw notFound('DNS account');
  return { account: a, cf: factory(await reveal(getPool(), a.credential_id)) };
}

export async function verifyDnsAccount(actor: Actor, id: string) {
  const { cf } = await clientFor(id);
  try {
    const r = await cf.verifyToken();
    await q(`UPDATE dns_accounts SET last_verified_at=now(), last_verify_ok=true, last_verify_message=$2 WHERE id=$1 AND org_id=$3`, [id, `Token ${r.status}`, actor.orgId]);
    return { ok: true, status: r.status };
  } catch (e) {
    await q(`UPDATE dns_accounts SET last_verified_at=now(), last_verify_ok=false, last_verify_message=$2 WHERE id=$1 AND org_id=$3`, [id, (e as Error).message.slice(0, 300), actor.orgId]);
    return { ok: false, error: (e as Error).message };
  }
}

/** Link a domain to a DNS account by looking up its zone (read-only). */
export async function linkDomain(actor: Actor, domainId: string, accountId: string, dmarcRua?: string | null) {
  const d = await one(`SELECT id, name FROM domains WHERE id=$1 AND org_id=$2`, [domainId, actor.orgId]);
  if (!d) throw notFound('Domain');
  const acc = await one(`SELECT id FROM dns_accounts WHERE id=$1 AND org_id=$2`, [accountId, actor.orgId]);
  if (!acc) throw notFound('DNS account');
  const { cf } = await clientFor(accountId);
  const zone = await cf.findZone(d.name);
  if (!zone) throw badRequest(`Zone ${d.name} not found in this Cloudflare account (or the token cannot read it)`);
  await q(`UPDATE domains SET dns_account_id=$2, dns_zone_id=$3, dns_provider='Cloudflare', dmarc_rua=COALESCE($4, dmarc_rua), updated_at=now() WHERE id=$1`,
    [domainId, accountId, zone.id, dmarcRua ?? null]);
  await audit(actor, 'dns.link', { type: 'domain', id: domainId }, { zone: zone.id, account: accountId });
  return { zoneId: zone.id, zoneStatus: zone.status };
}

// ---------------- Plan / apply / rollback ----------------

async function loadContext(orgId: string, domainId: string) {
  const d = await one(
    `SELECT d.*, p.expected_mx, p.spf_include FROM domains d LEFT JOIN providers p ON p.id=d.provider_id WHERE d.id=$1 AND d.org_id=$2`, [domainId, orgId]);
  if (!d) throw notFound('Domain');
  if (!d.dns_account_id || !d.dns_zone_id) throw badRequest('Domain is not linked to a DNS account yet');
  const key = await activeDkimKey(domainId);
  const desired: Desired = {
    domain: String(d.name), expectedMx: d.expected_mx ?? [], spfInclude: d.spf_include ?? null, dmarcRua: d.dmarc_rua ?? null,
    dkim: key ? { selector: key.selector, txt: key.public_txt } : null,
  };
  const { account, cf } = await clientFor(d.dns_account_id);
  const name = String(d.name);
  const [mx, apexTxt, dmarcTxt, dkimTxt, dkimCname] = await Promise.all([
    cf.listRecords(d.dns_zone_id, 'MX', name), cf.listRecords(d.dns_zone_id, 'TXT', name), cf.listRecords(d.dns_zone_id, 'TXT', `_dmarc.${name}`),
    key ? cf.listRecords(d.dns_zone_id, 'TXT', `${key.selector}._domainkey.${name}`) : Promise.resolve([]),
    key ? cf.listRecords(d.dns_zone_id, 'CNAME', `${key.selector}._domainkey.${name}`) : Promise.resolve([]),
  ]);
  return { d, account, cf, desired, zone: { mx, apexTxt, dmarcTxt, dkimTxt, dkimCname } };
}

export async function planDomainDns(orgId: string, domainId: string) {
  const { account, desired, zone } = await loadContext(orgId, domainId);
  const plan = computePlan(desired, zone);
  return { ...plan, writesEnabled: account.allow_writes, current: { mx: zone.mx.map((r) => `${r.priority} ${r.content}`), apexTxt: zone.apexTxt.map((r) => normTxt(r.content)), dmarc: zone.dmarcTxt.map((r) => normTxt(r.content)) } };
}

export async function applyDomainDns(actor: Actor, domainId: string, approvedIds: string[]) {
  if (!approvedIds.length) throw badRequest('Approve at least one change');
  const { d, account, cf, desired, zone } = await loadContext(actor.orgId, domainId);
  if (!account.allow_writes) throw forbidden('DNS writes are disabled for this account. An owner must enable them explicitly.');
  const plan = computePlan(desired, zone);
  const results: Array<{ id: string; status: 'applied' | 'failed' | 'stale'; error?: string }> = [];
  for (const id of approvedIds) {
    const c = plan.changes.find((x) => x.id === id);
    if (!c) { results.push({ id, status: 'stale', error: 'Change no longer in the plan (zone changed since review); re-plan and approve again' }); continue; }
    try {
      const rec = c.action === 'create'
        ? await cf.createRecord(d.dns_zone_id, { type: c.type, name: c.name, content: c.content, priority: c.priority })
        : await cf.updateRecord(d.dns_zone_id, c.recordId!, { type: c.type, name: c.name, content: c.content });
      await q(`INSERT INTO dns_changes (org_id, domain_id, dns_account_id, action, record_type, record_name, record_id, previous_content, new_content, priority, status, applied_by)
               VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9,$10,'applied',$11)`,
        [actor.orgId, domainId, account.id, c.action, c.type, c.name, rec.id, c.previous ?? null, c.content, c.priority ?? null, actor.label]);
      results.push({ id, status: 'applied' });
    } catch (e) {
      await q(`INSERT INTO dns_changes (org_id, domain_id, dns_account_id, action, record_type, record_name, record_id, previous_content, new_content, status, error, applied_by)
               VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9,'failed',$10,$11)`,
        [actor.orgId, domainId, account.id, c.action, c.type, c.name, c.recordId ?? null, c.previous ?? null, c.content, (e as Error).message.slice(0, 500), actor.label]);
      results.push({ id, status: 'failed', error: (e as Error).message });
    }
  }
  await audit(actor, 'dns.apply', { type: 'domain', id: domainId }, { results });
  return { results };
}

export async function dnsHistory(orgId: string, domainId: string) {
  return q(`SELECT id, action, record_type, record_name, previous_content, new_content, priority, status, error, applied_by, rolled_back_by, created_at, rolled_back_at
            FROM dns_changes WHERE org_id=$1 AND domain_id=$2 ORDER BY created_at DESC LIMIT 100`, [orgId, domainId]);
}

/** Rollback: a created record is deleted (we made it); an updated record gets its previous content back. */
export async function rollbackDnsChange(actor: Actor, changeId: number) {
  const ch = await one(`SELECT c.*, d.dns_zone_id FROM dns_changes c JOIN domains d ON d.id=c.domain_id WHERE c.id=$1 AND c.org_id=$2`, [changeId, actor.orgId]);
  if (!ch) throw notFound('DNS change');
  if (ch.status !== 'applied' || !['create', 'update'].includes(ch.action)) throw conflict('Only applied create/update changes can be rolled back');
  const { account, cf } = await clientFor(ch.dns_account_id);
  if (!account.allow_writes) throw forbidden('DNS writes are disabled for this account');
  if (ch.action === 'create') await cf.deleteRecord(ch.dns_zone_id, ch.record_id);
  else await cf.updateRecord(ch.dns_zone_id, ch.record_id, { type: ch.record_type, name: ch.record_name, content: ch.previous_content });
  await withTx(async (db) => {
    await q(`UPDATE dns_changes SET status='rolled_back', rolled_back_by=$2, rolled_back_at=now() WHERE id=$1`, [changeId, actor.label], db);
    await q(`INSERT INTO dns_changes (org_id, domain_id, dns_account_id, action, record_type, record_name, record_id, previous_content, new_content, status, applied_by)
             VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9,'applied',$10)`,
      [actor.orgId, ch.domain_id, ch.dns_account_id, ch.action === 'create' ? 'rollback_delete' : 'rollback_update', ch.record_type, ch.record_name, ch.record_id,
        ch.new_content, ch.action === 'create' ? null : ch.previous_content, actor.label], db);
    await audit(actor, 'dns.rollback', { type: 'domain', id: ch.domain_id }, { change: changeId, record: ch.record_name }, db);
  });
  return { ok: true };
}
