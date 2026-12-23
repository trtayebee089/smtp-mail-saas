import { config } from '../config.js';
import { getPool, one, q, withTx, type Db } from '../db/pool.js';
import type { DnsLookup, RecordType } from '../lib/dnsHealth.js';
import { badRequest, conflict, notFound, ProviderError } from '../lib/errors.js';
import { generateMailboxPassword } from '../lib/passwords.js';
import { validateMailboxAddress, validateSmtpEndpoint } from '../lib/validation.js';
import { replaceSecret, reveal, storeSecret } from '../lib/vault.js';
import { adapterFor } from '../providers/registry.js';
import type { ProviderRow } from '../providers/types.js';
import { enqueueProvisioning } from '../queue/queues.js';
import { audit, type Actor } from './audit.js';
import { runDnsCheck } from './domains.js';
import { recordImapProbe, recordProbe, runAuthProbe, runImapProbe } from './mailboxes.js';
import { bindDomainSendingIps } from './sendingIps.js';

/**
 * Provisioning workflow (one job = one mailbox):
 *  1 validate domain · 2 domain ownership/config · 3 capacity · 4 address · 5 job (created at request time)
 *  6 provision via adapter (create-or-adopt) · 7 credentials · 8 SMTP endpoint · 9 connect+auth test
 *  10 DNS prerequisites · 11 record result · 12 mark Active only if every required check passed.
 *
 * Idempotency:
 *  - mailboxes(org_id,email) is unique, so the same address can never be inserted twice.
 *  - A partial unique index allows at most one live job per mailbox.
 *  - The job claims itself with a conditional UPDATE, so a duplicated queue delivery is a no-op.
 *  - The password is generated and stored in the vault BEFORE the provider call, so a retry reuses it.
 *  - Adapters look the mailbox up before creating it (adopt instead of duplicate).
 */

export type Outcome =
  | { outcome: 'succeeded' }
  | { outcome: 'failed'; error: string }
  | { outcome: 'retry'; error: string }
  | { outcome: 'waiting'; delayMs: number }
  | { outcome: 'skipped'; reason: string };

type CreateSpec = { localPart: string; firstName?: string; lastName?: string };

const MAX_BATCH = 1000;

