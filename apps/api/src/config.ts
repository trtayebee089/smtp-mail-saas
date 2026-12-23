import 'dotenv/config';
import { config as loadDotenv } from 'dotenv';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { z } from 'zod';

// Load the repo-root .env too (workspace scripts run with cwd=apps/api).
const here = path.dirname(fileURLToPath(import.meta.url));
loadDotenv({ path: path.resolve(here, '../../../.env') });

const csv = (s: string | undefined) =>
  (s ?? '').split(',').map((x) => x.trim()).filter(Boolean);

const schema = z.object({
  NODE_ENV: z.enum(['development', 'test', 'production']).default('development'),
  /**
   * 'mailboxes' = phase-1 Mailbox mode: domains, DNS, mailbox creation and hand-off to sending tools only.
   * Sending, warm-up, pilot, reputation and suppressions are hidden (not deleted). 'full' = everything.
   */
  PRODUCT_MODE: z.enum(['full', 'mailboxes']).default('full'),
  PORT: z.coerce.number().int().default(4100),
  APP_ORIGIN: z.string().default('http://localhost:5180'),
  LOG_LEVEL: z.string().default('info'),
  DATABASE_URL: z.string().min(1),
  TEST_DATABASE_URL: z.string().optional(),
  REDIS_URL: z.string().default('redis://127.0.0.1:63799'),
  CREDENTIAL_KEYS: z.string().default(''),
  CREDENTIAL_ACTIVE_KEY: z.string().default('v1'),
  SESSION_TTL_HOURS: z.coerce.number().positive().default(12),
  COOKIE_SECURE: z.string().default('false').transform((v) => v === 'true'),
  PROVISIONING_CONCURRENCY: z.coerce.number().int().min(1).max(50).default(3),
  PROVISIONING_RATE_PER_MINUTE: z.coerce.number().int().min(1).default(30),
  PROVISIONING_MAX_ATTEMPTS: z.coerce.number().int().min(1).max(10).default(3),
  PROVISIONING_ASYNC_TIMEOUT_MINUTES: z.coerce.number().int().min(1).default(180),
  PROVISIONING_REQUIRED_DNS: z.string().default('mx,spf'),
  SMTP_CONNECT_TIMEOUT_MS: z.coerce.number().int().default(10000),
  SMTP_AUTH_TIMEOUT_MS: z.coerce.number().int().default(10000),
  SMTP_PROBE_EHLO_NAME: z.string().default('probe.mailinfra.local'),
  SMTP_TEST_CONCURRENCY: z.coerce.number().int().min(1).max(50).default(5),
  AUTHORIZED_TEST_RECIPIENTS: z.string().default(''),
  /** Dev only (local sandbox SMTP with a self-signed cert). Refused in production. */
  SMTP_PROBE_ALLOW_INVALID_CERTS: z.string().default('false').transform((v) => v === 'true'),
  DNS_RESOLVERS: z.string().default('1.1.1.1,8.8.8.8'),
  // ---- Sending (M2) ----
  /** Public origin used in unsubscribe links; must be reachable by recipients. */
  PUBLIC_BASE_URL: z.string().url().default('http://localhost:4100'),
  /** HMAC secret for unsubscribe tokens (min 32 chars). */
  UNSUBSCRIBE_SECRET: z.string().default(''),
  SEND_CONCURRENCY: z.coerce.number().int().min(1).max(100).default(5),
  SEND_RATE_PER_MINUTE: z.coerce.number().int().min(1).default(120),
  /** Minimum spacing between two sends from the same mailbox. */
  SEND_MIN_INTERVAL_SECONDS: z.coerce.number().int().min(0).default(60),
  SEND_MAX_ATTEMPTS: z.coerce.number().int().min(1).max(10).default(5),
  /** Auto-pause a campaign when its hard-bounce or complaint rate crosses these, after a minimum sample. */
  CAMPAIGN_MAX_HARD_BOUNCE_RATE: z.coerce.number().min(0).max(1).default(0.05),
  CAMPAIGN_MAX_COMPLAINT_RATE: z.coerce.number().min(0).max(1).default(0.003),
  CAMPAIGN_GUARD_MIN_SAMPLE: z.coerce.number().int().min(1).default(50),
  /** Pause a mailbox after this many policy rejections (5.7.x) in a row. */
  MAILBOX_PAUSE_AFTER_REJECTIONS: z.coerce.number().int().min(1).default(3),
  BOUNCE_POLLING_ENABLED: z.string().default('false').transform((v) => v === 'true'),
  BOUNCE_POLL_MINUTES: z.coerce.number().int().min(1).default(15),
  // ---- Pilot go/no-go thresholds (M3) ----
  PILOT_MIN_AUTH_SUCCESS: z.coerce.number().min(0).max(1).default(0.98),
  PILOT_MAX_HARD_BOUNCE: z.coerce.number().min(0).max(1).default(0.02),
  PILOT_MAX_COMPLAINT: z.coerce.number().min(0).max(1).default(0.001),
  PILOT_MAX_REJECTION: z.coerce.number().min(0).max(1).default(0.02),
  PILOT_MIN_INBOX: z.coerce.number().min(0).max(1).default(0.8),
  PILOT_MIN_DMARC_PASS: z.coerce.number().min(0).max(1).default(0.95),
  PILOT_MIN_READINESS: z.coerce.number().min(0).max(100).default(80),
  PILOT_MIN_SENT_SAMPLE: z.coerce.number().int().min(1).default(200),
  PILOT_MIN_PLACEMENT_SAMPLE: z.coerce.number().int().min(1).default(30),
  PILOT_MIN_AUTH_SAMPLE: z.coerce.number().int().min(1).default(20),
  PILOT_PARITY_POINTS: z.coerce.number().min(0).max(100).default(5),
  // ---- Reputation (M4) ----
  /** Resolvers for blocklist lookups. Spamhaus refuses public resolvers (1.1.1.1/8.8.8.8): use your own resolver or a DQS key. */
  DNSBL_RESOLVERS: z.string().default(''),
  SPAMHAUS_DQS_KEY: z.string().default(''),
  REPUTATION_AUTO_PAUSE: z.string().default('true').transform((v) => v === 'true'),
  REPUTATION_CHECK_INTERVAL_MINUTES: z.coerce.number().int().min(15).default(360),
  /**
   * Webhook that is told when a sending IP is paused automatically (JSON with a `text` key, so a Slack-style
   * incoming webhook works). Empty = no alert is sent.
   */
  ALERT_WEBHOOK_URL: z.string().trim().default('').refine((v) => v === '' || /^https?:\/\/[^\s/]+/i.test(v), 'must be an http(s) URL or empty'),
  DNS_CHECK_INTERVAL_MINUTES: z.coerce.number().int().min(5).default(360),
  // ---- Domain Connect (sync flow). Empty = not configured; see docs/DNS_CONNECT.md ----
  /** Our Domain Connect service-provider id: a domain we control, e.g. "mailinfra.example.com". */
  DOMAIN_CONNECT_PROVIDER_ID: z.string().default(''),
  DOMAIN_CONNECT_PROVIDER_NAME: z.string().default('MailInfra'),
  DOMAIN_CONNECT_SERVICE_ID: z.string().default('mailbox-auth'),
  /** Domain hosting the public signing key (template syncPubKeyDomain) and the TXT host label under it. */
  DOMAIN_CONNECT_KEY_DOMAIN: z.string().default(''),
  DOMAIN_CONNECT_KEY_HOST: z.string().default('_dck1'),
  /** PEM private key (\n escapes allowed) or a path to it. Generate with npm run domainconnect:setup. */
  DOMAIN_CONNECT_PRIVATE_KEY: z.string().default(''),
  DOMAIN_CONNECT_PRIVATE_KEY_FILE: z.string().default(''),
});

