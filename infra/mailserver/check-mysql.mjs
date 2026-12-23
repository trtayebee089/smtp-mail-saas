#!/usr/bin/env node
// End-to-end check of the mail server reading its mailboxes from MySQL (MAILDB_DRIVER=mysql). Dev machine only.
//
//   node infra/mailserver/check-mysql.mjs            (from the repository root; add --keep to leave the test rows)
//
// Needs Docker with the compose project "mailinfra": the MySQL service (profile "laravel"), GreenMail, and the
// api-laravel image (the mailbox rows are written by the real Laravel DovecotSqlAdapter through a mysql:// URL).
// What it does, in order:
//   1. creates the scratch database mailserver_dev_mysql, loads docs/mailserver/mailserver-schema.mysql.sql and the
//      two least-privilege users of roles.mysql.sql (dev passwords), and checks what those users may not do;
//   2. starts the second mail server container (compose service mailserver-mysql, profile mta-mysql, ports 22525 /
//      22587 / 22143 / 22993). The Postgres-backed dev container is not touched;
//   3. runs the checks below against the real Postfix + Dovecot and prints PASS/FAIL per check.
// It never touches the `mailinfra` database or any *_test database. Exit code 0 only when every check passed.
import { execFileSync, spawnSync } from 'node:child_process';
import crypto from 'node:crypto';
import fs from 'node:fs';
import net from 'node:net';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { ImapFlow } from 'imapflow';
import nodemailer from 'nodemailer';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const DB = 'mailserver_dev_mysql';
const ROOT_PW = 'mailinfra_root_dev';                    // dev MySQL root password from docker-compose.yml
const READER_PW = 'mail_reader_dev';                      // must match DB_PASSWORD of mailserver-mysql in docker-compose.yml
const PROVISIONER_PW = 'mail_provisioner_dev';
const MTA = { host: '127.0.0.1', mx: 22525, submission: 22587, imap: 22993 };
const SERVICE = 'mailserver-mysql';
const MAPS = '/etc/postfix';
const keep = process.argv.includes('--keep');
const run = crypto.randomBytes(3).toString('hex');
const DOMAIN = `e2e-${run}.mysql.test`;
const alice = `alice@${DOMAIN}`, bob = `bob@${DOMAIN}`;
const pw = { alice: `Pw-${crypto.randomBytes(9).toString('base64url')}`, bob: `Pw-${crypto.randomBytes(9).toString('base64url')}` };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

