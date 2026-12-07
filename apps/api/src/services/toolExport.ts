import { stringify } from 'csv-stringify/sync';
import { getPool, one, q, withTx } from '../db/pool.js';
import { badRequest, notFound } from '../lib/errors.js';
import { defaultToolFactory, scrub, type ToolFactory } from '../lib/sendingTools.js';
import { replaceSecret, reveal, storeSecret } from '../lib/vault.js';
import { audit, systemActor, type Actor } from './audit.js';

/**
 * Getting mailboxes into Instantly / Smartlead.
 *
 *  - PUSH (with passwords): server to server through the tool's API, using the org's API key from the vault.
 *    Passwords are decrypted only in memory for the request body; they never appear in a file, a log, an error or a response.
 *    Only mailboxes whose login we verified (auth_status = ok) and that have names are sent. A mailbox already pushed to the
 *    same tool account is skipped, and the tool's own duplicate check is respected. Warm-up in the tool is not switched on.
 *  - CSV (without passwords): the tool's column layout with the password columns left empty, per the MVP rule that
 *    passwords never appear in CSV exports.
 */

let factory: ToolFactory = defaultToolFactory;
export function _setToolFactory(f: ToolFactory | null) { factory = f ?? defaultToolFactory; }

export const TOOL_KINDS = { instantly: 'Instantly', smartlead: 'Smartlead' } as const;
export type ToolKind = keyof typeof TOOL_KINDS;

export async function listToolAccounts(orgId: string) {
  return q(`SELECT t.id, t.kind, t.name, t.last_verified_at, t.last_verify_ok, t.last_verify_message, t.created_at,
              (SELECT count(DISTINCT p.mailbox_id) FROM tool_pushes p WHERE p.tool_account_id=t.id AND p.status IN ('pushed','exists'))::int AS mailboxes
            FROM tool_accounts t WHERE t.org_id=$1 ORDER BY t.created_at`, [orgId]);
}

export async function createToolAccount(actor: Actor, input: { kind: ToolKind; name: string; apiKey: string }) {
  if (!(input.kind in TOOL_KINDS)) throw badRequest('Unknown tool');
  if (input.apiKey.trim().length < 10) throw badRequest('That does not look like an API key');
  return withTx(async (db) => {
    const cred = await storeSecret(db, actor.orgId, 'tool_api_key', input.apiKey.trim());
    const a = await one(`INSERT INTO tool_accounts (org_id, kind, name, credential_id) VALUES ($1,$2,$3,$4) RETURNING id`, [actor.orgId, input.kind, input.name, cred], db);
    await audit(actor, 'tool_account.create', { type: 'tool_account', id: a!.id }, { kind: input.kind, name: input.name }, db);
    return a!;
  });
}

export async function setToolAccountKey(actor: Actor, id: string, apiKey: string) {
  const a = await one(`SELECT credential_id FROM tool_accounts WHERE id=$1 AND org_id=$2`, [id, actor.orgId]);
  if (!a) throw notFound('Tool account');
  await replaceSecret(getPool(), a.credential_id, apiKey.trim());
  await audit(actor, 'tool_account.key_rotate', { type: 'tool_account', id });
}

export async function deleteToolAccount(actor: Actor, id: string) {
  const a = await one(`DELETE FROM tool_accounts WHERE id=$1 AND org_id=$2 RETURNING credential_id`, [id, actor.orgId]);
  if (!a) throw notFound('Tool account');
  await q(`DELETE FROM credentials WHERE id=$1`, [a.credential_id]);
  await audit(actor, 'tool_account.delete', { type: 'tool_account', id });
}

async function clientFor(orgId: string, id: string) {
  const a = await one(`SELECT * FROM tool_accounts WHERE id=$1 AND org_id=$2`, [id, orgId]);
  if (!a) throw notFound('Tool account');
  const key = await reveal(getPool(), a.credential_id);
  return { account: a, key, client: factory(a.kind, key) };
}

export async function verifyToolAccount(actor: Actor, id: string) {
  const { client, key } = await clientFor(actor.orgId, id);
  try {
    const status = await client.verify();
    await q(`UPDATE tool_accounts SET last_verified_at=now(), last_verify_ok=true, last_verify_message=$2 WHERE id=$1`, [id, status]);
    return { ok: true, status };
  } catch (e) {
    const msg = scrub((e as Error).message, [key]);
    await q(`UPDATE tool_accounts SET last_verified_at=now(), last_verify_ok=false, last_verify_message=$2 WHERE id=$1`, [id, msg]);
    return { ok: false, error: msg };
  }
}

