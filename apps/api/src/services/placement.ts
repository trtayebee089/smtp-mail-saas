import crypto from 'node:crypto';
import { config } from '../config.js';
import { getPool, one, q, withTx } from '../db/pool.js';
import { badRequest, conflict, notFound } from '../lib/errors.js';
import { headerValue, imapClient, isSpamFolder, parseAuthResults } from '../lib/imap.js';
import { isValidHostname } from '../lib/validation.js';
import { reveal, replaceSecret, storeSecret } from '../lib/vault.js';
import { enqueueMessages, enqueuePlacementCheck } from '../queue/queues.js';
import { audit, type Actor } from './audit.js';

/**
 * Inbox-placement testing.
 * We send one probe per (pilot mailbox × seed inbox) through the normal sending engine (limits, spacing and
 * suppression all apply), then read our own seed inboxes over IMAP and record where each probe landed:
 * INBOX, a spam/junk folder, or nowhere. We also record the receiving provider's SPF/DKIM/DMARC verdict
 * from its Authentication-Results header.
 * Limits: Gmail tabs (Promotions/Updates) are not visible over IMAP and count as "inbox".
 */

const LABELS = ['gmail', 'outlook', 'yahoo', 'other'] as const;

// ---------------- Seeds ----------------

export async function listSeeds(orgId: string) {
  return q(`SELECT id, email, provider_label, imap_host, imap_port, imap_username, spam_folders, enabled, last_checked_at, last_error, created_at
            FROM seed_inboxes WHERE org_id=$1 ORDER BY provider_label, email`, [orgId]);
}

export async function createSeed(actor: Actor, s: { email: string; providerLabel: string; imapHost: string; imapPort: number; imapUsername?: string | null; password: string; spamFolders?: string[] }) {
  if (!LABELS.includes(s.providerLabel as any)) throw badRequest(`providerLabel must be one of ${LABELS.join(', ')}`);
  if (!isValidHostname(s.imapHost)) throw badRequest('Invalid IMAP host');
  const email = s.email.trim().toLowerCase();
  return withTx(async (db) => {
    if (await one(`SELECT 1 FROM seed_inboxes WHERE org_id=$1 AND email=$2`, [actor.orgId, email], db)) throw conflict('Seed inbox already exists');
    const cred = await storeSecret(db, actor.orgId, 'imap_password', s.password);
    const row = await one(
      `INSERT INTO seed_inboxes (org_id, email, provider_label, imap_host, imap_port, imap_username, credential_id, spam_folders)
       VALUES ($1,$2,$3,$4,$5,$6,$7,$8) RETURNING id`,
      [actor.orgId, email, s.providerLabel, s.imapHost, s.imapPort, s.imapUsername || email, cred, s.spamFolders ?? []], db);
    await audit(actor, 'seed.create', { type: 'seed', id: row!.id }, { email, provider: s.providerLabel }, db);
    return row!;
  });
}

export async function updateSeed(actor: Actor, id: string, patch: { enabled?: boolean; spamFolders?: string[]; password?: string; providerLabel?: string }) {
  const s = await one(`SELECT * FROM seed_inboxes WHERE id=$1 AND org_id=$2`, [id, actor.orgId]);
  if (!s) throw notFound('Seed inbox');
  if (patch.providerLabel && !LABELS.includes(patch.providerLabel as any)) throw badRequest('Invalid provider label');
  if (patch.password) await replaceSecret(getPool(), s.credential_id, patch.password);
  await q(`UPDATE seed_inboxes SET enabled=COALESCE($2, enabled), spam_folders=COALESCE($3, spam_folders), provider_label=COALESCE($4, provider_label) WHERE id=$1`,
    [id, patch.enabled ?? null, patch.spamFolders ?? null, patch.providerLabel ?? null]);
  await audit(actor, 'seed.update', { type: 'seed', id }, { ...patch });
}

