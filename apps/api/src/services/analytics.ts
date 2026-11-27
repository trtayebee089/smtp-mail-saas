import { config } from '../config.js';
import { one, q } from '../db/pool.js';
import { Where } from '../lib/paging.js';
import { queueCounts, redis } from '../queue/queues.js';

/**
 * Every number here comes from real rows (mailboxes, smtp_tests, provisioning_jobs, email_events).
 * When there is no data (e.g. no sending before M2), the API returns null/0 together with `hasData:false`
 * so the UI can say "no data yet" instead of inventing figures.
 */

export type AnalyticsFilter = { from: Date; to: Date; domainId?: string; providerId?: string; mailboxStatus?: string };

function mailboxWhere(orgId: string, f: AnalyticsFilter, alias = 'm') {
  const w = new Where().add(`${alias}.org_id = ?`, orgId);
  if (f.domainId) w.add(`${alias}.domain_id = ?`, f.domainId);
  if (f.providerId) w.add(`${alias}.provider_id = ?`, f.providerId);
  if (f.mailboxStatus) w.add(`${alias}.status = ?::mailbox_status`, f.mailboxStatus);
  return w;
}

const pct = (num: number, den: number) => (den > 0 ? Math.round((num / den) * 10000) / 100 : null);

export async function dashboard(orgId: string, f: AnalyticsFilter) {
  const mw = mailboxWhere(orgId, f);
  const inv = await one(
    `SELECT count(*)::int AS total,
       count(*) FILTER (WHERE status='active')::int AS active,
       count(*) FILTER (WHERE status='failed')::int AS failed,
       count(*) FILTER (WHERE status='warning')::int AS warning,
       count(*) FILTER (WHERE status IN ('pending','provisioning','testing'))::int AS awaiting,
       count(*) FILTER (WHERE status='paused')::int AS paused,
       count(*) FILTER (WHERE status='disabled')::int AS disabled,
       count(*) FILTER (WHERE auth_status='ok')::int AS auth_ok,
       count(*) FILTER (WHERE auth_status='failed')::int AS auth_failed
     FROM mailboxes m ${mw.sql}`, mw.params);

  const dw = new Where().add('d.org_id = ?', orgId);
  if (f.domainId) dw.add('d.id = ?', f.domainId);
  if (f.providerId) dw.add('d.provider_id = ?', f.providerId);
  const domains = await one(
    `SELECT count(*)::int AS total,
       count(*) FILTER (WHERE status='active')::int AS active,
       count(*) FILTER (WHERE status IN ('warning','failed'))::int AS unhealthy,
       count(*) FILTER (WHERE dns_checked_at IS NULL)::int AS never_checked,
       round(avg(readiness_score))::int AS avg_readiness,
       json_build_object(
         'mx', json_build_object('pass', count(*) FILTER (WHERE mx_status='pass'), 'warn', count(*) FILTER (WHERE mx_status='warn'), 'fail', count(*) FILTER (WHERE mx_status='fail'), 'other', count(*) FILTER (WHERE mx_status IN ('unknown','pending'))),
         'spf', json_build_object('pass', count(*) FILTER (WHERE spf_status='pass'), 'warn', count(*) FILTER (WHERE spf_status='warn'), 'fail', count(*) FILTER (WHERE spf_status='fail'), 'other', count(*) FILTER (WHERE spf_status IN ('unknown','pending'))),
         'dkim', json_build_object('pass', count(*) FILTER (WHERE dkim_status='pass'), 'warn', count(*) FILTER (WHERE dkim_status='warn'), 'fail', count(*) FILTER (WHERE dkim_status='fail'), 'other', count(*) FILTER (WHERE dkim_status IN ('unknown','pending'))),
         'dmarc', json_build_object('pass', count(*) FILTER (WHERE dmarc_status='pass'), 'warn', count(*) FILTER (WHERE dmarc_status='warn'), 'fail', count(*) FILTER (WHERE dmarc_status='fail'), 'other', count(*) FILTER (WHERE dmarc_status IN ('unknown','pending')))
       ) AS auth
     FROM domains d ${dw.sql}`, dw.params);

  // SMTP tests in range
  const tw = mailboxWhere(orgId, f);
  const tp = [...tw.params, f.from, f.to];
  const range = `t.created_at >= $${tw.params.length + 1} AND t.created_at < $${tw.params.length + 2}`;
  const tests = await one(
    `SELECT count(*)::int AS total,
       count(*) FILTER (WHERE t.connected)::int AS connected,
       count(*) FILTER (WHERE t.tls IN ('implicit_ok','starttls_ok'))::int AS tls_ok,
       count(*) FILTER (WHERE t.auth <> 'not_attempted')::int AS auth_attempted,
       count(*) FILTER (WHERE t.auth = 'ok')::int AS auth_ok,
       count(*) FILTER (WHERE t.kind='send')::int AS sends,
       count(*) FILTER (WHERE t.kind='send' AND t.message_accepted)::int AS sends_accepted,
       round(avg(t.duration_ms))::int AS avg_ms
     FROM smtp_tests t JOIN mailboxes m ON m.id=t.mailbox_id ${tw.sql} AND ${range}`, tp);
  const testsByDay = await q(
    `SELECT to_char(date_trunc('day', t.created_at), 'YYYY-MM-DD') AS day,
       count(*) FILTER (WHERE t.auth='ok')::int AS ok, count(*) FILTER (WHERE t.auth<>'ok')::int AS failed
     FROM smtp_tests t JOIN mailboxes m ON m.id=t.mailbox_id ${tw.sql} AND ${range} GROUP BY 1 ORDER BY 1`, tp);

  // Provisioning in range
  const jobs = await one(
    `SELECT count(*) FILTER (WHERE j.status='succeeded')::int AS succeeded, count(*) FILTER (WHERE j.status='failed')::int AS failed,
            count(*) FILTER (WHERE j.status IN ('queued','running','waiting_provider'))::int AS in_flight
     FROM provisioning_jobs j JOIN mailboxes m ON m.id=j.mailbox_id ${tw.sql} AND j.created_at >= $${tw.params.length + 1} AND j.created_at < $${tw.params.length + 2}`, tp);

  // Sending events in range (populated once the M2 sending engine runs)
  const ew = new Where().add('e.org_id = ?', orgId).add('e.occurred_at >= ?', f.from).add('e.occurred_at < ?', f.to);
  if (f.domainId) ew.add('e.domain_id = ?', f.domainId);
  if (f.providerId) ew.add('e.mailbox_id IN (SELECT id FROM mailboxes WHERE provider_id = ?)', f.providerId);
  const ev = await one(
    `SELECT count(*) FILTER (WHERE type IN ('accepted','rejected','deferred','queued'))::int AS sent,
       count(*) FILTER (WHERE type='accepted')::int AS accepted, count(*) FILTER (WHERE type='delivered')::int AS delivered,
       count(*) FILTER (WHERE type='hard_bounce')::int AS hard_bounces, count(*) FILTER (WHERE type='soft_bounce')::int AS soft_bounces,
       count(*) FILTER (WHERE type='complaint')::int AS complaints, count(*) FILTER (WHERE type='unsubscribe')::int AS unsubscribes,
       count(*) FILTER (WHERE type='rejected')::int AS rejected, count(*) FILTER (WHERE type='deferred')::int AS deferred
     FROM email_events e ${ew.sql}`, ew.params);
  const volumeByDomain = await q(
    `SELECT d.name AS domain, count(*)::int AS accepted FROM email_events e JOIN domains d ON d.id=e.domain_id
     ${ew.sql} AND e.type='accepted' GROUP BY d.name ORDER BY 2 DESC LIMIT 15`, ew.params);
  const volumeByMailbox = await q(
    `SELECT m.email, count(*)::int AS accepted FROM email_events e JOIN mailboxes m ON m.id=e.mailbox_id
     ${ew.sql} AND e.type='accepted' GROUP BY m.email ORDER BY 2 DESC LIMIT 15`, ew.params);

  const errors = await q(
    `(SELECT 'smtp_test' AS source, m.email AS subject, t.error AS message, t.stage_failed AS detail, t.created_at AS at
        FROM smtp_tests t JOIN mailboxes m ON m.id=t.mailbox_id ${tw.sql} AND ${range} AND t.error IS NOT NULL)
     UNION ALL
     (SELECT 'provisioning', m.email, j.last_error, j.step, j.updated_at FROM provisioning_jobs j JOIN mailboxes m ON m.id=j.mailbox_id
        ${tw.sql} AND j.status='failed' AND j.updated_at >= $${tw.params.length + 1} AND j.updated_at < $${tw.params.length + 2})
     ORDER BY at DESC LIMIT 25`, tp);

  return {
    range: { from: f.from.toISOString(), to: f.to.toISOString() },
    inventory: { domains, mailboxes: inv },
    smtp: {
      ...tests,
      connectRate: pct(tests!.connected, tests!.total),
      tlsRate: pct(tests!.tls_ok, tests!.connected),
      authSuccessRate: pct(tests!.auth_ok, tests!.auth_attempted),
      byDay: testsByDay,
      note: 'SMTP connectivity and authentication only. Not delivery, not inbox placement.',
    },
    provisioning: { ...jobs, successRate: pct(jobs!.succeeded, jobs!.succeeded + jobs!.failed) },
    sending: {
      hasData: ev!.sent + ev!.hard_bounces + ev!.complaints > 0,
      ...ev,
      hardBounceRate: pct(ev!.hard_bounces, ev!.accepted),
      complaintRate: pct(ev!.complaints, ev!.accepted),
      volumeByDomain, volumeByMailbox,
      note: 'Populated by the sending engine (Milestone 2). "Accepted" means the SMTP server accepted the message; it is not proof of delivery.',
    },
    errors,
  };
}

