import { ImapFlow } from 'imapflow';
import { config } from '../config.js';

/**
 * IMAP client factory shared by bounce polling and seed placement checks.
 * Port 993 → implicit TLS. Other ports: STARTTLS is used when offered, and REQUIRED in production
 * (credentials are never sent over a plain connection in production).
 */
export function imapClient(o: { host: string; port: number; user: string; pass: string }) {
  return new ImapFlow({
    host: o.host, port: o.port, secure: o.port === 993, logger: false,
    doSTARTTLS: o.port === 993 ? undefined : config.isProd ? true : undefined,
    auth: { user: o.user, pass: o.pass },
    tls: { rejectUnauthorized: !(config.SMTP_PROBE_ALLOW_INVALID_CERTS && !config.isProd) },
    connectionTimeout: 15000, greetingTimeout: 15000, socketTimeout: 60000,
  });
}

/** Parses the topmost Authentication-Results header (the receiving provider's verdict). */
export function parseAuthResults(headerBlock: string) {
  const unfolded = headerBlock.replace(/\r?\n[ \t]+/g, ' ');
  const line = /^Authentication-Results:\s*(.+)$/im.exec(unfolded)?.[1] ?? null;
  if (!line) return { spf: null, dkim: null, dmarc: null, raw: null };
  const pick = (k: string) => new RegExp(`(?:^|[;\\s])${k}=([a-z]+)`, 'i').exec(line)?.[1]?.toLowerCase() ?? null;
  return { spf: pick('spf'), dkim: pick('dkim'), dmarc: pick('dmarc'), raw: line.slice(0, 1000) };
}

export function headerValue(headerBlock: string, name: string): string | null {
  const unfolded = headerBlock.replace(/\r?\n[ \t]+/g, ' ');
  return new RegExp(`^${name}:\\s*(.+)$`, 'im').exec(unfolded)?.[1]?.trim() ?? null;
}

const SPAM_NAMES = /^(junk|spam|bulk|bulk mail|junk e-?mail|\[gmail\]\/spam|inbox[./]junk|inbox[./]spam)$/i;
export function isSpamFolder(path: string, specialUse: string | undefined, extra: string[]) {
  return specialUse === '\\Junk' || extra.some((e) => e.toLowerCase() === path.toLowerCase()) || SPAM_NAMES.test(path);
}