/** Connects to the seed inbox and reports which folders would be checked. Read-only. */
export async function checkSeedConnection(actor: Actor, id: string) {
  const s = await one(`SELECT * FROM seed_inboxes WHERE id=$1 AND org_id=$2`, [id, actor.orgId]);
  if (!s) throw notFound('Seed inbox');
  const client = imapClient({ host: s.imap_host, port: s.imap_port, user: s.imap_username, pass: await reveal(getPool(), s.credential_id) });
  try {
    await client.connect();
    const boxes = await client.list();
    await client.logout();
    const spam = boxes.filter((b) => isSpamFolder(b.path, b.specialUse, s.spam_folders)).map((b) => b.path);
    await q(`UPDATE seed_inboxes SET last_checked_at=now(), last_error=$2 WHERE id=$1`, [id, spam.length ? null : 'No spam/junk folder detected; add its name to spam folders']);
    return { ok: true, inbox: 'INBOX', spamFolders: spam, allFolders: boxes.map((b) => b.path) };
  } catch (e) {
    client.close();
    await q(`UPDATE seed_inboxes SET last_checked_at=now(), last_error=$2 WHERE id=$1`, [id, (e as Error).message.slice(0, 500)]);
    return { ok: false, error: (e as Error).message };
  }
}

// ---------------- Tests ----------------

export type PlacementInput = {
  name: string; mailboxIds: string[]; seedIds: string[]; fromName: string; subject: string; text: string;
  includeUnsubscribe?: boolean; physicalAddress?: string | null; waitMinutes?: number; timeoutMinutes?: number;
};

export async function createPlacementTest(actor: Actor, input: PlacementInput) {
  const pairs = input.mailboxIds.length * input.seedIds.length;
  if (!pairs) throw badRequest('Choose at least one mailbox and one seed inbox');
  if (pairs > 2000) throw badRequest('At most 2000 probes per test (mailboxes × seeds)');
  if (input.includeUnsubscribe !== false && (input.physicalAddress ?? '').trim().length < 10) throw badRequest('A postal address is required when the probe mirrors campaign mail (unsubscribe footer)');
  const test = await withTx(async (db) => {
    const boxes = await q(`SELECT id, email, domain_id, status, sending_status FROM mailboxes WHERE org_id=$1 AND id = ANY($2)`, [actor.orgId, input.mailboxIds], db);
    const bad = boxes.filter((b) => b.status !== 'active' || !['enabled', 'limited'].includes(b.sending_status));
    if (boxes.length !== input.mailboxIds.length || bad.length) throw badRequest(`Mailboxes must be active for sending: ${bad.map((b) => b.email).join(', ') || 'unknown id'}`);
    const seeds = await q(`SELECT id, email FROM seed_inboxes WHERE org_id=$1 AND id = ANY($2) AND enabled`, [actor.orgId, input.seedIds], db);
    if (seeds.length !== input.seedIds.length) throw badRequest('Unknown or disabled seed inbox');
    const t = await one(
      `INSERT INTO placement_tests (org_id, name, from_name, subject, text_body, include_unsubscribe, physical_address, wait_minutes, timeout_minutes, created_by_label)
       VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9,$10) RETURNING *`,
      [actor.orgId, input.name, input.fromName, input.subject.replace(/[\r\n]+/g, ' '), input.text, input.includeUnsubscribe !== false,
        input.physicalAddress ?? null, input.waitMinutes ?? 5, input.timeoutMinutes ?? 60, actor.label], db);
    for (const b of boxes) {
      for (const [i, s] of seeds.entries()) {
        const token = crypto.randomBytes(12).toString('base64url');
        // Stagger probes per mailbox by the normal spacing interval.
        const msg = await one(
          `INSERT INTO messages (org_id, mailbox_id, domain_id, recipient, kind, subject, text_body, meta, next_attempt_at)
           VALUES ($1,$2,$3,$4,'seed',$5,$6,$7, now() + make_interval(secs => $8)) RETURNING id, next_attempt_at`,
          [actor.orgId, b.id, b.domain_id, s.email, t!.subject, t!.text_body,
            JSON.stringify({ seedToken: token, fromName: input.fromName, includeUnsubscribe: t!.include_unsubscribe, physicalAddress: t!.physical_address, placementTest: t!.id }),
            i * config.SEND_MIN_INTERVAL_SECONDS], db);
        await q(`INSERT INTO placement_results (test_id, mailbox_id, seed_id, token, message_ref) VALUES ($1,$2,$3,$4,$5)`, [t!.id, b.id, s.id, token, msg!.id], db);
      }
    }
    await audit(actor, 'placement.create', { type: 'placement_test', id: t!.id }, { mailboxes: boxes.length, seeds: seeds.length }, db);
    return t!;
  });
  const msgs = await q(`SELECT m.id, m.next_attempt_at FROM messages m JOIN placement_results r ON r.message_ref=m.id WHERE r.test_id=$1`, [test.id]);
  await enqueueMessages(msgs.map((m) => ({ id: m.id, attempt: 0, at: new Date(m.next_attempt_at) })));
  await enqueuePlacementCheck(test.id, test.wait_minutes * 60_000);
  return getPlacementTest(actor.orgId, test.id);
}

