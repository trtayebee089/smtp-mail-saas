import crypto from 'node:crypto';
import { getPool, one, q, withTx } from '../db/pool.js';
import { badRequest, conflict, notFound } from '../lib/errors.js';
import { reveal, storeSecret } from '../lib/vault.js';
import { audit, type Actor } from './audit.js';

/**
 * DKIM keys for domains signed by our own MTA. RSA-2048, private key encrypted in the vault,
 * public key published as "v=DKIM1; k=rsa; p=<base64 SPKI>". Rotation = generate a new selector,
 * publish it, switch the signer, then retire the old one (never delete before the switch).
 */

export function generateDkimKeyPair(bits = 2048) {
  const { publicKey, privateKey } = crypto.generateKeyPairSync('rsa', { modulusLength: bits });
  const spki = publicKey.export({ type: 'spki', format: 'der' }).toString('base64');
  return { publicTxt: `v=DKIM1; k=rsa; p=${spki}`, privatePem: privateKey.export({ type: 'pkcs8', format: 'pem' }).toString() };
}

export const defaultSelector = () => `mi${new Date().toISOString().slice(0, 7).replace('-', '')}`; // e.g. mi202611

export async function createDkimKey(actor: Actor, domainId: string, selector = defaultSelector()) {
  if (!/^[a-z0-9][a-z0-9-]{0,62}$/.test(selector)) throw badRequest('Selector must be lowercase letters, digits and dashes');
  return withTx(async (db) => {
    const d = await one(`SELECT id, name FROM domains WHERE id=$1 AND org_id=$2`, [domainId, actor.orgId], db);
    if (!d) throw notFound('Domain');
    if (await one(`SELECT 1 FROM dkim_keys WHERE domain_id=$1 AND selector=$2`, [domainId, selector], db)) throw conflict(`Selector ${selector} already exists for ${d.name}`);
    const kp = generateDkimKeyPair();
    const cred = await storeSecret(db, actor.orgId, 'dkim_private_key', kp.privatePem);
    const row = await one(
      `INSERT INTO dkim_keys (org_id, domain_id, selector, public_txt, private_credential_id) VALUES ($1,$2,$3,$4,$5) RETURNING id, selector, public_txt, created_at`,
      [actor.orgId, domainId, selector, kp.publicTxt, cred], db);
    // The domain's DKIM check should now look for this selector.
    await q(`UPDATE domains SET dkim_selector=$2, updated_at=now() WHERE id=$1`, [domainId, selector], db);
    await audit(actor, 'dkim.create', { type: 'domain', id: domainId }, { selector }, db);
    return { ...row!, dnsName: `${selector}._domainkey.${d.name}` };
  });
}

export async function listDkimKeys(orgId: string, domainId: string) {
  return q(`SELECT k.id, k.selector, k.bits, k.status, k.public_txt, k.created_at, k.retired_at, d.name || '' AS domain
            FROM dkim_keys k JOIN domains d ON d.id=k.domain_id WHERE k.org_id=$1 AND k.domain_id=$2 ORDER BY k.created_at DESC`, [orgId, domainId]);
}

export async function activeDkimKey(domainId: string) {
  return one(`SELECT * FROM dkim_keys WHERE domain_id=$1 AND status='active' ORDER BY created_at DESC LIMIT 1`, [domainId]);
}

export async function retireDkimKey(actor: Actor, keyId: string) {
  const k = await one(`UPDATE dkim_keys SET status='retired', retired_at=now() WHERE id=$1 AND org_id=$2 AND status='active' RETURNING domain_id, selector`, [keyId, actor.orgId]);
  if (!k) throw notFound('Active DKIM key');
  await audit(actor, 'dkim.retire', { type: 'domain', id: k.domain_id }, { selector: k.selector });
}

/**
 * OpenDKIM KeyTable / SigningTable entries for the own MTA (keys are only revealed server-side,
 * to an owner, for deployment — never through list endpoints).
 */
export async function exportOpenDkim(orgId: string) {
  const keys = await q(`SELECT k.selector, k.private_credential_id, d.name AS domain FROM dkim_keys k JOIN domains d ON d.id=k.domain_id
                        WHERE k.org_id=$1 AND k.status='active' ORDER BY d.name`, [orgId]);
  const keyTable: string[] = [], signingTable: string[] = [], files: Array<{ path: string; pem: string }> = [];
  for (const k of keys) {
    const path = `/etc/opendkim/keys/${k.domain}/${k.selector}.private`;
    keyTable.push(`${k.selector}._domainkey.${k.domain} ${k.domain}:${k.selector}:${path}`);
    signingTable.push(`*@${k.domain} ${k.selector}._domainkey.${k.domain}`);
    files.push({ path, pem: await reveal(getPool(), k.private_credential_id) });
  }
  return { keyTable: keyTable.join('\n') + '\n', signingTable: signingTable.join('\n') + '\n', files };
}
