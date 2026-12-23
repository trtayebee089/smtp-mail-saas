import { afterAll, beforeEach, describe, expect, it } from 'vitest';
import crypto from 'node:crypto';
import { closePool, getPool, one, q } from '../src/db/pool.js';
import { CloudflareClient, type CfRecord } from '../src/lib/cloudflare.js';
import { reveal } from '../src/lib/vault.js';
import { overrideAdapterFactory } from '../src/providers/registry.js';
import { closeQueues } from '../src/queue/queues.js';
import { applyAllocation, planAllocation } from '../src/services/allocation.js';
import { createDkimKey } from '../src/services/dkim.js';
import { _setCloudflareFactory, applyDomainDns, computePlan, createDnsAccount, DMARC_HOLD_NOTE, dnsHistory, linkDomain, planDomainDns, rollbackDnsChange, setDnsWrites, type ZoneState } from '../src/services/dnsAutomation.js';
import { createDomain } from '../src/services/domains.js';
import { registerMailbox } from '../src/services/mailboxes.js';
import { createProvider } from '../src/services/providers.js';
import { addSendingIp, checkDomainReputation, checkIpReputation, checkPtr, type Lookup } from '../src/services/reputation.js';
import { actorFor, resetDb } from './helpers.js';

afterAll(async () => { await closeQueues(); await closePool(); });

const rec = (type: string, name: string, content: string, priority?: number): CfRecord => ({ id: crypto.randomUUID(), type, name, content, priority, ttl: 1 });
const empty = (): ZoneState => ({ mx: [], apexTxt: [], dmarcTxt: [], dkimTxt: [], dkimCname: [] });
const desired = { domain: 'acme.example', expectedMx: ['mx1.mail.example', 'mx2.mail.example'], spfInclude: '_spf.mail.example', dmarcRua: 'dmarc@acme.example', dkim: { selector: 'mi202611', txt: 'v=DKIM1; k=rsa; p=AAAA' } };

describe('DNS plan rules', () => {
  it('creates everything on an empty zone', () => {
    const p = computePlan(desired, empty());
    expect(p.changes.map((c) => `${c.action} ${c.type} ${c.name} ${c.content}`)).toEqual([
      'create MX acme.example mx1.mail.example', 'create MX acme.example mx2.mail.example',
      'create TXT acme.example v=spf1 include:_spf.mail.example ~all',
      'create TXT _dmarc.acme.example v=DMARC1; p=none; rua=mailto:dmarc@acme.example; adkim=r; aspf=r',
      'create TXT mi202611._domainkey.acme.example v=DKIM1; k=rsa; p=AAAA',
    ]);
    expect(p.warnings).toEqual([]);
  });
  it('merges into an existing SPF instead of replacing it, keeping all mechanisms', () => {
    const z = empty(); z.apexTxt = [rec('TXT', 'acme.example', '"v=spf1 include:_spf.google.com -all"'), rec('TXT', 'acme.example', 'google-site-verification=x')];
    const c = computePlan(desired, z).changes.find((x) => x.purpose === 'spf')!;
    expect(c).toMatchObject({ action: 'update', previous: 'v=spf1 include:_spf.google.com -all', content: 'v=spf1 include:_spf.google.com include:_spf.mail.example -all', risk: 'medium' });
  });
  it('never touches multiple SPF, existing DMARC, a different DKIM key or a DKIM CNAME; never removes MX', () => {
    const z = empty();
    z.apexTxt = [rec('TXT', 'acme.example', 'v=spf1 -all'), rec('TXT', 'acme.example', 'v=spf1 a ~all')];
    z.dmarcTxt = [rec('TXT', '_dmarc.acme.example', 'v=DMARC1; p=reject')];
    z.dkimTxt = [rec('TXT', 'mi202611._domainkey.acme.example', 'v=DKIM1; k=rsa; p=OTHER')];
    z.mx = [rec('MX', 'acme.example', 'aspmx.l.google.com', 1), rec('MX', 'acme.example', 'mx1.mail.example', 10)];
    const p = computePlan(desired, z);
    expect(p.changes.map((c) => `${c.purpose}:${c.action}:${c.risk}`)).toEqual(['mx:create:high']);
    expect(p.warnings.join('\n')).toMatch(/aspmx\.l\.google\.com/);
    expect(p.warnings.join('\n')).toMatch(/2 SPF records/);
    expect(p.warnings.join('\n')).toMatch(/NOT overwritten/);
    const cn = empty(); cn.dkimCname = [rec('CNAME', 'mi202611._domainkey.acme.example', 'x.y')];
    expect(computePlan(desired, cn).warnings.join()).toMatch(/is a CNAME/);
  });
  it('holds a proposed DMARC record at p=none, with a note, until DKIM is confirmed passing', () => {
    // DKIM not confirmed (the default, and any stored status other than "pass").
    for (const d of [desired, { ...desired, dkimPassing: false }]) {
      const c = computePlan(d, empty()).changes.find((x) => x.purpose === 'dmarc')!;
      expect(c.content).toBe('v=DMARC1; p=none; rua=mailto:dmarc@acme.example; adkim=r; aspf=r');
      expect(c.note).toBe(DMARC_HOLD_NOTE);
      expect(c.note).toMatch(/tightened once DKIM passes/);
    }
    // DKIM passing: the note goes away; the plan itself still starts in monitoring mode.
    const ok = computePlan({ ...desired, dkimPassing: true }, empty()).changes.find((x) => x.purpose === 'dmarc')!;
    expect(ok.content).toMatch(/^v=DMARC1; p=none; /);
    expect(ok.note).toBeUndefined();
    // The note does not change the change id, so an approval given before the DKIM check still matches.
    expect(ok.id).toBe(computePlan(desired, empty()).changes.find((x) => x.purpose === 'dmarc')!.id);
    // The rua is kept as it was, and left out when the domain has none.
    expect(computePlan({ ...desired, dmarcRua: null }, empty()).changes.find((x) => x.purpose === 'dmarc')!.content).toBe('v=DMARC1; p=none; adkim=r; aspf=r');
    // An existing DMARC record is never overwritten, whatever the DKIM status.
    const z = empty(); z.dmarcTxt = [rec('TXT', '_dmarc.acme.example', 'v=DMARC1; p=reject')];
    for (const dkimPassing of [true, false]) expect(computePlan({ ...desired, dkimPassing }, z).changes.some((x) => x.purpose === 'dmarc')).toBe(false);
  });
});

