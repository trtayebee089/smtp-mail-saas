import crypto from 'node:crypto';
import { afterAll, afterEach, beforeEach, describe, expect, it } from 'vitest';
import { closePool, getPool, one, q } from '../src/db/pool.js';
import { overrideAdapterFactory } from '../src/providers/registry.js';
import { closeQueues } from '../src/queue/queues.js';
import { createDomain } from '../src/services/domains.js';
import { createProvider } from '../src/services/providers.js';
import { checkIpReputation, type Lookup } from '../src/services/reputation.js';
import { addSendingIp, bindDomainSendingIps, listSendingIps, setDomainSendingIps, setSendingIpPaused, setSendingPoolSize, updateSendingIp } from '../src/services/sendingIps.js';
import { actorFor, resetDb } from './helpers.js';

afterAll(async () => { await closeQueues(); await closePool(); });

let orgId: string;
let restore: (() => void) | null = null;
const pushed: Array<[string, string[]]> = [];
const paused: Array<[string, boolean]> = [];
const pool = async (id: string) => (await q(`SELECT host(s.ip) AS ip FROM domain_sending_ips x JOIN sending_ips s ON s.id = x.sending_ip_id WHERE x.domain_id=$1 ORDER BY x.position`, [id])).map((r) => r.ip);
beforeEach(async () => {
  orgId = await resetDb();
  pushed.length = 0; paused.length = 0;
  restore = overrideAdapterFactory('dovecot_sql', () => ({
    kind: 'dovecot_sql', capabilities: { createMailbox: true, lookupMailbox: true, listMailboxes: true, listDomains: true, asyncCreation: false, returnsPasswords: false },
    createBlockedReason: () => null, healthCheck: async () => ({ ok: true, message: '' }), lookupMailbox: async () => null,
    createMailbox: async (r) => ({ externalId: r.email, email: r.email, state: 'active' }), listMailboxes: async () => [], listDomains: async () => [],
    setDomainTransports: async (domain, transports) => { pushed.push([domain, transports]); },
    setTransportPaused: async (transport, on) => { paused.push([transport, on]); },
  }));
});
afterEach(() => { restore?.(); restore = null; });

async function setup() {
  const owner = actorFor(orgId, 'owner');
  const p = await createProvider(owner, { name: 'Own MTA', kind: 'dovecot_sql', config: {}, spfInclude: '_spf.mail.example' });
  const ip1 = await addSendingIp(owner, p.id, { ip: '203.0.113.10', transport: 'ip1', expectedPtr: 'mail1.example.com' });
  const ip2 = await addSendingIp(owner, p.id, { ip: '203.0.113.11', transport: 'ip2', expectedPtr: 'mail2.example.com.' });
  const domain = (name: string) => createDomain(owner, { name, providerId: p.id });
  return { owner, p, ip1, ip2, domain };
}

