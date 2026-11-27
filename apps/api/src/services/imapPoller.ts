import { ImapFlow } from 'imapflow';
import { config } from '../config.js';
import { getPool, one, q } from '../db/pool.js';
import { reveal } from '../lib/vault.js';
import { ingestRawReport } from './inbound.js';

/**
 * Read-only IMAP polling of a sending mailbox's INBOX for DSN/ARF reports.
 *  - Fetches with BODY.PEEK (imapflow's `source`), so messages are not marked as read, moved or deleted.
 *  - Only messages that look like reports are ingested; replies and other mail are ignored.
 *  - Tracks UIDVALIDITY + last UID per mailbox; the first poll looks back 14 days.
 * Enabled only with BOUNCE_POLLING_ENABLED=true.
 */
const LOOKS_LIKE_REPORT = /multipart\/report|report-type=|^Feedback-Type:|^Final-Recipient:|mailer-daemon|postmaster|undeliver|delivery status notification|returned mail|failure notice/im;

export async function pollMailboxForReports(mailboxId: string) {
  const db = getPool();
  const m = await one(`SELECT id, org_id, email, smtp_username, imap_host, imap_port, credential_id FROM mailboxes WHERE id=$1`, [mailboxId]);
  if (!m?.imap_host || !m.imap_port || !m.credential_id) return { skipped: 'no IMAP settings or credential' };
  const state = (await one(`SELECT * FROM mailbox_imap_state WHERE mailbox_id=$1`, [mailboxId])) ?? { uid_validity: null, last_uid: 0 };
  const client = new ImapFlow({
    host: m.imap_host, port: m.imap_port, secure: m.imap_port === 993, logger: false,
    auth: { user: m.smtp_username || m.email, pass: await reveal(db, m.credential_id) },
    tls: { rejectUnauthorized: !(config.SMTP_PROBE_ALLOW_INVALID_CERTS && !config.isProd) },
  });
  let found = 0, scanned = 0, lastUid = Number(state.last_uid);
  try {
    await client.connect();
    const lock = await client.getMailboxLock('INBOX');
    try {
      const box = client.mailbox as { uidValidity: bigint | number } | false;
      const validity = box ? String(box.uidValidity) : null;
      if (state.uid_validity && validity !== state.uid_validity) lastUid = 0; // mailbox was recreated
      const range = lastUid > 0 ? { uid: `${lastUid + 1}:*` } : { since: new Date(Date.now() - 14 * 86400_000) };
      for await (const msg of client.fetch(range as any, { uid: true, source: true }, { uid: true })) {
        if (msg.uid <= lastUid) continue; // "N:*" always returns the newest message
        scanned++;
        lastUid = Math.max(lastUid, msg.uid);
        const raw = msg.source?.toString('utf8') ?? '';
        if (!LOOKS_LIKE_REPORT.test(raw.slice(0, 20000))) continue;
        const r = await ingestRawReport(m.org_id, raw, { mailboxId, source: 'imap' });
        if (!r.duplicate && r.kind !== 'unrecognised') found++;
      }
      await q(`INSERT INTO mailbox_imap_state (mailbox_id, uid_validity, last_uid, last_polled_at, last_error, reports_found) VALUES ($1,$2,$3,now(),NULL,$4)
               ON CONFLICT (mailbox_id) DO UPDATE SET uid_validity=$2, last_uid=$3, last_polled_at=now(), last_error=NULL,
                 reports_found = mailbox_imap_state.reports_found + $4`, [mailboxId, validity, lastUid, found]);
    } finally {
      lock.release();
    }
    await client.logout();
    return { scanned, found };
  } catch (e) {
    await q(`INSERT INTO mailbox_imap_state (mailbox_id, last_polled_at, last_error) VALUES ($1, now(), $2)
             ON CONFLICT (mailbox_id) DO UPDATE SET last_polled_at=now(), last_error=$2`, [mailboxId, (e as Error).message.slice(0, 500)]);
    client.close();
    throw e;
  }
}
