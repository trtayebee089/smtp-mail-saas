import { SMTPServer } from 'smtp-server';
import selfsigned from 'selfsigned';
import type { AddressInfo } from 'node:net';
import { migrate } from '../src/db/migrate.js';
import { getPool, one, q } from '../src/db/pool.js';
import { hashPassword } from '../src/lib/passwords.js';
import type { Actor } from '../src/services/audit.js';
import type { DnsLookup } from '../src/lib/dnsHealth.js';

let migrated = false;
export async function resetDb() {
  if (!migrated) { await migrate(() => undefined); migrated = true; }
  await q(`TRUNCATE audit_logs, email_events, suppressions, smtp_tests, provisioning_jobs, provisioning_batches, dns_check_runs,
    domain_dns_records, mailboxes, domains, providers, credentials, api_tokens, sessions, users, organizations RESTART IDENTITY CASCADE`);
  const org = await one(`INSERT INTO organizations (name) VALUES ('Test Org') RETURNING id`);
  return org!.id as string;
}

export async function makeUser(orgId: string, role: Actor['role'], email = `${role}@example.com`, password = 'correct-horse-battery') {
  const u = await one(`INSERT INTO users (org_id, email, name, role, password_hash) VALUES ($1,$2,$3,$4,$5) RETURNING id`,
    [orgId, email, role, role, await hashPassword(password)]);
  return { id: u!.id as string, email, password };
}

export const actorFor = (orgId: string, role: Actor['role'] = 'owner', userId: string | null = null): Actor =>
  ({ orgId, role, userId, label: `${role}@example.com` });

/** A DNS fake that answers like a correctly configured domain unless overridden. */
export function fakeDns(records: { mx?: Record<string, Array<{ exchange: string; priority: number }>>; txt?: Record<string, string[]> }, label = 'fake'): DnsLookup {
  return {
    label,
    mx: async (n) => records.mx?.[n] ?? [],
    txt: async (n) => records.txt?.[n] ?? [],
  };
}
export function healthyDns(domain: string, mxHost = 'mx.test-provider.example'): DnsLookup {
  return fakeDns({
    mx: { [domain]: [{ exchange: mxHost, priority: 10 }] },
    txt: {
      [domain]: ['v=spf1 include:_spf.test-provider.example ~all'],
      [`_dmarc.${domain}`]: ['v=DMARC1; p=quarantine; rua=mailto:d@' + domain],
      [`default._domainkey.${domain}`]: ['v=DKIM1; k=rsa; p=' + Buffer.alloc(270, 7).toString('base64')],
    },
  });
}

/** Local SMTP server with a self-signed cert, STARTTLS, and a fixed credential table. */
export async function startSmtpServer(opts: { users?: Record<string, string>; secure?: boolean; noStartTls?: boolean; rejectRcpt?: boolean } = {}) {
  const pems = selfsigned.generate([{ name: 'commonName', value: 'localhost' }], { days: 1, keySize: 2048 });
  const users = opts.users ?? {};
  const accepted: string[] = [];
  const server = new SMTPServer({
    secure: !!opts.secure,
    key: pems.private,
    cert: pems.cert,
    authMethods: ['PLAIN', 'LOGIN'],
    disabledCommands: opts.noStartTls ? ['STARTTLS'] : [],
    allowInsecureAuth: !!opts.noStartTls,
    logger: false,
    onAuth(auth, _s, cb) {
      if (users[auth.username ?? ''] && users[auth.username!] === auth.password) return cb(null, { user: auth.username });
      return cb(Object.assign(new Error('Invalid username or password'), { responseCode: 535 }));
    },
    onRcptTo(addr, _s, cb) {
      if (opts.rejectRcpt) return cb(Object.assign(new Error('Recipient rejected'), { responseCode: 550 }));
      cb();
    },
    onData(stream, _s, cb) {
      let data = '';
      stream.on('data', (c) => (data += c));
      stream.on('end', () => { accepted.push(data); cb(); });
    },
  });
  await new Promise<void>((r) => server.listen(0, '127.0.0.1', () => r()));
  const port = (server.server.address() as AddressInfo).port;
  return { port, accepted, close: () => new Promise<void>((r) => server.close(() => r())) };
}

export { getPool };