/**
 * Reads each seed inbox once (INBOX + spam folders) and resolves pending probes.
 * Returns how many are still pending so the caller can schedule another pass.
 */
export async function checkPlacement(testId: string, now = new Date()) {
  const t = await one(`SELECT * FROM placement_tests WHERE id=$1`, [testId]);
  if (!t || t.status !== 'running') return { pending: 0, done: true };
  const seeds = await q(
    `SELECT DISTINCT s.* FROM seed_inboxes s JOIN placement_results r ON r.seed_id=s.id WHERE r.test_id=$1 AND r.placement='pending'`, [testId]);
  const since = new Date(new Date(t.created_at).getTime() - 86400_000);
  for (const s of seeds) {
    const pending = new Set((await q(`SELECT token FROM placement_results WHERE test_id=$1 AND seed_id=$2 AND placement='pending'`, [testId, s.id])).map((r) => r.token));
    const client = imapClient({ host: s.imap_host, port: s.imap_port, user: s.imap_username, pass: await reveal(getPool(), s.credential_id) });
    try {
      await client.connect();
      const boxes = await client.list();
      const folders = [{ path: 'INBOX', kind: 'inbox' as const }, ...boxes.filter((b) => isSpamFolder(b.path, b.specialUse, s.spam_folders)).map((b) => ({ path: b.path, kind: 'spam' as const }))];
      for (const f of folders) {
        if (!pending.size) break;
        const lock = await client.getMailboxLock(f.path, { readOnly: true });
        try {
          for await (const m of client.fetch({ since }, { uid: true, headers: ['x-mi-seed-token', 'authentication-results'] })) {
            const hdr = m.headers?.toString('utf8') ?? '';
            const token = headerValue(hdr, 'X-MI-Seed-Token');
            if (!token || !pending.has(token)) continue;
            const auth = parseAuthResults(hdr);
            await q(`UPDATE placement_results SET placement=$2::placement_state, folder=$3, found_at=now(), checked_at=now(),
                       auth_spf=$4, auth_dkim=$5, auth_dmarc=$6, auth_raw=$7 WHERE token=$1 AND placement='pending'`,
              [token, f.kind, f.path, auth.spf, auth.dkim, auth.dmarc, auth.raw]);
            pending.delete(token);
          }
        } finally {
          lock.release();
        }
      }
      await client.logout();
      await q(`UPDATE seed_inboxes SET last_checked_at=now(), last_error=NULL WHERE id=$1`, [s.id]);
    } catch (e) {
      client.close();
      await q(`UPDATE seed_inboxes SET last_checked_at=now(), last_error=$2 WHERE id=$1`, [s.id, (e as Error).message.slice(0, 500)]);
    }
  }
  // Probes whose send failed permanently will never arrive.
  await q(`UPDATE placement_results r SET placement='send_failed', note='Message ' || m.status || coalesce(': ' || m.last_response, ''), checked_at=now()
           FROM messages m WHERE r.message_ref=m.id AND r.test_id=$1 AND r.placement='pending' AND m.status IN ('bounced','rejected','failed','suppressed','cancelled')`, [testId]);
  const timedOut = now.getTime() > new Date(t.created_at).getTime() + t.timeout_minutes * 60_000;
  if (timedOut) {
    await q(`UPDATE placement_results r SET placement = CASE WHEN m.status='accepted' THEN 'missing'::placement_state ELSE 'send_failed'::placement_state END,
               note = CASE WHEN m.status='accepted' THEN 'Accepted for delivery but not found in INBOX or spam within the timeout'
                           ELSE 'Not sent before timeout (status ' || m.status || coalesce(', ' || m.hold_reason, '') || ')' END, checked_at=now()
             FROM messages m WHERE r.message_ref=m.id AND r.test_id=$1 AND r.placement='pending'`, [testId]);
  }
  const { n } = (await one(`SELECT count(*)::int AS n FROM placement_results WHERE test_id=$1 AND placement='pending'`, [testId]))!;
  if (!n) await q(`UPDATE placement_tests SET status='completed', completed_at=now() WHERE id=$1 AND status='running'`, [testId]);
  return { pending: n, done: n === 0, timedOut };
}

