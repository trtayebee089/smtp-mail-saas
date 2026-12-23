import { afterAll, beforeAll, describe, expect, it } from 'vitest';
import crypto from 'node:crypto';
import fs from 'node:fs';
import net from 'node:net';
import { fileURLToPath } from 'node:url';
import { ImapFlow } from 'imapflow';
import nodemailer from 'nodemailer';
import pg from 'pg';
import { Redis } from 'ioredis';
// @ts-expect-error mailauth ships no type declarations for this entry point
import { dkimVerify } from 'mailauth/lib/dkim/verify.js';
import { closePool, getPool, one, q } from '../src/db/pool.js';
import { probeImap } from '../src/lib/imapProbe.js';
import { probeSmtp } from '../src/lib/smtpProbe.js';
import { reveal } from '../src/lib/vault.js';
import type { DovecotSqlAdapter } from '../src/providers/dovecotSql.js';
import { adapterFor, loadProvider } from '../src/providers/registry.js';
import { closeQueues } from '../src/queue/queues.js';
import { createDkimKey, exportOpenDkim } from '../src/services/dkim.js';
import { createDomain } from '../src/services/domains.js';
import { runServerCheck } from '../src/services/mailServer.js';
import { _setProbeOverrides, recordImapProbe, runImapProbe, setMailboxForwarding } from '../src/services/mailboxes.js';
import { createProvider, setProviderSecret } from '../src/services/providers.js';
import { requestCreateBatch, runProvisioningJob } from '../src/services/provisioning.js';
import { addSendingIp, setDomainSendingIps, setSendingIpPaused } from '../src/services/sendingIps.js';
import { actorFor, healthyDns, resetDb } from './helpers.js';

/**
 * End-to-end against the real mail server container (infra/mailserver: Postfix + Dovecot + OpenDKIM):
 *   docker compose -p mailinfra --profile mta up -d --build
 * Panel provisioning → mail-server DB → Dovecot login (BLF-CRYPT) → submission → LMTP delivery → IMAP,
 * DKIM signing with the vault key (outbound is relayed to GreenMail in dev), the per-mailbox daily sending limit
 * enforced by the server's policy service, forwarding through mail_aliases, and the deployment checks.
 * The same server reading MySQL instead of PostgreSQL is checked by infra/mailserver/check-mysql.mjs.
 * Skipped when the container is not running.
 */
const MTA = { host: '127.0.0.1', mx: 12525, submission: 12587, imap: 12993, imapStartTls: 12143, hostname: 'mx.mailinfra.test' };
const GM = { host: '127.0.0.1', port: 13143 };
const MAIL_DB = 'postgres://mailinfra:mailinfra_dev@127.0.0.1:54329/mailserver_dev';
const up = (port: number) => new Promise<boolean>((r) => { const s = net.connect(port, '127.0.0.1', () => { s.destroy(); r(true); }); s.on('error', () => r(false)); });
const mtaUp = (await up(MTA.submission)) && (await up(GM.port));

const run = crypto.randomBytes(3).toString('hex');
const DOMAIN = `e2e-${run}.mta.test`;
const DKIM_DIR = fileURLToPath(new URL(`../../../.mta/dkim/e2e-${run}`, import.meta.url));
const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));

const submit = (user: string, pass: string) => nodemailer.createTransport({
  host: MTA.host, port: MTA.submission, secure: false, requireTLS: true, name: 'client.mailinfra.test',
  auth: { user, pass }, tls: { rejectUnauthorized: false },
});

async function fetchRaw(client: ImapFlow, subject: string, timeoutMs = 20000): Promise<string | null> {
  const until = Date.now() + timeoutMs;
  while (Date.now() < until) {
    const lock = await client.getMailboxLock('INBOX');
    try {
      const uids = (await client.search({ subject }, { uid: true })) || [];
      if (uids.length) {
        const m = await client.fetchOne(String(uids[uids.length - 1]), { source: true }, { uid: true });
        if (m && m.source) return m.source.toString();
      }
    } finally { lock.release(); }
    await sleep(500);
  }
  return null;
}

