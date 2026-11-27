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
  DNS_CHECK_INTERVAL_MINUTES: z.coerce.number().int().min(5).default(360),
});

const parsed = schema.safeParse(process.env);
if (!parsed.success) {
  // eslint-disable-next-line no-console
  console.error('Invalid environment configuration:', parsed.error.flatten().fieldErrors);
  throw new Error('Invalid environment configuration');
}
const env = parsed.data;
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
};
export type AppConfig = typeof config;