const parsed = schema.safeParse(process.env);
if (!parsed.success) {
  // eslint-disable-next-line no-console
  console.error('Invalid environment configuration:', parsed.error.flatten().fieldErrors);
  throw new Error('Invalid environment configuration');
}
const env = parsed.data;
if (env.NODE_ENV === 'production' && !env.PUBLIC_BASE_URL.startsWith('https://')) {
  throw new Error('PUBLIC_BASE_URL must use https in production (unsubscribe links)');
}
if (env.NODE_ENV === 'production' && !env.COOKIE_SECURE) {
  throw new Error('COOKIE_SECURE must be true in production (the panel is served over https)');
}
if (env.NODE_ENV === 'production' && env.SMTP_PROBE_ALLOW_INVALID_CERTS) {
  throw new Error('SMTP_PROBE_ALLOW_INVALID_CERTS must not be enabled in production');
}

export const config = {
  ...env,
  isTest: env.NODE_ENV === 'test',
  isProd: env.NODE_ENV === 'production',
  requiredDnsChecks: csv(env.PROVISIONING_REQUIRED_DNS) as Array<'mx' | 'spf' | 'dkim' | 'dmarc'>,
  authorizedTestRecipients: csv(env.AUTHORIZED_TEST_RECIPIENTS).map((e) => e.toLowerCase()),
  dnsResolvers: csv(env.DNS_RESOLVERS),
  dnsblResolvers: csv(env.DNSBL_RESOLVERS),
};
export type AppConfig = typeof config;