/** In-memory Cloudflare API with the v4 response envelope. */
function fakeCloudflare(zones: Record<string, CfRecord[]>) {
  const json = (status: number, body: unknown) => new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });
  const ok = (result: unknown) => json(200, { success: true, errors: [], result });
  const calls: string[] = [];
  const f = (async (url: string, init: RequestInit) => {
    const u = new URL(url); const m = init.method!; const path = u.pathname.replace('/client/v4', '');
    calls.push(`${m} ${path}`);
    if ((init.headers as any).Authorization !== 'Bearer cf-test-token-0123456789abcdef') return json(403, { success: false, errors: [{ code: 9109, message: 'Invalid access token' }] });
    if (path === '/user/tokens/verify') return ok({ id: 't', status: 'active' });
    if (path === '/zones') { const n = u.searchParams.get('name')!; return ok(zones[n] ? [{ id: `zone-${n}`, name: n, status: 'active' }] : []); }
    const mm = /^\/zones\/zone-([^/]+)\/dns_records(?:\/(.+))?$/.exec(path)!;
    const recs = zones[mm[1]];
    if (m === 'GET') return ok(recs.filter((r) => (!u.searchParams.get('type') || r.type === u.searchParams.get('type')) && (!u.searchParams.get('name') || r.name === u.searchParams.get('name'))));
    const body = init.body ? JSON.parse(String(init.body)) : {};
    if (m === 'POST') { const r = { id: crypto.randomUUID(), ttl: 1, ...body }; recs.push(r); return ok(r); }
    const i = recs.findIndex((r) => r.id === mm[2]);
    if (i < 0) return json(404, { success: false, errors: [{ code: 81044, message: 'Record not found' }] });
    if (m === 'PUT') { recs[i] = { ...recs[i], ...body }; return ok(recs[i]); }
    if (m === 'DELETE') { recs.splice(i, 1); return ok({ id: mm[2] }); }
    return json(405, { success: false, errors: [] });
  }) as unknown as typeof fetch;
  return { f, calls };
}

