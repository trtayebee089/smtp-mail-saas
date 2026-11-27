import crypto from 'node:crypto';
import { config } from '../config.js';
import { one, q, type Db } from '../db/pool.js';

/**
 * Application-level credential vault.
 * AES-256-GCM, a random 96-bit IV per secret, and AAD bound to (credential id, org, kind) so a ciphertext
 * cannot be swapped onto another row. Several key versions can be loaded at once for rotation.
 * Plaintext secrets never leave this module except through `reveal()`, which only server-side code calls
 * (the SMTP probe and provider adapters). No route serialises a secret.
 */

export type CredentialKind = 'smtp_password' | 'provider_api_token' | 'provider_db_url' | 'dkim_private_key' | 'dns_api_token' | 'imap_password' | 'tool_api_key';

type KeyRing = { active: string; keys: Map<string, Buffer> };
let ring: KeyRing | null = null;

export function parseKeyRing(spec: string, active: string): KeyRing {
  const keys = new Map<string, Buffer>();
  for (const part of spec.split(',').map((s) => s.trim()).filter(Boolean)) {
    const idx = part.indexOf(':');
    if (idx < 1) throw new Error('CREDENTIAL_KEYS entries must look like "<version>:<base64key>"');
    const version = part.slice(0, idx);
    const key = Buffer.from(part.slice(idx + 1), 'base64');
    if (key.length !== 32) throw new Error(`Credential key ${version} must be 32 bytes (base64-encoded)`);
    keys.set(version, key);
  }
  if (!keys.size) throw new Error('CREDENTIAL_KEYS is empty. Generate one with `npm run keys:generate -w apps/api`.');
  if (!keys.has(active)) throw new Error(`CREDENTIAL_ACTIVE_KEY "${active}" is not present in CREDENTIAL_KEYS`);
  return { active, keys };
}

function getRing(): KeyRing {
  if (!ring) ring = parseKeyRing(config.CREDENTIAL_KEYS, config.CREDENTIAL_ACTIVE_KEY);
  return ring;
}

/** For tests only. */
export function _setKeyRingForTests(r: KeyRing | null) {
  ring = r;
}

function aad(id: string, orgId: string, kind: string) {
  return Buffer.from(`${id}|${orgId}|${kind}`, 'utf8');
}

export function encryptSecret(id: string, orgId: string, kind: string, plaintext: string) {
  const r = getRing();
  const key = r.keys.get(r.active)!;
  const iv = crypto.randomBytes(12);
  const cipher = crypto.createCipheriv('aes-256-gcm', key, iv);
  cipher.setAAD(aad(id, orgId, kind));
  const ciphertext = Buffer.concat([cipher.update(plaintext, 'utf8'), cipher.final()]);
  return { keyVersion: r.active, iv, authTag: cipher.getAuthTag(), ciphertext };
}

export function decryptSecret(
  row: { id: string; org_id: string; kind: string; key_version: string; iv: Buffer; auth_tag: Buffer; ciphertext: Buffer },
): string {
  const key = getRing().keys.get(row.key_version);
  if (!key) throw new Error(`Credential key version ${row.key_version} is not loaded; cannot decrypt`);
  const decipher = crypto.createDecipheriv('aes-256-gcm', key, row.iv);
  decipher.setAAD(aad(row.id, row.org_id, row.kind));
  decipher.setAuthTag(row.auth_tag);
  return Buffer.concat([decipher.update(row.ciphertext), decipher.final()]).toString('utf8');
}

/** Stores a secret and returns its credential reference id. */
export async function storeSecret(db: Db, orgId: string, kind: CredentialKind, plaintext: string): Promise<string> {
  if (!plaintext) throw new Error('Refusing to store an empty secret');
  const id = crypto.randomUUID();
  const enc = encryptSecret(id, orgId, kind, plaintext);
  await q(
    `INSERT INTO credentials (id, org_id, kind, key_version, iv, auth_tag, ciphertext)
     VALUES ($1,$2,$3,$4,$5,$6,$7)`,
    [id, orgId, kind, enc.keyVersion, enc.iv, enc.authTag, enc.ciphertext],
    db,
  );
  return id;
}

/** Replace the secret behind an existing reference (credential rotation by the operator). */
export async function replaceSecret(db: Db, credentialId: string, plaintext: string): Promise<void> {
  const row = await one(`SELECT id, org_id, kind FROM credentials WHERE id = $1`, [credentialId], db);
  if (!row) throw new Error('Credential not found');
  const enc = encryptSecret(row.id, row.org_id, row.kind, plaintext);
  await q(
    `UPDATE credentials SET key_version=$2, iv=$3, auth_tag=$4, ciphertext=$5, rotated_at=now() WHERE id=$1`,
    [credentialId, enc.keyVersion, enc.iv, enc.authTag, enc.ciphertext],
    db,
  );
}

export async function reveal(db: Db, credentialId: string): Promise<string> {
  const row = await one(`SELECT * FROM credentials WHERE id = $1`, [credentialId], db);
  if (!row) throw new Error('Credential not found');
  return decryptSecret(row);
}

/** Re-encrypts every credential not on the active key version. Returns the count re-keyed. */
export async function rekeyAll(db: Db): Promise<number> {
  const active = getRing().active;
  const rows = await q(`SELECT * FROM credentials WHERE key_version <> $1`, [active], db);
  for (const row of rows) {
    const plain = decryptSecret(row);
    const enc = encryptSecret(row.id, row.org_id, row.kind, plain);
    await q(
      `UPDATE credentials SET key_version=$2, iv=$3, auth_tag=$4, ciphertext=$5, rotated_at=now() WHERE id=$1`,
      [row.id, enc.keyVersion, enc.iv, enc.authTag, enc.ciphertext],
      db,
    );
  }
  return rows.length;
}
