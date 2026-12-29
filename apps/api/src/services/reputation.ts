import { Resolver } from 'node:dns/promises';
import net from 'node:net';
import { config } from '../config.js';
import { one, q, withTx } from '../db/pool.js';
import { badRequest, conflict, notFound } from '../lib/errors.js';
import { audit, systemActor, type Actor } from './audit.js';
import { autoPauseListedIp } from './sendingIps.js';
import { ALERT_ONLY_IP_LISTS, LOG_ONLY_IP_LISTS, isAlertOnlyList, isLogOnlyList } from '../lib/blocklists.js';
import { sendingIpListedAlert } from './alerts.js';

/**
 * Reputation monitoring: DNS blocklists (IP + domain) and PTR / forward-confirmed reverse DNS for sending IPs.
 * Read-only DNS lookups. Return codes are interpreted per list; "refused" answers (e.g. Spamhaus via a
 * public resolver) are reported as errors, never as clean or listed.
 * A NEW domain listing can auto-pause that domain's mailboxes, and a NEW listing of a named sending IP pauses
 * that IP on the mail server (REPUTATION_AUTO_PAUSE); delisting never auto-resumes: an operator decides.
 */

export type Lookup = { a: (name: string) => Promise<string[]>; reverse: (ip: string) => Promise<string[]> };
type ListDef = { name: string; zone: () => string; /** Always-listed test entry, used to prove the list really answers this resolver. */ test: string; interpret: (answers: string[]) => { status: 'listed' | 'clean' | 'error'; detail: string } };

const EMPTY = new Set(['ENOTFOUND', 'ENODATA', 'NXDOMAIN']);
let shared: Lookup | null = null;
export function systemLookup(): Lookup {
  if (shared) return shared;
  const r = new Resolver({ timeout: 4000, tries: 2 });
  // DNSBL_RESOLVERS if set, otherwise the general DNS_RESOLVERS (the OS default can be an unusable local stub).
  const servers = config.dnsblResolvers.length ? config.dnsblResolvers : config.dnsResolvers;
  if (servers.length) r.setServers(servers);
  const wrap = async (fn: () => Promise<string[]>) => {
    try { return await fn(); } catch (e) { if (EMPTY.has((e as any).code)) return []; throw e; }
  };
  shared = { a: (n) => wrap(() => r.resolve4(n)), reverse: (ip) => wrap(() => r.reverse(ip)) };
  return shared;
}

const spamhausError = (a: string) => (a.startsWith('127.255.255.') ? `Spamhaus refused the query (${a}): use your own resolver or set SPAMHAUS_DQS_KEY` : null);
const simple = (name: string): ListDef['interpret'] => (ans) => (ans.length ? { status: 'listed', detail: `${name}: ${ans.join(', ')}` } : { status: 'clean', detail: 'not listed' });

export const IP_LISTS: ListDef[] = [
  { name: 'zen.spamhaus.org', test: '2.0.0.127', zone: () => (config.SPAMHAUS_DQS_KEY ? `${config.SPAMHAUS_DQS_KEY}.zen.dq.spamhaus.net` : 'zen.spamhaus.org'),
    interpret: (ans) => {
      const err = ans.map(spamhausError).find(Boolean);
      if (err) return { status: 'error', detail: err };
      const listed = ans.filter((a) => /^127\.0\.0\.(2|3|4|5|6|7|9|10|11)$/.test(a));
      return listed.length ? { status: 'listed', detail: `Spamhaus ZEN ${listed.join(', ')} (SBL/CSS/XBL/PBL)` } : { status: 'clean', detail: 'not listed' };
    } },
  { name: 'bl.spamcop.net', test: '2.0.0.127', zone: () => 'bl.spamcop.net', interpret: simple('SpamCop') },
  { name: 'b.barracudacentral.org', test: '2.0.0.127', zone: () => 'b.barracudacentral.org', interpret: simple('Barracuda BRBL') },
  { name: 'psbl.surriel.com', test: '2.0.0.127', zone: () => 'psbl.surriel.com', interpret: simple('PSBL') },
  // Log only (lib/blocklists.ts): these list whole networks, so a listing is recorded and never pauses the IP.
  { name: 'dnsbl-2.uceprotect.net', test: '2.0.0.127', zone: () => 'dnsbl-2.uceprotect.net', interpret: simple('UCEPROTECT level 2 (network)') },
  { name: 'dnsbl-3.uceprotect.net', test: '2.0.0.127', zone: () => 'dnsbl-3.uceprotect.net', interpret: simple('UCEPROTECT level 3 (provider)') },
];

