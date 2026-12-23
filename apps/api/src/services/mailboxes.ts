import { parse } from 'csv-parse/sync';
import { stringify } from 'csv-stringify/sync';
import { config } from '../config.js';
import { getPool, one, q, withTx, type Db } from '../db/pool.js';
import { badRequest, conflict, forbidden, notFound } from '../lib/errors.js';
import { adapterFor } from '../providers/registry.js';
import type { ProviderAdapter, ProviderRow } from '../providers/types.js';
import { orderBy, Where } from '../lib/paging.js';
import { isImplicitTlsPort, probeImap, type ImapProbeInput, type ImapProbeResult } from '../lib/imapProbe.js';
import { probeSmtp, type ProbeResult } from '../lib/smtpProbe.js';
import { validateDomain, validateMailboxAddress, validateSmtpEndpoint } from '../lib/validation.js';
import { replaceSecret, reveal, storeSecret } from '../lib/vault.js';
import { audit, type Actor } from './audit.js';
import { summarize, type ImportRowResult } from './domains.js';
import { pushDailyLimits } from './serverLimits.js';

export const MAILBOX_STATUSES = ['pending', 'provisioning', 'active', 'testing', 'warning', 'failed', 'paused', 'disabled'] as const;

/** Explicit allow-list of columns exposed by the API. Credentials are never selected. */
const PUBLIC_COLS = `
  m.id, m.email, m.local_part, m.first_name, m.last_name, m.external_id, m.domain_id, m.provider_id,
  m.smtp_host, m.smtp_port, m.smtp_security, m.smtp_username, (m.credential_id IS NOT NULL) AS has_credential,
  m.imap_host, m.imap_port, m.status, m.auth_status, m.sending_status, m.daily_limit,
  CASE WHEN m.sent_today_date = (now() AT TIME ZONE 'utc')::date THEN m.sent_today ELSE 0 END AS sent_today,
  m.last_test_at, m.last_success_test_at, m.last_error, m.paused_reason, m.created_at, m.updated_at,
  m.forward_to, m.imap_status, m.last_imap_test_at, m.last_imap_error,
  d.name AS domain_name, p.name AS provider_name, p.kind AS provider_kind`;
const FROM = `FROM mailboxes m JOIN domains d ON d.id = m.domain_id JOIN providers p ON p.id = m.provider_id`;

export type MailboxFilters = {
  page: number; pageSize: number; sort?: string; dir: 'asc' | 'desc';
  search?: string; status?: string; domainId?: string; providerId?: string; authStatus?: string;
};

function filterWhere(orgId: string, f: Partial<MailboxFilters>) {
  const w = new Where().add('m.org_id = ?', orgId);
  if (f.search) w.add('m.email ILIKE ?', `%${f.search}%`);
  if (f.status) w.add('m.status = ?::mailbox_status', f.status);
  if (f.domainId) w.add('m.domain_id = ?', f.domainId);
  if (f.providerId) w.add('m.provider_id = ?', f.providerId);
  if (f.authStatus) w.add('m.auth_status = ?::auth_state', f.authStatus);
  return w;
}

/** The same search and domain filter as the mailbox list, for other lists of mailboxes (sending volume). */
export const mailboxWhere = filterWhere;

export async function listMailboxes(orgId: string, f: MailboxFilters) {
  const w = filterWhere(orgId, f);
  const order = orderBy(f.sort, f.dir, { email: 'm.email', created_at: 'm.created_at', status: 'm.status', last_test_at: 'm.last_test_at', domain: 'd.name' }, 'm.created_at');
  const [items, total] = await Promise.all([
    q(`SELECT ${PUBLIC_COLS} ${FROM} ${w.sql} ${order} LIMIT ${f.pageSize} OFFSET ${(f.page - 1) * f.pageSize}`, w.params),
    one(`SELECT count(*)::int AS n ${FROM} ${w.sql}`, w.params),
  ]);
  return { items, total: total!.n, page: f.page, pageSize: f.pageSize };
}

export async function getMailbox(orgId: string, id: string, db: Db = getPool()) {
  const m = await one(`SELECT ${PUBLIC_COLS} ${FROM} WHERE m.id=$1 AND m.org_id=$2`, [id, orgId], db);
  if (!m) throw notFound('Mailbox');
  const [tests, jobs] = await Promise.all([
    q(`SELECT id, kind, connected, tls, tls_detail, auth, message_accepted, recipient, smtp_response, error, stage_failed, duration_ms, created_at
       FROM smtp_tests WHERE mailbox_id=$1 ORDER BY created_at DESC LIMIT 20`, [id], db),
    q(`SELECT id, mode, status, step, attempts, last_error, steps_log, created_at, finished_at FROM provisioning_jobs
       WHERE mailbox_id=$1 ORDER BY created_at DESC LIMIT 10`, [id], db),
  ]);
  return { ...m, tests, jobs };
}

