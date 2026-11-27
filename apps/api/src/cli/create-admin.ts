import readline from 'node:readline/promises';
import { closePool, one, q } from '../db/pool.js';
import { migrate } from '../db/migrate.js';
import { hashPassword } from '../lib/passwords.js';

/**
 * Bootstrap: creates the organization (if none) and an owner account.
 * Usage: npm run admin:create -w apps/api -- --email you@company.com --name "Your Name" [--org "Company"]
 * The password is read interactively (never passed on the command line), or from ADMIN_PASSWORD for automation.
 */
function arg(name: string) {
  const i = process.argv.indexOf(`--${name}`);
  return i > 0 ? process.argv[i + 1] : undefined;
}

async function main() {
  await migrate(() => undefined);
  const email = arg('email')?.toLowerCase();
  const name = arg('name') ?? 'Owner';
  if (!email) throw new Error('--email is required');
  let password = process.env.ADMIN_PASSWORD;
  if (!password) {
    const rl = readline.createInterface({ input: process.stdin, output: process.stdout });
    password = await rl.question('Password (min 12 chars): ');
    rl.close();
  }
  if (!password || password.length < 12) throw new Error('Password must be at least 12 characters');
  let org = await one(`SELECT id FROM organizations ORDER BY created_at LIMIT 1`);
  if (!org) org = await one(`INSERT INTO organizations (name) VALUES ($1) RETURNING id`, [arg('org') ?? 'Internal']);
  const existing = await one(`SELECT id FROM users WHERE email=$1`, [email]);
  if (existing) {
    await q(`UPDATE users SET password_hash=$2, role='owner', disabled_at=NULL WHERE id=$1`, [existing.id, await hashPassword(password)]);
    console.log(`Updated existing user ${email} (owner).`);
  } else {
    await q(`INSERT INTO users (org_id, email, name, role, password_hash) VALUES ($1,$2,$3,'owner',$4)`, [org!.id, email, name, await hashPassword(password)]);
    console.log(`Created owner ${email}.`);
  }
}

main().then(closePool).catch(async (e) => { console.error(e.message); await closePool(); process.exit(1); });