/** Step 1-5 for "create" mode: validate everything, reserve capacity, insert mailbox + job rows atomically. */
export async function requestCreateBatch(actor: Actor, input: { domainId: string; mailboxes: CreateSpec[]; label?: string; dailyLimit?: number }) {
  if (!input.mailboxes?.length) throw badRequest('No mailboxes requested');
  if (input.mailboxes.length > MAX_BATCH) throw badRequest(`At most ${MAX_BATCH} mailboxes per batch`);

  const result = await withTx(async (db) => {
    const domain = await one(`SELECT * FROM domains WHERE id=$1 AND org_id=$2 FOR UPDATE`, [input.domainId, actor.orgId], db);
    if (!domain) throw notFound('Domain');
    if (['suspended', 'failed'].includes(domain.status)) throw badRequest(`Domain is ${domain.status}`);
    if (!domain.provider_id) throw badRequest('Domain has no provider assigned. Set its email infrastructure provider first.');
    const provider = await one<ProviderRow>(`SELECT * FROM providers WHERE id=$1`, [domain.provider_id], db);
    if (!provider?.enabled) throw badRequest('Domain provider is disabled');
    const adapter = adapterFor(provider, db);
    const blocked = adapter.createBlockedReason() ?? (adapter.capabilities.createMailbox ? null : 'Provider cannot create mailboxes');
    if (blocked) throw conflict(`Provisioning blocked: ${blocked}`);

    // Step 3: capacity (domain row is locked, so concurrent batches cannot both pass this check)
    const { n } = (await one(`SELECT count(*)::int AS n FROM mailboxes WHERE domain_id=$1 AND status <> 'disabled'`, [domain.id], db))!;
    const cap = Math.min(domain.mailbox_capacity, provider.max_mailboxes_per_domain);

    const rejected: Array<{ value: string; reason: string }> = [];
    const accepted: Array<{ email: string; localPart: string; spec: CreateSpec }> = [];
    const seen = new Set<string>();
    for (const spec of input.mailboxes) {
      const v = validateMailboxAddress(`${spec.localPart}@${domain.name}`); // step 4
      if (!v.ok) { rejected.push({ value: spec.localPart, reason: v.error }); continue; }
      if (seen.has(v.email)) { rejected.push({ value: v.email, reason: 'Duplicate in request' }); continue; }
      seen.add(v.email);
      accepted.push({ email: v.email, localPart: v.localPart, spec });
    }
    if (n + accepted.length > cap) {
      throw conflict(`Capacity exceeded: domain has ${n} of ${cap} mailboxes, request adds ${accepted.length}`, { current: n, capacity: cap });
    }

    const batch = await one(`INSERT INTO provisioning_batches (org_id, label, mode, created_by) VALUES ($1,$2,'create',$3) RETURNING id`,
      [actor.orgId, input.label ?? `${domain.name}: ${accepted.length} mailbox(es)`, actor.userId ?? null], db);
    const jobs: Array<{ id: string; generation: number }> = [];
    for (const a of accepted) {
      const ins = await one(
        `INSERT INTO mailboxes (org_id, domain_id, provider_id, email, local_part, first_name, last_name, smtp_host, smtp_port, smtp_security, smtp_username,
           imap_host, imap_port, daily_limit, status)
         VALUES ($1,$2,$3,$4::text,$5,$6,$7,$8,$9,$10,$4::text,$11,$12,$13,'provisioning') ON CONFLICT (org_id, email) DO NOTHING RETURNING id`,
        [actor.orgId, domain.id, provider.id, a.email, a.localPart, a.spec.firstName ?? null, a.spec.lastName ?? null,
          provider.smtp_host, provider.smtp_port, provider.smtp_security, provider.imap_host, provider.imap_port,
          input.dailyLimit ?? provider.default_daily_limit],
        db,
      );
      if (!ins) { rejected.push({ value: a.email, reason: 'Already exists in inventory' }); continue; }
      const cred = await storeSecret(db, actor.orgId, 'smtp_password', generateMailboxPassword()); // step 7 (pre-generated)
      await q(`UPDATE mailboxes SET credential_id=$2 WHERE id=$1`, [ins.id, cred], db);
      const job = await one(`INSERT INTO provisioning_jobs (org_id, batch_id, mailbox_id, mode, step) VALUES ($1,$2,$3,'create','queued') RETURNING id, run_generation`,
        [actor.orgId, batch!.id, ins.id], db);
      jobs.push({ id: job!.id, generation: job!.run_generation });
    }
    await q(`UPDATE provisioning_batches SET total=$2 WHERE id=$1`, [batch!.id, jobs.length], db);
    await q(`UPDATE domains SET provisioning_status='in_progress', updated_at=now() WHERE id=$1`, [domain.id], db);
    await audit(actor, 'provisioning.batch_create', { type: 'batch', id: batch!.id }, { domain: domain.name, requested: input.mailboxes.length, queued: jobs.length, rejected: rejected.length }, db);
    return { batchId: batch!.id as string, jobs, rejected };
  });
  for (const j of result.jobs) await enqueueProvisioning(j.id, j.generation);
  return { batchId: result.batchId, queued: result.jobs.length, rejected: result.rejected };
}