/**
 * The stored SMTP password of one mailbox, for pasting into a sending tool. Decrypted for this response only;
 * the audit entry records who and which mailbox, never the value.
 */
export async function revealMailboxPassword(actor: Actor, id: string) {
  const m = await one<{ email: string; credential_id: string | null }>(`SELECT email, credential_id FROM mailboxes WHERE id=$1 AND org_id=$2`, [id, actor.orgId]);
  if (!m) throw notFound('Mailbox');
  if (!m.credential_id) throw badRequest('No password is stored for this mailbox');
  const password = await reveal(getPool(), m.credential_id);
  await audit(actor, 'mailbox.reveal_password', { type: 'mailbox', id }, { email: m.email });
  return { password };
}

// ---------------- Registration of existing mailboxes (manual provider / import) ----------------

export type RegisterInput = {
  email: string; providerId: string; firstName?: string | null; lastName?: string | null; externalId?: string | null;
  smtpHost?: string | null; smtpPort?: number | null; smtpSecurity?: 'ssl' | 'starttls' | 'none' | null; smtpUsername?: string | null;
  smtpPassword?: string | null; imapHost?: string | null; imapPort?: number | null; dailyLimit?: number | null;
};

async function loadProviderForOrg(db: Db, orgId: string, providerId: string) {
  const p = await one(`SELECT * FROM providers WHERE id=$1 AND org_id=$2`, [providerId, orgId], db);
  if (!p) throw badRequest('Unknown provider');
  if (!p.enabled) throw badRequest(`Provider "${p.name}" is disabled`);
  return p;
}

/**
 * Inserts a mailbox record for a mailbox that already exists at its provider. Never creates anything remotely.
 * Returns null if the address is already in the inventory (duplicate).
 */
async function insertExisting(db: Db, orgId: string, provider: any, domain: any, input: RegisterInput, email: string, localPart: string) {
  const host = input.smtpHost || provider.smtp_host;
  const port = input.smtpPort || provider.smtp_port;
  const security = input.smtpSecurity || provider.smtp_security;
  const problems = validateSmtpEndpoint(host, port, security);
  if (problems.length) throw badRequest(problems.join('; '));
  if (!input.smtpPassword) throw badRequest('SMTP password is required to register an existing mailbox');
  const ins = await one(
    `INSERT INTO mailboxes (org_id, domain_id, provider_id, email, local_part, first_name, last_name, external_id,
       smtp_host, smtp_port, smtp_security, smtp_username, imap_host, imap_port, daily_limit, status)
     VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9,$10,$11,$12,$13,$14,$15,'pending')
     ON CONFLICT (org_id, email) DO NOTHING RETURNING id`,
    [orgId, domain.id, provider.id, email, localPart, input.firstName ?? null, input.lastName ?? null, input.externalId ?? null,
      host, port, security, input.smtpUsername || email, input.imapHost || provider.imap_host, input.imapPort || provider.imap_port,
      input.dailyLimit ?? provider.default_daily_limit],
    db,
  );
  if (!ins) return null;
  const credId = await storeSecret(db, orgId, 'smtp_password', input.smtpPassword);
  await q(`UPDATE mailboxes SET credential_id=$2 WHERE id=$1`, [ins.id, credId], db);
  return ins.id as string;
}

async function capacityLeft(db: Db, domain: any) {
  const { n } = (await one(`SELECT count(*)::int AS n FROM mailboxes WHERE domain_id=$1 AND status <> 'disabled'`, [domain.id], db))!;
  return domain.mailbox_capacity - n;
}

export async function registerMailbox(actor: Actor, input: RegisterInput) {
  const v = validateMailboxAddress(input.email);
  if (!v.ok) throw badRequest(v.error);
  return withTx(async (db) => {
    const provider = await loadProviderForOrg(db, actor.orgId, input.providerId);
    const domain = await one(`SELECT * FROM domains WHERE org_id=$1 AND name=$2 FOR UPDATE`, [actor.orgId, v.domain], db);
    if (!domain) throw badRequest(`Domain ${v.domain} is not in the inventory. Add it first.`);
    if (domain.status === 'suspended') throw badRequest('Domain is suspended');
    if ((await capacityLeft(db, domain)) < 1) throw conflict(`Domain ${v.domain} is at its mailbox capacity (${domain.mailbox_capacity})`);
    const id = await insertExisting(db, actor.orgId, provider, domain, input, v.email, v.localPart);
    if (!id) throw conflict(`Mailbox ${v.email} already exists`);
    await audit(actor, 'mailbox.register', { type: 'mailbox', id }, { email: v.email, provider: provider.name }, db);
    return getMailbox(actor.orgId, id, db);
  });
}

