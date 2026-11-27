import { stringify } from 'csv-stringify/sync';
import { config } from '../config.js';
import { one, q } from '../db/pool.js';

/**
 * Pilot report (Phase 5): compares provider cohorts (e.g. Maildoso vs our own MTA) on measured data only.
 * Every go/no-go check states its threshold, the measured value and the sample it is based on; below the
 * minimum sample the verdict is "insufficient_data", never a guess.
 */

export type CheckStatus = 'pass' | 'fail' | 'insufficient_data';
export type Check = { key: string; label: string; threshold: string; value: number | null; display: string; sample: number; minSample: number; status: CheckStatus };

const pct = (n: number, d: number) => (d > 0 ? n / d : null);
const fmtPct = (v: number | null, digits = 2) => (v == null ? '—' : `${(v * 100).toFixed(digits)}%`);

export function evaluate(kind: 'min' | 'max', value: number | null, threshold: number, sample: number, minSample: number): CheckStatus {
  if (value == null || sample < minSample) return 'insufficient_data';
  return (kind === 'min' ? value >= threshold : value <= threshold) ? 'pass' : 'fail';
}

export function cohortChecks(c: {
  authAttempted: number; authOk: number; accepted: number; hardBounces: number; complaints: number; rejected: number;
  placementResolved: number; inbox: number; found: number; dmarcPass: number; readiness: number | null; domains: number;
}): { checks: Check[]; verdict: 'go' | 'no_go' | 'insufficient_data' } {
  const authRate = pct(c.authOk, c.authAttempted);
  const hb = pct(c.hardBounces, c.accepted);
  const cr = pct(c.complaints, c.accepted);
  const rj = pct(c.rejected, c.accepted + c.rejected);
  const inbox = pct(c.inbox, c.placementResolved);
  const dmarc = pct(c.dmarcPass, c.found);
  const checks: Check[] = [
    { key: 'auth', label: 'SMTP authentication success', threshold: `≥ ${fmtPct(config.PILOT_MIN_AUTH_SUCCESS, 0)}`, value: authRate, display: fmtPct(authRate, 1), sample: c.authAttempted, minSample: config.PILOT_MIN_AUTH_SAMPLE, status: evaluate('min', authRate, config.PILOT_MIN_AUTH_SUCCESS, c.authAttempted, config.PILOT_MIN_AUTH_SAMPLE) },
    { key: 'hard_bounce', label: 'Hard-bounce rate', threshold: `≤ ${fmtPct(config.PILOT_MAX_HARD_BOUNCE, 1)}`, value: hb, display: fmtPct(hb), sample: c.accepted, minSample: config.PILOT_MIN_SENT_SAMPLE, status: evaluate('max', hb, config.PILOT_MAX_HARD_BOUNCE, c.accepted, config.PILOT_MIN_SENT_SAMPLE) },
    { key: 'complaint', label: 'Complaint rate', threshold: `≤ ${fmtPct(config.PILOT_MAX_COMPLAINT, 2)}`, value: cr, display: fmtPct(cr, 3), sample: c.accepted, minSample: config.PILOT_MIN_SENT_SAMPLE, status: evaluate('max', cr, config.PILOT_MAX_COMPLAINT, c.accepted, config.PILOT_MIN_SENT_SAMPLE) },
    { key: 'rejection', label: 'SMTP rejection rate', threshold: `≤ ${fmtPct(config.PILOT_MAX_REJECTION, 1)}`, value: rj, display: fmtPct(rj), sample: c.accepted + c.rejected, minSample: config.PILOT_MIN_SENT_SAMPLE, status: evaluate('max', rj, config.PILOT_MAX_REJECTION, c.accepted + c.rejected, config.PILOT_MIN_SENT_SAMPLE) },
    { key: 'inbox', label: 'Seed inbox placement', threshold: `≥ ${fmtPct(config.PILOT_MIN_INBOX, 0)}`, value: inbox, display: fmtPct(inbox, 1), sample: c.placementResolved, minSample: config.PILOT_MIN_PLACEMENT_SAMPLE, status: evaluate('min', inbox, config.PILOT_MIN_INBOX, c.placementResolved, config.PILOT_MIN_PLACEMENT_SAMPLE) },
    { key: 'dmarc', label: 'DMARC pass at receivers', threshold: `≥ ${fmtPct(config.PILOT_MIN_DMARC_PASS, 0)}`, value: dmarc, display: fmtPct(dmarc, 1), sample: c.found, minSample: config.PILOT_MIN_PLACEMENT_SAMPLE, status: evaluate('min', dmarc, config.PILOT_MIN_DMARC_PASS, c.found, config.PILOT_MIN_PLACEMENT_SAMPLE) },
    { key: 'readiness', label: 'Average DNS readiness', threshold: `≥ ${config.PILOT_MIN_READINESS}/100`, value: c.readiness, display: c.readiness == null ? '—' : `${c.readiness}/100`, sample: c.domains, minSample: 1, status: evaluate('min', c.readiness, config.PILOT_MIN_READINESS, c.domains, 1) },
  ];
  const verdict = checks.some((k) => k.status === 'fail') ? 'no_go' : checks.some((k) => k.status === 'insufficient_data') ? 'insufficient_data' : 'go';
  return { checks, verdict };
}