const MB_SELECT = `SELECT m.id, m.email, m.first_name, m.last_name, m.status, m.auth_status, m.credential_id, m.daily_limit,
    COALESCE(m.smtp_host, p.smtp_host) AS smtp_host, COALESCE(m.smtp_port, p.smtp_port) AS smtp_port,
    COALESCE(m.imap_host, p.imap_host) AS imap_host, COALESCE(m.imap_port, p.imap_port) AS imap_port, m.smtp_username
  FROM mailboxes m JOIN providers p ON p.id=m.provider_id`;

/** Why a mailbox can't be sent to a tool, or null when it can. */
export function pushBlocker(m: any): string | null {
  if (!m.credential_id) return 'no stored password';
  if (['disabled', 'failed'].includes(m.status)) return `mailbox is ${m.status}`;
  if (m.auth_status !== 'ok') return 'login not verified: run a login test first';
  if (!m.first_name || !m.last_name) return 'first and last name are required by the tool';
  if (!m.smtp_host || !m.smtp_port) return 'missing SMTP host/port';
  if (!m.imap_host || !m.imap_port) return 'missing IMAP host/port';
  return null;
}

export async function pushPreview(orgId: string, input: { toolAccountId: string; mailboxIds?: string[]; providerId?: string; force?: boolean }) {
  const acc = await one(`SELECT id, kind, name FROM tool_accounts WHERE id=$1 AND org_id=$2`, [input.toolAccountId, orgId]);
  if (!acc) throw notFound('Tool account');
  const rows = await selectMailboxes(orgId, input);
  const done = new Set((await q(`SELECT DISTINCT mailbox_id FROM tool_pushes WHERE tool_account_id=$1 AND status IN ('pushed','exists')`, [acc.id])).map((r) => r.mailbox_id));
  const items = rows.map((m) => {
    const blocker = pushBlocker(m);
    return { id: m.id, email: m.email, state: blocker ? 'blocked' : done.has(m.id) && !input.force ? 'already' : 'ready', reason: blocker ?? (done.has(m.id) && !input.force ? `already sent to ${acc.name}` : null) };
  });
  const count = (s: string) => items.filter((i) => i.state === s).length;
  return { account: acc, summary: { total: items.length, ready: count('ready'), already: count('already'), blocked: count('blocked') }, items };
}

async function selectMailboxes(orgId: string, input: { mailboxIds?: string[]; providerId?: string }) {
  if (!input.mailboxIds?.length && !input.providerId) throw badRequest('Choose mailboxes or a provider');
  const params: unknown[] = [orgId];
  let where = 'WHERE m.org_id=$1';
  if (input.mailboxIds?.length) { params.push(input.mailboxIds); where += ` AND m.id = ANY($${params.length}::uuid[])`; }
  if (input.providerId) { params.push(input.providerId); where += ` AND m.provider_id=$${params.length}`; }
  return q(`${MB_SELECT} ${where} ORDER BY m.email LIMIT 5000`, params);
}

/** Create a run with one row per ready mailbox; the worker (or inline for small runs) does the pushing. */
export async function startPush(actor: Actor, input: { toolAccountId: string; mailboxIds?: string[]; providerId?: string; force?: boolean }) {
  const prev = await pushPreview(actor.orgId, input);
  const ready = prev.items.filter((i) => i.state === 'ready');
  if (!ready.length) throw badRequest(prev.summary.total ? 'None of these mailboxes can be sent: see the reasons in the preview' : 'No mailboxes match');
  return withTx(async (db) => {
    const run = await one(`INSERT INTO tool_push_runs (org_id, tool_account_id, total, skipped, started_by) VALUES ($1,$2,$3,$4,$5) RETURNING id`,
      [actor.orgId, input.toolAccountId, ready.length, prev.summary.total - ready.length, actor.label], db);
    await q(`INSERT INTO tool_pushes (run_id, tool_account_id, mailbox_id) SELECT $1, $2, unnest($3::uuid[])`, [run!.id, input.toolAccountId, ready.map((r) => r.id)], db);
    await audit(actor, 'tool_push.start', { type: 'tool_account', id: input.toolAccountId }, { run: run!.id, mailboxes: ready.length, skipped: prev.summary.total - ready.length }, db);
    return { runId: run!.id as string, queued: ready.length, skipped: prev.summary.total - ready.length };
  });
}

