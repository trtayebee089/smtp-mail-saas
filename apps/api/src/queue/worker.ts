import { DelayedError, Worker, type Job } from 'bullmq';
import { config } from '../config.js';
import { closePool, q } from '../db/pool.js';
import { migrate } from '../db/migrate.js';
import { parseKeyRing } from '../lib/vault.js';
import { runWarmupSweep } from '../services/warmup.js';
import { runPush } from '../services/toolExport.js';
import { systemActor } from '../services/audit.js';
import { runDnsCheck } from '../services/domains.js';
import { testMailbox } from '../services/mailboxes.js';
import { runProvisioningJob } from '../services/provisioning.js';
import { processMessage } from '../services/sending.js';
import { pollMailboxForReports } from '../services/imapPoller.js';
import { checkPlacement } from '../services/placement.js';
import { checkDomainReputation, checkIpReputation } from '../services/reputation.js';
import { closeQueues, enqueueDnsCheck, enqueueMessages, enqueuePlacementCheck, enqueueProvisioning, queue, QUEUE_NAMES, redis } from './queues.js';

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
      if (job.name === 'rep-sweep') {
        const ds = await q(`SELECT id, org_id FROM domains`);
        const ips = await q(`SELECT id, org_id FROM sending_ips`);
        await queue(QUEUE_NAMES.dns).addBulk([
          ...ds.map((d) => ({ name: 'rep-domain', data: { orgId: d.org_id, id: d.id }, opts: { jobId: `rep-d-${d.id}-${Math.floor(Date.now() / 60000)}` } })),
          ...ips.map((i) => ({ name: 'rep-ip', data: { orgId: i.org_id, id: i.id }, opts: { jobId: `rep-i-${i.id}-${Math.floor(Date.now() / 60000)}` } })),
        ]);
        return { queued: ds.length + ips.length };
      }
      if (job.name === 'ip-sweep') {
        // Mailbox mode: only the named sending IPs of our own mail servers are checked (blocklists + PTR).
        const ips = await q(`SELECT id, org_id FROM sending_ips WHERE transport IS NOT NULL`);
        await queue(QUEUE_NAMES.dns).addBulk(ips.map((i) => ({ name: 'rep-ip', data: { orgId: i.org_id, id: i.id }, opts: { jobId: `rep-i-${i.id}-${Math.floor(Date.now() / 60000)}` } })));
        return { queued: ips.length };
      }
      if (job.name === 'warmup') return runWarmupSweep();
      if (job.name === 'tool-push') return runPush(job.data.runId);
      if (job.name === 'rep-domain') return (await checkDomainReputation(job.data.orgId, job.data.id)).transitions;
      if (job.name === 'rep-ip') return (await checkIpReputation(job.data.orgId, job.data.id)).transitions;
      const rep = await runDnsCheck(job.data.orgId, job.data.domainId);
      return { score: rep.score };
    },
    { connection: redis(), concurrency: 4, limiter: { max: 120, duration: 60_000 } },
  );

  // Mailbox mode: the sending, bounce-polling and placement workers are never started.
  const full = config.PRODUCT_MODE === 'full';
  const send = full && new Worker(
    QUEUE_NAMES.send,
    async (job: Job) => {
      if (job.name === 'sweep') return sweepOrphanedMessages();
      const out = await processMessage(job.data.messageId);
      // Held (limit/spacing/mailbox unavailable) and retry outcomes are rescheduled as new delayed jobs.
      if (out.outcome === 'held' || out.outcome === 'retry') await enqueueMessages([{ id: job.data.messageId, attempt: 0, at: out.until }]);
      if (out.outcome !== 'skipped') log('send', { messageId: job.data.messageId, outcome: out.outcome, ...('reason' in out ? { reason: out.reason.slice(0, 160) } : {}) });
      return out;
    },
    { connection: redis(), concurrency: config.SEND_CONCURRENCY, limiter: { max: config.SEND_RATE_PER_MINUTE, duration: 60_000 } },
  );

  const bounces = full && new Worker(
    QUEUE_NAMES.bounces,
    async (job: Job) => {
      if (job.name === 'sweep') {
        const rows = await q(`SELECT id FROM mailboxes WHERE imap_host IS NOT NULL AND credential_id IS NOT NULL AND status NOT IN ('disabled')
                              AND id IN (SELECT DISTINCT mailbox_id FROM messages WHERE sent_at > now() - interval '30 days')`);
        await queue(QUEUE_NAMES.bounces).addBulk(rows.map((r) => ({ name: 'poll', data: { mailboxId: r.id }, opts: { jobId: `poll-${r.id}-${Math.floor(Date.now() / 60000)}`, attempts: 1 } })));
        return { queued: rows.length };
      }
      return pollMailboxForReports(job.data.mailboxId);
    },
    { connection: redis(), concurrency: 3 },
  );

  const placement = full && new Worker(
    QUEUE_NAMES.placement,
    async (job: Job) => {
      const r = await checkPlacement(job.data.testId);
      if (!r.done) await enqueuePlacementCheck(job.data.testId, 2 * 60_000); // re-check every 2 minutes until resolved or timed out
      return r;
    },
    { connection: redis(), concurrency: 2 },
  );

  const all = [provisioning, tests, dns, send, bounces, placement].filter((w): w is Worker => !!w);
  for (const w of all) {
    w.on('failed', (job, err) => log('job failed', { queue: w.name, id: job?.id, err: err.message }));
    w.on('error', (err) => log('worker error', { queue: w.name, err: err.message }));
  }
  return all;
}