export async function pilotReport(orgId: string, range: { from: Date; to: Date }) {
  const P = [orgId, range.from, range.to];
  const cohorts = await q(
    `WITH mb AS (SELECT id, provider_id, domain_id, status, auth_status, daily_limit FROM mailboxes WHERE org_id=$1),
     ev AS (SELECT m.provider_id, e.type, count(*)::int AS n FROM email_events e JOIN mb m ON m.id=e.mailbox_id
            WHERE e.org_id=$1 AND e.occurred_at >= $2 AND e.occurred_at < $3 GROUP BY 1,2),
     t AS (SELECT m.provider_id, count(*) FILTER (WHERE s.auth <> 'not_attempted')::int AS attempted, count(*) FILTER (WHERE s.auth='ok')::int AS ok
           FROM smtp_tests s JOIN mb m ON m.id=s.mailbox_id WHERE s.created_at >= $2 AND s.created_at < $3 GROUP BY 1),
     pl AS (SELECT m.provider_id, count(*) FILTER (WHERE r.placement IN ('inbox','spam','missing'))::int AS resolved,
              count(*) FILTER (WHERE r.placement='inbox')::int AS inbox, count(*) FILTER (WHERE r.placement='spam')::int AS spam,
              count(*) FILTER (WHERE r.placement='missing')::int AS missing, count(*) FILTER (WHERE r.placement IN ('inbox','spam'))::int AS found,
              count(*) FILTER (WHERE r.auth_dmarc='pass')::int AS dmarc_pass, count(*) FILTER (WHERE r.auth_spf='pass')::int AS spf_pass,
              count(*) FILTER (WHERE r.auth_dkim='pass')::int AS dkim_pass
            FROM placement_results r JOIN placement_tests pt ON pt.id=r.test_id JOIN mb m ON m.id=r.mailbox_id
            WHERE pt.org_id=$1 AND pt.created_at >= $2 AND pt.created_at < $3 GROUP BY 1),
     dns AS (SELECT provider_id, round(avg(readiness_score))::int AS readiness, count(*)::int AS domains FROM domains WHERE org_id=$1 GROUP BY 1)
     SELECT p.id, p.name, p.kind,
       (SELECT count(*) FROM mb WHERE mb.provider_id=p.id AND mb.status <> 'disabled')::int AS mailboxes,
       (SELECT count(*) FROM mb WHERE mb.provider_id=p.id AND mb.status='active')::int AS active,
       (SELECT coalesce(sum(daily_limit),0) FROM mb WHERE mb.provider_id=p.id AND mb.status='active')::int AS daily_capacity,
       coalesce((SELECT jsonb_object_agg(type, n) FROM ev WHERE ev.provider_id=p.id), '{}'::jsonb) AS events,
       coalesce(t.attempted,0) AS auth_attempted, coalesce(t.ok,0) AS auth_ok,
       coalesce(pl.resolved,0) AS placement_resolved, coalesce(pl.inbox,0) AS inbox, coalesce(pl.spam,0) AS spam, coalesce(pl.missing,0) AS missing,
       coalesce(pl.found,0) AS found, coalesce(pl.dmarc_pass,0) AS dmarc_pass, coalesce(pl.spf_pass,0) AS spf_pass, coalesce(pl.dkim_pass,0) AS dkim_pass,
       dns.readiness, coalesce(dns.domains,0) AS domains
     FROM providers p LEFT JOIN t ON t.provider_id=p.id LEFT JOIN pl ON pl.provider_id=p.id LEFT JOIN dns ON dns.provider_id=p.id
     WHERE p.org_id=$1 ORDER BY p.created_at`, P);

  const placementByLabel = await q(
    `SELECT p.name AS provider, s.provider_label AS seed, count(*) FILTER (WHERE r.placement='inbox')::int AS inbox,
       count(*) FILTER (WHERE r.placement='spam')::int AS spam, count(*) FILTER (WHERE r.placement='missing')::int AS missing
     FROM placement_results r JOIN placement_tests pt ON pt.id=r.test_id JOIN mailboxes m ON m.id=r.mailbox_id JOIN providers p ON p.id=m.provider_id
     JOIN seed_inboxes s ON s.id=r.seed_id WHERE pt.org_id=$1 AND pt.created_at >= $2 AND pt.created_at < $3 GROUP BY 1,2 ORDER BY 1,2`, P);

  const enriched = cohorts.map((c) => {
    const e = c.events as Record<string, number>;
    const accepted = e.accepted ?? 0;
    const evalInput = {
      authAttempted: c.auth_attempted, authOk: c.auth_ok, accepted, hardBounces: e.hard_bounce ?? 0, complaints: e.complaint ?? 0, rejected: e.rejected ?? 0,
      placementResolved: c.placement_resolved, inbox: c.inbox, found: c.found, dmarcPass: c.dmarc_pass, readiness: c.readiness, domains: c.domains,
    };
    const { checks, verdict } = cohortChecks(evalInput);
    return {
      id: c.id, name: c.name, kind: c.kind, mailboxes: c.mailboxes, active: c.active, dailyCapacity: c.daily_capacity, domains: c.domains,
      sending: { accepted, deferred: e.deferred ?? 0, hardBounces: e.hard_bounce ?? 0, softBounces: e.soft_bounce ?? 0, complaints: e.complaint ?? 0, unsubscribes: e.unsubscribe ?? 0, rejected: e.rejected ?? 0 },
      placement: { resolved: c.placement_resolved, inbox: c.inbox, spam: c.spam, missing: c.missing, inboxRate: pct(c.inbox, c.placement_resolved),
        authAtReceivers: { found: c.found, spfPass: pct(c.spf_pass, c.found), dkimPass: pct(c.dkim_pass, c.found), dmarcPass: pct(c.dmarc_pass, c.found) } },
      readiness: c.readiness, checks, verdict,
    };
  });

  // Cohort comparison: only between cohorts with enough placement data.
  const comparable = enriched.filter((c) => c.placement.resolved >= config.PILOT_MIN_PLACEMENT_SAMPLE && c.placement.inboxRate != null);
  const best = comparable.reduce<number | null>((m, c) => (m == null || c.placement.inboxRate! > m ? c.placement.inboxRate! : m), null);
  const comparison = comparable.length < 2
    ? { status: 'insufficient_data' as const, note: `Needs at least two cohorts with ≥ ${config.PILOT_MIN_PLACEMENT_SAMPLE} resolved placement probes each.`, cohorts: [] as Array<{ name: string; inboxRate: number; gapPoints: number; parity: boolean }> }
    : { status: 'ok' as const, note: `Parity = within ${config.PILOT_PARITY_POINTS} points of the best cohort's inbox rate.`,
        cohorts: comparable.map((c) => { const gap = Math.round((best! - c.placement.inboxRate!) * 1000) / 10; return { name: c.name, inboxRate: c.placement.inboxRate!, gapPoints: gap, parity: gap <= config.PILOT_PARITY_POINTS }; }) };

  return { range: { from: range.from.toISOString(), to: range.to.toISOString() }, thresholds: thresholds(), cohorts: enriched, placementByLabel, comparison, scaling: await scalingProjection(orgId, range, enriched) };
}