const ALIASES: Record<string, string[]> = {
  email: ['email', 'email_address', 'mailbox', 'address', 'email_account', 'from_email'],
  smtpPassword: ['smtp_password', 'password', 'pass', 'smtp_pass'],
  smtpHost: ['smtp_host', 'smtp_server', 'smtp_hostname'],
  smtpPort: ['smtp_port'],
  smtpSecurity: ['smtp_security', 'smtp_encryption', 'encryption', 'security'],
  smtpUsername: ['smtp_username', 'smtp_user', 'username', 'user_name', 'login', 'smtp_login'],
  imapHost: ['imap_host', 'imap_server'],
  imapPort: ['imap_port'],
  firstName: ['first_name', 'firstname'],
  lastName: ['last_name', 'lastname'],
  fullName: ['from_name', 'full_name', 'name'],
  imapPassword: ['imap_password'],
  dailyLimit: ['daily_limit', 'daily_sending_limit'],
  externalId: ['external_id', 'mailbox_id', 'id'],
};
const pickCol = (r: Record<string, string>, key: string) => ALIASES[key].map((a) => r[a]).find((v) => v !== undefined && v !== '');

function normSecurity(v?: string) {
  if (!v) return null;
  const s = v.toLowerCase();
  if (['ssl', 'tls', 'implicit', 'smtps'].includes(s)) return 'ssl' as const;
  if (['starttls', 'start_tls'].includes(s)) return 'starttls' as const;
  if (['none', 'plain'].includes(s)) return 'none' as const;
  return undefined;
}

/**
 * Imports mailboxes that already exist at a provider, with their credentials. Passwords are encrypted
 * row by row; the CSV text itself is never stored or logged.
 */
/** Which of our fields each CSV header maps to; unknown headers are listed so a wrong export is obvious before import. */
/**
 * Sending-tool layouts (Instantly, Smartlead), e.g. the ready-to-import files Maildoso produces. Their daily-limit
 * column is the tool's own campaign setting, so it is ignored: our provider limit and warm-up ramp govern sending.
 */
export function detectToolLayout(norm: string[]): 'instantly' | 'smartlead' | null {
  if (['smtp_username', 'smtp_password', 'imap_password', 'warmup_enabled'].every((h) => norm.includes(h))) return 'instantly';
  if (['from_email', 'user_name', 'password', 'max_email_per_day'].every((h) => norm.includes(h))) return 'smartlead';
  return null;
}

export function csvColumnMapping(headers: string[]) {
  const norm = headers.map((c) => c.trim().toLowerCase().replace(/[\s-]+/g, '_'));
  const layout = detectToolLayout(norm);
  const mapped: Record<string, string> = {};
  for (const [field, aliases] of Object.entries(ALIASES)) {
    if (layout && field === 'dailyLimit') continue;
    const hit = aliases.find((a) => norm.includes(a));
    if (hit) mapped[field] = hit;
  }
  const used = new Set(Object.values(mapped));
  return { layout, mapped, ignored: norm.filter((h) => !used.has(h)), missingRequired: ['email', 'smtpPassword'].filter((f) => !mapped[f]) };
}

class DryRunRollback extends Error {}

