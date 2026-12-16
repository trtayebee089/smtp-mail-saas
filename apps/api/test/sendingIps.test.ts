import { afterAll, afterEach, beforeEach, describe, expect, it } from 'vitest';
import { closePool, getPool, one, q } from '../src/db/pool.js';
import { overrideAdapterFactory } from '../src/providers/registry.js';
import { closeQueues } from '../src/queue/queues.js';
import { createDomain } from '../src/services/domains.js';
import { createProvider } from '../src/services/providers.js';
import { addSendingIp, bindDomainSendingIp, listSendingIps, moveDomainSendingIp, updateSendingIp } from '../src/services/sendingIps.js';
import { actorFor, resetDb } from './helpers.js';

afterAll(async () => { await closeQueues(); await closePool(); });

let orgId: string;
let restore: (() => void) | null = null;
const pushed: Array<[string, string | null]> = [];
beforeEach(async () => {
  orgId = await resetDb();
  pushed.length = 0;
  restore = overrideAdapterFactory('dovecot_sql', () => ({
    kind: 'dovecot_sql', capabilities: { createMailbox: true, lookupMailbox: true, listMailboxes: true, listDomains: true, asyncCreation: false, returnsPasswords: false },
    createBlockedReason: () => null, healthCheck: async () => ({ ok: true, message: '' }), lookupMailbox: async () => null,
    createMailbox: async (r) => ({ externalId: r.email, email: r.email, state: 'active' }), listMailboxes: async () => [], listDomains: async () => [],
    setDomainTransport: async (domain, transport) => { pushed.push([domain, transport]); },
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
    expect(await bindDomainSendingIp(db, a.id, p.id)).toEqual({ transport: 'ip1', ip: '203.0.113.10', newlyBound: true });
    expect(await bindDomainSendingIp(db, b.id, p.id)).toMatchObject({ transport: 'ip2', newlyBound: true });
    expect(await bindDomainSendingIp(db, c.id, p.id)).toMatchObject({ transport: 'ip1', newlyBound: true });
    // Sticky: asking again never re-balances.
    expect(await bindDomainSendingIp(db, b.id, p.id)).toEqual({ transport: 'ip2', ip: '203.0.113.11', newlyBound: false });
    const rows = await q(`SELECT d.name, host(s.ip) AS ip FROM domains d JOIN sending_ips s ON s.id = d.sending_ip_id ORDER BY d.name`);
    expect(rows).toEqual([{ name: 'a.example', ip: '203.0.113.10' }, { name: 'b.example', ip: '203.0.113.11' }, { name: 'c.example', ip: '203.0.113.10' }]);
    expect((await one(`SELECT expected_ptr FROM sending_ips WHERE id=$1`, [ip2.id]))!.expected_ptr).toBe('mail2.example.com');
    expect(ip1.id).toBeTruthy();
  });

  it('skips inactive IPs for new domains but leaves their domains where they are', async () => {
    const { owner, p, ip1, domain } = await setup();
    const a = await domain('a.example');
    await bindDomainSendingIp(getPool(), a.id, p.id);
    await updateSendingIp(owner, ip1.id, { active: false });
    const b = await domain('b.example'), c = await domain('c.example');
    expect((await bindDomainSendingIp(getPool(), b.id, p.id)).transport).toBe('ip2');
    expect((await bindDomainSendingIp(getPool(), c.id, p.id)).transport).toBe('ip2');
    expect((await bindDomainSendingIp(getPool(), a.id, p.id)).transport).toBe('ip1');
  });

  it('uses the server default when no IPs are named', async () => {
    const owner = actorFor(orgId, 'owner');
    const p = await createProvider(owner, { name: 'Single IP', kind: 'dovecot_sql', config: {} });
    const d = await createDomain(owner, { name: 'single.example', providerId: p.id });
    expect(await bindDomainSendingIp(getPool(), d.id, p.id)).toEqual({ transport: null, ip: null, newlyBound: false });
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
    await bindDomainSendingIp(getPool(), a.id, p.id);
    await expect(moveDomainSendingIp(owner, a.id, ip2.id, '')).rejects.toThrow(/reason/);
    expect(await moveDomainSendingIp(owner, a.id, ip2.id, 'Retiring ip1')).toEqual({ domain: 'a.example', from: '203.0.113.10', to: '203.0.113.11' });
    expect(pushed).toEqual([['a.example', 'ip2']]);
    const log = await one(`SELECT metadata FROM audit_logs WHERE action='domain.sending_ip_move'`);
    expect(log!.metadata).toMatchObject({ domain: 'a.example', from: '203.0.113.10', to: '203.0.113.11', reason: 'Retiring ip1' });
  });

  it('refuses to move a domain that is on a blocklist', async () => {
    const { owner, p, ip2, domain } = await setup();
    const a = await domain('listed.example');
    await bindDomainSendingIp(getPool(), a.id, p.id);
    await q(`INSERT INTO reputation_checks (org_id, target_type, target, list, status) VALUES ($1,'domain','listed.example','dbl.spamhaus.org','listed')`, [orgId]);
    await expect(moveDomainSendingIp(owner, a.id, ip2.id, 'Try a clean IP')).rejects.toThrow(/cannot be moved/);
    expect(pushed).toEqual([]);
    expect((await one(`SELECT host(s.ip) AS ip FROM domains d JOIN sending_ips s ON s.id=d.sending_ip_id WHERE d.id=$1`, [a.id]))!.ip).toBe('203.0.113.10');
  });

  it('does not move anything when the mail server cannot be updated', async () => {
    const { owner, p, ip2, domain } = await setup();
    restore?.();
    restore = overrideAdapterFactory('dovecot_sql', () => ({
      kind: 'dovecot_sql', capabilities: { createMailbox: true, lookupMailbox: true, listMailboxes: true, listDomains: true, asyncCreation: false, returnsPasswords: false },
      createBlockedReason: () => null, healthCheck: async () => ({ ok: true, message: '' }), lookupMailbox: async () => null,
      createMailbox: async (r) => ({ externalId: r.email, email: r.email, state: 'active' }), listMailboxes: async () => [], listDomains: async () => [],
      setDomainTransport: async () => { throw new Error('mail-server DB unreachable'); },
    }));
    const a = await domain('a.example');
    await bindDomainSendingIp(getPool(), a.id, p.id);
    await expect(moveDomainSendingIp(owner, a.id, ip2.id, 'Retiring ip1')).rejects.toThrow(/unreachable/);
    expect((await one(`SELECT host(s.ip) AS ip FROM domains d JOIN sending_ips s ON s.id=d.sending_ip_id WHERE d.id=$1`, [a.id]))!.ip).toBe('203.0.113.10');
  });
});