/** "Verify" batch: run steps 7-12 for mailboxes that already exist (imported / manual provider). */
export async function requestVerifyBatch(actor: Actor, input: { mailboxIds: string[]; label?: string }) {
  if (!input.mailboxIds?.length) throw badRequest('No mailboxes selected');
  if (input.mailboxIds.length > MAX_BATCH * 5) throw badRequest('Too many mailboxes in one request');
  const result = await withTx(async (db) => {
    const batch = await one(`INSERT INTO provisioning_batches (org_id, label, mode, created_by) VALUES ($1,$2,'verify',$3) RETURNING id`,
      [actor.orgId, input.label ?? `Verify ${input.mailboxIds.length} mailbox(es)`, actor.userId ?? null], db);
    const rows = await q(
      `SELECT m.id FROM mailboxes m WHERE m.org_id=$1 AND m.id = ANY($2) AND m.status NOT IN ('disabled','paused')
         AND NOT EXISTS (SELECT 1 FROM provisioning_jobs j WHERE j.mailbox_id=m.id AND j.status IN ('queued','running','waiting_provider'))`,
      [actor.orgId, input.mailboxIds], db);
    const jobs: Array<{ id: string; generation: number }> = [];
    for (const r of rows) {
      const job = await one(
        `INSERT INTO provisioning_jobs (org_id, batch_id, mailbox_id, mode, step) VALUES ($1,$2,$3,'verify','queued')
         ON CONFLICT DO NOTHING RETURNING id, run_generation`, [actor.orgId, batch!.id, r.id], db);
      if (job) jobs.push({ id: job.id, generation: job.run_generation });
    }
    if (jobs.length) await q(`UPDATE mailboxes SET status='testing', updated_at=now() WHERE id = ANY($1)`, [rows.map((r) => r.id)], db);
    await q(`UPDATE provisioning_batches SET total=$2 WHERE id=$1`, [batch!.id, jobs.length], db);
    await audit(actor, 'provisioning.batch_verify', { type: 'batch', id: batch!.id }, { requested: input.mailboxIds.length, queued: jobs.length }, db);
    return { batchId: batch!.id as string, jobs, skipped: input.mailboxIds.length - jobs.length };
  });
  for (const j of result.jobs) await enqueueProvisioning(j.id, j.generation);
  return { batchId: result.batchId, queued: result.jobs.length, skipped: result.skipped };
}

/** Retry a failed/cancelled job: same row, new generation (so the queue sees a new job id), attempts reset. */
export async function retryJob(actor: Actor, jobId: string) {
  const job = await withTx(async (db) => {
    const j = await one(
      `UPDATE provisioning_jobs SET status='queued', run_generation=run_generation+1, attempts=0, last_error=NULL, step='queued',
         waiting_since=NULL, finished_at=NULL, updated_at=now()
       WHERE id=$1 AND org_id=$2 AND status IN ('failed','cancelled') RETURNING id, run_generation, mailbox_id, mode`, [jobId, actor.orgId], db);
    if (!j) {
      const exists = await one(`SELECT status FROM provisioning_jobs WHERE id=$1 AND org_id=$2`, [jobId, actor.orgId], db);
      if (!exists) throw notFound('Job');
      throw conflict(`Job is ${exists.status}; only failed or cancelled jobs can be retried`);
    }
    await q(`UPDATE mailboxes SET status = CASE WHEN $2='create' THEN 'provisioning'::mailbox_status ELSE 'testing'::mailbox_status END, updated_at=now()
             WHERE id=$1 AND status NOT IN ('paused','disabled')`, [j.mailbox_id, j.mode], db);
    await audit(actor, 'provisioning.retry', { type: 'job', id: jobId }, {}, db);
    return j;
  });
  await enqueueProvisioning(job.id, job.run_generation);
  return { jobId: job.id, generation: job.run_generation };
}

/** Retry for a mailbox: retries its latest failed job, or starts a verify job if it never had one. */
export async function retryMailbox(actor: Actor, mailboxId: string) {
  const latest = await one(`SELECT id, status FROM provisioning_jobs WHERE mailbox_id=$1 AND org_id=$2 ORDER BY created_at DESC LIMIT 1`, [mailboxId, actor.orgId]);
  if (latest && ['failed', 'cancelled'].includes(latest.status)) return retryJob(actor, latest.id);
  if (latest && ['queued', 'running', 'waiting_provider'].includes(latest.status)) throw conflict('A provisioning job is already in progress for this mailbox');
  return requestVerifyBatch(actor, { mailboxIds: [mailboxId], label: 'Re-verify' });
}