export async function importMailboxesCsv(actor: Actor, csvText: string, opts: { providerId: string; createMissingDomains?: boolean; dryRun?: boolean }) {
  let records: Record<string, string>[];
  try {
    records = parse(csvText, { columns: (h: string[]) => h.map((c) => c.trim().toLowerCase().replace(/[\s-]+/g, '_')), skip_empty_lines: true, trim: true, bom: true });
  } catch (e) {
    throw badRequest(`CSV could not be parsed: ${(e as Error).message}`);
  }
  if (records.length > 5000) throw badRequest('At most 5000 mailboxes per import');
  const columns = csvColumnMapping(records.length ? Object.keys(records[0]) : []);
  const results: ImportRowResult[] = [];
  const createdIds: string[] = [];
  const seen = new Set<string>();
  await withTx(async (db) => {
    const provider = await loadProviderForOrg(db, actor.orgId, opts.providerId);
    const domainCache = new Map<string, any>();
    for (const [i, r] of records.entries()) {
      const row = i + 2;
      const raw = pickCol(r, 'email') ?? '';
      const v = validateMailboxAddress(raw);
      if (!v.ok) { results.push({ row, value: raw, result: 'invalid', message: v.error }); continue; }
      if (seen.has(v.email)) { results.push({ row, value: v.email, result: 'duplicate', message: 'Duplicate within this file' }); continue; }
      seen.add(v.email);
      let domain = domainCache.get(v.domain);
      if (!domain) {
        domain = await one(`SELECT * FROM domains WHERE org_id=$1 AND name=$2 FOR UPDATE`, [actor.orgId, v.domain], db);
        if (!domain && opts.createMissingDomains) {
          const dv = validateDomain(v.domain);
          if (dv.ok) {
            domain = await one(`INSERT INTO domains (org_id, name, provider_id, mailbox_capacity) VALUES ($1,$2,$3,$4) RETURNING *`,
              [actor.orgId, dv.domain, provider.id, provider.max_mailboxes_per_domain], db);
          }
        }
        if (domain) domainCache.set(v.domain, domain);
      }
      if (!domain) { results.push({ row, value: v.email, result: 'invalid', message: `Domain ${v.domain} is not in the inventory` }); continue; }
      if (domain.status === 'suspended') { results.push({ row, value: v.email, result: 'invalid', message: 'Domain is suspended' }); continue; }
      // Exports often give only the port (Maildoso's API does); infer the mode from the well-known ports.
      const portForSec = pickCol(r, 'smtpPort');
      const secRaw = pickCol(r, 'smtpSecurity');
      const sec = secRaw ? normSecurity(secRaw) : portForSec === '465' ? 'ssl' : portForSec === '587' || portForSec === '25' ? 'starttls' : null;
      if (sec === undefined) { results.push({ row, value: v.email, result: 'invalid', message: 'smtp_security must be ssl, starttls or none' }); continue; }
      const portRaw = pickCol(r, 'smtpPort');
      const imapPortRaw = pickCol(r, 'imapPort');
      const limitRaw = columns.layout ? undefined : pickCol(r, 'dailyLimit');
      // One login per mailbox: a separate IMAP password would be lost, so such a row is refused instead.
      const imapPw = pickCol(r, 'imapPassword');
      if (imapPw && imapPw !== pickCol(r, 'smtpPassword')) { results.push({ row, value: v.email, result: 'invalid', message: 'IMAP password differs from the SMTP password; separate IMAP logins are not supported' }); continue; }
      let firstName = pickCol(r, 'firstName'), lastName = pickCol(r, 'lastName');
      const full = pickCol(r, 'fullName');
      if (!firstName && !lastName && full) { const parts = full.trim().split(/\s+/); firstName = parts[0]; lastName = parts.slice(1).join(' ') || undefined; }
      const input: RegisterInput = {
        email: v.email, providerId: provider.id, firstName, lastName,
        externalId: pickCol(r, 'externalId'), smtpHost: pickCol(r, 'smtpHost'), smtpPort: portRaw ? Number(portRaw) : null,
        smtpSecurity: sec, smtpUsername: pickCol(r, 'smtpUsername'), smtpPassword: pickCol(r, 'smtpPassword'),
        imapHost: pickCol(r, 'imapHost'), imapPort: imapPortRaw ? Number(imapPortRaw) : null, dailyLimit: limitRaw ? Number(limitRaw) : null,
      };
      if (input.dailyLimit != null && (!Number.isInteger(input.dailyLimit) || input.dailyLimit < 0)) { results.push({ row, value: v.email, result: 'invalid', message: 'daily_limit must be a non-negative integer' }); continue; }
      const existing = await one(`SELECT id FROM mailboxes WHERE org_id=$1 AND email=$2`, [actor.orgId, v.email], db);
      if (existing) { results.push({ row, value: v.email, result: 'duplicate', message: 'Already in inventory' }); continue; }
      if ((await capacityLeft(db, domain)) < 1) { results.push({ row, value: v.email, result: 'invalid', message: `Domain at capacity (${domain.mailbox_capacity})` }); continue; }
      try {
        // Savepoint so one bad row does not abort the whole import transaction.
        await q('SAVEPOINT row_sp', [], db);
        const id = await insertExisting(db, actor.orgId, provider, domain, input, v.email, v.localPart);
        await q('RELEASE SAVEPOINT row_sp', [], db);
        if (id) { createdIds.push(id); results.push({ row, value: v.email, result: 'created', id }); }
        else results.push({ row, value: v.email, result: 'duplicate', message: 'Already in inventory' });
      } catch (e) {
        await q('ROLLBACK TO SAVEPOINT row_sp', [], db);
        results.push({ row, value: v.email, result: 'invalid', message: (e as Error).message });
      }
    }
    // Dry run: everything above ran for real inside the transaction (same validation, capacity and duplicate
    // checks), then it is rolled back, so nothing is written and no secret is stored.
    if (opts.dryRun) throw new DryRunRollback();
    await audit(actor, 'mailbox.import_csv', { type: 'mailbox' }, { provider: provider.name, ...summarize(results) }, db);
  }).catch((e) => { if (!(e instanceof DryRunRollback)) throw e; });
  return { dryRun: !!opts.dryRun, columns, summary: summarize(results), results, createdIds: opts.dryRun ? [] : createdIds };
}