describe('sending IP binding', () => {
  it('binds each new domain to the least-loaded active IP, once, and keeps it', async () => {
    const { p, ip1, ip2, domain } = await setup();
    const a = await domain('a.example'), b = await domain('b.example'), c = await domain('c.example');
    const db = getPool();
    expect(await bindDomainSendingIps(db, a.id, p.id)).toEqual({ transports: ['ip1'], ips: ['203.0.113.10'], newlyBound: true });
    expect(await bindDomainSendingIps(db, b.id, p.id)).toMatchObject({ transports: ['ip2'], newlyBound: true });
    expect(await bindDomainSendingIps(db, c.id, p.id)).toMatchObject({ transports: ['ip1'], newlyBound: true });
    // Sticky: asking again never re-balances.
    expect(await bindDomainSendingIps(db, b.id, p.id)).toEqual({ transports: ['ip2'], ips: ['203.0.113.11'], newlyBound: false });
    const rows = await q(`SELECT d.name, host(s.ip) AS ip FROM domains d JOIN domain_sending_ips x ON x.domain_id = d.id JOIN sending_ips s ON s.id = x.sending_ip_id ORDER BY d.name`);
    expect(rows).toEqual([{ name: 'a.example', ip: '203.0.113.10' }, { name: 'b.example', ip: '203.0.113.11' }, { name: 'c.example', ip: '203.0.113.10' }]);
    expect((await one(`SELECT expected_ptr FROM sending_ips WHERE id=$1`, [ip2.id]))!.expected_ptr).toBe('mail2.example.com');
    expect(ip1.id).toBeTruthy();
  });

  it('skips inactive IPs for new domains but leaves their domains where they are', async () => {
    const { owner, p, ip1, domain } = await setup();
    const a = await domain('a.example');
    await bindDomainSendingIps(getPool(), a.id, p.id);
    await updateSendingIp(owner, ip1.id, { active: false });
    const b = await domain('b.example'), c = await domain('c.example');
    expect((await bindDomainSendingIps(getPool(), b.id, p.id)).transports).toEqual(['ip2']);
    expect((await bindDomainSendingIps(getPool(), c.id, p.id)).transports).toEqual(['ip2']);
    expect((await bindDomainSendingIps(getPool(), a.id, p.id)).transports).toEqual(['ip1']);
  });

  it('uses the server default when no IPs are named', async () => {
    const owner = actorFor(orgId, 'owner');
    const p = await createProvider(owner, { name: 'Single IP', kind: 'dovecot_sql', config: {} });
    const d = await createDomain(owner, { name: 'single.example', providerId: p.id });
    expect(await bindDomainSendingIps(getPool(), d.id, p.id)).toEqual({ transports: [], ips: [], newlyBound: false });
  });

  it('gives the SENDING_IPS line and one SPF record covering every IP', async () => {
    const { p } = await setup();
    const r = await listSendingIps(orgId, p.id);
    expect(r.env).toBe('SENDING_IPS="ip1:203.0.113.10:mail1.example.com ip2:203.0.113.11:mail2.example.com"');
    expect(r.spf).toEqual({ name: '_spf.mail.example', value: 'v=spf1 ip4:203.0.113.10 ip4:203.0.113.11 -all' });
  });

  it('validates names and refuses duplicates', async () => {
    const { owner, p } = await setup();
    await expect(addSendingIp(owner, p.id, { ip: '203.0.113.12', transport: 'smtp', expectedPtr: 'mail3.example.com' })).rejects.toThrow(/Postfix service name/);
    await expect(addSendingIp(owner, p.id, { ip: '203.0.113.12', transport: 'IP 3', expectedPtr: 'mail3.example.com' })).rejects.toThrow(/letters, digits/);
    await expect(addSendingIp(owner, p.id, { ip: '203.0.113.12', transport: 'ip1', expectedPtr: 'mail3.example.com' })).rejects.toThrow(/already used/);
    await expect(addSendingIp(owner, p.id, { ip: '203.0.113.10', transport: 'ip3', expectedPtr: 'mail3.example.com' })).rejects.toThrow(/already registered/);
    await expect(addSendingIp(owner, p.id, { ip: '2001:db8::1', transport: 'ip3', expectedPtr: 'mail3.example.com' })).rejects.toThrow(/IPv4/);
  });
});

describe('moving a domain to another IP', () => {
  it('needs a reason, pushes to the mail server first, and is audited', async () => {
    const { owner, p, ip2, domain } = await setup();
    const a = await domain('a.example');
    await bindDomainSendingIps(getPool(), a.id, p.id);
    await expect(setDomainSendingIps(owner, a.id, [ip2.id], '')).rejects.toThrow(/reason/);
    expect(await setDomainSendingIps(owner, a.id, [ip2.id], 'Retiring ip1')).toEqual({ domain: 'a.example', from: ['203.0.113.10'], to: ['203.0.113.11'] });
    expect(pushed).toEqual([['a.example', ['ip2']]]);
    const log = await one(`SELECT metadata FROM audit_logs WHERE action='domain.sending_ip_move'`);
    expect(log!.metadata).toMatchObject({ domain: 'a.example', from: '203.0.113.10', to: '203.0.113.11', reason: 'Retiring ip1' });
  });

  it('refuses to move a domain that is on a blocklist', async () => {
    const { owner, p, ip2, domain } = await setup();
    const a = await domain('listed.example');
    await bindDomainSendingIps(getPool(), a.id, p.id);
    await q(`INSERT INTO reputation_checks (org_id, target_type, target, list, status) VALUES ($1,'domain','listed.example','dbl.spamhaus.org','listed')`, [orgId]);
    await expect(setDomainSendingIps(owner, a.id, [ip2.id], 'Try a clean IP')).rejects.toThrow(/cannot be moved/);
    expect(pushed).toEqual([]);
    expect(await pool(a.id)).toEqual(['203.0.113.10']);
  });

  it('does not move anything when the mail server cannot be updated', async () => {
    const { owner, p, ip2, domain } = await setup();
    restore?.();
    restore = overrideAdapterFactory('dovecot_sql', () => ({
      kind: 'dovecot_sql', capabilities: { createMailbox: true, lookupMailbox: true, listMailboxes: true, listDomains: true, asyncCreation: false, returnsPasswords: false },
      createBlockedReason: () => null, healthCheck: async () => ({ ok: true, message: '' }), lookupMailbox: async () => null,
      createMailbox: async (r) => ({ externalId: r.email, email: r.email, state: 'active' }), listMailboxes: async () => [], listDomains: async () => [],
      setDomainTransports: async () => { throw new Error('mail-server DB unreachable'); },
      setTransportPaused: async () => { throw new Error('mail-server DB unreachable'); },
    }));
    const a = await domain('a.example');
    await bindDomainSendingIps(getPool(), a.id, p.id);
    await expect(setDomainSendingIps(owner, a.id, [ip2.id], 'Retiring ip1')).rejects.toThrow(/unreachable/);
    expect(await pool(a.id)).toEqual(['203.0.113.10']);
  });
});

