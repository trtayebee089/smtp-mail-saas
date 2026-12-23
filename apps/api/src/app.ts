import cookie from '@fastify/cookie';
import rateLimit from '@fastify/rate-limit';
import fastifyStatic from '@fastify/static';
import Fastify from 'fastify';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { ZodError } from 'zod';
import { config } from './config.js';
import { AppError, ProviderError } from './lib/errors.js';
import { registerRoutes } from './routes/index.js';
import { registerSendingRoutes } from './routes/sending.js';
import { registerPilotRoutes } from './routes/pilot.js';
import { registerScaleRoutes } from './routes/scale.js';
import { registerGoLiveRoutes } from './routes/golive.js';
import { registerConnectRoutes } from './routes/connect.js';

export async function buildApp(opts: { logger?: boolean } = {}) {
  const app = Fastify({
    trustProxy: true,
    // Unsubscribe tokens (/u/:token) are ~200 chars; the default 100-char param limit would return 414.
    maxParamLength: 1024,
    bodyLimit: 6 * 1024 * 1024,
    logger: opts.logger === false ? false : {
      level: config.LOG_LEVEL,
      // Structured logs never contain credentials, cookies or tokens.
      redact: {
        paths: ['req.headers.authorization', 'req.headers.cookie', 'req.headers["x-csrf-token"]', 'res.headers["set-cookie"]',
          '*.password', '*.smtpPassword', '*.secret', '*.token', '*.csv'],
        censor: '[redacted]',
      },
    },
  });

  await app.register(cookie);
  await app.register(rateLimit, { max: 600, timeWindow: '1 minute' });

  app.addHook('onSend', async (_req, reply, payload) => {
    reply.header('X-Content-Type-Options', 'nosniff');
    reply.header('X-Frame-Options', 'DENY');
    reply.header('Referrer-Policy', 'same-origin');
    reply.header('Cache-Control', reply.getHeader('Cache-Control') ?? 'no-store');
    return payload;
  });

  app.setErrorHandler((err: any, req, reply) => {
    if (err instanceof ZodError) {
      return reply.code(400).send({ error: 'validation_error', message: err.issues.map((i) => `${i.path.join('.') || 'body'}: ${i.message}`).join('; '), details: err.issues });
    }
    if (err instanceof AppError) return reply.code(err.statusCode).send({ error: err.code, message: err.message, details: err.details });
    if (err instanceof ProviderError) {
      req.log.warn({ err: err.message }, 'provider error');
      return reply.code(err.permanent ? 422 : 502).send({ error: 'provider_error', message: err.message });
    }
    if ((err as any).statusCode && (err as any).statusCode < 500) return reply.code((err as any).statusCode).send({ error: 'request_error', message: err.message });
    req.log.error({ err }, 'unhandled error');
    return reply.code(500).send({ error: 'internal_error', message: 'Internal server error' });
  });

  // RFC 8058 one-click unsubscribe POSTs are form-encoded; keep the raw string (only /u/:token reads it).
  app.addContentTypeParser('application/x-www-form-urlencoded', { parseAs: 'string', bodyLimit: 4096 }, (_req, body, done) => done(null, body));

  // Mailbox mode (phase 1) leaves out sending, pilot, go-live/warm-up/suppressions and reputation routes.
  const full = config.PRODUCT_MODE === 'full';
  await registerRoutes(app);
  if (full) await registerSendingRoutes(app);
  if (full) await registerPilotRoutes(app);
  await registerScaleRoutes(app, { reputation: full });
  if (full) await registerGoLiveRoutes(app);
  await registerConnectRoutes(app);

  // Serve the built panel (apps/web-nuxt, `npm run build`) in production. It is a static single-page app.
  const webDist = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../web-nuxt/.output/public');
  if (fs.existsSync(webDist)) {
    await app.register(fastifyStatic, { root: webDist, wildcard: false });
    // Built assets have a content hash in their name, so they can be cached for good; the HTML shell cannot.
    app.addHook('onSend', async (req, reply) => {
      if (req.url.startsWith('/_nuxt/') && reply.statusCode === 200) reply.header('Cache-Control', 'public, max-age=31536000, immutable');
    });
    app.setNotFoundHandler((req, reply) => {
      if (req.url.startsWith('/api/') || req.url.startsWith('/health') || req.url.startsWith('/u/') || req.url.startsWith('/_nuxt/')) return reply.code(404).send({ error: 'not_found', message: 'Route not found' });
      reply.header('Cache-Control', 'no-cache');
      return reply.sendFile('index.html');
    });
  }
  return app;
}