export async function updateMailbox(actor: Actor, id: string, patch: {
  firstName?: string | null; lastName?: string | null; dailyLimit?: number; smtpHost?: string; smtpPort?: number;
  smtpSecurity?: 'ssl' | 'starttls' | 'none'; smtpUsername?: string; imapHost?: string | null; imapPort?: number | null; externalId?: string | null;
}) {
  return withTx(async (db) => {
    const cur = await one(`SELECT * FROM mailboxes WHERE id=$1 AND org_id=$2 FOR UPDATE`, [id, actor.orgId], db);
    if (!cur) throw notFound('Mailbox');
    const host = patch.smtpHost ?? cur.smtp_host, port = patch.smtpPort ?? cur.smtp_port, sec = patch.smtpSecurity ?? cur.smtp_security;
    if (patch.smtpHost || patch.smtpPort || patch.smtpSecurity) {
      const problems = validateSmtpEndpoint(host, port, sec);
      if (problems.length) throw badRequest(problems.join('; '));
    }
    const smtpChanged = host !== cur.smtp_host || port !== cur.smtp_port || sec !== cur.smtp_security || (patch.smtpUsername && patch.smtpUsername !== cur.smtp_username);
    await q(
      `UPDATE mailboxes SET first_name=COALESCE($3, first_name), last_name=COALESCE($4, last_name), daily_limit=COALESCE($5, daily_limit),
         smtp_host=$6, smtp_port=$7, smtp_security=$8, smtp_username=COALESCE($9, smtp_username),
         imap_host=COALESCE($10, imap_host), imap_port=COALESCE($11, imap_port), external_id=COALESCE($12, external_id),
         auth_status = CASE WHEN $13::boolean THEN 'unknown'::auth_state ELSE auth_status END, updated_at=now()
       WHERE id=$1 AND org_id=$2`,
      [id, actor.orgId, patch.firstName ?? null, patch.lastName ?? null, patch.dailyLimit ?? null, host, port, sec,
        patch.smtpUsername ?? null, patch.imapHost ?? null, patch.imapPort ?? null, patch.externalId ?? null, smtpChanged],
      db,
    );
    // Our own mail server enforces the limit itself; if it cannot be told, the change is not saved.
    if (patch.dailyLimit !== undefined && patch.dailyLimit !== cur.daily_limit) await pushDailyLimits(actor.orgId, [id], { strict: true, db });
    await audit(actor, 'mailbox.update', { type: 'mailbox', id }, { ...patch }, db);
    return getMailbox(actor.orgId, id, db);
  });
}

/** Credential rotation: replace the stored SMTP password. Old ciphertext is overwritten, never kept. */
export async function setMailboxPassword(actor: Actor, id: string, password: string) {
  if (!password || password.length < 8) throw badRequest('Password must be at least 8 characters');
  await withTx(async (db) => {
    const m = await one(`SELECT id, credential_id FROM mailboxes WHERE id=$1 AND org_id=$2 FOR UPDATE`, [id, actor.orgId], db);
    if (!m) throw notFound('Mailbox');
    if (m.credential_id) await replaceSecret(db, m.credential_id, password);
    else {
      const cred = await storeSecret(db, actor.orgId, 'smtp_password', password);
      await q(`UPDATE mailboxes SET credential_id=$2 WHERE id=$1`, [id, cred], db);
    }
    await q(`UPDATE mailboxes SET auth_status='unknown', updated_at=now() WHERE id=$1`, [id], db);
    await audit(actor, 'mailbox.credential_rotate', { type: 'mailbox', id }, {}, db);
  });
}

export type SafeAction = 'pause' | 'resume' | 'disable';