export async function capacityReport(orgId: string) {
  const providers = await q(
    `SELECT p.id, p.name, p.kind, p.enabled, p.max_mailboxes_per_domain, p.default_daily_limit, p.domain_daily_limit,
       (SELECT count(*) FROM domains d WHERE d.provider_id=p.id)::int AS domains,
       (SELECT coalesce(sum(d.mailbox_capacity),0) FROM domains d WHERE d.provider_id=p.id)::int AS domain_capacity,
       (SELECT count(*) FROM mailboxes m WHERE m.provider_id=p.id AND m.status <> 'disabled')::int AS mailboxes,
       (SELECT count(*) FROM mailboxes m WHERE m.provider_id=p.id AND m.status = 'active')::int AS active,
       (SELECT coalesce(sum(m.daily_limit),0) FROM mailboxes m WHERE m.provider_id=p.id AND m.status = 'active')::int AS daily_send_capacity
     FROM providers p WHERE p.org_id=$1 ORDER BY p.created_at`, [orgId]);
  const totals = await one(
    `SELECT (SELECT count(*) FROM mailboxes WHERE org_id=$1 AND status <> 'disabled')::int AS mailboxes,
            (SELECT coalesce(sum(mailbox_capacity),0) FROM domains WHERE org_id=$1 AND status <> 'suspended')::int AS capacity,
            (SELECT count(*) FROM domains WHERE org_id=$1)::int AS domains`, [orgId]);
  const fullDomains = await q(
    `SELECT d.name, d.mailbox_capacity, count(m.*)::int AS used FROM domains d LEFT JOIN mailboxes m ON m.domain_id=d.id AND m.status <> 'disabled'
     WHERE d.org_id=$1 GROUP BY d.id HAVING count(m.*) >= d.mailbox_capacity ORDER BY d.name LIMIT 50`, [orgId]);
  const throughput = await one(
    `SELECT count(*) FILTER (WHERE finished_at > now() - interval '1 hour')::int AS finished_1h,
       count(*) FILTER (WHERE finished_at > now() - interval '24 hours')::int AS finished_24h,
       round(avg(extract(epoch FROM finished_at - started_at)) FILTER (WHERE status='succeeded' AND finished_at > now() - interval '24 hours'))::int AS avg_job_seconds,
       count(*) FILTER (WHERE status IN ('queued','running','waiting_provider'))::int AS backlog
     FROM provisioning_jobs WHERE org_id=$1`, [orgId]);
  let queues: Record<string, Record<string, number>> | null = null;
  let redisMemory: string | null = null;
  try {
    queues = await queueCounts();
    const info = await redis().info('memory');
    redisMemory = /used_memory_human:(\S+)/.exec(info)?.[1] ?? null;
  } catch { /* Redis unavailable: report as such */ }
  const db = await one(`SELECT pg_size_pretty(pg_database_size(current_database())) AS size,
    (SELECT count(*) FROM pg_stat_activity WHERE datname = current_database())::int AS connections`);
  const mem = process.memoryUsage();

  const recommendations: string[] = [];
  const free = totals!.capacity - totals!.mailboxes;
  if (totals!.domains === 0) recommendations.push('No domains in inventory yet. Import domains first.');
  else if (free <= Math.max(5, totals!.capacity * 0.1)) recommendations.push(`Only ${free} mailbox slots left across all domains. Add domains before the next batch.`);
  const perHour = throughput!.finished_1h;
  if (throughput!.backlog > 0 && perHour > 0) {
    const hours = throughput!.backlog / perHour;
    recommendations.push(`Backlog of ${throughput!.backlog} jobs clears in about ${hours.toFixed(1)}h at the measured ${perHour} jobs/h.${hours > 4 ? ' Raise PROVISIONING_CONCURRENCY only if provider limits allow it.' : ''}`);
  } else if (throughput!.backlog > 0) recommendations.push(`Backlog of ${throughput!.backlog} jobs with no completions in the last hour. Check that the worker is running.`);
  if (!recommendations.length) recommendations.push('No capacity pressure detected from current measurements.');

  return {
    totals: { ...totals, available: free },
    providers, fullDomains, throughput,
    queues, settings: { concurrency: config.PROVISIONING_CONCURRENCY, ratePerMinute: config.PROVISIONING_RATE_PER_MINUTE },
    resources: { database: db, redisMemory, apiProcess: { rssMb: Math.round(mem.rss / 1048576), heapUsedMb: Math.round(mem.heapUsed / 1048576) } },
    recommendations,
  };
}

/** Per-domain health report (DNS + mailbox auth + recent failures). */
export async function domainHealthReport(orgId: string, domainId: string) {
  return one(
    `SELECT d.name, d.status, d.readiness_score, d.mx_status, d.spf_status, d.dkim_status, d.dmarc_status, d.dns_checked_at,
       count(m.*)::int AS mailboxes, count(m.*) FILTER (WHERE m.auth_status='ok')::int AS auth_ok,
       count(m.*) FILTER (WHERE m.auth_status='failed')::int AS auth_failed,
       count(m.*) FILTER (WHERE m.status IN ('failed','warning'))::int AS unhealthy
     FROM domains d LEFT JOIN mailboxes m ON m.domain_id=d.id WHERE d.id=$1 AND d.org_id=$2 GROUP BY d.id`, [domainId, orgId]);
}