export async function getPlacementTest(orgId: string, id: string) {
  const t = await one(`SELECT * FROM placement_tests WHERE id=$1 AND org_id=$2`, [id, orgId]);
  if (!t) throw notFound('Placement test');
  const results = await q(
    `SELECT r.id, r.placement, r.folder, r.found_at, r.auth_spf, r.auth_dkim, r.auth_dmarc, r.note, m.email AS mailbox, m.id AS mailbox_id,
            p.name AS provider, s.email AS seed, s.provider_label, x.status AS message_status
     FROM placement_results r JOIN mailboxes m ON m.id=r.mailbox_id JOIN providers p ON p.id=m.provider_id JOIN seed_inboxes s ON s.id=r.seed_id
     LEFT JOIN messages x ON x.id=r.message_ref WHERE r.test_id=$1 ORDER BY m.email, s.provider_label, s.email`, [id]);
  const bySeedLabel: Record<string, Record<string, number>> = {};
  for (const r of results) {
    bySeedLabel[r.provider_label] ??= { inbox: 0, spam: 0, missing: 0, send_failed: 0, pending: 0 };
    bySeedLabel[r.provider_label][r.placement]++;
  }
  return { ...t, results, bySeedLabel };
}

export async function listPlacementTests(orgId: string) {
  return q(
    `SELECT t.id, t.name, t.status, t.created_at, t.completed_at, t.created_by_label,
       count(r.*)::int AS total, count(r.*) FILTER (WHERE r.placement='inbox')::int AS inbox, count(r.*) FILTER (WHERE r.placement='spam')::int AS spam,
       count(r.*) FILTER (WHERE r.placement='missing')::int AS missing, count(r.*) FILTER (WHERE r.placement='send_failed')::int AS send_failed,
       count(r.*) FILTER (WHERE r.placement='pending')::int AS pending
     FROM placement_tests t LEFT JOIN placement_results r ON r.test_id=t.id WHERE t.org_id=$1 GROUP BY t.id ORDER BY t.created_at DESC LIMIT 50`, [orgId]);
}

export async function cancelPlacementTest(actor: Actor, id: string) {
  const t = await one(`UPDATE placement_tests SET status='cancelled', completed_at=now() WHERE id=$1 AND org_id=$2 AND status='running' RETURNING id`, [id, actor.orgId]);
  if (!t) throw conflict('Only running tests can be cancelled');
  await q(`UPDATE messages SET status='cancelled', hold_reason='Placement test cancelled', updated_at=now()
           WHERE id IN (SELECT message_ref FROM placement_results WHERE test_id=$1) AND status IN ('queued','deferred')`, [id]);
  await audit(actor, 'placement.cancel', { type: 'placement_test', id });
}