describe.skipIf(!mtaUp)('own mail server end to end (Postfix + Dovecot + OpenDKIM container)', () => {
  let orgId: string; let providerId: string; let domainId: string;
  const ipIds: Record<string, string> = {};
  const pw: Record<string, string> = {};
  const mailDb = new pg.Pool({ connectionString: MAIL_DB, max: 2 });

  beforeAll(async () => {
    const r = new Redis('redis://127.0.0.1:63799/15'); await r.flushdb(); await r.quit();
    orgId = await resetDb();
    _setProbeOverrides({ allowInvalidCerts: true }); // the dev container uses a self-signed certificate
    const a = actorFor(orgId);
    const p = await createProvider(a, {
      name: 'Own MTA (dev container)', kind: 'dovecot_sql', config: { mxPort: MTA.mx, mailHostname: MTA.hostname },
      smtpHost: MTA.host, smtpPort: MTA.submission, smtpSecurity: 'starttls', imapHost: MTA.host, imapPort: MTA.imap,
      maxMailboxesPerDomain: 10, expectedMx: ['mx.test-provider.example'], spfInclude: '_spf.test-provider.example', dkimSelectors: ['default'],
    });
    await setProviderSecret(a, p.id, MAIL_DB);
    providerId = p.id;
    // The dev container defines transports ip1 and ip2 (SENDING_IPS in docker-compose.yml), told apart by HELO name.
    await mailDb.query(`UPDATE mail_transport_state SET paused=false WHERE transport IN ('ip1','ip2')`).catch(() => undefined);
    ipIds.ip1 = (await addSendingIp(a, p.id, { ip: '192.0.2.1', transport: 'ip1', expectedPtr: 'out1.mailinfra.test' })).id;
    ipIds.ip2 = (await addSendingIp(a, p.id, { ip: '192.0.2.2', transport: 'ip2', expectedPtr: 'out2.mailinfra.test' })).id;
    domainId = (await createDomain(a, { name: DOMAIN, providerId: p.id, mailboxCapacity: 10 })).id;
  });

  afterAll(async () => {
    // The dev transports ip1/ip2 are shared by every run: never leave one paused behind.
    await mailDb.query(`UPDATE mail_transport_state SET paused=false WHERE transport IN ('ip1','ip2')`).catch(() => undefined);
    await mailDb.query(`DELETE FROM mail_send_counters WHERE email LIKE $1`, [`%@${DOMAIN}`]).catch(() => undefined);
    await mailDb.query(`DELETE FROM mail_aliases WHERE source LIKE $1`, [`%@${DOMAIN}`]).catch(() => undefined);
    await mailDb.query(`DELETE FROM mail_users WHERE domain=$1`, [DOMAIN]).catch(() => undefined);
    await mailDb.query(`DELETE FROM mail_domains WHERE domain=$1`, [DOMAIN]).catch(() => undefined);
    await mailDb.end();
    fs.rmSync(DKIM_DIR, { recursive: true, force: true });
    _setProbeOverrides({});
    await closeQueues(); await closePool();
  });

  it('provisions through the panel into the real server, and the mailbox passes SMTP AUTH', async () => {
    const res = await requestCreateBatch(actorFor(orgId), { domainId, mailboxes: [
      { localPart: 'alice', firstName: 'Alice', lastName: 'Ng' }, { localPart: 'bob', firstName: 'Bob', lastName: 'Ito' }] });
    expect(res.queued).toBe(2);
    for (const j of await q(`SELECT id FROM provisioning_jobs WHERE batch_id=$1`, [res.batchId])) {
      await runProvisioningJob(j.id, { finalAttempt: false, dnsLookups: [healthyDns(DOMAIN)] });
    }
    const boxes = await q(`SELECT email, status, credential_id, imap_status, last_imap_error FROM mailboxes WHERE domain_id=$1 ORDER BY email`, [domainId]);
    expect(boxes.map((b) => [b.email, b.status])).toEqual([[`alice@${DOMAIN}`, 'active'], [`bob@${DOMAIN}`, 'active']]);
    for (const b of boxes) pw[b.email.split('@')[0]] = await reveal(getPool(), b.credential_id);

    const { rows } = await mailDb.query(`SELECT email, password_hash FROM mail_users WHERE domain=$1 ORDER BY email`, [DOMAIN]);
    expect(rows).toHaveLength(2);
    expect(rows[0].password_hash).toMatch(/^\{BLF-CRYPT\}\$2y\$12\$/); // the real Dovecot accepted this hash above
    expect(JSON.stringify(rows)).not.toContain(pw.alice);

    // The IMAP sign-in check ran after creation against the real Dovecot. The container's port 993 is published as
    // 12993, which the probe treats as implicit TLS like 993 itself.
    expect(boxes.map((b) => b.imap_status)).toEqual(['ok', 'ok']);
    expect(boxes[0].last_imap_error).toBeNull();
  }, 120000);

  it('IMAP sign-in check against the real Dovecot: STARTTLS, sign in, sign out; stored on the mailbox', async () => {
    // Port 143 of the container (published as 12143) offers STARTTLS. Only the IMAP check runs here (no SMTP AUTH).
    await q(`UPDATE mailboxes SET imap_port=$2 WHERE domain_id=$1`, [domainId, MTA.imapStartTls]);
    const load = (local: string) => one(`SELECT m.*, p.connect_timeout_ms, p.auth_timeout_ms FROM mailboxes m JOIN providers p ON p.id=m.provider_id WHERE m.email=$1`, [`${local}@${DOMAIN}`]);
    const alice = await load('alice');
    const r = await runImapProbe(alice, pw.alice);
    expect(r).toMatchObject({ connected: true, tls: 'starttls', auth: 'ok', stageFailed: null, error: null });
    await recordImapProbe(getPool(), alice.id, r);
    expect(await one(`SELECT imap_status, last_imap_error FROM mailboxes WHERE id=$1`, [alice.id])).toEqual({ imap_status: 'ok', last_imap_error: null });
    // In production nothing changes for this server: TLS is there, so the password may be sent.
    const strict = await probeImap({ host: MTA.host, port: MTA.imapStartTls, username: `bob@${DOMAIN}`, password: pw.bob, connectTimeoutMs: 5000, authTimeoutMs: 30000, requireTls: true, allowInvalidCerts: true });
    expect(strict).toMatchObject({ tls: 'starttls', auth: 'ok', stageFailed: null });
    // The dev certificate is self-signed: without the test override the check stops at TLS and sends no password.
    const untrusted = await probeImap({ host: MTA.host, port: MTA.imapStartTls, username: `bob@${DOMAIN}`, password: pw.bob, connectTimeoutMs: 5000, authTimeoutMs: 30000, requireTls: true });
    expect(untrusted).toMatchObject({ connected: true, tls: 'starttls', auth: 'not_attempted', stageFailed: 'tls' });
  });

  it('refuses a wrong password and a deactivated mailbox', async () => {
    const probe = (password: string) => probeSmtp({ host: MTA.host, port: MTA.submission, security: 'starttls', username: `alice@${DOMAIN}`, password,
      ehloName: 'probe.mailinfra.test', connectTimeoutMs: 5000, authTimeoutMs: 30000, allowInvalidCerts: true });
    expect((await probe('definitely-wrong')).auth).toBe('failed');
    await mailDb.query(`UPDATE mail_users SET active=false WHERE email=$1`, [`alice@${DOMAIN}`]);
    try {
      expect((await probe(pw.alice)).auth).toBe('failed');
    } finally {
      await mailDb.query(`UPDATE mail_users SET active=true WHERE email=$1`, [`alice@${DOMAIN}`]);
    }
    // Dovecot delays logins from an IP after failures (auth penalty, up to ~15s), so this one can be slow.
    expect((await probe(pw.alice)).auth).toBe('ok');
  }, 90000);

  it('delivers mail between our own mailboxes (submission → LMTP) and IMAP login works', async () => {
    const subject = `local delivery ${run}`;
    await submit(`alice@${DOMAIN}`, pw.alice).sendMail({ from: `alice@${DOMAIN}`, to: `bob@${DOMAIN}`, subject, text: 'Hello Bob' });
    const imap = new ImapFlow({ host: MTA.host, port: MTA.imap, secure: true, tls: { rejectUnauthorized: false }, auth: { user: `bob@${DOMAIN}`, pass: pw.bob }, logger: false });
    await imap.connect();
    try {
      const raw = await fetchRaw(imap, subject);
      expect(raw).toBeTruthy();
      expect(raw).toContain('Hello Bob');
      expect(raw).toMatch(/Authentication-Results: mx\.mailinfra\.test/);
    } finally { await imap.logout(); }
  });

  it('refuses to let a mailbox send as another address', async () => {
    const err = await submit(`alice@${DOMAIN}`, pw.alice)
      .sendMail({ from: `bob@${DOMAIN}`, envelope: { from: `bob@${DOMAIN}`, to: [`bob@${DOMAIN}`] }, to: `bob@${DOMAIN}`, subject: 'spoof', text: 'x' })
      .then(() => null, (e) => e);
    expect(err).toBeTruthy();
    expect(err.responseCode).toBe(553);
    expect(String(err.response)).toMatch(/not owned by user/i);
  });

  it('signs outbound mail with the DKIM key from the vault, verifiable against the published record', async () => {
    const key = await createDkimKey(actorFor(orgId), domainId, 'e2e');
    const exp = await exportOpenDkim(orgId);
    // Write this run's export into its own subdirectory; the container merges subdirectories and reloads.
    fs.mkdirSync(DKIM_DIR, { recursive: true });
    fs.writeFileSync(`${DKIM_DIR}/KeyTable`, exp.keyTable.split('\n').filter((l) => l.includes(DOMAIN)).join('\n') + '\n');
    fs.writeFileSync(`${DKIM_DIR}/SigningTable`, exp.signingTable.split('\n').filter((l) => l.includes(DOMAIN)).join('\n') + '\n');
    for (const f of exp.files.filter((f) => f.path.includes(DOMAIN))) {
      const target = `${DKIM_DIR}/${f.path.replace('/etc/opendkim/', '')}`;
      fs.mkdirSync(target.slice(0, target.lastIndexOf('/')), { recursive: true });
      fs.writeFileSync(target, f.pem);
    }

    const rcpt = `dkim-${run}@outside.test`; // relayed to GreenMail by the dev container; never leaves the machine
    let signed: string | null = null;
    for (let attempt = 0; attempt < 8 && !signed; attempt++) {
      const subject = `dkim ${run} #${attempt}`;
      const sent = await submit(`alice@${DOMAIN}`, pw.alice).sendMail({ from: `Alice Ng <alice@${DOMAIN}>`, to: rcpt, subject, text: 'Signed hello' })
        .then(() => true, (e) => { if (e.responseCode >= 500) throw e; return false; }); // 4xx: deferred, try again
      if (!sent) { await sleep(2000); continue; }
      const gm = new ImapFlow({ ...GM, secure: false, auth: { user: rcpt, pass: 'x' }, logger: false });
      await gm.connect();
      const raw = await fetchRaw(gm, subject, 15000).finally(() => gm.logout().catch(() => undefined));
      if (raw && /^DKIM-Signature:/im.test(raw)) signed = raw;
      else await sleep(3000); // OpenDKIM reloads keys within ~5s of the export appearing
    }
    expect(signed, 'no DKIM-signed message arrived').toBeTruthy();
    expect(signed).toMatch(new RegExp(`d=${DOMAIN.replace(/\./g, '\\.')};`));
    expect(signed).toMatch(/s=e2e;/);

    const resolver = async (name: string, type: string) => {
      if (type === 'TXT' && name === key.dnsName) return [[key.public_txt]];
      throw Object.assign(new Error('not found'), { code: 'ENOTFOUND' });
    };
    const v = await dkimVerify(Buffer.from(signed!), { resolver });
    const r = v.results.find((x: any) => x.signingDomain === DOMAIN);
    expect(r?.status?.result).toBe('pass');
  }, 120000);

  /** Sends from alice and returns the raw message as GreenMail received it (outbound is relayed there in dev). */
  async function sendOut(rcpt: string, subject: string) {
    await submit(`alice@${DOMAIN}`, pw.alice).sendMail({ from: `alice@${DOMAIN}`, to: rcpt, subject, text: 'Routing check' });
    const gm = new ImapFlow({ ...GM, secure: false, auth: { user: rcpt, pass: 'x' }, logger: false });
    await gm.connect();
    return fetchRaw(gm, subject, 20000).finally(() => gm.logout().catch(() => undefined));
  }

  it('sends each domain from its own bound IP (HELO), and follows an owner move', async () => {
    const { rows } = await mailDb.query(`SELECT transport FROM mail_domains WHERE domain=$1`, [DOMAIN]);
    expect(rows[0].transport).toBe('ip1'); // bound by provisioning: first domain on the least-loaded IP
    const rcpt = `route-${run}@outside.test`;
    const first = await sendOut(rcpt, `route ${run} ip1`);
    expect(first).toMatch(/out1\.mailinfra\.test/);
    expect(first).not.toMatch(/out2\.mailinfra\.test/);

    await setDomainSendingIps(actorFor(orgId, 'owner'), domainId, [ipIds.ip2], 'e2e: move to ip2');
    expect((await mailDb.query(`SELECT transport FROM mail_domains WHERE domain=$1`, [DOMAIN])).rows[0].transport).toBe('ip2');
    // Postfix caches the last routing result per sender+recipient inside its long-lived processes (up to ~100 s idle),
    // so a move applies to new sender/recipient pairs at once and to repeated ones within a couple of minutes.
    const second = await sendOut(`route2-${run}@outside.test`, `route ${run} ip2`);
    expect(second).toMatch(/out2\.mailinfra\.test/);
    expect(second).not.toMatch(/out1\.mailinfra\.test/);
  }, 90000);

  it('refuses mail through a paused sending IP with a temporary error instead of sending it from another IP', async () => {
    const owner = actorFor(orgId, 'owner');
    // The domain is on ip2 alone after the move above. Give it a pool of two: alice always uses the same member.
    await setDomainSendingIps(owner, domainId, [ipIds.ip1, ipIds.ip2], 'e2e: pool of two');
    const which = async (n: number) => ((await sendOut(`pool${n}-${run}@outside.test`, `pool ${run} ${n}`)) ?? '').match(/out[12]\.mailinfra\.test/)?.[0];
    const first = await which(1);
    expect(first).toMatch(/^out[12]/);
    expect(await which(2)).toBe(first); // stable per mailbox, no per-message rotation
    const mine = first === 'out1.mailinfra.test' ? ipIds.ip1 : ipIds.ip2;

    await setSendingIpPaused(owner, mine, true, 'e2e: pause the IP alice uses');
    try {
      // Postfix refuses the message with a temporary error, so the sending tool keeps it and retries later.
      const err = await submit(`alice@${DOMAIN}`, pw.alice).sendMail({ from: `alice@${DOMAIN}`, to: `held-${run}@outside.test`, subject: `held ${run}`, text: 'Must wait' }).then(() => null, (e) => e);
      expect(err?.responseCode).toBe(450);
      expect(String(err?.response)).toMatch(/sending IP of this mailbox is paused/);
    } finally {
      await setSendingIpPaused(owner, mine, false, '');
    }
    expect(await which(3)).toBe(first);
  }, 120000);

  it('delivers postmaster@ and abuse@ of every domain to the platform postmaster', async () => {
    const subject = `postmaster ${run}`;
    await submit(`alice@${DOMAIN}`, pw.alice).sendMail({ from: `alice@${DOMAIN}`, to: [`postmaster@${DOMAIN}`, `abuse@${DOMAIN}`], subject, text: 'RFC 2142' });
    const gm = new ImapFlow({ ...GM, secure: false, auth: { user: 'postmaster@platform.mailinfra.test', pass: 'x' }, logger: false });
    await gm.connect();
    const raw = await fetchRaw(gm, subject, 20000).finally(() => gm.logout().catch(() => undefined));
    expect(raw, 'postmaster mail did not arrive').toBeTruthy();
    // Unknown addresses are still refused at RCPT (no catch-all).
    const err = await submit(`alice@${DOMAIN}`, pw.alice).sendMail({ from: `alice@${DOMAIN}`, to: `nobody-${run}@${DOMAIN}`, subject: 'x', text: 'x' }).then(() => null, (e) => e);
    expect(err?.responseCode).toBe(550);
  }, 60000);

  it('enforces the mailbox daily sending limit at submission: 450 over the limit, other mailboxes unaffected, new UTC day resets', async () => {
    const adapter = adapterFor(await loadProvider(providerId, orgId)) as DovecotSqlAdapter;
    // One kept-open connection per mailbox (one AUTH each): the server allows 20 AUTH commands a minute per client,
    // and the tests above have used most of them. If the allowance is used up, wait for the next minute.
    const kept = (user: string, pass: string) => nodemailer.createTransport({
      host: MTA.host, port: MTA.submission, secure: false, requireTLS: true, name: 'client.mailinfra.test', pool: true, maxConnections: 1,
      auth: { user, pass }, tls: { rejectUnauthorized: false },
    });
    const bobBox = kept(`bob@${DOMAIN}`, pw.bob); const aliceBox = kept(`alice@${DOMAIN}`, pw.alice);
    /** Resolves to null when the server accepted the message, or to the SMTP error. */
    const sendVia = async (box: ReturnType<typeof kept>, mail: { from: string; to: string | string[]; subject: string }) => {
      const once = () => box.sendMail({ ...mail, text: 'Limit check' }).then(() => null, (e) => e);
      let e = await once();
      if (e && /too many AUTH/i.test(String(e.message))) { await sleep(62000); e = await once(); }
      return e;
    };
    const bobSends = (subject: string, to: string | string[] = `alice@${DOMAIN}`) => sendVia(bobBox, { from: `bob@${DOMAIN}`, to, subject });
    const count = async (email: string) => (await mailDb.query(`SELECT sent FROM mail_send_counters WHERE email=$1 AND day=(now() AT TIME ZONE 'UTC')::date`, [email])).rows[0]?.sent ?? 0;

    // Provisioning writes the panel's daily limit to the mail server; alice's mail above was counted and stayed under it.
    expect((await mailDb.query(`SELECT daily_limit FROM mail_users WHERE email=$1`, [`alice@${DOMAIN}`])).rows[0].daily_limit).toBeGreaterThan(2);
    const aliceBefore = await count(`alice@${DOMAIN}`);
    expect(aliceBefore).toBeGreaterThan(2);

    await adapter.setMailboxDailyLimit(`bob@${DOMAIN}`, 2);
    try {
      expect(await adapter.mailboxSendingToday(`bob@${DOMAIN}`)).toEqual({ sentToday: 0, dailyLimit: 2 });
      expect(await bobSends(`limit ${run} 1`)).toBeNull();
      expect(await bobSends(`limit ${run} 2`)).toBeNull();
      // Third message of the day: a temporary error, so the sending tool keeps it and retries later. Not counted.
      const third = await bobSends(`limit ${run} 3`);
      expect(third?.responseCode).toBe(450);
      expect(String(third?.response)).toMatch(/4\.7\.1 .*Daily sending limit reached for this mailbox \(2 a day\), try again tomorrow/);
      expect(await adapter.mailboxSendingToday(`bob@${DOMAIN}`)).toEqual({ sentToday: 2, dailyLimit: 2 });

      // Another mailbox is unaffected, and nothing of bob's was moved onto it.
      expect(await sendVia(aliceBox, { from: `alice@${DOMAIN}`, to: `bob@${DOMAIN}`, subject: `limit ${run} alice` })).toBeNull();
      expect(await count(`alice@${DOMAIN}`)).toBe(aliceBefore + 1);

      // The count is per UTC day: with today's row moved to yesterday the mailbox may send again.
      await mailDb.query(`UPDATE mail_send_counters SET day = day - 1 WHERE email=$1 AND day=(now() AT TIME ZONE 'UTC')::date`, [`bob@${DOMAIN}`]);
      expect(await bobSends(`limit ${run} next day`)).toBeNull();
      expect(await count(`bob@${DOMAIN}`)).toBe(1);

      // Recipients are counted: two recipients with one place left are refused whole and add nothing.
      const two = await bobSends(`limit ${run} two`, [`alice@${DOMAIN}`, `second-${run}@outside.test`]);
      expect(two?.responseCode).toBe(450);
      expect(await count(`bob@${DOMAIN}`)).toBe(1);
      // A report to a role address always passes and is not counted.
      expect(await bobSends(`limit ${run} role`, `postmaster@${DOMAIN}`)).toBeNull();
      expect(await count(`bob@${DOMAIN}`)).toBe(1);

      // 0 means the mailbox may not send (as in the panel), which is not the same as "no limit".
      await adapter.setMailboxDailyLimit(`bob@${DOMAIN}`, 0);
      const zero = await bobSends(`limit ${run} zero`);
      expect(zero?.responseCode).toBe(450);
      expect(String(zero?.response)).toMatch(/Sending is turned off for this mailbox/);
    } finally {
      await adapter.setMailboxDailyLimit(`bob@${DOMAIN}`, null);
    }
    expect(await bobSends(`limit ${run} unlimited`)).toBeNull();

    // The limit given at creation is written with the mailbox, and a retry refreshes it without touching the password.
    const before = (await mailDb.query(`SELECT password_hash FROM mail_users WHERE email=$1`, [`bob@${DOMAIN}`])).rows[0].password_hash;
    await adapter.createMailbox({ email: `bob@${DOMAIN}`, firstName: 'Bob', lastName: 'Ito', password: 'Another-Password-9', dailyLimit: 15 });
    const after = (await mailDb.query(`SELECT password_hash, daily_limit FROM mail_users WHERE email=$1`, [`bob@${DOMAIN}`])).rows[0];
    expect(after).toEqual({ password_hash: before, daily_limit: 15 });
    await adapter.setMailboxDailyLimit(`bob@${DOMAIN}`, null);
    bobBox.close(); aliceBox.close();
  }, 240000);

  it('forwards a copy to the forwarding address while the mailbox keeps its own copy, and reports the sending history', async () => {
    const admin = actorFor(orgId, 'admin');
    const aliceId = (await one<{ id: string }>(`SELECT id FROM mailboxes WHERE email=$1`, [`alice@${DOMAIN}`]))!.id;
    // One kept-open connection (one AUTH), with the same wait as the limit test when the AUTH allowance is used up.
    const bobBox = nodemailer.createTransport({
      host: MTA.host, port: MTA.submission, secure: false, requireTLS: true, name: 'client.mailinfra.test', pool: true, maxConnections: 1,
      auth: { user: `bob@${DOMAIN}`, pass: pw.bob }, tls: { rejectUnauthorized: false },
    });
    const toAlice = async (subject: string) => {
      const once = () => bobBox.sendMail({ from: `bob@${DOMAIN}`, to: `alice@${DOMAIN}`, subject, text: 'Forwarding check' }).then(() => null, (e) => e);
      let e = await once();
      if (e && /too many AUTH/i.test(String(e.message))) { await sleep(62000); e = await once(); }
      expect(e, subject).toBeNull();
    };
    const inbox = async (who: 'alice' | 'bob', subject: string, timeoutMs = 20000) => {
      const c = new ImapFlow({ host: MTA.host, port: MTA.imap, secure: true, tls: { rejectUnauthorized: false }, auth: { user: `${who}@${DOMAIN}`, pass: pw[who] }, logger: false });
      await c.connect();
      return fetchRaw(c, subject, timeoutMs).finally(() => c.logout().catch(() => undefined));
    };
    const outside = async (rcpt: string, subject: string, timeoutMs = 20000) => {
      const gm = new ImapFlow({ ...GM, secure: false, auth: { user: rcpt, pass: 'x' }, logger: false });
      await gm.connect();
      return fetchRaw(gm, subject, timeoutMs).finally(() => gm.logout().catch(() => undefined));
    };
    const alias = async () => (await mailDb.query(`SELECT destination, active FROM mail_aliases WHERE source=$1`, [`alice@${DOMAIN}`])).rows[0] ?? null;

    try {
      // 1. To another mailbox on the same server: the row the panel writes is "alice, bob", and both get the message.
      expect((await setMailboxForwarding(admin, aliceId, `bob@${DOMAIN}`)).forward_to).toBe(`bob@${DOMAIN}`);
      expect(await alias()).toEqual({ destination: `alice@${DOMAIN}, bob@${DOMAIN}`, active: true });
      await toAlice(`forward ${run} local`);
      expect(await inbox('alice', `forward ${run} local`), 'the mailbox keeps its own copy').toContain('Forwarding check');
      expect(await inbox('bob', `forward ${run} local`), 'the copy arrives at the forwarding address').toContain('Forwarding check');

      // 2. To an outside address (relayed to GreenMail in dev): the original sender is kept, nothing is rewritten.
      const rcpt = `fwd-${run}@outside.test`;
      await setMailboxForwarding(admin, aliceId, rcpt);
      await toAlice(`forward ${run} outside`);
      expect(await inbox('alice', `forward ${run} outside`)).toBeTruthy();
      const copy = await outside(rcpt, `forward ${run} outside`);
      expect(copy, 'the copy did not arrive outside').toBeTruthy();
      expect(copy).toMatch(new RegExp(`^From: bob@${DOMAIN.replace(/\./g, '\\.')}`, 'm'));

      // 3. Off: the row is switched off, the mailbox still gets its mail, nothing more leaves.
      expect((await setMailboxForwarding(admin, aliceId, null)).forward_to).toBeNull();
      expect((await alias()).active).toBe(false);
      await toAlice(`forward ${run} off`);
      expect(await inbox('alice', `forward ${run} off`)).toBeTruthy();
      expect(await outside(rcpt, `forward ${run} off`, 4000)).toBeNull();
    } finally {
      bobBox.close();
      await mailDb.query(`UPDATE mail_aliases SET active=false WHERE source=$1`, [`alice@${DOMAIN}`]).catch(() => undefined);
    }

    // Sending history: what the server counted per UTC day, read in one query for both mailboxes.
    const adapter = adapterFor(await loadProvider(providerId, orgId)) as DovecotSqlAdapter;
    const counted = (await mailDb.query(`SELECT email, to_char(day, 'YYYY-MM-DD') AS day, sent FROM mail_send_counters
      WHERE email LIKE $1 AND day >= (now() AT TIME ZONE 'UTC')::date - 1 ORDER BY email, day`, [`%@${DOMAIN}`])).rows;
    const history = await adapter.mailboxSendingHistory([`Alice@${DOMAIN}`, `bob@${DOMAIN}`], 2);
    expect(history).toEqual(counted);
    expect(history.filter((h) => h.email === `bob@${DOMAIN}`)).toHaveLength(2); // the limit test moved one of bob's days to yesterday
    expect(history.find((h) => h.email === `alice@${DOMAIN}`)!.sent).toBeGreaterThan(2);
    expect((await adapter.mailboxSendingHistory([`bob@${DOMAIN}`], 1)).map((h) => h.email)).toEqual([`bob@${DOMAIN}`]);
    await adapter.close();
  }, 240000);

  it('deployment check: not an open relay, TLS before AUTH, unauthenticated submission refused', async () => {
    // Both sending IPs added in beforeAll are checked: the first against the server hostname, the second against its own PTR.
    const ptrs: Record<string, string> = { '192.0.2.1': 'mx.mailinfra.test', '192.0.2.2': 'out2.mailinfra.test' };
    const lookup = { reverse: async (ip: string) => (ptrs[ip] ? [ptrs[ip]] : []), a: async (n: string) => Object.keys(ptrs).filter((ip) => ptrs[ip] === n) };
    const r = await runServerCheck(actorFor(orgId), providerId, lookup);
    const s = Object.fromEntries(r.checks.map((c) => [c.id, c.status]));
    expect(s).toMatchObject({
      mx_banner: 'pass', mx_auth_plaintext: 'pass', open_relay: 'pass', mx_tls: 'warn',
      sub_auth_plaintext: 'pass', sub_auth: 'pass', sub_unauth: 'pass', ptr: 'pass', 'ptr:192.0.2.2': 'pass',
      sub_tls: 'fail', // self-signed dev certificate: correctly not production-ready
      imap_tls: 'warn',
    });
    expect(r.ready).toBe(false);
    const stored = await one(`SELECT server_check, server_checked_at FROM providers WHERE id=$1`, [providerId]);
    expect(stored!.server_check.checks).toHaveLength(r.checks.length);
    expect(await one(`SELECT 1 FROM audit_logs WHERE action='provider.server_check'`)).toBeTruthy();
  });
});

