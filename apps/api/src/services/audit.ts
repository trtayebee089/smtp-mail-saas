import { q, type Db, getPool } from '../db/pool.js';

export type Actor = {
  orgId: string;
  userId?: string | null;
  tokenId?: string | null;
  label: string; // email of user, "token:<name>" or "system"
  role: 'owner' | 'admin' | 'operator' | 'viewer';
  ip?: string | null;
};

export const systemActor = (orgId: string): Actor => ({ orgId, label: 'system', role: 'owner' });

const SECRET_KEYS = /pass(word)?|secret|token|api[_-]?key|authorization|cookie|db_?url/i;

/** Removes anything that looks like a secret from audit metadata before it is persisted. */
export function scrub(meta: unknown): unknown {
  if (Array.isArray(meta)) return meta.map(scrub);
  if (meta && typeof meta === 'object') {
    const out: Record<string, unknown> = {};
    for (const [k, v] of Object.entries(meta)) out[k] = SECRET_KEYS.test(k) ? '[redacted]' : scrub(v);
    return out;
  }
  return meta;
}

export async function audit(
  actor: Actor,
  action: string,
  target: { type?: string; id?: string | null } = {},
  metadata: Record<string, unknown> = {},
  db: Db = getPool(),
) {
  await q(
    `INSERT INTO audit_logs (org_id, actor_user_id, actor_token_id, actor_label, action, target_type, target_id, metadata, ip)
     VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9)`,
    [actor.orgId, actor.userId ?? null, actor.tokenId ?? null, actor.label, action, target.type ?? null,
      target.id ?? null, JSON.stringify(scrub(metadata)), actor.ip ?? null],
    db,
  );
}
