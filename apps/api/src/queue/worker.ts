import { DelayedError, Worker, type Job } from 'bullmq';
import { config } from '../config.js';
import { closePool, q } from '../db/pool.js';
import { migrate } from '../db/migrate.js';
import { parseKeyRing } from '../lib/vault.js';
import { systemActor } from '../services/audit.js';
import { runDnsCheck } from '../services/domains.js';
import { testMailbox } from '../services/mailboxes.js';
import { runProvisioningJob } from '../services/provisioning.js';
import { closeQueues, enqueueDnsCheck, enqueueProvisioning, queue, QUEUE_NAMES, redis } from './queues.js';

/**
 * Worker process. Run one or many (horizontal scaling): BullMQ distributes jobs, the limiter is global
 * across all workers (it lives in Redis), and the DB claim makes duplicate delivery harmless.
 */

const log = (msg: string, extra: Record<string, unknown> = {}) =>
  console.log(JSON.stringify({ t: new Date().toISOString(), level: 'info', msg, ...extra }));

export function startWorkers() {
  const provisioning = new Worker(
    QUEUE_NAMES.provisioning,
    async (job: Job, token?: string) => {
      const attempts = job.opts.attempts ?? 1;
      const out = await runProvisioningJob(job.data.jobId, { finalAttempt: job.attemptsMade + 1 >= attempts });
      log('provisioning job', { jobId: job.data.jobId, outcome: out.outcome, attempt: job.attemptsMade + 1 });
      if (out.outcome === 'waiting') {
        await job.moveToDelayed(Date.now() + out.delayMs, token);
        throw new DelayedError();
      }
      if (out.outcome === 'retry') throw new Error(out.error); // BullMQ retries with exponential backoff
      return out;
    },
    {
      connection: redis(),
      concurrency: config.PROVISIONING_CONCURRENCY,
      limiter: { max: config.PROVISIONING_RATE_PER_MINUTE, duration: 60_000 },
      lockDuration: 120_000,
    },
  );

  const tests = new Worker(
    QUEUE_NAMES.mailboxTests,
    async (job: Job) => {
      const r = await testMailbox(systemActor(job.data.orgId), job.data.mailboxId);
      return { auth: r.auth, tls: r.tls, ms: r.durationMs };
    },
    { connection: redis(), concurrency: config.SMTP_TEST_CONCURRENCY, limiter: { max: 60, duration: 60_000 } },
  );

  const dns = new Worker(
    QUEUE_NAMES.dns,
    async (job: Job) => {
      if (job.name === 'sweep') {
        const rows = await q(`SELECT id, org_id FROM domains WHERE status <> 'suspended'`);
        for (const r of rows) await enqueueDnsCheck(r.org_id, r.id);
        return { queued: rows.length };
      }
      const rep = await runDnsCheck(job.data.orgId, job.data.domainId);
      return { score: rep.score };
    },
    { connection: redis(), concurrency: 4, limiter: { max: 120, duration: 60_000 } },
  );

  for (const w of [provisioning, tests, dns]) {
    w.on('failed', (job, err) => log('job failed', { queue: w.name, id: job?.id, err: err.message }));
    w.on('error', (err) => log('worker error', { queue: w.name, err: err.message }));
  }
  return [provisioning, tests, dns];
}

/** Re-enqueue DB jobs that are live but may have been lost from Redis (e.g. Redis restarted without persistence). */
async function recoverLiveJobs() {
  const rows = await q(`SELECT id, run_generation FROM provisioning_jobs WHERE status IN ('queued','waiting_provider','running')`);
  for (const r of rows) await enqueueProvisioning(r.id, r.run_generation);
  if (rows.length) log('re-enqueued live provisioning jobs', { count: rows.length });
}

async function main() {
  parseKeyRing(config.CREDENTIAL_KEYS, config.CREDENTIAL_ACTIVE_KEY);
  await migrate((m) => log(`migrate: ${m}`));
  const workers = startWorkers();
  await recoverLiveJobs();
  await queue(QUEUE_NAMES.dns).upsertJobScheduler('dns-sweep', { every: config.DNS_CHECK_INTERVAL_MINUTES * 60_000 }, { name: 'sweep', data: {} });
  log('workers started', { concurrency: config.PROVISIONING_CONCURRENCY, ratePerMinute: config.PROVISIONING_RATE_PER_MINUTE });
  const shutdown = async () => {
    await Promise.all(workers.map((w) => w.close()));
    await closeQueues();
    await closePool();
    process.exit(0);
  };
  process.on('SIGINT', shutdown);
  process.on('SIGTERM', shutdown);
}

if (process.argv[1]?.replace(/\\/g, '/').match(/queue\/worker\.(t|j)s$/)) {
  main().catch((e) => { console.error(e); process.exit(1); });
}