/**
 * Re-enqueue due messages that have no job (e.g. Redis lost its data). Runs only when the send queue is empty,
 * so it never duplicates a large healthy backlog.
 */
export async function sweepOrphanedMessages() {
  const c = await queue(QUEUE_NAMES.send).getJobCounts('waiting', 'delayed', 'active', 'prioritized');
  if ((c.waiting ?? 0) + (c.delayed ?? 0) + (c.active ?? 0) + (c.prioritized ?? 0) > 1) return { skipped: 'queue not empty' };
  const rows = await q(
    `SELECT x.id, x.next_attempt_at FROM messages x LEFT JOIN campaigns c ON c.id=x.campaign_id
     WHERE x.status IN ('queued','deferred') AND (c.id IS NULL OR c.status IN ('queued','sending')) LIMIT 20000`);
  await enqueueMessages(rows.map((r) => ({ id: r.id, attempt: 0, at: new Date(r.next_attempt_at) })));
  return { requeued: rows.length };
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
  if (config.PRODUCT_MODE !== 'full') {
    // Mailbox mode: the DNS sweep and the sending-IP blocklist sweep run; sending, bounce, domain reputation and
    // warm-up schedules are removed.
    for (const [q, id] of [[QUEUE_NAMES.send, 'send-sweep'], [QUEUE_NAMES.bounces, 'bounce-sweep'], [QUEUE_NAMES.dns, 'reputation-sweep'], [QUEUE_NAMES.dns, 'warmup-sweep']] as const)
      await queue(q).removeJobScheduler(id).catch(() => undefined);
    await queue(QUEUE_NAMES.dns).upsertJobScheduler('ip-sweep', { every: config.REPUTATION_CHECK_INTERVAL_MINUTES * 60_000 }, { name: 'ip-sweep', data: {} });
  } else {
  await queue(QUEUE_NAMES.dns).removeJobScheduler('ip-sweep').catch(() => undefined);
  await queue(QUEUE_NAMES.send).upsertJobScheduler('send-sweep', { every: 5 * 60_000 }, { name: 'sweep', data: {} });
  if (config.BOUNCE_POLLING_ENABLED) {
    await queue(QUEUE_NAMES.bounces).upsertJobScheduler('bounce-sweep', { every: config.BOUNCE_POLL_MINUTES * 60_000 }, { name: 'sweep', data: {} });
  } else {
    await queue(QUEUE_NAMES.bounces).removeJobScheduler('bounce-sweep').catch(() => undefined);
  }
  await queue(QUEUE_NAMES.dns).upsertJobScheduler('reputation-sweep', { every: config.REPUTATION_CHECK_INTERVAL_MINUTES * 60_000 }, { name: 'rep-sweep', data: {} });
  // Warm-up steps are idempotent per UTC day, so an hourly sweep picks up new days promptly and safely.
  await queue(QUEUE_NAMES.dns).upsertJobScheduler('warmup-sweep', { every: 60 * 60_000 }, { name: 'warmup', data: {} });
  }
  await queue(QUEUE_NAMES.dns).upsertJobScheduler('dns-sweep', { every: config.DNS_CHECK_INTERVAL_MINUTES * 60_000 }, { name: 'sweep', data: {} });
  log('workers started', { mode: config.PRODUCT_MODE, concurrency: config.PROVISIONING_CONCURRENCY, ratePerMinute: config.PROVISIONING_RATE_PER_MINUTE });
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