function thresholds() {
  return {
    minAuthSuccess: config.PILOT_MIN_AUTH_SUCCESS, maxHardBounce: config.PILOT_MAX_HARD_BOUNCE, maxComplaint: config.PILOT_MAX_COMPLAINT,
    maxRejection: config.PILOT_MAX_REJECTION, minInbox: config.PILOT_MIN_INBOX, minDmarcPass: config.PILOT_MIN_DMARC_PASS, minReadiness: config.PILOT_MIN_READINESS,
    minSentSample: config.PILOT_MIN_SENT_SAMPLE, minPlacementSample: config.PILOT_MIN_PLACEMENT_SAMPLE, parityPoints: config.PILOT_PARITY_POINTS,
  };
}

export async function scalingProjection(orgId: string, range: { from: Date; to: Date }, cohorts: Array<{ name: string; verdict: string; checks: Check[] }>) {
  const prov = await one(
    `SELECT count(*)::int AS finished, max(per_hour)::int AS peak_per_hour, round(avg(secs))::int AS avg_job_seconds FROM (
       SELECT date_trunc('hour', finished_at) AS h, count(*) OVER (PARTITION BY date_trunc('hour', finished_at)) AS per_hour,
              extract(epoch FROM finished_at - started_at) AS secs
       FROM provisioning_jobs WHERE org_id=$1 AND status='succeeded' AND finished_at >= $2 AND finished_at < $3) x`, [orgId, range.from, range.to]);
  const send = await one(
    `SELECT coalesce(max(n),0)::int AS peak_per_hour, coalesce(round(avg(n)),0)::int AS avg_per_active_hour, count(*)::int AS active_hours FROM (
       SELECT date_trunc('hour', occurred_at) h, count(*) n FROM email_events WHERE org_id=$1 AND type='accepted' AND occurred_at >= $2 AND occurred_at < $3 GROUP BY 1) x`,
    [orgId, range.from, range.to]);
  const inv = await one(
    `SELECT (SELECT count(*) FROM mailboxes WHERE org_id=$1 AND status <> 'disabled')::int AS mailboxes,
            (SELECT count(*) FROM mailboxes WHERE org_id=$1 AND status='active')::int AS active,
            (SELECT coalesce(sum(daily_limit),0) FROM mailboxes WHERE org_id=$1 AND status='active')::int AS daily_capacity,
            (SELECT coalesce(sum(mailbox_capacity),0) FROM domains WHERE org_id=$1 AND status <> 'suspended')::int AS slots,
            (SELECT coalesce(round(avg(max_mailboxes_per_domain)),10) FROM providers WHERE org_id=$1)::int AS per_domain`, [orgId]);
  const days = Math.max(1, (range.to.getTime() - range.from.getTime()) / 86400_000);
  const acceptedTotal = (await one(`SELECT count(*)::int AS n FROM email_events WHERE org_id=$1 AND type='accepted' AND occurred_at >= $2 AND occurred_at < $3`, [orgId, range.from, range.to]))!.n;
  const avgPerDay = Math.round((acceptedTotal / days) * 10) / 10;
  const targets = [300, 1000, 2000].map((target) => {
    const more = Math.max(0, target - inv!.mailboxes);
    const extraDomains = Math.max(0, Math.ceil((target - inv!.slots) / inv!.per_domain));
    return {
      target, additionalMailboxes: more, additionalDomains: extraDomains,
      provisioningHours: prov!.peak_per_hour ? Math.round((more / prov!.peak_per_hour) * 10) / 10 : null,
    };
  });

  const recs: string[] = [];
  const failing = cohorts.filter((c) => c.verdict === 'no_go');
  const insufficient = cohorts.filter((c) => c.verdict === 'insufficient_data');
  const go = cohorts.filter((c) => c.verdict === 'go');
  for (const c of failing) recs.push(`Do not scale ${c.name}: ${c.checks.filter((k) => k.status === 'fail').map((k) => `${k.label} ${k.display} (target ${k.threshold})`).join('; ')}. Fix these first.`);
  for (const c of insufficient) {
    const need = c.checks.filter((k) => k.status === 'insufficient_data').map((k) => `${k.label}: ${k.sample}/${k.minSample}`).join('; ');
    recs.push(`${c.name}: not enough data for a decision (${need}). Keep the pilot running before scaling.`);
  }
  if (go.length) recs.push(`${go.map((c) => c.name).join(', ')} meets every threshold. Scale in steps (e.g. ×2 mailboxes), re-running placement tests after each step, rather than jumping straight to the target.`);
  if (inv!.daily_capacity > 0) {
    const util = avgPerDay / inv!.daily_capacity;
    recs.push(`Measured volume: ${acceptedTotal} accepted over ${Math.round(days)} days (≈ ${avgPerDay}/day) against ${inv!.daily_capacity}/day of configured capacity (${(util * 100).toFixed(0)}% used).${util < 0.5 ? ' Volume, not mailbox count, is the constraint right now.' : util > 0.85 ? ' Capacity is close to saturation: add mailboxes before raising per-mailbox limits.' : ''}`);
  }
  if (prov!.peak_per_hour) recs.push(`Measured provisioning throughput peaks at ${prov!.peak_per_hour} mailboxes/hour; reaching 2,000 mailboxes needs about ${targets[2].provisioningHours}h of provisioning plus ${targets[2].additionalDomains} more domains at ${inv!.per_domain}/domain.`);
  else recs.push('No provisioning runs in this range, so provisioning throughput is not yet measured.');
  if (!send!.active_hours) recs.push('No accepted sends in this range, so sending throughput is not yet measured.');

  return { inventory: inv, provisioning: prov, sending: { ...send, acceptedTotal, avgPerDay }, targets, recommendations: recs };
}

