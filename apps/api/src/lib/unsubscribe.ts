import crypto from 'node:crypto';
import { config } from '../config.js';

/**
 * Stateless, signed unsubscribe tokens: base64url(JSON payload) + "." + HMAC-SHA256.
 * The payload names org, recipient, campaign and message so an unsubscribe can be attributed.
 * Tokens do not expire: an unsubscribe link must keep working (CAN-SPAM requires at least 30 days).
 */
export type UnsubPayload = { o: string; e: string; c?: string | null; m?: string | null };

function secret() {
  if (config.UNSUBSCRIBE_SECRET.length < 32) throw new Error('UNSUBSCRIBE_SECRET must be set (min 32 chars) before sending');
  return config.UNSUBSCRIBE_SECRET;
}

export function signUnsubscribe(p: UnsubPayload): string {
  const body = Buffer.from(JSON.stringify(p)).toString('base64url');
  const sig = crypto.createHmac('sha256', secret()).update(body).digest('base64url');
  return `${body}.${sig}`;
}

export function verifyUnsubscribe(token: string): UnsubPayload | null {
  const [body, sig] = token.split('.');
  if (!body || !sig) return null;
  const expected = crypto.createHmac('sha256', secret()).update(body).digest();
  const given = Buffer.from(sig, 'base64url');
  if (given.length !== expected.length || !crypto.timingSafeEqual(given, expected)) return null;
  try {
    const p = JSON.parse(Buffer.from(body, 'base64url').toString('utf8'));
    return typeof p?.o === 'string' && typeof p?.e === 'string' ? p : null;
  } catch {
    return null;
  }
}

export const unsubscribeUrl = (token: string) => `${config.PUBLIC_BASE_URL.replace(/\/+$/, '')}/u/${token}`;
