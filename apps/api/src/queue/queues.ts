import { Queue } from 'bullmq';
import { Redis } from 'ioredis';
import { config } from '../config.js';

export const QUEUE_NAMES = {
  provisioning: 'provisioning',
  mailboxTests: 'mailbox-tests',
  dns: 'dns-checks',
  send: 'send',
  bounces: 'bounce-poll',
  placement: 'placement-check',
} as const;

let connection: Redis | null = null;
const queues = new Map<string, Queue>();

export function redis(): Redis {
  if (!connection) connection = new Redis(config.REDIS_URL, { maxRetriesPerRequest: null, lazyConnect: false });
  return connection;
}

export function queue(name: (typeof QUEUE_NAMES)[keyof typeof QUEUE_NAMES]): Queue {
  let q = queues.get(name);
  if (!q) {
    q = new Queue(name, {
      connection: redis(),
      defaultJobOptions: { removeOnComplete: { count: 5000, age: 7 * 86400 }, removeOnFail: { count: 5000, age: 14 * 86400 } },
    });
    queues.set(name, q);
  }
  return q;
}

/**
 * Enqueue one provisioning job. The BullMQ job id is derived from (db job id, generation), so a double
 * submit of the same job is a no-op in Redis. The DB partial unique index stops duplicates per mailbox.
 */
export async function enqueueProvisioning(jobId: string, generation: number) {
  await queue(QUEUE_NAMES.provisioning).add(
    'provision',
    { jobId },
    {
      jobId: `prov-${jobId}-g${generation}`,
      attempts: config.PROVISIONING_MAX_ATTEMPTS,
      backoff: { type: 'exponential', delay: 30_000 },
    },
  );
}

export async function enqueueMailboxTests(orgId: string, mailboxIds: string[]) {
  const stamp = Date.now();
  await queue(QUEUE_NAMES.mailboxTests).addBulk(
    mailboxIds.map((id) => ({ name: 'test', data: { orgId, mailboxId: id }, opts: { jobId: `test-${id}-${stamp}`, attempts: 1 } })),
  );
}

export async function enqueueDnsCheck(orgId: string, domainId: string) {
  await queue(QUEUE_NAMES.dns).add('check', { orgId, domainId }, { jobId: `dns-${domainId}-${Math.floor(Date.now() / 60000)}`, attempts: 2, backoff: { type: 'fixed', delay: 60_000 } });
}

/**
 * Enqueue message sends, delayed until each message's next_attempt_at. Duplicate jobs for one message are harmless:
 * the worker claims the message row atomically, so only one delivery attempt happens.
 */
export async function enqueueMessages(list: Array<{ id: string; attempt: number; at: Date }>) {
  const nonce = Date.now();
  for (let i = 0; i < list.length; i += 500) {
    await queue(QUEUE_NAMES.send).addBulk(list.slice(i, i + 500).map((m) => ({
      name: 'send', data: { messageId: m.id },
      opts: { jobId: `msg-${m.id}-${m.at.getTime()}-${nonce}`, delay: Math.max(0, m.at.getTime() - Date.now()), attempts: 1 },
    })));
  }
}

export async function enqueuePlacementCheck(testId: string, delayMs: number) {
  await queue(QUEUE_NAMES.placement).add('check', { testId }, { jobId: `placement-${testId}-${Date.now() + delayMs}`, delay: delayMs, attempts: 1 });
}

export async function queueCounts() {
  const out: Record<string, Record<string, number>> = {};
  for (const name of Object.values(QUEUE_NAMES)) {
    out[name] = await queue(name).getJobCounts('waiting', 'active', 'delayed', 'failed', 'completed', 'prioritized');
  }
  return out;
}

export async function closeQueues() {
  await Promise.all([...queues.values()].map((q) => q.close()));
  queues.clear();
  if (connection) { await connection.quit().catch(() => undefined); connection = null; }
}