/** Pause/resume/disable only change our inventory and sending gate. They never delete anything at the provider. */
export async function applyStatusAction(actor: Actor, ids: string[], action: SafeAction, reason?: string) {
  if (!ids.length) throw badRequest('No mailboxes selected');
  if (ids.length > 1000) throw badRequest('At most 1000 mailboxes per bulk action');
  let sql: string;
  if (action === 'pause') sql = `UPDATE mailboxes SET status='paused', sending_status='paused', paused_reason=$3, updated_at=now() WHERE org_id=$1 AND id = ANY($2) AND status NOT IN ('disabled') RETURNING id`;
  else if (action === 'disable') sql = `UPDATE mailboxes SET status='disabled', sending_status='disabled', paused_reason=$3, updated_at=now() WHERE org_id=$1 AND id = ANY($2) RETURNING id`;
  else sql = `UPDATE mailboxes SET status = CASE WHEN auth_status='ok' THEN 'active'::mailbox_status ELSE 'pending'::mailbox_status END,
                sending_status = CASE WHEN auth_status='ok' THEN 'enabled'::sending_state ELSE 'not_ready'::sending_state END,
                paused_reason=NULL, updated_at=now() WHERE org_id=$1 AND id = ANY($2) AND status IN ('paused','disabled') RETURNING id`;
  const rows = await q(sql, action === 'resume' ? [actor.orgId, ids] : [actor.orgId, ids, reason ?? null]);
  await audit(actor, `mailbox.${action}`, { type: 'mailbox' }, { requested: ids.length, affected: rows.length, reason });
  return { affected: rows.length, ids: rows.map((r) => r.id) };
}

export async function exportMailboxesCsv(orgId: string, f: Partial<MailboxFilters> & { ids?: string[] }) {
  const w = filterWhere(orgId, f);
  if (f.ids?.length) w.add('m.id = ANY(?)', f.ids);
  const rows = await q(`SELECT ${PUBLIC_COLS} ${FROM} ${w.sql} ORDER BY d.name, m.email`, w.params);
  const columns = ['email', 'domain_name', 'provider_name', 'provider_kind', 'external_id', 'smtp_host', 'smtp_port', 'smtp_security', 'smtp_username',
    'imap_host', 'imap_port', 'status', 'auth_status', 'sending_status', 'daily_limit', 'sent_today', 'last_success_test_at', 'last_error', 'created_at', 'forward_to', 'imap_status'];
  // Credentials are deliberately not exported. Pushing credentials to a sequencer is a separate, audited M2 feature.
  return stringify(rows.map((r) => ({ ...r, last_success_test_at: r.last_success_test_at?.toISOString?.() ?? '', created_at: r.created_at?.toISOString?.() ?? '' })), { header: true, columns });
}

// ---------------- SMTP tests ----------------

async function loadForTest(db: Db, orgId: string, id: string) {
  const m = await one(`SELECT m.*, p.connect_timeout_ms, p.auth_timeout_ms FROM mailboxes m JOIN providers p ON p.id=m.provider_id WHERE m.id=$1 AND m.org_id=$2`, [id, orgId], db);
  if (!m) throw notFound('Mailbox');
  return m;
}

export async function recordProbe(db: Db, mailboxId: string, kind: 'connect' | 'auth' | 'send', r: ProbeResult, recipient: string | null = null) {
  await q(
    `INSERT INTO smtp_tests (mailbox_id, kind, connected, tls, tls_detail, auth, message_accepted, recipient, smtp_response, error, stage_failed, duration_ms)
     VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9,$10,$11,$12)`,
    [mailboxId, kind, r.connected, r.tls, r.tlsDetail, r.auth, r.messageAccepted, recipient, r.smtpResponse?.slice(0, 2000) ?? null, r.error?.slice(0, 2000) ?? null, r.stageFailed, r.durationMs],
    db,
  );
}

export type ProbeOverrides = { allowInvalidCerts?: boolean };
let probeOverrides: ProbeOverrides = {};
/** Test hook (self-signed certificates in the local SMTP test server). */
export function _setProbeOverrides(o: ProbeOverrides) { probeOverrides = o; }

export async function runAuthProbe(m: any, password: string, send?: { to: string }) {
  return probeSmtp({
    host: m.smtp_host, port: m.smtp_port, security: m.smtp_security, username: m.smtp_username || m.email, password,
    ehloName: config.SMTP_PROBE_EHLO_NAME,
    connectTimeoutMs: Math.min(m.connect_timeout_ms ?? config.SMTP_CONNECT_TIMEOUT_MS, 60000),
    authTimeoutMs: Math.min(m.auth_timeout_ms ?? config.SMTP_AUTH_TIMEOUT_MS, 60000),
    allowInvalidCerts: probeOverrides.allowInvalidCerts ?? (config.SMTP_PROBE_ALLOW_INVALID_CERTS && !config.isProd),
    send: send && {
      from: m.email, to: send.to, subject: 'Infrastructure connectivity test',
      text: `This is an internal infrastructure test sent from ${m.email} to an authorized test recipient.\nSMTP acceptance of this message does not prove delivery or inbox placement.`,
    },
  });
}

