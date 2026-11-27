import crypto from 'node:crypto';
import type { FastifyReply, FastifyRequest } from 'fastify';
import { config } from '../config.js';
import { one, q } from '../db/pool.js';
import { forbidden, unauthorized } from '../lib/errors.js';
import { hashPassword, randomToken, sha256, verifyPassword } from '../lib/passwords.js';
import type { Actor } from '../services/audit.js';

export const SESSION_COOKIE = 'mi_session';
export type Role = 'owner' | 'admin' | 'operator' | 'viewer';
const RANK: Record<Role, number> = { viewer: 0, operator: 1, admin: 2, owner: 3 };

declare module 'fastify' {
  interface FastifyRequest {
    actor?: Actor & { csrfToken?: string; via: 'session' | 'token'; name?: string };
  }
}

export async function createSession(userId: string, ip: string | null, ua: string | null) {
  const token = randomToken(32);
  const csrf = randomToken(24);
  const expires = new Date(Date.now() + config.SESSION_TTL_HOURS * 3600_000);
  await q(`INSERT INTO sessions (id, user_id, csrf_token, ip, user_agent, expires_at) VALUES ($1,$2,$3,$4,$5,$6)`,
    [sha256(token), userId, csrf, ip, ua?.slice(0, 300) ?? null, expires]);
  await q(`DELETE FROM sessions WHERE expires_at < now()`);
  return { token, csrf, expires };
}

// Equalise timing between "unknown user" and "wrong password".
const DUMMY_HASH = hashPassword('timing-equaliser-not-a-real-password');

export async function verifyLogin(email: string, password: string) {
  const user = await one(`SELECT * FROM users WHERE email=$1`, [email.trim().toLowerCase()]);
  const ok = await verifyPassword(password, user?.password_hash ?? (await DUMMY_HASH));
  if (!user || !ok || user.disabled_at) return null;
  await q(`UPDATE users SET last_login_at=now() WHERE id=$1`, [user.id]);
  return user;
}

export async function destroySession(token: string) {
  await q(`DELETE FROM sessions WHERE id=$1`, [sha256(token)]);
}

function safeEqual(a: string, b: string) {
  const ab = Buffer.from(a), bb = Buffer.from(b);
  return ab.length === bb.length && crypto.timingSafeEqual(ab, bb);
}

/** Resolves the caller from a session cookie or a Bearer API token. Does not enforce a role. */
export async function resolveActor(req: FastifyRequest) {
  const authz = req.headers.authorization;
  if (authz?.startsWith('Bearer ')) {
    const raw = authz.slice(7).trim();
    const t = await one(`SELECT * FROM api_tokens WHERE token_hash=$1 AND revoked_at IS NULL`, [sha256(raw)]);
    if (!t) throw unauthorized('Invalid API token');
    q(`UPDATE api_tokens SET last_used_at=now() WHERE id=$1`, [t.id]).catch(() => undefined);
    req.actor = { orgId: t.org_id, tokenId: t.id, label: `token:${t.name}`, role: t.role, ip: req.ip, via: 'token' };
    return req.actor;
  }
  const cookie = req.cookies?.[SESSION_COOKIE];
  if (!cookie) throw unauthorized();
  const s = await one(
    `SELECT s.csrf_token, u.id AS user_id, u.org_id, u.email, u.name, u.role FROM sessions s JOIN users u ON u.id=s.user_id
     WHERE s.id=$1 AND s.expires_at > now() AND u.disabled_at IS NULL`, [sha256(cookie)]);
  if (!s) throw unauthorized('Session expired');
  req.actor = { orgId: s.org_id, userId: s.user_id, label: s.email, role: s.role, ip: req.ip, csrfToken: s.csrf_token, via: 'session', name: s.name };
  return req.actor;
}

/** preHandler factory: authenticate, enforce CSRF for cookie sessions on unsafe methods, and enforce minimum role. */
export function requireRole(min: Role) {
  return async (req: FastifyRequest, _reply: FastifyReply) => {
    const actor = await resolveActor(req);
    if (actor.via === 'session' && !['GET', 'HEAD', 'OPTIONS'].includes(req.method)) {
      const header = req.headers['x-csrf-token'];
      if (typeof header !== 'string' || !actor.csrfToken || !safeEqual(header, actor.csrfToken)) throw forbidden('Missing or invalid CSRF token');
    }
    if (RANK[actor.role as Role] < RANK[min]) throw forbidden(`Requires ${min} role`);
  };
}

export function canGrant(actorRole: Role, target: Role) {
  // Only owners may create/modify owners and admins; admins manage operators and viewers.
  return actorRole === 'owner' || RANK[target] < RANK.admin;
}

export function newApiToken() {
  const raw = `mi_${randomToken(30)}`;
  return { raw, hash: sha256(raw), prefix: raw.slice(0, 10) };
}