describe('a fixed pool of IPs per domain', () => {
  async function three() {
    const x = await setup();
    const ip3 = await addSendingIp(x.owner, x.p.id, { ip: '203.0.113.12', transport: 'ip3', expectedPtr: 'mail3.example.com' });
    return { ...x, ip3 };
  }

  it('binds a new domain to as many least-loaded IPs as the pool size, in a fixed order, and keeps them', async () => {
    const { owner, p, domain } = await three();
    await expect(setSendingPoolSize(owner, p.id, 5)).rejects.toThrow(/1 to 4/);
    await setSendingPoolSize(owner, p.id, 2);
    expect((await listSendingIps(orgId, p.id)).poolSize).toBe(2);
    const a = await domain('a.example'), b = await domain('b.example');
    expect(await bindDomainSendingIps(getPool(), a.id, p.id)).toEqual({ transports: ['ip1', 'ip2'], ips: ['203.0.113.10', '203.0.113.11'], newlyBound: true });
    // ip3 has no domains yet, so it comes first for the next domain.
    expect((await bindDomainSendingIps(getPool(), b.id, p.id)).transports).toEqual(['ip3', 'ip1']);
    // A later change of the pool size never touches a bound domain.
    await setSendingPoolSize(owner, p.id, 3);
    expect(await bindDomainSendingIps(getPool(), a.id, p.id)).toEqual({ transports: ['ip1', 'ip2'], ips: ['203.0.113.10', '203.0.113.11'], newlyBound: false });
  });

  it('lets the owner set a pool of up to four IPs, with a reason', async () => {
    const { owner, p, ip1, ip2, ip3, domain } = await three();
    const a = await domain('a.example');
    await bindDomainSendingIps(getPool(), a.id, p.id);
    expect(await setDomainSendingIps(owner, a.id, [ip2.id, ip3.id], 'Spread over two hosts')).toEqual({ domain: 'a.example', from: ['203.0.113.10'], to: ['203.0.113.11', '203.0.113.12'] });
    expect(pushed).toEqual([['a.example', ['ip2', 'ip3']]]);
    expect(await pool(a.id)).toEqual(['203.0.113.11', '203.0.113.12']);
    await expect(setDomainSendingIps(owner, a.id, [ip1.id, ip2.id, ip3.id, ip1.id, crypto.randomUUID()], 'too many')).rejects.toThrow(/does not belong|at most/);
    expect(await setDomainSendingIps(owner, a.id, [], 'Back to the default IP')).toMatchObject({ to: [] });
    expect(await pool(a.id)).toEqual([]);
  });
});

