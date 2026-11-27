/**
 * Prepare Domain Connect for this panel. Writes nothing to DNS and calls no API.
 *
 *   npm run domainconnect:setup -w apps/api -- --provider-id mailinfra.example.com --key-domain mailinfra.example.com --panel panel.example.com [--out .domainconnect]
 *
 * Produces in --out:
 *   private-key.pem              keep secret; set DOMAIN_CONNECT_PRIVATE_KEY_FILE to it (or paste into DOMAIN_CONNECT_PRIVATE_KEY)
 *   <providerId>.<serviceId>.json the template to submit to github.com/Domain-Connect/Templates
 *   public-key-records.txt       TXT records to publish (by you) at <keyHost>.<keyDomain>
 * An existing private key in --out is reused, never overwritten.
 */
import fs from 'node:fs';
import path from 'node:path';
import { buildTemplate, generateSigningKey, publicKeyRecords } from '../lib/domainConnect.js';

const arg = (name: string, fallback?: string) => {
  const i = process.argv.indexOf(`--${name}`);
  return i > 0 ? process.argv[i + 1] : fallback;
};
const providerId = arg('provider-id'), keyDomain = arg('key-domain'), panel = arg('panel');
const serviceId = arg('service-id', 'mailbox-auth')!, keyHost = arg('key-host', '_dck1')!, providerName = arg('provider-name', 'MailInfra')!;
const out = path.resolve(arg('out', '.domainconnect')!);
if (!providerId || !keyDomain || !panel) {
  console.error('Usage: --provider-id <your-domain> --key-domain <domain for the public key> --panel <panel hostname> [--service-id mailbox-auth] [--key-host _dck1] [--out dir]');
  process.exit(2);
}
fs.mkdirSync(out, { recursive: true });
const keyFile = path.join(out, 'private-key.pem');
let publicKeyPem: string;
if (fs.existsSync(keyFile)) {
  const crypto = await import('node:crypto');
  publicKeyPem = crypto.createPublicKey(fs.readFileSync(keyFile, 'utf8')).export({ type: 'spki', format: 'pem' }).toString();
  console.log(`Reusing existing key ${keyFile}`);
} else {
  const k = generateSigningKey();
  fs.writeFileSync(keyFile, k.privateKeyPem, { mode: 0o600 });
  publicKeyPem = k.publicKeyPem;
  console.log(`Created ${keyFile} (keep it secret; it is gitignored via .domainconnect/)`);
}
const template = buildTemplate({ providerId, providerName, serviceId, keyDomain, keyHost, redirectDomain: panel });
const tplFile = path.join(out, `${providerId}.${serviceId}.json`);
fs.writeFileSync(tplFile, `${JSON.stringify(template, null, 2)}\n`);
const recs = publicKeyRecords(publicKeyPem);
fs.writeFileSync(path.join(out, 'public-key-records.txt'), recs.map((r) => `${keyHost}.${keyDomain}  TXT  "${r}"`).join('\n') + '\n');
console.log(`Template: ${tplFile}`);
console.log(`Publish these TXT records at ${keyHost}.${keyDomain} yourself (nothing was written to DNS):`);
for (const r of recs) console.log(`  "${r}"`);
console.log('\nThen set in the panel environment:');
console.log(`  DOMAIN_CONNECT_PROVIDER_ID=${providerId}\n  DOMAIN_CONNECT_SERVICE_ID=${serviceId}\n  DOMAIN_CONNECT_KEY_DOMAIN=${keyDomain}\n  DOMAIN_CONNECT_KEY_HOST=${keyHost}\n  DOMAIN_CONNECT_PRIVATE_KEY_FILE=${keyFile}`);
