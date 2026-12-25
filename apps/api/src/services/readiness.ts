import { config } from '../config.js';
import { LOG_ONLY_IP_LISTS } from '../lib/blocklists.js';
import { one, q } from '../db/pool.js';
import { queue, QUEUE_NAMES } from '../queue/queues.js';

/**
 * Go-live checklist for the pilot. Every item is computed from real records and configuration. Nothing here is
 * assumed or sampled, and an item we cannot measure is reported as such, never as passing.
 *
 * fail = the pilot cannot run or its results would be meaningless; warn = it can run but something important is
 * missing; pass = done. `ready` means no failing item.
 */

export type ItemStatus = 'pass' | 'warn' | 'fail';
export type Item = { id: string; label: string; status: ItemStatus; detail: string; action?: { label: string; href: string } };
type Group = { id: string; label: string; items: Item[] };

export type ReadinessDeps = {
  /** HTTP GET used for the public-endpoint probes (injected in tests). Returns the status code, or throws. */
  httpStatus?: (url: string) => Promise<number>;
  /** Number of workers attached to the send queue (injected in tests). */
  sendWorkers?: () => Promise<number>;
  /** Overrides PUBLIC_BASE_URL (tests). */
  publicBaseUrl?: string;
};

async function defaultHttpStatus(url: string) {
  const r = await fetch(url, { method: 'GET', redirect: 'manual', signal: AbortSignal.timeout(6000) });
  return r.status;
}

const pct = (n: number) => `${(n * 100).toFixed(0)}%`;
const isLocal = (u: URL) => /^(localhost|127\.|10\.|192\.168\.|\[::1\])/.test(u.hostname) || u.hostname.endsWith('.localhost') || u.hostname.endsWith('.test');