export async function cancelJob(actor: Actor, jobId: string) {
  const j = await one(`UPDATE provisioning_jobs SET status='cancelled', finished_at=now(), updated_at=now()
    WHERE id=$1 AND org_id=$2 AND status IN ('queued','waiting_provider') RETURNING id, mailbox_id`, [jobId, actor.orgId]);
  if (!j) throw conflict('Only queued or waiting jobs can be cancelled');
  await q(`UPDATE mailboxes SET status='failed', last_error='Provisioning cancelled by operator', updated_at=now() WHERE id=$1 AND status IN ('provisioning','testing')`, [j.mailbox_id]);
  await audit(actor, 'provisioning.cancel', { type: 'job', id: jobId });
  return { cancelled: true };
}

// ---------------- Runner ----------------

class StepFailure extends Error {
  constructor(public step: string, message: string, public permanent: boolean, public mailboxStatus: 'failed' | 'warning' = 'failed') {
    super(message);
  }
}

async function logStep(db: Db, jobId: string, step: string, ok: boolean, detail?: string) {
  await q(
    `UPDATE provisioning_jobs SET step=$2, steps_log = steps_log || $3::jsonb, updated_at=now() WHERE id=$1`,
    [jobId, step, JSON.stringify([{ step, ok, detail: detail?.slice(0, 500) ?? null, at: new Date().toISOString() }])],
    db,
  );
}

async function refreshDomainProvisioningState(db: Db, domainId: string) {
  await q(
    `UPDATE domains d SET provisioning_status = s.state::provisioning_state, updated_at=now() FROM (
       SELECT CASE
         WHEN count(*) FILTER (WHERE status IN ('provisioning','testing','pending')) > 0 THEN 'in_progress'
         WHEN count(*) = 0 THEN 'not_started'
         WHEN count(*) FILTER (WHERE status = 'failed') = count(*) THEN 'failed'
         WHEN count(*) FILTER (WHERE status = 'failed') > 0 THEN 'partial'
         ELSE 'complete' END AS state
       FROM mailboxes WHERE domain_id=$1 AND status <> 'disabled') s
     WHERE d.id=$1`, [domainId], db);
}

export type RunOptions = { finalAttempt: boolean; dnsLookups?: DnsLookup[]; asyncPollMs?: number };