export const DOMAIN_LISTS: ListDef[] = [
  { name: 'dbl.spamhaus.org', test: 'dbltest.com', zone: () => (config.SPAMHAUS_DQS_KEY ? `${config.SPAMHAUS_DQS_KEY}.dbl.dq.spamhaus.net` : 'dbl.spamhaus.org'),
    interpret: (ans) => {
      const err = ans.map(spamhausError).find(Boolean);
      if (err) return { status: 'error', detail: err };
      if (ans.includes('127.0.1.255')) return { status: 'error', detail: 'Spamhaus DBL: invalid query' };
      const listed = ans.filter((a) => /^127\.0\.1\.\d+$/.test(a));
      return listed.length ? { status: 'listed', detail: `Spamhaus DBL ${listed.join(', ')}` } : { status: 'clean', detail: 'not listed' };
    } },
  { name: 'multi.surbl.org', test: 'test.surbl.org', zone: () => 'multi.surbl.org',
    interpret: (ans) => {
      if (ans.includes('127.0.0.1')) return { status: 'error', detail: 'SURBL refused the query (access blocked from this resolver)' };
      return ans.length ? { status: 'listed', detail: `SURBL ${ans.join(', ')}` } : { status: 'clean', detail: 'not listed' };
    } },
];

export function reverseIp(ip: string) {
  if (net.isIPv4(ip)) return ip.split('.').reverse().join('.');
  throw badRequest('Only IPv4 blocklist lookups are supported');
}

/**
 * A "clean" answer is only meaningful if the list actually answers our resolver. Some lists (notably Spamhaus via
 * public resolvers) return NXDOMAIN for everything, which would look clean. Each list's always-listed test entry
 * is queried first; if it does not come back listed, that list is reported as an error. Cached for 10 minutes.
 */
const health = new WeakMap<Lookup, Map<string, { ok: boolean; detail: string; at: number }>>();
async function listHealth(l: ListDef, lookup: Lookup) {
  let m = health.get(lookup);
  if (!m) { m = new Map(); health.set(lookup, m); }
  const cached = m.get(l.name);
  if (cached && Date.now() - cached.at < 600_000) return cached;
  let res: { ok: boolean; detail: string; at: number };
  try {
    const r = l.interpret(await lookup.a(`${l.test}.${l.zone()}`));
    res = r.status === 'listed' ? { ok: true, detail: '', at: Date.now() }
      : { ok: false, detail: r.status === 'error' ? r.detail : `${l.name} is not answering from this resolver (its test entry is not listed), so a clean result would be meaningless. Set DNSBL_RESOLVERS to your own recursive resolver${l.name.includes('spamhaus') ? ' or SPAMHAUS_DQS_KEY' : ''}.`, at: Date.now() };
  } catch (e) {
    res = { ok: false, detail: `${l.name} test lookup failed: ${(e as any).code ?? (e as Error).message}`, at: Date.now() };
  }
  m.set(l.name, res);
  return res;
}

export async function checkTarget(type: 'ip' | 'domain', target: string, lookup: Lookup) {
  const lists = type === 'ip' ? IP_LISTS : DOMAIN_LISTS;
  const key = type === 'ip' ? reverseIp(target) : target.toLowerCase();
  return Promise.all(lists.map(async (l) => {
    const h = await listHealth(l, lookup);
    if (!h.ok) return { list: l.name, status: 'error' as const, detail: h.detail };
    try {
      const ans = await lookup.a(`${key}.${l.zone()}`);
      return { list: l.name, ...l.interpret(ans) };
    } catch (e) {
      return { list: l.name, status: 'error' as const, detail: `Lookup failed: ${(e as any).code ?? (e as Error).message}` };
    }
  }));
}

/** PTR + forward-confirmed reverse DNS (FCrDNS): the PTR name must resolve back to the same IP. */
export async function checkPtr(ip: string, lookup: Lookup, expected?: string | null) {
  const names = (await lookup.reverse(ip).catch((): string[] => [])).map((n) => n.toLowerCase().replace(/\.$/, ''));
  let fcrdns = false;
  for (const n of names) if ((await lookup.a(n).catch((): string[] => [])).includes(ip)) fcrdns = true;
  const matches = expected ? names.includes(expected.toLowerCase().replace(/\.$/, '')) : null;
  return { names, fcrdns, matchesExpected: matches };
}