// ---------------- Exports ----------------

export async function mailboxRows(orgId: string, range: { from: Date; to: Date }) {
  return q(
    `SELECT m.email, p.name AS provider, d.name AS domain, m.status, m.auth_status, m.daily_limit,
       count(e.*) FILTER (WHERE e.type='accepted')::int AS accepted, count(e.*) FILTER (WHERE e.type='deferred')::int AS deferred,
       count(e.*) FILTER (WHERE e.type='hard_bounce')::int AS hard_bounces, count(e.*) FILTER (WHERE e.type='complaint')::int AS complaints,
       count(e.*) FILTER (WHERE e.type='rejected')::int AS rejected, count(e.*) FILTER (WHERE e.type='unsubscribe')::int AS unsubscribes,
       (SELECT count(*) FROM placement_results r JOIN placement_tests t ON t.id=r.test_id WHERE r.mailbox_id=m.id AND r.placement='inbox' AND t.created_at >= $2 AND t.created_at < $3)::int AS seed_inbox,
       (SELECT count(*) FROM placement_results r JOIN placement_tests t ON t.id=r.test_id WHERE r.mailbox_id=m.id AND r.placement='spam' AND t.created_at >= $2 AND t.created_at < $3)::int AS seed_spam,
       (SELECT count(*) FROM placement_results r JOIN placement_tests t ON t.id=r.test_id WHERE r.mailbox_id=m.id AND r.placement='missing' AND t.created_at >= $2 AND t.created_at < $3)::int AS seed_missing
     FROM mailboxes m JOIN providers p ON p.id=m.provider_id JOIN domains d ON d.id=m.domain_id
     LEFT JOIN email_events e ON e.mailbox_id=m.id AND e.occurred_at >= $2 AND e.occurred_at < $3
     WHERE m.org_id=$1 GROUP BY m.id, p.name, d.name ORDER BY p.name, d.name, m.email`, [orgId, range.from, range.to]);
}