const compose = (args, opts = {}) => execFileSync('docker', ['compose', '-p', 'mailinfra', ...args], { cwd: ROOT, encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'], ...opts });
/** SQL on the dev MySQL server as a given user; returns stdout, throws with the server's message on an error. */
function sql(text, { user = 'root', password = ROOT_PW, db = DB } = {}) {
  const r = spawnSync('docker', ['compose', '-p', 'mailinfra', 'exec', '-T', '-e', `MYSQL_PWD=${password}`, 'mysql', 'mysql', `-u${user}`, '-N', '-B', ...(db ? [db] : [])],
    { cwd: ROOT, input: text, encoding: 'utf8' });
  if (r.status !== 0) throw new Error((r.stderr || r.stdout || 'mysql failed').trim());
  return r.stdout.trim();
}
/** Calls methods of the real Laravel adapter (apps/api-laravel) against the MySQL mail database, as the provisioner. */
function adapter(calls) {
  const php = `require 'vendor/autoload.php';
    $a = new App\\Providers\\Mail\\DovecotSqlAdapter(['id' => 'check', 'kind' => 'dovecot_sql', 'config' => [], 'secret_credential_id' => 'x',
      'smtp_host' => '127.0.0.1', 'smtp_port' => 22587, 'smtp_security' => 'starttls', 'imap_host' => '127.0.0.1', 'imap_port' => 22993], fn () => getenv('MAILDB_URL'));
    $out = [];
    foreach (json_decode(stream_get_contents(STDIN), true) as [$method, $args]) { $out[] = $a->{$method}(...$args); }
    echo "\\nRESULT:" . json_encode($out);`;
  const r = spawnSync('docker', ['compose', '-p', 'mailinfra', '--profile', 'laravel', 'run', '--rm', '--no-deps', '-T',
    '-e', `MAILDB_URL=mysql://mailinfra_provisioner:${PROVISIONER_PW}@mysql:3306/${DB}`, 'api-laravel', 'php', '-r', php],
  { cwd: ROOT, input: JSON.stringify(calls), encoding: 'utf8' });
  const m = /\nRESULT:(.*)$/s.exec(r.stdout || '');
  if (r.status !== 0 || !m) throw new Error(`adapter call failed: ${(r.stderr || '').split('\n').filter((l) => !/Container|^\s*$/.test(l)).join(' ').slice(0, 500)} ${(r.stdout || '').slice(0, 500)}`);
  return JSON.parse(m[1]);
}
const inServer = (...cmd) => spawnSync('docker', ['compose', '-p', 'mailinfra', 'exec', '-T', SERVICE, ...cmd], { cwd: ROOT, encoding: 'utf8' });
const postmap = (key, map) => inServer('postmap', '-q', key, `mysql:${MAPS}/mysql-${map}.cf`).stdout.trim();

const submit = (user, pass) => nodemailer.createTransport({
  host: MTA.host, port: MTA.submission, secure: false, requireTLS: true, name: 'client.mailinfra.test',
  auth: { user, pass }, tls: { rejectUnauthorized: false }, connectionTimeout: 30000, greetingTimeout: 30000, socketTimeout: 60000,
});
/** Sends one message (a new connection each time); resolves to null when accepted, or to the SMTP error. */
async function send(from, pass, to, subject, extra = {}) {
  const once = () => submit(from, pass).sendMail({ from, to, subject, text: 'MySQL check', ...extra }).then(() => null, (e) => e);
  let e = await once();
  // The server allows 20 AUTH commands a minute per client address; when this script is faster than that, wait a minute.
  if (e && /too many AUTH/i.test(String(e.message))) { await sleep(62000); e = await once(); }
  return e;
}
async function imapFind(user, pass, subject, timeoutMs = 20000) {
  const c = new ImapFlow({ host: MTA.host, port: MTA.imap, secure: true, tls: { rejectUnauthorized: false }, auth: { user, pass }, logger: false });
  await c.connect();
  try {
    const until = Date.now() + timeoutMs;
    while (Date.now() < until) {
      const lock = await c.getMailboxLock('INBOX');
      try {
        const uids = (await c.search({ subject }, { uid: true })) || [];
        if (uids.length) { const m = await c.fetchOne(String(uids[uids.length - 1]), { source: true }, { uid: true }); if (m && m.source) return m.source.toString(); }
      } finally { lock.release(); }
      await sleep(500);
    }
    return null;
  } finally { await c.logout().catch(() => undefined); }
}
/** A raw SMTP dialogue on port 25 (no AUTH there): returns the reply to each command. */
function smtp25(lines) {
  return new Promise((resolve, reject) => {
    const s = net.connect(MTA.mx, MTA.host); const replies = []; let buf = ''; let i = 0;
    s.setTimeout(20000, () => { s.destroy(); reject(new Error('port 25 timeout')); });
    s.on('error', reject);
    s.on('data', (d) => {
      buf += d.toString();
      const all = buf.split('\r\n'); const last = all[all.length - 2];
      if (!buf.endsWith('\r\n') || !last || !/^\d{3} /.test(last)) return;
      replies.push(buf.trim()); buf = '';
      if (i < lines.length) s.write(`${lines[i++]}\r\n`); else { s.end(); resolve(replies); }
    });
  });
}

let failed = 0; let passed = 0;
async function check(name, fn) {
  try { const detail = await fn(); passed++; console.log(`PASS  ${name}${detail ? `  [${detail}]` : ''}`); }
  catch (e) { failed++; console.log(`FAIL  ${name}\n      ${String(e && e.message ? e.message : e).split('\n').join('\n      ')}`); }
}
const must = (cond, message) => { if (!cond) throw new Error(message); };
const counter = (email) => Number(sql(`SELECT COALESCE((SELECT sent FROM mail_send_counters WHERE email='${email}' AND day=UTC_DATE()), 0)`));

// ---------------------------------------------------------------------------------------------------------------
console.log(`MySQL mail server check, run ${run}, domain ${DOMAIN}\n`);

// 1. Scratch database, schema, least-privilege users.
sql(`CREATE DATABASE IF NOT EXISTS \`${DB}\``, { db: null });
sql(fs.readFileSync(path.join(ROOT, 'docs/mailserver/mailserver-schema.mysql.sql'), 'utf8'));
sql(fs.readFileSync(path.join(ROOT, 'docs/mailserver/mailserver-schema.mysql.sql'), 'utf8')); // safe to run again
const roles = fs.readFileSync(path.join(ROOT, 'docs/mailserver/roles.mysql.sql'), 'utf8')
  .replaceAll('`mailserver`', `\`${DB}\``).replace('change-me-reader', READER_PW).replace('change-me-provisioner', PROVISIONER_PW);
sql(`${roles}\nALTER USER 'mail_reader'@'%' IDENTIFIED BY '${READER_PW}';\nALTER USER 'mailinfra_provisioner'@'%' IDENTIFIED BY '${PROVISIONER_PW}';`, { db: null });
console.log(`prepared  database ${DB}: schema loaded twice (idempotent), users mail_reader and mailinfra_provisioner`);

// 2. The MySQL-backed mail server container.
compose(['--profile', 'mta-mysql', 'up', '-d', '--build', SERVICE], { stdio: ['ignore', 'ignore', 'pipe'] });
let health = '';
for (let i = 0; i < 60 && health !== 'healthy'; i++) {
  const id = compose(['--profile', 'mta-mysql', 'ps', '-q', SERVICE]).trim();
  health = id ? execFileSync('docker', ['inspect', '-f', '{{.State.Health.Status}}', id], { encoding: 'utf8' }).trim() : '';
  if (id && execFileSync('docker', ['inspect', '-f', '{{.State.Status}}', id], { encoding: 'utf8' }).trim() === 'exited') { health = 'exited'; break; }
  if (health !== 'healthy') await sleep(3000);
}
console.log(`started   ${SERVICE}: ${health}\n`);
if (health !== 'healthy') { console.log(compose(['--profile', 'mta-mysql', 'logs', '--tail', '40', SERVICE])); process.exit(1); }

await check('the container reads MySQL: map set and Dovecot driver picked from MAILDB_DRIVER', async () => {
  const main = inServer('postconf', '-h', 'virtual_mailbox_domains', 'sender_dependent_default_transport_maps', 'smtpd_sender_login_maps').stdout.trim().split('\n');
  must(main.every((l) => l.startsWith('mysql:/etc/postfix/mysql-')), `Postfix maps are not the mysql set: ${main.join(' | ')}`);
  const dovecot = inServer('sh', '-c', 'grep -c "^driver = mysql" /etc/dovecot/dovecot-sql.conf.ext').stdout.trim();
  must(dovecot === '1', 'Dovecot driver is not mysql');
  const logs = compose(['--profile', 'mta-mysql', 'logs', SERVICE]);
  must(/Mailbox database: mysql at mysql:3306\/mailserver_dev_mysql/.test(logs), 'start log does not name the MySQL database');
  return main[0];
});

await check('an unknown MAILDB_DRIVER stops the container at once with a clear message', async () => {
  const r = spawnSync('docker', ['compose', '-p', 'mailinfra', '--profile', 'mta-mysql', 'run', '--rm', '--no-deps', '-T', '-e', 'MAILDB_DRIVER=oracle', SERVICE], { cwd: ROOT, encoding: 'utf8' });
  must(r.status === 1, `exit code ${r.status}`);
  must(/MAILDB_DRIVER must be 'pgsql' or 'mysql' \(got 'oracle'\)/.test(r.stderr + r.stdout), `message: ${(r.stderr + r.stdout).slice(-300)}`);
  return 'exit 1';
});

await check('least privilege: the mail server user cannot change mailboxes; the panel user cannot delete or write counters', async () => {
  const refused = (text, who) => { try { sql(text, who); return false; } catch (e) { return /denied/i.test(e.message); } };
  const reader = { user: 'mail_reader', password: READER_PW }, prov = { user: 'mailinfra_provisioner', password: PROVISIONER_PW };
  must(refused(`UPDATE mail_users SET daily_limit = NULL`, reader), 'mail_reader could UPDATE mail_users');
  must(refused(`INSERT INTO mail_domains (domain) VALUES ('x.example')`, reader), 'mail_reader could INSERT mail_domains');
  must(refused(`DELETE FROM mail_send_counters`, reader), 'mail_reader could DELETE counters');
  must(refused(`UPDATE mail_transport_state SET paused = false`, reader), 'mail_reader could UPDATE mail_transport_state');
  must(refused(`DELETE FROM mail_users`, prov), 'provisioner could DELETE mail_users');
  must(refused(`INSERT INTO mail_send_counters (email, day, sent) VALUES ('x@x.example', UTC_DATE(), 1)`, prov), 'provisioner could write counters');
  must(refused(`SELECT 1 FROM mailinfra.users LIMIT 1`, { ...prov, db: null }), 'provisioner could read the panel database');
});

// 3. Mailboxes written the way the panel writes them: the Laravel adapter, mysql:// URL, provisioner user.
await check('the Laravel adapter creates the domain and two mailboxes in MySQL (bcrypt {BLF-CRYPT} hashes, pool ip1+ip2)', async () => {
  const out = adapter([
    ['createMailbox', [{ email: alice, firstName: 'Alice', lastName: 'Ng', password: pw.alice, domainTransports: ['ip1', 'ip2'] }]],
    ['createMailbox', [{ email: bob, firstName: 'Bob', lastName: 'Ito', password: pw.bob, domainTransports: [] }]],
    ['healthCheck', []],
  ]);
  must(out[0].state === 'active' && out[1].state === 'active', JSON.stringify(out));
  must(out[2].ok === true, out[2].message);
  const rows = sql(`SELECT CONCAT(email, ' ', LEFT(password_hash, 18), ' ', active) FROM mail_users WHERE domain='${DOMAIN}' ORDER BY email`).split('\n');
  must(rows.length === 2 && rows.every((r) => /\{BLF-CRYPT\}\$2y\$12\$ 1$/.test(r)), rows.join(' | '));
  must(!sql(`SELECT password_hash FROM mail_users WHERE domain='${DOMAIN}'`).includes(pw.alice), 'plain password stored');
  const d = sql(`SELECT CONCAT(transport, ' ', CAST(transports AS CHAR)) FROM mail_domains WHERE domain='${DOMAIN}'`);
  must(d === 'ip1 ["ip1", "ip2"]', d);
  return out[2].message;
});

await check('SMTP AUTH on the submission port: right password accepted, wrong password refused', async () => {
  await submit(alice, pw.alice).verify();
  const bad = await submit(alice, 'definitely-wrong').verify().then(() => null, (e) => e);
  must(bad && bad.responseCode === 535, `wrong password gave ${bad ? bad.responseCode : 'success'}`);
  // Dovecot delays logins after a failure (auth penalty), so the next one can be slow; it must still work.
  await submit(alice, pw.alice).verify();
  return 'ok / 535 / ok';
});

await check('a message to a local mailbox is delivered (LMTP) and readable over IMAP', async () => {
  const subject = `local delivery ${run}`;
  const err = await send(alice, pw.alice, bob, subject, { text: 'Hello Bob from MySQL' });
  must(!err, `submission refused: ${err && err.response}`);
  const raw = await imapFind(bob, pw.bob, subject);
  must(raw && raw.includes('Hello Bob from MySQL'), 'message not found in bob\'s INBOX');
  must(/Authentication-Results: mx\.mailinfra\.test/.test(raw), 'no Authentication-Results header');
  const wrongImap = await imapFind(bob, 'wrong-password', subject, 1000).then(() => null, (e) => e);
  must(wrongImap, 'IMAP accepted a wrong password');
});

await check('a mailbox cannot send as another address, nor from a sender domain the server does not host', async () => {
  const spoof = await send(alice, pw.alice, bob, 'spoof', { from: bob, envelope: { from: bob, to: [bob] } });
  must(spoof && spoof.responseCode === 553 && /not owned by user/i.test(spoof.response), `as bob: ${spoof && spoof.response}`);
  const foreign = `someone@not-hosted-${run}.example`;
  const f = await send(alice, pw.alice, bob, 'foreign sender', { from: foreign, envelope: { from: foreign, to: [bob] } });
  must(f && f.responseCode === 553, `foreign sender domain: ${f ? f.response : 'accepted'}`);
  must(postmap(`not-hosted-${run}.example`, 'domains') === '' && postmap(DOMAIN, 'domains') === '1', 'domains map');
  return '553 twice';
});

await check('port 25: no relay for outsiders, unknown local mailbox refused, postmaster@ of a hosted domain accepted', async () => {
  const r = await smtp25(['EHLO probe.mailinfra.test', `MAIL FROM:<${alice}>`, 'RCPT TO:<victim@outside-relay.example>', 'RSET',
    `MAIL FROM:<${alice}>`, `RCPT TO:<nobody-${run}@${DOMAIN}>`, 'RSET', `MAIL FROM:<${alice}>`, `RCPT TO:<postmaster@${DOMAIN}>`, 'QUIT']);
  must(/^(454|554) /.test(r[3]) && /Relay access denied/i.test(r[3]), `relay attempt: ${r[3]}`);
  must(/^550 /.test(r[6]), `unknown mailbox: ${r[6]}`);
  must(/^250 /.test(r[9]), `postmaster@: ${r[9]}`);
  must(!/AUTH/.test(r[1]), 'AUTH is offered on port 25 before TLS');
  must(postmap(`postmaster@${DOMAIN}`, 'aliases') === 'postmaster@platform.mailinfra.test' && postmap(`abuse@${DOMAIN}`, 'aliases') === 'postmaster@platform.mailinfra.test', 'aliases map');
  must(postmap(`sales@${DOMAIN}`, 'aliases') === '' && postmap(`postmaster@not-hosted-${run}.example`, 'aliases') === '', 'aliases map answers for others');
  return r[3].slice(0, 40);
});

await check('sender transport: each mailbox maps to one fixed IP of its domain\'s pool, stable on every lookup', async () => {
  const a1 = postmap(alice, 'sender-transport'), b1 = postmap(bob, 'sender-transport');
  must(/^ip[12]:$/.test(a1) && /^ip[12]:$/.test(b1), `alice=${a1} bob=${b1}`);
  for (let i = 0; i < 5; i++) must(postmap(alice, 'sender-transport') === a1 && postmap(bob, 'sender-transport') === b1, 'lookup changed between calls');
  must(postmap(alice.toUpperCase().replace(DOMAIN.toUpperCase(), DOMAIN), 'sender-transport') === a1, 'local part case changes the IP');
  // 40 mailbox names over a pool of two: both members are used, each name always the same one.
  const spread = new Set(); for (let i = 0; i < 40; i++) spread.add(postmap(`user${i}@${DOMAIN}`, 'sender-transport'));
  must(spread.size === 2 && [...spread].every((t) => /^ip[12]:$/.test(t)), `pool spread: ${[...spread].join(',')}`);
  // A pool of one, then no pool (server default IP = no answer), then back.
  adapter([['setDomainTransports', [DOMAIN, ['ip2']]]]);
  must(postmap(alice, 'sender-transport') === 'ip2:' && postmap(bob, 'sender-transport') === 'ip2:', 'pool of one');
  adapter([['setDomainTransports', [DOMAIN, []]]]);
  must(postmap(alice, 'sender-transport') === '', 'empty pool must give no transport (default IP)');
  must(postmap(`x@not-hosted-${run}.example`, 'sender-transport') === '', 'foreign domain got a transport');
  adapter([['setDomainTransports', [DOMAIN, ['ip1', 'ip2']]]]);
  must(postmap(alice, 'sender-transport') === a1, 'same pool gives another member than before');
  return `alice ${a1} bob ${b1}`;
});

await check('a paused sending IP: the lookup answers the temporary error, submission gets 450, nothing is re-routed', async () => {
  const mine = postmap(alice, 'sender-transport').replace(':', '');
  const other = mine === 'ip1' ? 'ip2' : 'ip1';
  adapter([['setTransportPaused', [mine, true]]]);
  try {
    must(postmap(alice, 'sender-transport') === 'retry:4.7.1 The sending IP of this mailbox is paused', `lookup: ${postmap(alice, 'sender-transport')}`);
    // A mailbox on the other IP of the pool is not affected, and alice is not moved onto it.
    const onOther = [...Array(40).keys()].map((i) => `user${i}@${DOMAIN}`).find((u) => postmap(u, 'sender-transport') === `${other}:`);
    must(onOther, 'no mailbox name maps to the other IP');
    const err = await send(alice, pw.alice, `held-${run}@outside.test`, `held ${run}`);
    must(err && err.responseCode === 450 && /sending IP of this mailbox is paused/.test(err.response), `submission: ${err ? err.response : 'accepted'}`);
  } finally { adapter([['setTransportPaused', [mine, false]]]); }
  must(postmap(alice, 'sender-transport') === `${mine}:`, 'after resume the mailbox is not back on its own IP');
  const err = await send(alice, pw.alice, `resumed-${run}@outside.test`, `resumed ${run}`);
  must(!err, `after resume: ${err && err.response}`);
  return `paused ${mine}: 450`;
});

await check('daily sending limit 2: the third message of the day is deferred with 450, another mailbox is unaffected', async () => {
  adapter([['setMailboxDailyLimit', [bob, 2]]]);
  sql(`DELETE FROM mail_send_counters WHERE email='${bob}'`);
  const before = counter(alice);
  for (const n of [1, 2]) { const e = await send(bob, pw.bob, alice, `limit ${run} ${n}`); must(!e, `message ${n}: ${e && e.response}`); }
  const third = await send(bob, pw.bob, alice, `limit ${run} 3`);
  must(third && third.responseCode === 450, `third message: ${third ? third.response : 'accepted'}`);
  must(/4\.7\.1 .*Daily sending limit reached for this mailbox \(2 a day\), try again tomorrow/.test(third.response), third.response);
  must(counter(bob) === 2, `bob's count is ${counter(bob)}, expected 2 (a refused message must not be counted)`);
  must(await imapFind(alice, pw.alice, `limit ${run} 2`) !== null, 'the second message was not delivered');
  must(await imapFind(alice, pw.alice, `limit ${run} 3`, 3000) === null, 'the refused third message was delivered');
  const a = await send(alice, pw.alice, bob, `limit ${run} alice`);
  must(!a, `alice (no limit set) was refused: ${a && a.response}`);
  must(counter(alice) === before + 1, 'alice\'s mail is not counted');
  return third.response.replace(/\s+/g, ' ').slice(0, 110);
});

await check('the count is per UTC day: with the counter row moved to yesterday the mailbox sends again', async () => {
  sql(`UPDATE mail_send_counters SET day = UTC_DATE() - INTERVAL 1 DAY WHERE email='${bob}' AND day = UTC_DATE()`);
  const e = await send(bob, pw.bob, alice, `limit ${run} next day`);
  must(!e, `after the date change: ${e && e.response}`);
  must(counter(bob) === 1, `today's count is ${counter(bob)}, expected 1`);
  must(sql(`SELECT sent FROM mail_send_counters WHERE email='${bob}' AND day = UTC_DATE() - INTERVAL 1 DAY`) === '2', 'yesterday\'s row changed');
});

await check('recipients are counted, a message over the rest of the limit is refused whole, role addresses are not counted, limit 0 blocks', async () => {
  // bob: limit 2, 1 used today. Two recipients would make 3.
  const two = await send(bob, pw.bob, [alice, `second-${run}@outside.test`], `limit ${run} two rcpt`);
  must(two && two.responseCode === 450, `two recipients with one place left: ${two ? two.response : 'accepted'}`);
  must(counter(bob) === 1, `count after the refused message is ${counter(bob)}`);
  const role = await send(bob, pw.bob, `postmaster@${DOMAIN}`, `limit ${run} role`);
  must(!role, `mail to postmaster@ was refused: ${role && role.response}`);
  must(counter(bob) === 1, 'mail to postmaster@ was counted');
  adapter([['setMailboxDailyLimit', [bob, 3]]]);
  const ok = await send(bob, pw.bob, [alice, `second-${run}@outside.test`], `limit ${run} two rcpt ok`);
  must(!ok, `two recipients within the limit: ${ok && ok.response}`);
  must(counter(bob) === 3, `count is ${counter(bob)}, expected 3 (1 + 2 recipients)`);
  adapter([['setMailboxDailyLimit', [bob, 0]]]);
  sql(`DELETE FROM mail_send_counters WHERE email='${bob}'`);
  const zero = await send(bob, pw.bob, alice, `limit ${run} zero`);
  must(zero && zero.responseCode === 450 && /Sending is turned off for this mailbox/.test(zero.response), `limit 0: ${zero ? zero.response : 'accepted'}`);
  adapter([['setMailboxDailyLimit', [bob, null]]]);
  const none = await send(bob, pw.bob, alice, `limit ${run} none`);
  must(!none, `no limit set: ${none && none.response}`);
});

await check('fail closed: when the limit check cannot reach the database the message is deferred (451), not let through', async () => {
  // Point only the policy service at a closed port; Postfix and Dovecot keep their own settings.
  inServer('sh', '-c', 'cp -p /etc/mailserver/policy.env /tmp/policy.env.bak && sed -i "s/^DB_PORT=.*/DB_PORT=1/" /etc/mailserver/policy.env && postfix reload >/dev/null 2>&1');
  await sleep(1500);
  let e;
  try { e = await send(alice, pw.alice, bob, `limit ${run} db down`); }
  finally { inServer('sh', '-c', 'cp -p /tmp/policy.env.bak /etc/mailserver/policy.env && rm -f /tmp/policy.env.bak && postfix reload >/dev/null 2>&1'); await sleep(1500); }
  must(e && e.responseCode === 451 && /Sending limit check is temporarily unavailable/.test(e.response), `with the database unreachable: ${e ? e.response : 'ACCEPTED'}`);
  const again = await send(alice, pw.alice, bob, `limit ${run} db back`);
  must(!again, `after the database is back: ${again && again.response}`);
  return e.response.replace(/\s+/g, ' ').slice(0, 100);
});

if (!keep) {
  sql(`DELETE FROM mail_send_counters WHERE email LIKE '%@${DOMAIN}'; DELETE FROM mail_users WHERE domain='${DOMAIN}'; DELETE FROM mail_domains WHERE domain='${DOMAIN}';
       UPDATE mail_transport_state SET paused = false WHERE transport IN ('ip1','ip2');`);
}
console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
