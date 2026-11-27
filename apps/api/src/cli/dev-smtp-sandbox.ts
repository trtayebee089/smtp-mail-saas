/**
 * LOCAL DEVELOPMENT ONLY: a sandbox SMTP submission server (STARTTLS, self-signed cert, AUTH PLAIN/LOGIN)
 * for exercising the verify/test workflow end to end without touching real infrastructure.
 * Messages are accepted and discarded. Never deploy this.
 *
 *   SANDBOX_USERS="a@sandbox.test:Pass-1234,b@sandbox.test:Pass-5678" npm run sandbox:smtp -w apps/api
 *
 * The API must run with SMTP_PROBE_ALLOW_INVALID_CERTS=true (refused when NODE_ENV=production).
 *
 * Optional: SANDBOX_DELIVER_IMAP=127.0.0.1:13143 delivers mail for *@seed.test into the local GreenMail container
 * (recipients whose local part contains "junk" go to the Junk folder), so placement tests can be demoed end to end.
 */
import { config as loadDotenv } from 'dotenv';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { SMTPServer } from 'smtp-server';
loadDotenv({ path: path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../../../.env') });
import selfsigned from 'selfsigned';
import { ImapFlow } from 'imapflow';

const deliver = process.env.SANDBOX_DELIVER_IMAP?.split(':');
async function deliverToSeed(to: string, raw: string) {
  if (!deliver || !to.endsWith('@seed.test')) return;
  const junk = to.split('@')[0].includes('junk');
  const c = new ImapFlow({ host: deliver[0], port: Number(deliver[1]), secure: false, auth: { user: to, pass: 'x' }, logger: false });
  await c.connect();
  if (junk) { try { await c.mailboxCreate('Junk'); } catch { /* exists */ } }
  const auth = `Authentication-Results: sandbox; spf=pass; dkim=${junk ? 'none' : 'pass'}; dmarc=${junk ? 'fail' : 'pass'}\r\n`;
  await c.append(junk ? 'Junk' : 'INBOX', auth + raw);
  await c.logout();
  console.log(`[sandbox] delivered to ${to} → ${junk ? 'Junk' : 'INBOX'}`);
}

if (process.env.NODE_ENV === 'production') throw new Error('The SMTP sandbox must never run in production');
const port = Number(process.env.SANDBOX_SMTP_PORT ?? 2587);
const users = new Map(
  (process.env.SANDBOX_USERS ?? '').split(',').map((p) => p.trim()).filter(Boolean).map((p) => {
    const i = p.indexOf(':');
    return [p.slice(0, i).toLowerCase(), p.slice(i + 1)] as const;
  }),
);
const pems = selfsigned.generate([{ name: 'commonName', value: 'localhost' }], { days: 30, keySize: 2048 });
const server = new SMTPServer({
  key: pems.private, cert: pems.cert, authMethods: ['PLAIN', 'LOGIN'], logger: false, banner: 'MailInfra dev sandbox',
  onAuth(auth, _s, cb) {
    const ok = users.get((auth.username ?? '').toLowerCase()) === auth.password;
    console.log(`[sandbox] AUTH ${auth.username} → ${ok ? 'ok' : 'rejected'}`);
    return ok ? cb(null, { user: auth.username }) : cb(Object.assign(new Error('Invalid credentials'), { responseCode: 535 }));
  },
  onData(stream, s, cb) {
    let raw = ''; stream.on('data', (c) => (raw += c));
    stream.on('end', async () => {
      console.log(`[sandbox] accepted message from ${s.envelope.mailFrom && (s.envelope.mailFrom as any).address}`);
      for (const r of s.envelope.rcptTo) await deliverToSeed(r.address, raw).catch((e) => console.log(`[sandbox] seed delivery failed: ${e.message}`));
      cb();
    });
  },
});
server.listen(port, '127.0.0.1', () => console.log(`[sandbox] SMTP sandbox on 127.0.0.1:${port} (STARTTLS) with ${users.size} user(s)`));