describe('Cloudflare automation (plan → approve → apply → rollback)', () => {
  let orgId: string;
  beforeEach(async () => { orgId = await resetDb(); });

  it('only writes approved changes on an explicitly write-enabled account, records history and rolls back', async () => {
    const zone: CfRecord[] = [rec('TXT', 'acme.example', 'v=spf1 include:_spf.google.com ~all')];
    const cf = fakeCloudflare({ 'acme.example': zone });
    _setCloudflareFactory((t) => new CloudflareClient(t, cf.f));
    const owner = actorFor(orgId, 'owner'), admin = actorFor(orgId, 'admin');
    const p = await createProvider(owner, { name: 'Own MTA', kind: 'manual', config: {}, expectedMx: ['mx1.mail.example'], spfInclude: '_spf.mail.example' });
    const d = await createDomain(owner, { name: 'acme.example', providerId: p.id });
    const acc = await createDnsAccount(owner, { name: 'CF main', token: 'cf-test-token-0123456789abcdef' });
    expect(await linkDomain(owner, d.id, acc.id, 'dmarc@acme.example')).toEqual({ zoneId: 'zone-acme.example', zoneStatus: 'active' });
    await createDkimKey(owner, d.id, 'mi202611');

    const plan = await planDomainDns(orgId, d.id);
    expect(plan.writesEnabled).toBe(false);
    expect(plan.changes.map((c) => c.purpose)).toEqual(['mx', 'spf', 'dmarc', 'dkim']);
    // DKIM has not been checked for this domain yet, so the DMARC proposal says why it stays at p=none.
    expect(plan.changes.find((c) => c.purpose === 'dmarc')).toMatchObject({ content: 'v=DMARC1; p=none; rua=mailto:dmarc@acme.example; adkim=r; aspf=r', note: DMARC_HOLD_NOTE });
    await q(`UPDATE domains SET dkim_status='pass' WHERE id=$1`, [d.id]);
    expect((await planDomainDns(orgId, d.id)).changes.find((c) => c.purpose === 'dmarc')!.note).toBeUndefined();
    await q(`UPDATE domains SET dkim_status='unknown' WHERE id=$1`, [d.id]);
    const ids = Object.fromEntries(plan.changes.map((c) => [c.purpose, c.id]));

    await expect(applyDomainDns(admin, d.id, [ids.mx])).rejects.toThrow(/writes are disabled/);
    await expect(setDnsWrites(admin, acc.id, true)).rejects.toThrow(/Only an owner/);
    await setDnsWrites(owner, acc.id, true);
    expect(cf.calls.filter((c) => !c.startsWith('GET'))).toEqual([]); // nothing written so far

    const r = await applyDomainDns(admin, d.id, [ids.spf, ids.dmarc, ids.dkim, '0123456789abcdef']);
    expect(r.results.map((x) => x.status)).toEqual(['applied', 'applied', 'applied', 'stale']);
    expect(zone.find((x) => x.type === 'TXT' && x.name === 'acme.example')!.content).toBe('v=spf1 include:_spf.google.com include:_spf.mail.example ~all');
    expect(zone.some((x) => x.type === 'MX')).toBe(false); // not approved → not written
    expect(zone.find((x) => x.name === 'mi202611._domainkey.acme.example')!.content).toMatch(/^v=DKIM1; k=rsa; p=MII/);

    const again = await planDomainDns(orgId, d.id);
    expect(again.changes.map((c) => c.purpose)).toEqual(['mx']); // idempotent: applied items are gone from the plan

    const hist = await dnsHistory(orgId, d.id);
    const spfChange = hist.find((h) => h.record_type === 'TXT' && h.record_name === 'acme.example')!;
    const dmarcChange = hist.find((h) => h.record_name === '_dmarc.acme.example')!;
    await rollbackDnsChange(admin, spfChange.id);
    await rollbackDnsChange(admin, dmarcChange.id);
    expect(zone.find((x) => x.type === 'TXT' && x.name === 'acme.example')!.content).toBe('v=spf1 include:_spf.google.com ~all');
    expect(zone.some((x) => x.name === '_dmarc.acme.example')).toBe(false); // we created it, so rollback may delete it
    await expect(rollbackDnsChange(admin, spfChange.id)).rejects.toThrow(/Only applied/);
    expect(await one(`SELECT count(*)::int AS n FROM audit_logs WHERE action IN ('dns.apply','dns.rollback','dns_account.writes_enabled')`)).toEqual({ n: 4 });
  });

  it('DKIM keys sign and verify: the published TXT matches the private key in the vault', async () => {
    const owner = actorFor(orgId, 'owner');
    const d = await createDomain(owner, { name: 'sign.example' });
    const k = await createDkimKey(owner, d.id, 'sel1');
    expect(k.dnsName).toBe('sel1._domainkey.sign.example');
    const row = await one(`SELECT private_credential_id, public_txt FROM dkim_keys WHERE id=$1`, [k.id]);
    const priv = await reveal(getPool(), row!.private_credential_id);
    const pub = crypto.createPublicKey({ key: Buffer.from(/p=([A-Za-z0-9+/=]+)/.exec(row!.public_txt)![1], 'base64'), format: 'der', type: 'spki' });
    const sig = crypto.sign('sha256', Buffer.from('dkim test'), priv);
    expect(crypto.verify('sha256', Buffer.from('dkim test'), pub, sig)).toBe(true);
    expect((pub as any).asymmetricKeyDetails.modulusLength).toBe(2048);
    expect(await one(`SELECT dkim_selector FROM domains WHERE id=$1`, [d.id])).toEqual({ dkim_selector: 'sel1' });
    expect(JSON.stringify(await q(`SELECT * FROM dkim_keys`))).not.toContain('PRIVATE KEY');
  });
});