const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));

/** Process a run. Safe to call again after a crash: only 'pending' rows are pushed. */
export async function runPush(runId: string, opts: { spacingMs?: number } = {}) {
  const run = await one(`UPDATE tool_push_runs SET status='running' WHERE id=$1 AND status IN ('queued','running') RETURNING *`, [runId]);
  if (!run) return { skipped: 'run not found or finished' };
  const { client, key } = await clientFor(run.org_id, run.tool_account_id);
  const spacing = opts.spacingMs ?? (client.kind === 'smartlead' ? 400 : 150);
  const pending = await q(`SELECT tp.id AS push_id, m.* FROM tool_pushes tp JOIN (${MB_SELECT}) m ON m.id=tp.mailbox_id WHERE tp.run_id=$1 AND tp.status='pending' ORDER BY m.email`, [runId]);
  for (const m of pending) {
    const blocker = pushBlocker(m);
    if (blocker) { await q(`UPDATE tool_pushes SET status='skipped', error=$2, updated_at=now() WHERE id=$1`, [m.push_id, blocker]); continue; }
    let password = '';
    try {
      password = await reveal(getPool(), m.credential_id);
      const r = await client.push({
        email: m.email, firstName: m.first_name, lastName: m.last_name, smtpHost: m.smtp_host, smtpPort: m.smtp_port, imapHost: m.imap_host, imapPort: m.imap_port,
        username: m.smtp_username || m.email, password, dailyLimit: m.daily_limit,
      });
      await q(`UPDATE tool_pushes SET status=$2, remote_id=$3, error=$4, updated_at=now() WHERE id=$1`, [m.push_id, r.status, r.remoteId, r.message ?? null]);
    } catch (e) {
      await q(`UPDATE tool_pushes SET status='failed', error=$2, updated_at=now() WHERE id=$1`, [m.push_id, scrub((e as Error).message, [password, key])]);
    } finally { password = ''; }
    if (spacing) await sleep(spacing);
  }
  const c = await one(`SELECT count(*) FILTER (WHERE status='pushed')::int AS pushed, count(*) FILTER (WHERE status='exists')::int AS already,
                         count(*) FILTER (WHERE status='failed')::int AS failed, count(*) FILTER (WHERE status='skipped')::int AS skipped,
                         count(*) FILTER (WHERE status='pending')::int AS pending FROM tool_pushes WHERE run_id=$1`, [runId]);
  await q(`UPDATE tool_push_runs SET status=CASE WHEN $6::int > 0 THEN 'running' ELSE 'done' END, pushed=$2, already=$3, failed=$4, skipped=skipped + $5,
             finished_at=CASE WHEN $6::int > 0 THEN NULL ELSE now() END WHERE id=$1`, [runId, c!.pushed, c!.already, c!.failed, c!.skipped, c!.pending]);
  await audit(systemActor(run.org_id), 'tool_push.finish', { type: 'tool_account', id: run.tool_account_id }, { run: runId, ...c });
  return c;
}

export async function getPushRun(orgId: string, runId: string) {
  const run = await one(`SELECT r.*, t.name AS account_name, t.kind FROM tool_push_runs r JOIN tool_accounts t ON t.id=r.tool_account_id WHERE r.id=$1 AND r.org_id=$2`, [runId, orgId]);
  if (!run) throw notFound('Push run');
  const items = await q(`SELECT tp.status, tp.remote_id, tp.error, m.email FROM tool_pushes tp JOIN mailboxes m ON m.id=tp.mailbox_id WHERE tp.run_id=$1 ORDER BY m.email`, [runId]);
  return { ...run, items };
}

export async function listPushRuns(orgId: string) {
  return q(`SELECT r.id, r.status, r.total, r.pushed, r.already, r.failed, r.skipped, r.started_by, r.created_at, r.finished_at, t.name AS account_name, t.kind
            FROM tool_push_runs r JOIN tool_accounts t ON t.id=r.tool_account_id WHERE r.org_id=$1 ORDER BY r.created_at DESC LIMIT 20`, [orgId]);
}

// ---------------- CSV layouts ----------------