export async function runProvisioningJob(jobId: string, opts: RunOptions): Promise<Outcome> {
  const db = getPool();
  // Claim: only a queued/waiting job can start; a duplicate delivery or a cancelled job is skipped.
  const job = await one(
    `UPDATE provisioning_jobs SET status='running', attempts=attempts+1, started_at=COALESCE(started_at, now()), updated_at=now()
     WHERE id=$1 AND (status IN ('queued','waiting_provider')
       -- a worker that crashed mid-run leaves 'running'; the queue redelivers the stalled job and we may reclaim it
       OR (status='running' AND updated_at < now() - interval '10 minutes')) RETURNING *`, [jobId]);
  if (!job) return { outcome: 'skipped', reason: 'Job is not in a runnable state (already finished, running or cancelled)' };

  const m = await one(`SELECT * FROM mailboxes WHERE id=$1`, [job.mailbox_id]);
  if (!m) return finish(db, job, null, { outcome: 'failed', error: 'Mailbox record no longer exists' });
  try {
    // 1-2. Domain
    const domain = await one(`SELECT * FROM domains WHERE id=$1`, [m.domain_id]);
    if (!domain) throw new StepFailure('validate_domain', 'Domain record missing', true);
    if (['suspended', 'failed'].includes(domain.status)) throw new StepFailure('validate_domain', `Domain is ${domain.status}`, true);
    await logStep(db, jobId, 'validate_domain', true, domain.name);

    // 3. Capacity
    const { n } = (await one(`SELECT count(*)::int AS n FROM mailboxes WHERE domain_id=$1 AND status <> 'disabled'`, [domain.id]))!;
    if (n > domain.mailbox_capacity) throw new StepFailure('capacity', `Domain is over capacity (${n}/${domain.mailbox_capacity})`, true);
    await logStep(db, jobId, 'capacity', true, `${n}/${domain.mailbox_capacity}`);

    // 4. Address
    const v = validateMailboxAddress(m.email);
    if (!v.ok) throw new StepFailure('validate_address', v.error, true);
    await logStep(db, jobId, 'validate_address', true);

    const provider = await one<ProviderRow>(`SELECT * FROM providers WHERE id=$1`, [m.provider_id]);
    if (!provider) throw new StepFailure('provider', 'Provider record missing', true);
    if (!provider.enabled) throw new StepFailure('provider', 'Provider is disabled', true);
    const adapter = adapterFor(provider);

    // 6-7. Provision at provider (create mode only)
    if (job.mode === 'create') {
      if (!m.credential_id) throw new StepFailure('credentials', 'No pre-generated credential on mailbox', true);
      const password = await reveal(db, m.credential_id);
      // Own mail server: the domain sends from its fixed pool of IPs, bound now if this is its first mailbox.
      let domainTransports: string[] = [];
      if (provider.kind === 'dovecot_sql') {
        const b = await bindDomainSendingIps(db, domain.id, provider.id);
        domainTransports = b.transports;
        await logStep(db, jobId, 'sending_ip', true, b.ips.length ? `${b.ips.join(', ')} (${b.transports.join(', ')})${b.newlyBound ? ', newly bound' : ''}` : 'server default IP');
      }
      let remote;
      try {
        remote = await adapter.createMailbox({ email: m.email, firstName: m.first_name ?? m.local_part, lastName: m.last_name ?? '-', password, domainTransports, dailyLimit: m.daily_limit });
      } catch (e) {
        const perm = e instanceof ProviderError ? e.permanent : false;
        throw new StepFailure('provision', (e as Error).message, perm);
      }
      if (remote.state === 'failed') throw new StepFailure('provision', `Provider reports mailbox setup failed (${remote.rawStatus ?? 'failed'})`, true);
      // Persist whatever the provider told us (identifier, SMTP endpoint, adopted password).
      await withTx(async (tx) => {
        if (remote.password && remote.password !== password) await replaceSecret(tx, m.credential_id, remote.password);
        await q(
          `UPDATE mailboxes SET external_id=COALESCE($2, external_id), smtp_host=COALESCE($3, smtp_host), smtp_port=COALESCE($4, smtp_port),
             smtp_security=COALESCE($5::smtp_security, smtp_security), smtp_username=COALESCE($6, smtp_username),
             imap_host=COALESCE($7, imap_host), imap_port=COALESCE($8, imap_port), updated_at=now() WHERE id=$1`,
          [m.id, remote.externalId, remote.smtp?.host ?? null, remote.smtp?.port ?? null, remote.smtp?.security ?? null, remote.username ?? null,
            remote.imap?.host ?? null, remote.imap?.port ?? null], tx);
      });
      if (remote.state === 'pending') {
        const since = job.waiting_since ? new Date(job.waiting_since).getTime() : Date.now();
        if (Date.now() - since > config.PROVISIONING_ASYNC_TIMEOUT_MINUTES * 60_000) {
          throw new StepFailure('provision', `Provider did not finish setup within ${config.PROVISIONING_ASYNC_TIMEOUT_MINUTES} minutes (last status: ${remote.rawStatus})`, true);
        }
        await q(`UPDATE provisioning_jobs SET status='waiting_provider', waiting_since=COALESCE(waiting_since, now()), attempts=GREATEST(attempts-1,0), updated_at=now() WHERE id=$1`, [jobId]);
        await logStep(db, jobId, 'provision', true, `Provider status ${remote.rawStatus ?? 'pending'}; waiting`);
        return { outcome: 'waiting', delayMs: opts.asyncPollMs ?? 60_000 };
      }
      await logStep(db, jobId, 'provision', true, `Provider status ${remote.rawStatus ?? remote.state}${remote.externalId ? `, id ${remote.externalId}` : ''}`);
    } else {
      await logStep(db, jobId, 'provision', true, 'verify mode: mailbox already exists at provider; nothing created');
    }

    // 8. SMTP endpoint
    const fresh = await one(`SELECT m.*, p.connect_timeout_ms, p.auth_timeout_ms FROM mailboxes m JOIN providers p ON p.id=m.provider_id WHERE m.id=$1`, [m.id]);
    const problems = validateSmtpEndpoint(fresh.smtp_host, fresh.smtp_port, fresh.smtp_security);
    if (problems.length) throw new StepFailure('smtp_config', problems.join('; '), true);
    if (!fresh.credential_id) throw new StepFailure('credentials', 'No SMTP credential stored', true);
    await logStep(db, jobId, 'smtp_config', true, `${fresh.smtp_host}:${fresh.smtp_port} ${fresh.smtp_security}`);

    // 9. Connect + TLS + AUTH
    const probe = await runAuthProbe(fresh, await reveal(db, fresh.credential_id));
    await recordProbe(db, m.id, 'auth', probe);
    await q(`UPDATE mailboxes SET last_test_at=now(), auth_status=$2::auth_state, last_success_test_at = CASE WHEN $2='ok' THEN now() ELSE last_success_test_at END WHERE id=$1`,
      [m.id, probe.auth === 'ok' ? 'ok' : 'failed']);
    if (probe.auth !== 'ok') {
      throw new StepFailure('smtp_auth', `SMTP ${probe.stageFailed ?? 'auth'} failed: ${probe.error ?? 'unknown error'}`, false);
    }
    await logStep(db, jobId, 'smtp_auth', true, `TLS ${probe.tls}${probe.tlsDetail ? ` (${probe.tlsDetail})` : ''}, AUTH ok in ${probe.durationMs}ms`);

    // 9b. IMAP sign-in. Information only: it is stored on the mailbox and never decides whether the mailbox goes active.
    try {
      const imap = await runImapProbe(fresh, await reveal(db, fresh.credential_id));
      await recordImapProbe(db, m.id, imap);
      if (imap) await logStep(db, jobId, 'imap_auth', imap.auth === 'ok', imap.auth === 'ok' ? `IMAP sign-in ok in ${imap.durationMs}ms` : `IMAP ${imap.stageFailed ?? 'auth'} failed: ${imap.error ?? 'unknown error'} (does not block the mailbox)`);
    } catch { /* never fails the job */ }

    // 10. DNS prerequisites (re-check if stale)
    const stale = !domain.dns_checked_at || Date.now() - new Date(domain.dns_checked_at).getTime() > 30 * 60_000;
    let statuses: Record<RecordType, string>;
    if (stale) {
      const rep = await runDnsCheck(domain.org_id, domain.id, opts.dnsLookups);
      statuses = { mx: rep.checks.mx.status, spf: rep.checks.spf.status, dkim: rep.checks.dkim.status, dmarc: rep.checks.dmarc.status };
    } else {
      statuses = { mx: domain.mx_status, spf: domain.spf_status, dkim: domain.dkim_status, dmarc: domain.dmarc_status };
    }
    const failing = config.requiredDnsChecks.filter((t) => !['pass', 'warn'].includes(statuses[t]));
    if (failing.length) {
      throw new StepFailure('dns', `Required DNS checks not passing: ${failing.map((t) => `${t.toUpperCase()}=${statuses[t]}`).join(', ')}. Fix DNS, then retry.`, true, 'warning');
    }
    await logStep(db, jobId, 'dns', true, Object.entries(statuses).map(([k, s]) => `${k}:${s}`).join(' '));

    // 11-12. Record + activate
    await q(`UPDATE mailboxes SET status = CASE WHEN status IN ('paused','disabled') THEN status ELSE 'active'::mailbox_status END,
               sending_status = CASE WHEN status IN ('paused','disabled') THEN sending_status ELSE 'enabled'::sending_state END,
               last_error=NULL, updated_at=now() WHERE id=$1`, [m.id]);
    return finish(db, job, m, { outcome: 'succeeded' });
  } catch (e) {
    const f = e instanceof StepFailure ? e : new StepFailure('internal', (e as Error).message, false);
    await logStep(db, jobId, f.step, false, f.message);
    if (!f.permanent && !opts.finalAttempt) {
      await q(`UPDATE provisioning_jobs SET status='queued', last_error=$2, updated_at=now() WHERE id=$1`, [jobId, f.message]);
      await q(`UPDATE mailboxes SET last_error=$2, updated_at=now() WHERE id=$1`, [m.id, f.message]);
      return { outcome: 'retry', error: f.message };
    }
    await q(`UPDATE mailboxes SET status = CASE WHEN status IN ('paused','disabled') THEN status ELSE $2::mailbox_status END,
               sending_status = CASE WHEN status IN ('paused','disabled') THEN sending_status ELSE 'not_ready'::sending_state END,
               last_error=$3, updated_at=now() WHERE id=$1`, [m.id, f.mailboxStatus, f.message]);
    return finish(db, job, m, { outcome: 'failed', error: f.message });
  }
}