export async function domainRows(orgId: string, range: { from: Date; to: Date }) {
  return q(
    `SELECT d.name AS domain, p.name AS provider, d.status, d.readiness_score, d.mx_status, d.spf_status, d.dkim_status, d.dmarc_status,
       (SELECT count(*) FROM mailboxes m WHERE m.domain_id=d.id AND m.status='active')::int AS active_mailboxes,
       count(e.*) FILTER (WHERE e.type='accepted')::int AS accepted, count(e.*) FILTER (WHERE e.type='hard_bounce')::int AS hard_bounces,
       count(e.*) FILTER (WHERE e.type='complaint')::int AS complaints, count(e.*) FILTER (WHERE e.type='rejected')::int AS rejected
     FROM domains d LEFT JOIN providers p ON p.id=d.provider_id
     LEFT JOIN email_events e ON e.domain_id=d.id AND e.occurred_at >= $2 AND e.occurred_at < $3
     WHERE d.org_id=$1 GROUP BY d.id, p.name ORDER BY d.name`, [orgId, range.from, range.to]);
}

export const toCsv = (rows: any[]) => stringify(rows, { header: true, columns: rows.length ? Object.keys(rows[0]) : ['empty'] });

export function reportMarkdown(r: Awaited<ReturnType<typeof pilotReport>>) {
  const lines = [
    `# Pilot report`, '', `Range: ${r.range.from.slice(0, 10)} → ${r.range.to.slice(0, 10)} · generated ${new Date().toISOString()}`, '',
    '> Every figure is computed from recorded events, SMTP tests and seed-inbox checks. "Accepted" means accepted by the sending server; inbox placement comes only from our own seed inboxes.', '',
    '## Cohorts', '', '| Cohort | Active / total | Accepted | Hard bounce | Complaints | Rejected | Seed inbox | Verdict |', '|---|---|---|---|---|---|---|---|',
    ...r.cohorts.map((c) => `| ${c.name} (${c.kind}) | ${c.active} / ${c.mailboxes} | ${c.sending.accepted} | ${c.sending.hardBounces} | ${c.sending.complaints} | ${c.sending.rejected} | ${c.placement.inboxRate == null ? '—' : (c.placement.inboxRate * 100).toFixed(1) + '%'} (${c.placement.resolved}) | **${c.verdict.replace('_', ' ')}** |`),
    '', '## Go / no-go checks', '',
  ];
  for (const c of r.cohorts) {
    lines.push(`### ${c.name}`, '', '| Check | Target | Measured | Sample | Result |', '|---|---|---|---|---|');
    for (const k of c.checks) lines.push(`| ${k.label} | ${k.threshold} | ${k.display} | ${k.sample} (min ${k.minSample}) | ${k.status.replace('_', ' ')} |`);
    lines.push('');
  }
  lines.push('## Cohort comparison', '', r.comparison.note, '');
  for (const c of r.comparison.cohorts) lines.push(`- ${c.name}: inbox ${(c.inboxRate * 100).toFixed(1)}%, gap ${c.gapPoints} pts → ${c.parity ? 'parity' : 'behind'}`);
  lines.push('', '## Scaling', '', ...r.scaling.recommendations.map((x) => `- ${x}`), '', '| Target | More mailboxes | More domains | Provisioning time (measured rate) |', '|---|---|---|---|',
    ...r.scaling.targets.map((t) => `| ${t.target} | ${t.additionalMailboxes} | ${t.additionalDomains} | ${t.provisioningHours == null ? 'not measured' : t.provisioningHours + ' h'} |`));
  return lines.join('\n') + '\n';
}