/** Test hook: replace the IMAP sign-in check (null = the real one). */
let imapProber: ((input: ImapProbeInput) => Promise<ImapProbeResult>) | null = null;
export function _setImapProber(f: typeof imapProber) { imapProber = f; }

/**
 * IMAP sign-in check for a mailbox row loaded with its mail server's timeouts. Signs in and out; reads no mail.
 * null = the mailbox has no IMAP host or port. Never throws: any error becomes a failed result.
 */
export async function runImapProbe(m: any, password: string): Promise<ImapProbeResult | null> {
  if (!m.imap_host || !m.imap_port) return null;
  const started = Date.now();
  try {
    return await (imapProber ?? probeImap)({
      host: m.imap_host, port: m.imap_port, username: m.smtp_username || m.email, password,
      connectTimeoutMs: Math.min(m.connect_timeout_ms ?? config.SMTP_CONNECT_TIMEOUT_MS, 60000),
      authTimeoutMs: Math.min(m.auth_timeout_ms ?? config.SMTP_AUTH_TIMEOUT_MS, 60000),
      requireTls: config.isProd,
      allowInvalidCerts: probeOverrides.allowInvalidCerts ?? (config.SMTP_PROBE_ALLOW_INVALID_CERTS && !config.isProd),
    });
  } catch (e) {
    // The password must never reach an error text, whatever threw.
    const msg = String((e as Error)?.message ?? e).split(password).join('***').slice(0, 500);
    return { connected: false, tls: isImplicitTlsPort(m.imap_port) ? 'implicit' : 'none', auth: 'not_attempted', stageFailed: 'connect', error: msg, durationMs: Date.now() - started };
  }
}

/**
 * Stores the IMAP check on the mailbox. Information only: status, sending_status, auth_status and last_error are
 * not touched. No IMAP endpoint (null) = status unknown, and the time of the last real check is kept.
 */
export async function recordImapProbe(db: Db, mailboxId: string, r: ImapProbeResult | null) {
  if (!r) {
    await q(`UPDATE mailboxes SET imap_status='unknown', last_imap_error=NULL WHERE id=$1 AND imap_status <> 'unknown'`, [mailboxId], db);
    return;
  }
  const ok = r.auth === 'ok' && !r.stageFailed;
  await q(`UPDATE mailboxes SET imap_status=$2::auth_state, last_imap_test_at=now(), last_imap_error=$3 WHERE id=$1`,
    [mailboxId, ok ? 'ok' : 'failed', ok ? null : (r.error ?? 'IMAP sign-in failed').slice(0, 2000)], db);
}

/**
 * Connection + TLS + authentication test for one mailbox. Updates auth_status and health fields.
 * The IMAP sign-in is checked too and returned as `imap`; it is information only.
 * Paused/disabled mailboxes keep their status; only their auth data is refreshed.
 */
export async function testMailbox(actor: Actor, id: string, opts: { sendTo?: string } = {}) {
  const db = getPool();
  const m = await loadForTest(db, actor.orgId, id);
  if (opts.sendTo) {
    const to = opts.sendTo.trim().toLowerCase();
    if (!config.authorizedTestRecipients.includes(to)) throw forbidden('Recipient is not on AUTHORIZED_TEST_RECIPIENTS');
  }
  const problems = validateSmtpEndpoint(m.smtp_host, m.smtp_port, m.smtp_security);
  if (problems.length) throw badRequest(problems.join('; '));
  if (!m.credential_id) throw badRequest('Mailbox has no stored credential');
  const password = await reveal(db, m.credential_id);
  const r = await runAuthProbe(m, password, opts.sendTo ? { to: opts.sendTo.trim().toLowerCase() } : undefined);
  const imap = await runImapProbe(m, password);
  const kind = opts.sendTo ? 'send' : 'auth';
  await withTx(async (tx) => {
    await recordProbe(tx, id, kind, r, opts.sendTo ?? null);
    const ok = r.auth === 'ok';
    await q(
      `UPDATE mailboxes SET last_test_at=now(),
         auth_status = $2::auth_state,
         last_success_test_at = CASE WHEN $3::boolean THEN now() ELSE last_success_test_at END,
         last_error = CASE WHEN $3::boolean THEN NULL ELSE $4 END,
         -- A passing test never promotes a mailbox (promotion needs the full verify pipeline incl. DNS);
         -- a failing test demotes an active mailbox to warning and closes its sending gate.
         status = CASE WHEN NOT $3::boolean AND status = 'active' THEN 'warning'::mailbox_status ELSE status END,
         sending_status = CASE WHEN NOT $3::boolean AND sending_status = 'enabled' THEN 'not_ready'::sending_state ELSE sending_status END,
         updated_at=now()
       WHERE id=$1`,
      [id, r.auth === 'ok' ? 'ok' : r.auth === 'not_attempted' ? 'unknown' : 'failed', ok, r.error],
      tx,
    );
    await recordImapProbe(tx, id, imap);
    if (opts.sendTo) await audit(actor, 'mailbox.test_send', { type: 'mailbox', id }, { recipient: opts.sendTo, accepted: r.messageAccepted }, tx);
  });
  return { ...r, imap };
}