async function finish(db: Db, job: any, m: any, out: Outcome): Promise<Outcome> {
  await q(`UPDATE provisioning_jobs SET status=$2::job_status, last_error=$3, finished_at=now(), updated_at=now() WHERE id=$1`,
    [job.id, out.outcome === 'succeeded' ? 'succeeded' : 'failed', out.outcome === 'failed' ? out.error : null], db);
  if (m) await refreshDomainProvisioningState(db, m.domain_id);
  return out;
}

// ---------------- Read models ----------------

export async function listBatches(orgId: string, limit = 25) {
  return q(
    `SELECT b.*, u.email AS created_by_email,
       count(j.*) FILTER (WHERE j.status='succeeded')::int AS succeeded,
       count(j.*) FILTER (WHERE j.status='failed')::int AS failed,
       count(j.*) FILTER (WHERE j.status IN ('queued'))::int AS queued,
       count(j.*) FILTER (WHERE j.status IN ('running'))::int AS running,
       count(j.*) FILTER (WHERE j.status='waiting_provider')::int AS waiting,
       count(j.*) FILTER (WHERE j.status='cancelled')::int AS cancelled,
       max(j.finished_at) AS last_finished_at
     FROM provisioning_batches b LEFT JOIN provisioning_jobs j ON j.batch_id=b.id LEFT JOIN users u ON u.id=b.created_by
     WHERE b.org_id=$1 GROUP BY b.id, u.email ORDER BY b.created_at DESC LIMIT $2`, [orgId, limit]);
}

export async function getBatch(orgId: string, id: string) {
  const [b] = await q(
    `SELECT b.*, count(j.*) FILTER (WHERE j.status='succeeded')::int AS succeeded, count(j.*) FILTER (WHERE j.status='failed')::int AS failed,
       count(j.*) FILTER (WHERE j.status IN ('queued','running','waiting_provider'))::int AS in_flight
     FROM provisioning_batches b LEFT JOIN provisioning_jobs j ON j.batch_id=b.id WHERE b.id=$1 AND b.org_id=$2 GROUP BY b.id`, [id, orgId]);
  if (!b) throw notFound('Batch');
  const jobs = await q(
    `SELECT j.id, j.status, j.step, j.attempts, j.last_error, j.mode, j.updated_at, m.email, m.id AS mailbox_id
     FROM provisioning_jobs j JOIN mailboxes m ON m.id=j.mailbox_id WHERE j.batch_id=$1 ORDER BY m.email`, [id]);
  return { ...b, jobs };
}