async function record(orgId: string, type: 'ip' | 'domain', target: string, results: Awaited<ReturnType<typeof checkTarget>>) {
  const transitions: Array<{ list: string; event: 'listed' | 'delisted'; detail: string }> = [];
  for (const r of results) {
    const prev = await one(`SELECT status FROM reputation_checks WHERE org_id=$1 AND target_type=$2 AND target=$3 AND list=$4`, [orgId, type, target, r.list]);
    await q(`INSERT INTO reputation_checks (org_id, target_type, target, list, status, response, checked_at) VALUES ($1,$2,$3,$4,$5,$6,now())
             ON CONFLICT (org_id, target_type, target, list) DO UPDATE SET status=$5, response=$6, checked_at=now()`, [orgId, type, target, r.list, r.status, r.detail]);
    if (r.status === 'listed' && prev?.status !== 'listed') transitions.push({ list: r.list, event: 'listed', detail: r.detail });
    if (r.status === 'clean' && prev?.status === 'listed') transitions.push({ list: r.list, event: 'delisted', detail: r.detail });
  }
  return transitions;
}

export async function checkDomainReputation(orgId: string, domainId: string, lookup: Lookup = systemLookup()) {
  const d = await one(`SELECT id, name FROM domains WHERE id=$1 AND org_id=$2`, [domainId, orgId]);
  if (!d) throw notFound('Domain');
  const results = await checkTarget('domain', d.name, lookup);
  const transitions = await record(orgId, 'domain', d.name, results);
  for (const t of transitions) {
    let action: string | null = null;
    if (t.event === 'listed' && config.REPUTATION_AUTO_PAUSE) {
      await withTx(async (db) => {
        const paused = await q(`UPDATE mailboxes SET sending_status='paused', status = CASE WHEN status='active' THEN 'paused'::mailbox_status ELSE status END,
                                  paused_reason=$2, updated_at=now() WHERE domain_id=$1 AND status NOT IN ('disabled') AND sending_status <> 'paused' RETURNING id`,
          [d.id, `Domain listed on ${t.list}: investigate and request delisting before resuming`], db);
        await q(`UPDATE domains SET status = CASE WHEN status='suspended' THEN status ELSE 'warning'::domain_status END, notes = coalesce(notes,'') || $2, updated_at=now() WHERE id=$1`,
          [d.id, `\n[${new Date().toISOString().slice(0, 10)}] Listed on ${t.list}`], db);
        action = `paused ${paused.length} mailbox(es)`;
        await audit(systemActor(orgId), 'reputation.auto_pause', { type: 'domain', id: d.id }, { list: t.list, paused: paused.length }, db);
      });
    }
    await q(`INSERT INTO reputation_events (org_id, target_type, target, list, event, response, action_taken) VALUES ($1,'domain',$2,$3,$4,$5,$6)`,
      [orgId, d.name, t.list, t.event, t.detail, action ?? (t.event === 'delisted' ? 'none (resume manually)' : 'alert only')]);
  }
  return { target: d.name, results, transitions };
}

