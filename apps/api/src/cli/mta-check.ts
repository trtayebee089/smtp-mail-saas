import { parseArgs } from 'node:util';
import { config } from '../config.js';
import { closePool } from '../db/pool.js';
import { checkMailServer } from '../lib/mtaCheck.js';
import { systemLookup } from '../services/reputation.js';

/**
 * Deployment check for our own mail server: banner, STARTTLS and certificate, open-relay test, TLS-before-AUTH,
 * unauthenticated submission, IMAP TLS and PTR/FCrDNS. Never sends a message (stops before DATA).
 *   npm run mta:check -w apps/api -- --host mail.example.com --ip 203.0.113.10
 * Exit code 0 = ready, 1 = at least one check failed.
 */
const { values: a } = parseArgs({
  options: {
    host: { type: 'string' }, hostname: { type: 'string' }, ip: { type: 'string' },
    'mx-port': { type: 'string', default: '25' }, 'submission-port': { type: 'string', default: '587' }, 'imap-port': { type: 'string', default: '993' },
  },
});
if (!a.host) { console.error('--host <mail server> is required'); process.exit(2); }

const r = await checkMailServer({
  host: a.host, hostname: a.hostname, ip: a.ip ?? null,
  mxPort: Number(a['mx-port']), submissionPort: Number(a['submission-port']) || null, imapPort: Number(a['imap-port']) || null,
  heloName: config.SMTP_PROBE_EHLO_NAME, lookup: systemLookup(),
});
const icon = { pass: 'PASS', warn: 'WARN', fail: 'FAIL', skip: 'SKIP' } as const;
for (const c of r.checks) console.log(`${icon[c.status].padEnd(5)} ${c.label}\n      ${c.detail}`);
console.log(`\n${r.ready ? 'READY: no failing checks.' : 'NOT READY: fix the failing checks before sending.'}`);
await closePool();
process.exit(r.ready ? 0 : 1);