describe('pausing a sending IP', () => {
  const lookupListing = (listedIp: string): Lookup => ({
    // Every list answers its test entry (so "clean" is trusted) and lists only `listedIp`.
    a: async (name) => (name.startsWith('2.0.0.127.') || name.startsWith(listedIp.split('.').reverse().join('.') + '.') ? ['127.0.0.2'] : []),
    reverse: async () => [],
  });

  it('pauses a newly blocklisted IP on the mail server, moves nothing, and never resumes by itself', async () => {
    const { owner, p, ip1, ip2, domain } = await setup();
    await setSendingPoolSize(owner, p.id, 2);
    const a = await domain('a.example');
    await bindDomainSendingIps(getPool(), a.id, p.id);
    const r = await checkIpReputation(orgId, ip1.id, lookupListing('203.0.113.10'));
    expect(r.transitions.some((t) => t.event === 'listed')).toBe(true);
    expect(paused).toEqual([['ip1', true]]);
    expect(pushed).toEqual([]); // the pool is untouched: nothing is re-routed
    expect(await pool(a.id)).toEqual(['203.0.113.10', '203.0.113.11']);
    const row = await one(`SELECT paused_at, paused_reason FROM sending_ips WHERE id=$1`, [ip1.id]);
    expect(row!.paused_at).toBeTruthy();
    expect(row!.paused_reason).toMatch(/Listed on/);
    expect((await one(`SELECT action_taken FROM reputation_events WHERE target='203.0.113.10' AND event='listed' LIMIT 1`))!.action_taken).toMatch(/paused this IP/);
    expect(await one(`SELECT 1 AS x FROM audit_logs WHERE action='sending_ip.pause'`)).toBeTruthy();

    // Still listed: resuming is refused. A paused IP takes no new domain and cannot be added to a pool.
    await expect(setSendingIpPaused(owner, ip1.id, false, '')).rejects.toThrow(/still listed/);
    const b = await domain('b.example');
    expect((await bindDomainSendingIps(getPool(), b.id, p.id)).transports).toEqual(['ip2']);
    await expect(setDomainSendingIps(owner, b.id, [ip1.id], 'try the paused one')).rejects.toThrow(/paused/);

    // Delisted: still paused until the owner resumes it.
    await checkIpReputation(orgId, ip1.id, lookupListing('198.51.100.99'));
    expect((await one(`SELECT paused_at FROM sending_ips WHERE id=$1`, [ip1.id]))!.paused_at).toBeTruthy();
    expect(await setSendingIpPaused(owner, ip1.id, false, '')).toMatchObject({ paused: false, pushed: true });
    expect(paused).toEqual([['ip1', true], ['ip1', false]]);
    expect((await one(`SELECT paused_at FROM sending_ips WHERE id=$1`, [ip1.id]))!.paused_at).toBeNull();
  });

  it('lets the owner pause by hand with a reason, and keeps an automatic pause when the mail server is unreachable', async () => {
    const { owner, ip1, ip2 } = await setup();
    await expect(setSendingIpPaused(owner, ip1.id, true, '')).rejects.toThrow(/reason/);
    expect(await setSendingIpPaused(owner, ip1.id, true, 'Host maintenance')).toMatchObject({ ip: '203.0.113.10', paused: true, pushed: true });
    restore?.();
    restore = overrideAdapterFactory('dovecot_sql', () => ({
      kind: 'dovecot_sql', capabilities: { createMailbox: true, lookupMailbox: true, listMailboxes: true, listDomains: true, asyncCreation: false, returnsPasswords: false },
      createBlockedReason: () => null, healthCheck: async () => ({ ok: true, message: '' }), lookupMailbox: async () => null,
      createMailbox: async (r) => ({ externalId: r.email, email: r.email, state: 'active' }), listMailboxes: async () => [], listDomains: async () => [],
      setTransportPaused: async () => { throw new Error('mail-server DB unreachable'); },
    }));
    await expect(setSendingIpPaused(owner, ip2.id, true, 'By hand, server down')).rejects.toThrow(/unreachable/);
    expect((await one(`SELECT paused_at FROM sending_ips WHERE id=$1`, [ip2.id]))!.paused_at).toBeNull();
    await checkIpReputation(orgId, ip2.id, lookupListing('203.0.113.11'));
    expect((await one(`SELECT paused_at FROM sending_ips WHERE id=$1`, [ip2.id]))!.paused_at).toBeTruthy();
    expect((await one(`SELECT action_taken FROM reputation_events WHERE target='203.0.113.11' LIMIT 1`))!.action_taken).toMatch(/could not be reached/);
  });
});