describe('reputation monitoring', () => {
  let orgId: string;
  beforeEach(async () => { orgId = await resetDb(); });
  // Lists answer their always-listed test entries unless a test overrides them.
  const TEST_POINTS: Record<string, string[]> = {
    '2.0.0.127.zen.spamhaus.org': ['127.0.0.2'], '2.0.0.127.bl.spamcop.net': ['127.0.0.2'], '2.0.0.127.b.barracudacentral.org': ['127.0.0.2'],
    '2.0.0.127.psbl.surriel.com': ['127.0.0.2'], 'dbltest.com.dbl.spamhaus.org': ['127.0.1.2'], 'test.surbl.org.multi.surbl.org': ['127.0.0.254'],
  };
  const lookup = (answers: Record<string, string[]>, ptr: Record<string, string[]> = {}): Lookup => {
    const all = { ...TEST_POINTS, ...answers };
    return { a: async (n) => all[n] ?? [], reverse: async (ip) => ptr[ip] ?? [] };
  };

  it('auto-pauses a newly listed domain once, records listing/delisting, and never auto-resumes', async () => {
    const a = actorFor(orgId);
    const p = await createProvider(a, { name: 'P', kind: 'manual', config: {}, smtpHost: 'smtp.p.example', smtpPort: 587, smtpSecurity: 'starttls' });
    const d = await createDomain(a, { name: 'listed.example', providerId: p.id });
    const m = await registerMailbox(a, { email: 'x@listed.example', providerId: p.id, smtpPassword: 'pw-123456' });
    await q(`UPDATE mailboxes SET status='active', sending_status='enabled' WHERE id=$1`, [m.id]);
    await q(`UPDATE domains SET status='active' WHERE id=$1`, [d.id]);

    const listed = lookup({ 'listed.example.dbl.spamhaus.org': ['127.0.1.2'] });
    const r1 = await checkDomainReputation(orgId, d.id, listed);
    expect(r1.transitions).toEqual([{ list: 'dbl.spamhaus.org', event: 'listed', detail: 'Spamhaus DBL 127.0.1.2' }]);
    expect(await one(`SELECT status, sending_status, paused_reason FROM mailboxes`)).toMatchObject({ status: 'paused', sending_status: 'paused', paused_reason: expect.stringMatching(/dbl\.spamhaus\.org/) });
    expect(await one(`SELECT status FROM domains`)).toEqual({ status: 'warning' });
    expect((await checkDomainReputation(orgId, d.id, listed)).transitions).toEqual([]); // still listed: no duplicate event
    const r3 = await checkDomainReputation(orgId, d.id, lookup({}));
    expect(r3.transitions.map((t) => t.event)).toEqual(['delisted']);
    expect(await one(`SELECT sending_status FROM mailboxes`)).toEqual({ sending_status: 'paused' }); // operator resumes
    expect((await q(`SELECT event, action_taken FROM reputation_events ORDER BY id`)).map((e) => `${e.event}:${e.action_taken}`))
      .toEqual(['listed:paused 1 mailbox(es)', 'delisted:none (resume manually)']);
  });

  it('reports a Spamhaus public-resolver refusal as an error, not as clean', async () => {
    const a = actorFor(orgId);
    const d = await createDomain(a, { name: 'refused.example' });
    const r = await checkDomainReputation(orgId, d.id, lookup({ 'refused.example.dbl.spamhaus.org': ['127.255.255.254'] }));
    expect(r.results.find((x) => x.list === 'dbl.spamhaus.org')).toMatchObject({ status: 'error', detail: expect.stringMatching(/refused/) });
    expect(r.transitions).toEqual([]);
  });

  it('checks IP blocklists (alert only) and forward-confirmed reverse DNS', async () => {
    const a = actorFor(orgId);
    const ip = await addSendingIp(a, { ip: '192.0.2.10', expectedPtr: 'mta1.mail.example' });
    const lk = lookup({ '10.2.0.192.zen.spamhaus.org': ['127.0.0.3'], 'mta1.mail.example': ['192.0.2.10'] }, { '192.0.2.10': ['mta1.mail.example.'] });
    const r = await checkIpReputation(orgId, ip.id, lk);
    expect(r.ptr).toEqual({ names: ['mta1.mail.example'], fcrdns: true, matchesExpected: true });
    expect(r.transitions.map((t) => t.list)).toEqual(['zen.spamhaus.org']);
    expect(await one(`SELECT action_taken FROM reputation_events`)).toEqual({ action_taken: 'alert only' });
    expect((await checkPtr('192.0.2.10', lookup({}, { '192.0.2.10': ['spoofed.example'] }))).fcrdns).toBe(false);
  });

  it('reports a list as an error when its always-listed test entry does not answer (no false "clean")', async () => {
    const a = actorFor(orgId);
    const d = await createDomain(a, { name: 'silent.example' });
    // Simulates Spamhaus via a public resolver: NXDOMAIN for everything, including dbltest.com.
    const r = await checkDomainReputation(orgId, d.id, lookup({ 'dbltest.com.dbl.spamhaus.org': [] }));
    expect(r.results.find((x) => x.list === 'dbl.spamhaus.org')).toMatchObject({ status: 'error', detail: expect.stringMatching(/not answering from this resolver/) });
    expect(r.results.find((x) => x.list === 'multi.surbl.org')!.status).toBe('clean');
  });
});

