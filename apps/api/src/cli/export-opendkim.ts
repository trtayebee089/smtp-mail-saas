import fs from 'node:fs';
import path from 'node:path';
import { closePool, one } from '../db/pool.js';
import { exportOpenDkim } from '../services/dkim.js';

/**
 * Writes OpenDKIM KeyTable, SigningTable and private keys for the own MTA. Run ON the mail server host (or a
 * secure deploy box) only: private keys leave the vault here and nowhere else.
 *   npm run dkim:export -w apps/api -- --out /etc/opendkim
 */
const i = process.argv.indexOf('--out');
const out = i > 0 ? process.argv[i + 1] : null;
if (!out) { console.error('--out <directory> is required'); process.exit(1); }
const org = await one(`SELECT id FROM organizations ORDER BY created_at LIMIT 1`);
const r = await exportOpenDkim(org!.id);
fs.mkdirSync(out, { recursive: true });
fs.writeFileSync(path.join(out, 'KeyTable'), r.keyTable);
fs.writeFileSync(path.join(out, 'SigningTable'), r.signingTable);
for (const f of r.files) {
  const target = path.join(out, f.path.replace('/etc/opendkim/', ''));
  fs.mkdirSync(path.dirname(target), { recursive: true });
  fs.writeFileSync(target, f.pem, { mode: 0o600 });
}
console.log(`Wrote ${r.files.length} key(s) to ${out}. Set KeyTable/SigningTable paths in opendkim.conf and chown to the opendkim user.`);
await closePool();