describe('deployment check catches a misconfigured server', () => {
  it('flags an open relay, missing STARTTLS, plaintext AUTH and missing PTR', async () => {
    const { SMTPServer } = await import('smtp-server');
    // Deliberately broken server: no TLS, AUTH over plaintext, accepts any recipient without login.
    const srv = new SMTPServer({ disabledCommands: ['STARTTLS'], allowInsecureAuth: true, authOptional: true, logger: false,
      onAuth: (_a, _s, cb) => cb(null, { user: 'x' }), onData: (st, _s, cb) => { st.resume(); st.on('end', () => cb()); } });
    await new Promise<void>((r) => srv.listen(0, '127.0.0.1', () => r()));
    const port = (srv.server.address() as net.AddressInfo).port;
    try {
      const { checkMailServer } = await import('../src/lib/mtaCheck.js');
      const r = await checkMailServer({ host: '127.0.0.1', hostname: 'mx.broken.test', mxPort: port, submissionPort: port, imapPort: null,
        ip: '198.51.100.7', heloName: 'probe.mailinfra.test', timeoutMs: 4000, lookup: { reverse: async () => [], a: async () => [] } });
      const s = Object.fromEntries(r.checks.map((c) => [c.id, c.status]));
      expect(s.open_relay).toBe('fail');
      expect(r.checks.find((c) => c.id === 'open_relay')!.detail).toMatch(/OPEN RELAY/);
      expect(s.mx_auth_plaintext).toBe('fail');
      expect(s.mx_tls).toBe('fail');
      expect(s.sub_auth_plaintext).toBe('fail');
      expect(s.ptr).toBe('fail');
      expect(r.ready).toBe(false);
    } finally {
      await new Promise<void>((r) => srv.close(() => r()));
    }
  });
});