export async function checkIpReputation(orgId: string, ipId: string, lookup: Lookup = systemLookup()) {
  const ip = await one(`SELECT s.id, host(s.ip) AS ip, s.expected_ptr, p.name AS provider FROM sending_ips s LEFT JOIN providers p ON p.id=s.provider_id WHERE s.id=$1 AND s.org_id=$2`, [ipId, orgId]);
  if (!ip) throw notFound('Sending IP');
  const [results, ptr] = await Promise.all([checkTarget('ip', ip.ip, lookup), checkPtr(ip.ip, lookup, ip.expected_ptr)]);
  await q(`UPDATE sending_ips SET ptr_actual=$2, fcrdns_ok=$3, last_checked_at=now() WHERE id=$1`, [ipId, ptr.names, ptr.fcrdns]);
  const transitions = await record(orgId, 'ip', ip.ip, results);
  // Lists that only alert: one message for all of this check's new listings, and the IP keeps sending.
  const alertLists = transitions.filter((t) => t.event === 'listed' && isAlertOnlyList(t.list)).map((t) => t.list);
  const alerted = alertLists.length ? await sendingIpListedAlert(orgId, { id: ipId, ip: ip.ip, provider: ip.provider ?? null, listedOn: alertLists }) : 'off';
  const alertAction = { sent: 'alert sent', off: 'alert not sent: no alert address is set', failed: 'alert could not be delivered' }[alerted] + ' (this list never pauses an IP)';
  for (const t of transitions) {
    const action = isLogOnlyList(t.list) ? 'logged only (this list never pauses an IP)'
      : isAlertOnlyList(t.list) ? (t.event === 'listed' ? alertAction : 'none')
      : t.event === 'listed' ? await autoPauseListedIp(orgId, ipId, t.list) : 'none (resume manually)';
    await q(`INSERT INTO reputation_events (org_id, target_type, target, list, event, response, action_taken) VALUES ($1,'ip',$2,$3,$4,$5,$6)`,
      [orgId, ip.ip, t.list, t.event, t.detail, action]);
  }
  return { target: ip.ip, results, ptr, transitions };
}

// ---------------- CRUD + read models ----------------

export async function addSendingIp(actor: Actor, input: { ip: string; providerId?: string | null; expectedPtr?: string | null; notes?: string | null }) {
  if (!net.isIPv4(input.ip)) throw badRequest('Enter an IPv4 address');
  if (await one(`SELECT 1 FROM sending_ips WHERE org_id=$1 AND ip=$2`, [actor.orgId, input.ip])) throw conflict('IP already registered');
  const r = await one(`INSERT INTO sending_ips (org_id, ip, provider_id, expected_ptr, notes) VALUES ($1,$2,$3,$4,$5) RETURNING id`,
    [actor.orgId, input.ip, input.providerId ?? null, input.expectedPtr ?? null, input.notes ?? null]);
  await audit(actor, 'sending_ip.create', { type: 'sending_ip', id: r!.id }, { ip: input.ip });
  return r!;
}

export async function reputationOverview(orgId: string) {
  const [ips, domains, events] = await Promise.all([
    q(`SELECT s.id, host(s.ip) AS ip, s.expected_ptr, s.ptr_actual, s.fcrdns_ok, s.last_checked_at, s.notes, p.name AS provider,
         coalesce((SELECT json_agg(json_build_object('list', c.list, 'status', c.status, 'response', c.response, 'logOnly', c.list = ANY($2::text[]), 'alertOnly', c.list = ANY($3::text[])) ORDER BY c.list) FROM reputation_checks c
                   WHERE c.org_id=s.org_id AND c.target_type='ip' AND c.target=host(s.ip)), '[]') AS checks
       FROM sending_ips s LEFT JOIN providers p ON p.id=s.provider_id WHERE s.org_id=$1 ORDER BY s.ip`, [orgId, LOG_ONLY_IP_LISTS, ALERT_ONLY_IP_LISTS]),
    q(`SELECT d.id, d.name, d.status,
         coalesce((SELECT json_agg(json_build_object('list', c.list, 'status', c.status, 'response', c.response, 'checked_at', c.checked_at) ORDER BY c.list) FROM reputation_checks c
                   WHERE c.org_id=d.org_id AND c.target_type='domain' AND c.target=d.name::text), '[]') AS checks
       FROM domains d WHERE d.org_id=$1 ORDER BY d.name LIMIT 2000`, [orgId]),
    q(`SELECT * FROM reputation_events WHERE org_id=$1 ORDER BY created_at DESC LIMIT 50`, [orgId]),
  ]);
  return {
    ips, domains, events,
    summary: {
      domainsListed: domains.filter((d) => d.checks.some((c: any) => c.status === 'listed')).length,
      ipsListed: ips.filter((i) => i.checks.some((c: any) => c.status === 'listed' && !c.logOnly)).length,
      errors: [...domains, ...ips].filter((x) => x.checks.some((c: any) => c.status === 'error')).length,
      unchecked: domains.filter((d) => !d.checks.length).length,
    },
    note: config.SPAMHAUS_DQS_KEY || config.dnsblResolvers.length ? null : 'Spamhaus answers public resolvers with a refusal; set DNSBL_RESOLVERS to your own resolver or SPAMHAUS_DQS_KEY for valid Spamhaus results.',
  };
}