// ---------------- Forwarding ----------------

const FORWARD_EMAIL = /^[a-z0-9._%+-]+@[a-z0-9-]+(\.[a-z0-9-]+)+$/;

/** null / empty = turn forwarding off; otherwise the trimmed, lower-cased address. Throws 400 on anything else. */
function normalizeForwardTo(v: string | null | undefined): string | null {
  if (v == null) return null;
  const s = String(v).trim().toLowerCase();
  if (!s) return null;
  if (s.length > 254 || !FORWARD_EMAIL.test(s) || s.includes('..')) throw badRequest('Enter a valid email address to forward to.');
  return s;
}

type AdapterCache = Map<string, ProviderAdapter>;

/**
 * One mailbox: checks, then the mail server (strict), then our own row. If the mail server cannot be written,
 * nothing is saved, so the panel never shows a forwarding address the mail server does not apply.
 */
async function applyForwarding(actor: Actor, id: string, target: string | null, adapters: AdapterCache) {
  const db = getPool();
  const m = await one<{ id: string; email: string; provider_id: string }>(`SELECT id, email, provider_id FROM mailboxes WHERE id=$1 AND org_id=$2`, [id, actor.orgId], db);
  if (!m) throw notFound('Mailbox');
  if (target && target === m.email.toLowerCase()) throw badRequest('A mailbox cannot forward to its own address.');
  if (target) {
    const chained = await one(`SELECT 1 FROM mailboxes WHERE org_id=$1 AND lower(email)=$2 AND forward_to IS NOT NULL`, [actor.orgId, target], db);
    if (chained) throw badRequest('That mailbox forwards its own mail. Choose an address that does not forward.');
  }
  let adapter = adapters.get(m.provider_id);
  if (!adapter) {
    const provider = await one<ProviderRow>(`SELECT * FROM providers WHERE id=$1`, [m.provider_id], db);
    adapter = adapterFor(provider!, db);
    adapters.set(m.provider_id, adapter);
  }
  if (!adapter.setMailboxForward) throw badRequest('Forwarding is not available for this mailbox.');
  await adapter.setMailboxForward(m.email, target);
  await q(`UPDATE mailboxes SET forward_to=$2, updated_at=now() WHERE id=$1`, [id, target], db);
  await audit(actor, target ? 'mailbox.forwarding_set' : 'mailbox.forwarding_cleared', { type: 'mailbox', id }, target ? { forwardTo: target } : {}, db);
  return m;
}

const closeAdapters = async (adapters: AdapterCache) => { for (const a of adapters.values()) await a.close?.().catch(() => undefined); };

/** Forward a copy of every incoming message of this mailbox to one address, or stop (null). The mailbox keeps its copy. */
export async function setMailboxForwarding(actor: Actor, id: string, forwardTo: string | null) {
  const target = normalizeForwardTo(forwardTo);
  const adapters: AdapterCache = new Map();
  try { await applyForwarding(actor, id, target, adapters); } finally { await closeAdapters(adapters); }
  return getMailbox(actor.orgId, id);
}

/** The same for many mailboxes. Each one is handled on its own: a failure is reported and the rest carry on. */
export async function setMailboxesForwarding(actor: Actor, ids: string[], forwardTo: string | null) {
  const target = normalizeForwardTo(forwardTo);
  const unique = [...new Set(ids)];
  const emails = new Map((await q<{ id: string; email: string }>(`SELECT id, email FROM mailboxes WHERE org_id=$1 AND id = ANY($2::uuid[])`, [actor.orgId, unique])).map((r) => [r.id, r.email]));
  const adapters: AdapterCache = new Map();
  let updated = 0;
  const failed: Array<{ id: string; email: string; error: string }> = [];
  try {
    for (const id of unique) {
      try { await applyForwarding(actor, id, target, adapters); updated++; }
      catch (e) { failed.push({ id, email: emails.get(id) ?? '', error: (e as Error).message }); }
    }
  } finally { await closeAdapters(adapters); }
  return { updated, failed };
}