/**
 * Exactly the files Maildoso hands out for these tools (same headers, same order), so they import the same way.
 * IMAP uses the mailbox's SMTP login, as in Maildoso's files. Tool warm-up stays off here as in the API push;
 * the warm-up columns keep Maildoso's values only so the file shape matches. Passwords are empty unless an owner
 * explicitly includes them (see exportToolCsv).
 */
type Row = { m: any; pw: string };
const LAYOUTS: Record<'instantly' | 'smartlead', Array<[string, (r: Row) => unknown]>> = {
  instantly: [
    ['Email', ({ m }) => m.email], ['First Name', ({ m }) => m.first_name], ['Last Name', ({ m }) => m.last_name],
    ['IMAP Username', ({ m }) => m.smtp_username || m.email], ['IMAP Password', ({ pw }) => pw], ['IMAP Host', ({ m }) => m.imap_host], ['IMAP Port', ({ m }) => m.imap_port],
    ['SMTP Username', ({ m }) => m.smtp_username || m.email], ['SMTP Password', ({ pw }) => pw], ['SMTP Host', ({ m }) => m.smtp_host], ['SMTP Port', ({ m }) => m.smtp_port],
    ['Daily Limit', ({ m }) => m.daily_limit], ['Warmup Enabled', () => 'FALSE'], ['Warmup Limit', () => 80], ['Warmup Increment', () => 4],
  ],
  smartlead: [
    ['from_name', ({ m }) => [m.first_name, m.last_name].filter(Boolean).join(' ')], ['from_email', ({ m }) => m.email],
    ['user_name', ({ m }) => m.smtp_username || m.email], ['password', ({ pw }) => pw], ['smtp_host', ({ m }) => m.smtp_host], ['smtp_port', ({ m }) => m.smtp_port],
    ['imap_user_name', ({ m }) => m.smtp_username || m.email], ['imap_password', ({ pw }) => pw], ['imap_host', ({ m }) => m.imap_host], ['imap_port', ({ m }) => m.imap_port],
    ['custom_tracking_url', () => ''], ['max_email_per_day', ({ m }) => m.daily_limit], ['warmup_enabled', () => 'FALSE'],
    ['total_warmup_per_day', () => 50], ['daily_rampup', () => 50], ['reply_rate_percentage', () => 30],
    ['bcc', () => ''], ['signature', () => ''], ['different_reply_to_address', () => ''],
  ],
};
export const TOOL_CSV_HEADERS = { instantly: LAYOUTS.instantly.map(([h]) => h), smartlead: LAYOUTS.smartlead.map(([h]) => h) };

/** Typed by an owner to include passwords; checked server-side. */
export const PASSWORD_EXPORT_CONFIRMATION = 'INCLUDE PASSWORDS';

/**
 * Tool CSV. Without `includePasswords` the password columns are empty (any viewer may export).
 * With it, the caller must be an owner (enforced by the route) and passwords are decrypted for this response only:
 * never stored, cached or logged; the audit entry records who, how many and which format, not the values.
 */
export async function exportToolCsv(orgId: string, format: 'instantly' | 'smartlead', filter: { mailboxIds?: string[]; providerId?: string; status?: string },
  opts: { includePasswords?: boolean } = {}) {
  const params: unknown[] = [orgId];
  let where = 'WHERE m.org_id=$1';
  if (filter.mailboxIds?.length) { params.push(filter.mailboxIds); where += ` AND m.id = ANY($${params.length}::uuid[])`; }
  if (filter.providerId) { params.push(filter.providerId); where += ` AND m.provider_id=$${params.length}`; }
  if (filter.status) { params.push(filter.status); where += ` AND m.status=$${params.length}::mailbox_status`; }
  if (opts.includePasswords) where += ` AND m.status NOT IN ('disabled')`;
  const rows = await q(`${MB_SELECT} ${where} ORDER BY m.email`, params);
  const cols = LAYOUTS[format];
  let withPassword = 0;
  const data: unknown[][] = [];
  for (const m of rows) {
    let pw = '';
    if (opts.includePasswords && m.credential_id) { pw = await reveal(getPool(), m.credential_id); withPassword++; }
    data.push(cols.map(([, f]) => f({ m, pw }) ?? ''));
    pw = '';
  }
  return { count: rows.length, withPassword, csv: stringify(data, { header: true, columns: cols.map(([h]) => h), record_delimiter: 'unix' }) };
}