export async function goLiveReadiness(orgId: string, deps: ReadinessDeps = {}) {
  const httpStatus = deps.httpStatus ?? defaultHttpStatus;
  const sendWorkers = deps.sendWorkers ?? (async () => (await queue(QUEUE_NAMES.send).getWorkers()).length);
  const groups: Group[] = [];
  const g = (id: string, label: string) => { const grp = { id, label, items: [] as Item[] }; groups.push(grp); return grp.items; };

  // ---------- Public endpoints (unsubscribe links in every message point here) ----------
  {
    const items = g('public', 'Public endpoints');
    const publicUrl = deps.publicBaseUrl ?? config.PUBLIC_BASE_URL;
    const base = new URL(publicUrl);
    if (base.protocol !== 'https:' || isLocal(base)) {
      items.push({ id: 'public_url', label: 'Public HTTPS base URL', status: 'fail',
        detail: `PUBLIC_BASE_URL is ${publicUrl}. Unsubscribe links in real mail would not work for recipients. Deploy the public host (docs/DEPLOY_PANEL.md) and set an https URL.` });
    } else {
      let live: number | null = null, admin: number | null = null, err = '';
      try { live = await httpStatus(new URL('/health/live', base).toString()); } catch (e) { err = (e as Error).message; }
      try { admin = await httpStatus(new URL('/api/auth/me', base).toString()); } catch { /* unreachable is fine for the admin probe */ }
      items.push({ id: 'public_url', label: 'Public HTTPS base URL', status: live === 200 ? 'pass' : 'fail',
        detail: live === 200 ? `${publicUrl} answers over HTTPS.` : `${publicUrl}/health/live did not answer 200 (${live ?? err}). Unsubscribe links would fail.` });
      items.push({ id: 'public_admin_hidden', label: 'Admin API not exposed on the public host', status: admin === 401 || admin === 403 ? 'warn' : 'pass',
        detail: admin === 401 || admin === 403 ? 'The panel API answers on the public unsubscribe host. Restrict that host to /u/* and /health/* (see the Caddyfile).' : 'Only public routes answer on the unsubscribe host.' });
    }
    items.push({ id: 'unsub_secret', label: 'Unsubscribe token secret', status: config.UNSUBSCRIBE_SECRET.length >= 32 ? 'pass' : 'fail',
      detail: config.UNSUBSCRIBE_SECRET.length >= 32 ? 'Set (tokens are HMAC-signed).' : 'UNSUBSCRIBE_SECRET is missing or shorter than 32 characters.' });
  }

  // ---------- Mailboxes and cohorts ----------
  const cohorts = await q<any>(
    `SELECT p.id, p.name, p.kind, p.enabled, p.server_check, p.server_checked_at,
       count(m.id) FILTER (WHERE m.status <> 'disabled')::int AS total,
       count(m.id) FILTER (WHERE m.status = 'active')::int AS active,
       count(m.id) FILTER (WHERE m.status <> 'disabled' AND m.auth_status = 'ok')::int AS auth_ok,
       count(m.id) FILTER (WHERE m.status <> 'disabled' AND m.auth_status <> 'unknown')::int AS auth_tested,
       count(m.id) FILTER (WHERE m.status = 'active' AND m.warmup_status IN ('ramping','held','complete'))::int AS warming
     FROM providers p LEFT JOIN mailboxes m ON m.provider_id = p.id WHERE p.org_id=$1 GROUP BY p.id ORDER BY p.created_at`, [orgId]);
  {
    const items = g('cohorts', 'Mailboxes and cohorts');
    const min = config.PILOT_MIN_AUTH_SAMPLE;
    const existing = cohorts.filter((c) => c.kind === 'maildoso' || c.kind === 'manual');
    const own = cohorts.filter((c) => c.kind === 'dovecot_sql');
    const sum = (cs: any[], k: string) => cs.reduce((s, c) => s + c[k], 0);
    const ex = sum(existing, 'active');
    items.push({ id: 'cohort_existing', label: 'Existing (Maildoso) cohort imported and active', status: ex >= min ? 'pass' : sum(existing, 'total') ? 'warn' : 'fail',
      detail: existing.length ? `${ex} active of ${sum(existing, 'total')} mailboxes in ${existing.map((c) => c.name).join(', ')} (pilot minimum ${min}).` : 'No Maildoso or manual provider yet. Import the existing mailboxes with their credentials.',
      action: { label: 'Import mailboxes', href: '/mailboxes' } });
    const ow = sum(own, 'active');
    items.push({ id: 'cohort_own', label: 'Own-infrastructure cohort provisioned and active', status: ow >= min ? 'pass' : own.length ? 'warn' : 'fail',
      detail: own.length ? `${ow} active of ${sum(own, 'total')} mailboxes on ${own.map((c) => c.name).join(', ')} (pilot minimum ${min}).` : 'No self-hosted provider yet. The pilot compares Maildoso against our own mail server.',
      action: { label: own.length ? 'Provision' : 'Add provider', href: own.length ? '/provisioning' : '/providers' } });
    const tested = sum(cohorts, 'auth_tested'), ok = sum(cohorts, 'auth_ok');
    items.push({ id: 'auth', label: 'SMTP login verified', status: !tested ? 'fail' : ok / tested >= config.PILOT_MIN_AUTH_SUCCESS ? 'pass' : 'warn',
      detail: tested ? `${ok} of ${tested} tested mailboxes log in (${pct(ok / tested)}; target ${pct(config.PILOT_MIN_AUTH_SUCCESS)}).` : 'No mailbox has been tested yet.',
      action: { label: 'Mailboxes', href: '/mailboxes' } });
    if (own.length) {
      const w = sum(own, 'warming');
      items.push({ id: 'warmup', label: 'Warm-up ramp on new mailboxes', status: ow && w >= ow ? 'pass' : 'warn',
        detail: ow ? `${w} of ${ow} active own-infrastructure mailboxes have a ramp. New mailboxes and new IPs should start low and rise with measured health.` : 'No active own-infrastructure mailboxes yet.',
        action: { label: 'Warm-up', href: '/golive#warmup' } });
    }
  }

  // ---------- Own mail server ----------
  const ownProviders = cohorts.filter((c) => c.kind === 'dovecot_sql');
  if (ownProviders.length) {
    const items = g('mta', 'Own mail server');
    for (const p of ownProviders) {
      const r = p.server_check, ageDays = p.server_checked_at ? (Date.now() - new Date(p.server_checked_at).getTime()) / 86400000 : null;
      const failing = r ? r.checks.filter((c: any) => c.status === 'fail').map((c: any) => c.label) : [];
      items.push({ id: `mta_${p.id}`, label: `Server check: ${p.name}`,
        status: !r ? 'fail' : !r.ready ? 'fail' : ageDays! > 7 ? 'warn' : 'pass',
        detail: !r ? 'Never run. It confirms the server is not an open relay and that TLS and reverse DNS are right.'
          : !r.ready ? `Not ready: ${failing.join('; ')}.` : ageDays! > 7 ? `Passed ${Math.floor(ageDays!)} days ago; re-run after any change.` : 'Passed in the last 7 days.',
        action: { label: 'Providers', href: '/providers' } });
    }
    const ips = await q<any>(`SELECT host(ip) AS ip, fcrdns_ok FROM sending_ips WHERE org_id=$1`, [orgId]);
    items.push({ id: 'ptr', label: 'Sending IPs have forward-confirmed reverse DNS',
      status: !ips.length ? 'fail' : ips.every((i) => i.fcrdns_ok === true) ? 'pass' : 'fail',
      detail: !ips.length ? 'No sending IP recorded. Add the mail server IP(s) so PTR and blocklists are monitored.'
        : ips.map((i) => `${i.ip}: ${i.fcrdns_ok == null ? 'not checked' : i.fcrdns_ok ? 'ok' : 'failing'}`).join(' · '),
      action: { label: 'Reputation', href: '/reputation' } });
  }

  // ---------- DNS and reputation ----------
  {
    const items = g('dns', 'DNS and reputation');
    const d = await one<any>(
      `SELECT count(*)::int AS n, count(*) FILTER (WHERE status='active')::int AS ready, round(avg(readiness_score))::int AS score
       FROM domains d WHERE org_id=$1 AND EXISTS (SELECT 1 FROM mailboxes m WHERE m.domain_id=d.id AND m.status <> 'disabled')`, [orgId]);
    items.push({ id: 'dns', label: 'Sending domains pass DNS checks', status: !d.n ? 'fail' : d.ready === d.n ? 'pass' : (d.score ?? 0) >= config.PILOT_MIN_READINESS ? 'warn' : 'fail',
      detail: d.n ? `${d.ready} of ${d.n} domains with mailboxes are ready; average readiness ${d.score ?? '—'}/100 (minimum ${config.PILOT_MIN_READINESS}).` : 'No domains with mailboxes yet.',
      action: { label: 'Domains', href: '/domains' } });
    const rep = await one<any>(
      `SELECT count(*) FILTER (WHERE status='listed' AND list <> ALL($2::text[]))::int AS listed, count(*) FILTER (WHERE status='error' AND list ILIKE '%spamhaus%')::int AS sh_err,
              count(*)::int AS n, max(checked_at) AS last FROM reputation_checks WHERE org_id=$1`, [orgId, LOG_ONLY_IP_LISTS]);
    items.push({ id: 'blocklists', label: 'Not on any blocklist', status: !rep.n ? 'warn' : rep.listed ? 'fail' : 'pass',
      detail: !rep.n ? 'Blocklist checks have not run yet.' : rep.listed ? `${rep.listed} active listing(s). Fix and request delisting before sending.` : 'No listings on the lists that answered.',
      action: { label: 'Reputation', href: '/reputation' } });
    items.push({ id: 'spamhaus', label: 'Spamhaus results are trustworthy', status: config.SPAMHAUS_DQS_KEY || config.dnsblResolvers.length ? (rep.sh_err ? 'warn' : 'pass') : 'warn',
      detail: config.SPAMHAUS_DQS_KEY ? 'Using a Spamhaus DQS key.' : config.dnsblResolvers.length ? `Using DNSBL_RESOLVERS ${config.dnsblResolvers.join(', ')}${rep.sh_err ? ', but Spamhaus did not answer from it' : ''}.`
        : 'Public resolvers are refused by Spamhaus, so its lists report "error". Set SPAMHAUS_DQS_KEY (free) or DNSBL_RESOLVERS.' });
  }

  // ---------- Measurement ----------
  {
    const items = g('measurement', 'Measurement');
    const seeds = await q<any>(`SELECT provider_label, last_checked_at, last_error FROM seed_inboxes WHERE org_id=$1 AND enabled`, [orgId]);
    const healthy = seeds.filter((s) => s.last_checked_at && !s.last_error);
    const labels = new Set(healthy.map((s) => s.provider_label));
    items.push({ id: 'seeds', label: 'Seed inboxes across major providers', status: healthy.length >= 3 && labels.size >= 2 ? 'pass' : healthy.length ? 'warn' : 'fail',
      detail: seeds.length ? `${healthy.length} of ${seeds.length} seeds connected, covering ${[...labels].join(', ') || 'none'}. Aim for at least Gmail and Outlook, several each.` : 'No seed inboxes. Placement (inbox vs spam) cannot be measured without them.',
      action: { label: 'Pilot', href: '/pilot' } });
    const ib = await one<any>(`SELECT count(*)::int AS n FROM inbound_reports WHERE org_id=$1`, [orgId]);
    items.push({ id: 'bounces', label: 'Bounce and complaint processing', status: config.BOUNCE_POLLING_ENABLED || ib.n ? 'pass' : 'warn',
      detail: config.BOUNCE_POLLING_ENABLED ? `IMAP bounce polling every ${config.BOUNCE_POLL_MINUTES} min${ib.n ? `; ${ib.n} reports processed` : ''}.` : ib.n ? `${ib.n} reports ingested via the API.` : 'BOUNCE_POLLING_ENABLED is off and no reports have been ingested, so bounce rates would read as zero.' });
    const sup = await one<any>(`SELECT count(*)::int AS n FROM suppressions WHERE org_id=$1`, [orgId]);
    items.push({ id: 'suppressions', label: 'Existing opt-outs imported', status: sup.n ? 'pass' : 'warn',
      detail: sup.n ? `${sup.n} suppressed addresses.` : 'The suppression list is empty. Import unsubscribes and bounces from the current sequencer before the first send.',
      action: { label: 'Suppressions', href: '/suppressions' } });
  }

  // ---------- Operations ----------
  {
    const items = g('ops', 'Operations');
    let workers: number | null = null;
    try { workers = await sendWorkers(); } catch { /* Redis down */ }
    items.push({ id: 'worker', label: 'Background worker running', status: workers ? 'pass' : 'fail',
      detail: workers == null ? 'Could not reach Redis.' : workers ? `${workers} worker(s) attached to the send queue.` : 'No worker is attached: nothing will be sent, tested or checked. Start `npm run start:worker`.' });
    items.push({ id: 'test_recipients', label: 'Authorized test recipients', status: config.authorizedTestRecipients.length ? 'pass' : 'warn',
      detail: config.authorizedTestRecipients.length ? `${config.authorizedTestRecipients.length} address(es) may receive test sends.` : 'AUTHORIZED_TEST_RECIPIENTS is empty, so test sends are refused.' });
    items.push({ id: 'prod_mode', label: 'Production mode', status: config.isProd ? 'pass' : 'warn',
      detail: config.isProd ? 'NODE_ENV=production (strict TLS, https-only links).' : 'Running in development mode. Production enforces https links and refuses invalid certificates.' });
  }

  const all = groups.flatMap((x) => x.items);
  return {
    ready: !all.some((i) => i.status === 'fail'),
    counts: { pass: all.filter((i) => i.status === 'pass').length, warn: all.filter((i) => i.status === 'warn').length, fail: all.filter((i) => i.status === 'fail').length },
    groups, checkedAt: new Date().toISOString(),
  };
}