describe('bulk allocation planner', () => {
  let orgId: string;
  let restore: () => void;
  beforeEach(async () => {
    orgId = await resetDb();
    restore?.();
    // A provider that can create mailboxes (the real adapters need external services).
    restore = overrideAdapterFactory('maildoso', () => ({
      kind: 'maildoso', capabilities: { createMailbox: true, lookupMailbox: true, listMailboxes: false, listDomains: false, asyncCreation: false, returnsPasswords: false },
      createBlockedReason: () => null, healthCheck: async () => ({ ok: true, message: '' }), lookupMailbox: async () => null,
      createMailbox: async (r) => ({ externalId: r.email, email: r.email, state: 'active' }), listMailboxes: async () => [], listDomains: async () => [],
    }));
  });

  it('spreads real identities evenly over ready domains with free capacity and skips taken addresses', async () => {
    const a = actorFor(orgId);
    const p = await createProvider(a, { name: 'Creatable', kind: 'maildoso', config: {}, smtpHost: 'smtp.x.example', smtpPort: 587, smtpSecurity: 'starttls', maxMailboxesPerDomain: 4 });
    const manual = await createProvider(a, { name: 'Manual', kind: 'manual', config: {} });
    const ds = [];
    for (const n of ['a-one.example', 'b-two.example', 'c-three.example']) ds.push(await createDomain(a, { name: n, providerId: p.id, mailboxCapacity: 4 }));
    await createDomain(a, { name: 'd-manual.example', providerId: manual.id });
    const notReady = await createDomain(a, { name: 'e-dns-pending.example', providerId: p.id });
    await q(`UPDATE domains SET status='active' WHERE id = ANY($1)`, [ds.map((d) => d.id)]);
    void notReady;
    // One existing mailbox: ana.lee is taken on a-one
    await q(`INSERT INTO mailboxes (org_id, domain_id, provider_id, email, local_part, status) VALUES ($1,$2,$3,'ana.lee@a-one.example','ana.lee','active')`, [orgId, ds[0].id, p.id]);

    const people = ['Ana Lee', 'Bo Chen', 'Cy Diaz', 'Dee Ray', 'Eli Moss', 'Fay Kim', 'Gus Hill', 'Hal Ito', 'Ivy Ng', 'Jo Park', 'Kai Lund', 'Lu Wong']
      .map((n) => ({ firstName: n.split(' ')[0], lastName: n.split(' ')[1] }));
    const plan = await planAllocation(orgId, { identities: people });
    expect(plan.summary).toMatchObject({ requested: 12, allocated: 11, domainsUsed: 3, unallocated: 1, freeSlots: 11 });
    const sizes = plan.allocation.map((x) => x.mailboxes.length).sort();
    expect(sizes).toEqual([3, 4, 4]); // a-one had 1 used → 3 free
    expect(plan.allocation.find((x) => x.domain === 'a-one.example')!.mailboxes.map((m) => m.localPart)).not.toContain('ana.lee');
    expect(plan.excluded.map((e) => e.domain).sort()).toEqual(['d-manual.example', 'e-dns-pending.example']);

    const applied = await applyAllocation(a, { identities: people.slice(0, 6), label: 'Wave 1' });
    expect(applied.batches.reduce((s, b) => s + (b.queued ?? 0), 0)).toBe(6);
    expect(await one(`SELECT count(*)::int AS n FROM mailboxes WHERE status='provisioning'`)).toEqual({ n: 6 });
  });
});
