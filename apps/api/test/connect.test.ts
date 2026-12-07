import crypto from 'node:crypto';
import { afterAll, afterEach, beforeEach, describe, expect, it } from 'vitest';
import { closePool, one, q } from '../src/db/pool.js';
import { CloudflareClient, type CfRecord } from '../src/lib/cloudflare.js';
import { DigitalOceanClient } from '../src/lib/dnsProviders/digitalocean.js';
import { GoDaddyClient } from '../src/lib/dnsProviders/godaddy.js';
import { PorkbunClient } from '../src/lib/dnsProviders/porkbun.js';
import { buildTemplate, generateSigningKey, publicKeyRecords } from '../src/lib/domainConnect.js';
import { classifyNameservers, detectDnsProvider, type NsLookup } from '../src/lib/nsDetect.js';
import { InstantlyClient, SmartleadClient } from '../src/lib/sendingTools.js';
import { closeQueues } from '../src/queue/queues.js';
import {
  _setDnsClientFactory, _setNsLookup, autoLinkDomains, createDnsAccount, createZoneRecord, deleteZoneRecord, dnsHistory, linkDomain,
  listZoneRecords, rollbackDnsChange, setDnsWrites, updateZoneRecord,
} from '../src/services/dnsAutomation.js';
import { _setDomainConnectConfig, _setDomainConnectDeps, completeDomainConnect, connectOverview, startDomainConnect } from '../src/services/domainConnect.js';
import { createDkimKey } from '../src/services/dkim.js';
import { createDomain } from '../src/services/domains.js';
import { registerMailbox } from '../src/services/mailboxes.js';
import { createProvider } from '../src/services/providers.js';
import { _setToolFactory, createToolAccount, exportToolCsv, getPushRun, pushPreview, runPush, startPush, verifyToolAccount } from '../src/services/toolExport.js';
import { actorFor, fakeDns, resetDb } from './helpers.js';

let orgId: string;
beforeEach(async () => { orgId = await resetDb(); });
afterEach(() => { _setDnsClientFactory(null); _setNsLookup(null); _setDomainConnectDeps(null); _setDomainConnectConfig(undefined); _setToolFactory(null); });
afterAll(async () => { await closeQueues(); await closePool(); });

const json = (status: number, body: unknown) => new Response(body === null ? null : JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });

/** Minimal Cloudflare v4 fake holding several zones. */
function fakeCf(zones: Record<string, CfRecord[]>) {
  const ok = (result: unknown) => json(200, { success: true, errors: [], result });
  return (async (url: string, init: RequestInit) => {
    const u = new URL(url); const m = init.method!; const path = u.pathname.replace('/client/v4', '');
    if (path === '/user/tokens/verify') return ok({ id: 't', status: 'active' });
    if (path === '/zones') { const n = u.searchParams.get('name')!; return ok(zones[n] ? [{ id: `zone-${n}`, name: n, status: 'active' }] : []); }
    const mm = /^\/zones\/zone-([^/]+)\/dns_records(?:\/(.+))?$/.exec(path)!;
    const recs = zones[mm[1]];
    if (m === 'GET') return ok(recs.filter((r) => (!u.searchParams.get('type') || r.type === u.searchParams.get('type')) && (!u.searchParams.get('name') || r.name === u.searchParams.get('name'))));
    const body = init.body ? JSON.parse(String(init.body)) : {};
    if (m === 'POST') { const r = { id: crypto.randomUUID(), ttl: 1, ...body }; recs.push(r); return ok(r); }
    const i = recs.findIndex((r) => r.id === mm[2]);
    if (m === 'PUT') { recs[i] = { ...recs[i], ...body }; return ok(recs[i]); }
    if (m === 'DELETE') { recs.splice(i, 1); return ok({ id: mm[2] }); }
    return json(405, { success: false, errors: [] });
  }) as unknown as typeof fetch;
}
const rec = (type: string, name: string, content: string, priority?: number): CfRecord => ({ id: crypto.randomUUID(), type, name, content, ttl: 1, ...(priority !== undefined ? { priority } : {}) });
const nsFake = (map: Record<string, string[]>, txt: Record<string, string[]> = {}): NsLookup => ({ ns: async (n) => map[n] ?? [], txt: async (n) => txt[n] ?? [] });

describe('DNS host detection from nameservers', () => {
  it('names the provider and whether we have an API adapter', () => {
    expect(classifyNameservers(['ada.ns.cloudflare.com.', 'bob.ns.cloudflare.com'])).toMatchObject({ kind: 'cloudflare', apiSupported: true });
    expect(classifyNameservers(['ns07.domaincontrol.com', 'ns08.domaincontrol.com'])).toMatchObject({ kind: 'godaddy', apiSupported: true });
    expect(classifyNameservers(['ns1.digitalocean.com', 'ns2.digitalocean.com'])).toMatchObject({ kind: 'digitalocean' });
    expect(classifyNameservers(['curitiba.ns.porkbun.com', 'fortaleza.ns.porkbun.com'])).toMatchObject({ kind: 'porkbun' });
    expect(classifyNameservers(['dns1.registrar-servers.com', 'dns2.registrar-servers.com'])).toMatchObject({ kind: 'namecheap', apiSupported: false });
    expect(classifyNameservers(['ns-1.awsdns-01.org', 'ns-2.awsdns-02.co.uk'])).toMatchObject({ kind: 'route53' });
    expect(classifyNameservers(['ns1.example-host.net'])).toMatchObject({ kind: null, label: 'Unknown (example-host.net)' });
    expect(classifyNameservers(['ada.ns.cloudflare.com', 'ns1.other.net'])).toMatchObject({ kind: 'cloudflare', apiSupported: false });
  });
  it('walks up from a subdomain to the zone that has NS records', async () => {
    const det = await detectDnsProvider('mail.acme.example', nsFake({ 'acme.example': ['a.ns.cloudflare.com', 'b.ns.cloudflare.com'] }));
    expect(det.kind).toBe('cloudflare');
  });
});

describe('automatic linking (read-only)', () => {
  it('detects each domain and links it to the API account that holds its zone', async () => {
    const owner = actorFor(orgId, 'owner');
    const p = await createProvider(owner, { name: 'Own', kind: 'manual', config: {} });
    const a = await createDomain(owner, { name: 'cf-one.example', providerId: p.id });
    const b = await createDomain(owner, { name: 'cf-missing.example', providerId: p.id });
    const c = await createDomain(owner, { name: 'gd.example', providerId: p.id });
    const d = await createDomain(owner, { name: 'nc.example', providerId: p.id });
    _setNsLookup(nsFake({
      'cf-one.example': ['x.ns.cloudflare.com'], 'cf-missing.example': ['x.ns.cloudflare.com'],
      'gd.example': ['ns1.domaincontrol.com'], 'nc.example': ['dns1.registrar-servers.com'],
    }));
    const zones = { 'cf-one.example': [] as CfRecord[] };
    _setDnsClientFactory((kind, secret) => new CloudflareClient(JSON.parse(secret).token, fakeCf(zones)));
    await createDnsAccount(owner, { name: 'CF', kind: 'cloudflare', credentials: { token: 'cf-token-0123456789' } });

    const r = await autoLinkDomains(owner);
    const by = Object.fromEntries(r.results.map((x) => [x.domain, x.result]));
    expect(by).toEqual({ 'cf-one.example': 'linked', 'cf-missing.example': 'not_found', 'gd.example': 'no_account', 'nc.example': 'no_api' });
    expect(await one(`SELECT dns_zone_id, dns_provider, dns_detected_kind FROM domains WHERE id=$1`, [a.id])).toEqual({ dns_zone_id: 'zone-cf-one.example', dns_provider: 'Cloudflare', dns_detected_kind: 'cloudflare' });
    expect((await one(`SELECT dns_provider FROM domains WHERE id=$1`, [d.id]))!.dns_provider).toBe('Namecheap');
    void b; void c;
    // Running again reports the link instead of redoing it.
    expect((await autoLinkDomains(owner, [a.id])).results[0].result).toBe('already_linked');
  });

  it('refuses unknown provider kinds and incomplete credentials', async () => {
    const owner = actorFor(orgId, 'owner');
    await expect(createDnsAccount(owner, { name: 'X', kind: 'namecheap', credentials: { token: 'abcdefghijk' } })).rejects.toThrow(/No API adapter/);
    await expect(createDnsAccount(owner, { name: 'P', kind: 'porkbun', credentials: { apiKey: 'pk1_0123456789' } })).rejects.toThrow(/Secret API key is required/);
  });
});

describe('DNS record manager', () => {
  async function linked(zone: CfRecord[]) {
    const owner = actorFor(orgId, 'owner'), admin = actorFor(orgId, 'admin');
    _setDnsClientFactory((kind, secret) => new CloudflareClient(JSON.parse(secret).token, fakeCf({ 'acme.example': zone })));
    const p = await createProvider(owner, { name: 'Own', kind: 'manual', config: {} });
    const d = await createDomain(owner, { name: 'acme.example', providerId: p.id });
    const acc = await createDnsAccount(owner, { name: 'CF', kind: 'cloudflare', credentials: { token: 'cf-token-0123456789' } });
    await linkDomain(owner, d.id, acc.id);
    return { owner, admin, d, acc };
  }

  it('lists the live zone and refuses writes until an owner enables them', async () => {
    const zone = [rec('A', 'acme.example', '192.0.2.1'), rec('TXT', 'acme.example', '"v=spf1 include:_spf.google.com ~all"'), rec('NS', 'acme.example', 'a.ns.cloudflare.com')];
    const { admin, owner, d, acc } = await linked(zone);
    const l = await listZoneRecords(orgId, d.id);
    expect(l.records.map((r) => `${r.type}:${r.editable}:${r.sensitive}`)).toEqual(['NS:false:false', 'A:true:false', 'TXT:true:true']);
    expect(l.records[2].content).toBe('v=spf1 include:_spf.google.com ~all');
    await expect(createZoneRecord(admin, d.id, { type: 'A', name: 'www', content: '192.0.2.2' })).rejects.toThrow(/writes are disabled/);
    await setDnsWrites(owner, acc.id, true);
    const created = await createZoneRecord(admin, d.id, { type: 'A', name: 'www', content: '192.0.2.2' });
    expect(zone.find((r) => r.id === created.id)).toMatchObject({ name: 'www.acme.example', content: '192.0.2.2' });
  });

  it('blocks edits that would break mail auth and needs explicit confirmation for auth records', async () => {
    const spf = rec('TXT', 'acme.example', 'v=spf1 include:_spf.google.com ~all');
    const zone = [spf, rec('CNAME', 'track.acme.example', 'x.example.net'), rec('TXT', '_dmarc.acme.example', 'v=DMARC1; p=none')];
    const { admin, owner, d, acc } = await linked(zone);
    await setDnsWrites(owner, acc.id, true);
    await expect(createZoneRecord(admin, d.id, { type: 'TXT', name: '@', content: 'v=spf1 -all', confirmSensitive: true })).rejects.toThrow(/already has an SPF record/);
    await expect(createZoneRecord(admin, d.id, { type: 'TXT', name: '_dmarc', content: 'v=DMARC1; p=reject', confirmSensitive: true })).rejects.toThrow(/already has a DMARC/);
    await expect(createZoneRecord(admin, d.id, { type: 'A', name: 'track', content: '192.0.2.9' })).rejects.toThrow(/is a CNAME/);
    await expect(createZoneRecord(admin, d.id, { type: 'CNAME', name: '@', content: 'x.example.net' })).rejects.toThrow(/apex/);
    await expect(createZoneRecord(admin, d.id, { type: 'A', name: 'other.example.org.', content: '192.0.2.9' })).rejects.toThrow(/inside acme\.example/);
    await expect(createZoneRecord(admin, d.id, { type: 'A', name: 'x', content: 'not-an-ip' })).rejects.toThrow(/IPv4/);
    await expect(updateZoneRecord(admin, d.id, spf.id, { type: 'TXT', name: '@', content: 'v=spf1 include:_spf.google.com include:mail.example ~all' })).rejects.toThrow(/Confirm/);
    await expect(updateZoneRecord(admin, d.id, spf.id, { type: 'MX', name: '@', content: 'mx.example', priority: 10, confirmSensitive: true })).rejects.toThrow(/record type/);
    await expect(createZoneRecord(admin, d.id, { type: 'MX', name: '@', content: 'mx1.mail.example', priority: 10 })).rejects.toThrow(/Confirm/);
  });

  it('logs every manual change and rolls back updates and deletions', async () => {
    const spf = rec('TXT', 'acme.example', 'v=spf1 include:_spf.google.com ~all');
    const mx = rec('MX', 'acme.example', 'old-mx.example', 5);
    const zone = [spf, mx];
    const { admin, owner, d, acc } = await linked(zone);
    await setDnsWrites(owner, acc.id, true);
    await updateZoneRecord(admin, d.id, spf.id, { type: 'TXT', name: '@', content: 'v=spf1 include:_spf.google.com include:_spf.mail.example ~all', confirmSensitive: true });
    expect(zone.find((r) => r.id === spf.id)!.content).toContain('_spf.mail.example');

    await expect(deleteZoneRecord(admin, d.id, mx.id, { name: 'wrong.acme.example', confirmSensitive: true })).rejects.toThrow(/Type the record name/);
    await expect(deleteZoneRecord(admin, d.id, mx.id, { name: 'acme.example' })).rejects.toThrow(/confirm explicitly/);
    await deleteZoneRecord(admin, d.id, mx.id, { name: 'acme.example', confirmSensitive: true });
    expect(zone.find((r) => r.type === 'MX')).toBeUndefined();

    const h = await dnsHistory(orgId, d.id);
    expect(h.map((x) => `${x.action}:${x.status}:${x.source}`)).toEqual(['delete:applied:manual', 'update:applied:manual']);
    await rollbackDnsChange(admin, Number(h[0].id));
    expect(zone.find((r) => r.type === 'MX')).toMatchObject({ content: 'old-mx.example', priority: 5 });
    await rollbackDnsChange(admin, Number(h[1].id));
    expect(zone.find((r) => r.id === spf.id)!.content).toBe('v=spf1 include:_spf.google.com ~all');
    expect((await one(`SELECT count(*)::int AS n FROM audit_logs WHERE action LIKE 'dns.record_%'`))!.n).toBe(2);
  });
});

describe('provider adapters speak each documented API', () => {
  it('DigitalOcean: FQDN filter, relative names back, MX target with trailing dot', async () => {
    const calls: Array<{ m: string; url: string; body?: any }> = [];
    const f = (async (url: string, init: RequestInit) => {
      calls.push({ m: init.method ?? 'GET', url, body: init.body ? JSON.parse(String(init.body)) : undefined });
      if ((init.headers as any).Authorization !== 'Bearer do-token') return json(401, { id: 'unauthorized', message: 'Unable to authenticate you' });
      const u = new URL(url);
      if (u.pathname === '/v2/domains/acme.example') return json(200, { domain: { name: 'acme.example', ttl: 1800 } });
      if (u.pathname === '/v2/domains/acme.example/records' && (init.method ?? 'GET') === 'GET') return json(200, { domain_records: [{ id: 11, type: 'MX', name: '@', data: 'mx.acme.example', priority: 10, ttl: 1800 }], meta: { total: 1 } });
      if (u.pathname === '/v2/domains/acme.example/records') return json(201, { domain_record: { id: 12, ...JSON.parse(String(init.body)) } });
      if (u.pathname === '/v2/domains/acme.example/records/12' && init.method === 'DELETE') return new Response(null, { status: 204 });
      return json(404, { id: 'not_found', message: 'The resource you were accessing could not be found.' });
    }) as unknown as typeof fetch;
    const c = new DigitalOceanClient('do-token', f);
    const zone = (await c.findZone('mail.acme.example'))!;
    expect(zone.name).toBe('acme.example');
    expect(await c.listRecords(zone, 'MX', 'acme.example')).toEqual([{ id: '11', type: 'MX', name: 'acme.example', content: 'mx.acme.example', priority: 10, ttl: 1800 }]);
    expect(calls.at(-1)!.url).toContain('name=acme.example');
    const created = await c.createRecord(zone, { type: 'MX', name: 'acme.example', content: 'mx1.mail.example', priority: 10 });
    expect(calls.at(-1)!.body).toMatchObject({ type: 'MX', name: '@', data: 'mx1.mail.example.', priority: 10 });
    expect(created).toMatchObject({ id: '12', name: 'acme.example', content: 'mx1.mail.example' });
    await c.deleteRecord(zone, '12');
    await expect(new DigitalOceanClient('bad', f).verify()).rejects.toThrow(/401/);
  });

  it('Porkbun: header auth, subdomain-only names, string ids', async () => {
    const bodies: any[] = [];
    const f = (async (url: string, init: RequestInit) => {
      const h = init.headers as any; const u = new URL(url); bodies.push({ path: u.pathname, body: JSON.parse(String(init.body)) });
      if (h['X-API-Key'] !== 'pk1_x' || h['X-Secret-API-Key'] !== 'sk1_y') return json(400, { status: 'ERROR', message: 'Invalid API key.' });
      if (u.pathname.endsWith('/ping')) return json(200, { status: 'SUCCESS', yourIp: '198.51.100.1' });
      if (u.pathname.endsWith('/dns/retrieve/acme.example')) return json(200, { status: 'SUCCESS', records: [{ id: '106926659', name: '_dmarc.acme.example', type: 'TXT', content: 'v=DMARC1; p=none', ttl: '600', prio: null }] });
      if (u.pathname.endsWith('/dns/retrieve/locked.example')) return json(400, { status: 'ERROR', code: 'API_ACCESS_DISABLED', message: 'API access is not enabled for this domain.' });
      if (u.pathname.endsWith('/dns/create/acme.example')) return json(200, { status: 'SUCCESS', id: 106926700 });
      return json(400, { status: 'ERROR', message: 'Invalid domain.' });
    }) as unknown as typeof fetch;
    const c = new PorkbunClient('pk1_x', 'sk1_y', f);
    expect(await c.verify()).toBe('API key accepted');
    const zone = (await c.findZone('acme.example'))!;
    expect(await c.listRecords(zone, 'TXT', '_dmarc.acme.example')).toEqual([{ id: '106926659', type: 'TXT', name: '_dmarc.acme.example', content: 'v=DMARC1; p=none', priority: undefined, ttl: 600 }]);
    const r = await c.createRecord(zone, { type: 'TXT', name: 'acme.example', content: 'v=spf1 ~all' });
    expect(bodies.at(-1)!.body).toEqual({ name: '', type: 'TXT', content: 'v=spf1 ~all', ttl: '600' });
    expect(r.id).toBe('106926700');
    await expect(c.findZone('locked.example')).rejects.toThrow(/API access is off/);
  });

  it('GoDaddy v3: bearer token, relative names, record ids', async () => {
    const bodies: any[] = [];
    const f = (async (url: string, init: RequestInit) => {
      if ((init.headers as any).Authorization !== 'Bearer gd-pat') return json(401, { code: 'UNABLE_TO_AUTHENTICATE', message: 'Unauthorized' });
      const u = new URL(url); if (init.body) bodies.push(JSON.parse(String(init.body)));
      if (u.pathname === '/v3/domains/zones/acme.example/dns-records' && (init.method ?? 'GET') === 'GET') return json(200, { records: [{ recordId: 'r1', name: '@', type: 'MX', data: 'mx.acme.example', priority: 10, ttl: 3600 }] });
      if (u.pathname === '/v3/domains/zones/acme.example/dns-records') return json(201, { recordId: 'r2', ...JSON.parse(String(init.body)) });
      return json(404, { code: 'NOT_FOUND', message: 'Zone not found' });
    }) as unknown as typeof fetch;
    const c = new GoDaddyClient('gd-pat', f);
    const zone = (await c.findZone('www.acme.example'))!;
    expect(zone.name).toBe('acme.example');
    expect((await c.listAll(zone))[0]).toMatchObject({ id: 'r1', name: 'acme.example', content: 'mx.acme.example', priority: 10 });
    expect(await c.createRecord(zone, { type: 'TXT', name: '_dmarc.acme.example', content: 'v=DMARC1; p=none' })).toMatchObject({ id: 'r2', name: '_dmarc.acme.example' });
    expect(bodies.at(-1)).toMatchObject({ name: '_dmarc', type: 'TXT', data: 'v=DMARC1; p=none' });
  });
});

describe('Domain Connect', () => {
  const key = generateSigningKey();
  const cfg = { providerId: 'mailinfra.example', providerName: 'MailInfra', serviceId: 'mailbox-auth', keyDomain: 'mailinfra.example', keyHost: '_dck1', privateKeyPem: key.privateKeyPem, redirectDomain: 'panel.example' };

  function dcFetch(templateKnown: boolean) {
    return (async (url: string) => {
      const u = new URL(url);
      if (u.host === 'api.dnsprovider.example' && u.pathname === '/v2/acme.example/settings')
        return json(200, { providerId: 'dnsprovider.example', providerName: 'ExampleDNS', urlAPI: 'https://api.dnsprovider.example', urlSyncUX: 'https://connect.dnsprovider.example' });
      if (u.pathname === '/v2/domainTemplates/providers/mailinfra.example/services/mailbox-auth') return templateKnown ? json(200, { version: 1 }) : json(404, null);
      return json(404, null);
    }) as unknown as typeof fetch;
  }

  async function setup(dnsState: { mx?: Record<string, Array<{ exchange: string; priority: number }>>; txt?: Record<string, string[]> }) {
    const owner = actorFor(orgId, 'owner'), admin = actorFor(orgId, 'admin');
    const p = await createProvider(owner, { name: 'Own MTA', kind: 'manual', config: {}, expectedMx: ['mx1.mail.example'], spfInclude: '_spf.mail.example' });
    const d = await createDomain(owner, { name: 'acme.example', providerId: p.id });
    await createDkimKey(owner, d.id, 'mi1');
    _setNsLookup(nsFake({ 'acme.example': ['ns1.dnsprovider.example'] }));
    const live: { mx: Record<string, Array<{ exchange: string; priority: number }>>; txt: Record<string, string[]> } = { mx: { ...(dnsState.mx ?? {}) }, txt: { '_domainconnect.acme.example': ['api.dnsprovider.example'], ...(dnsState.txt ?? {}) } };
    _setDomainConnectDeps({ lookups: () => [fakeDns(live)] });
    return { owner, admin, d, live };
  }

  it('is reported honestly when our template is not onboarded or the panel is not configured', async () => {
    const { d } = await setup({});
    _setDomainConnectConfig(cfg);
    _setDomainConnectDeps({ fetch: dcFetch(false) });
    let o = await connectOverview(orgId, d.id, { refresh: true });
    expect(o.domainConnect).toMatchObject({ status: 'template_missing', providerName: 'ExampleDNS' });
    expect(o.recommended).toBe('manual');
    expect(o.manual.records.map((r) => `${r.group}:${r.present}`)).toEqual(['mx:false', 'spf:false', 'dkim:false', 'dmarc:false']);
    _setDomainConnectConfig(null);
    o = await connectOverview(orgId, d.id, { refresh: true });
    expect(o.domainConnect.status).toBe('not_configured');
    await expect(startDomainConnect(actorFor(orgId, 'admin'), d.id)).rejects.toThrow(/not configured/);
  });

  it('builds a signed apply link that leaves out groups that would replace existing records', async () => {
    const { admin, d } = await setup({ mx: { 'acme.example': [{ exchange: 'aspmx.l.google.com', priority: 1 }] }, txt: { 'acme.example': ['v=spf1 include:_spf.google.com ~all'] } });
    _setDomainConnectConfig(cfg);
    _setDomainConnectDeps({ fetch: dcFetch(true) });
    const o = await connectOverview(orgId, d.id, { refresh: true });
    expect(o.domainConnect).toMatchObject({ status: 'available', groups: ['spf', 'dkim', 'dmarc'] });
    expect(o.skippedGroups[0]).toMatchObject({ group: 'mx' });
    expect(o.recommended).toBe('domain_connect');

    const r = await startDomainConnect(admin, d.id);
    const url = new URL(r.url);
    expect(url.origin + url.pathname).toBe('https://connect.dnsprovider.example/v2/domainTemplates/providers/mailinfra.example/services/mailbox-auth/apply');
    expect(url.searchParams.get('groupId')).toBe('spf,dkim,dmarc');
    expect(url.searchParams.get('mx')).toBeNull();
    expect(url.searchParams.get('spfinclude')).toBe('_spf.mail.example');
    expect(url.searchParams.get('redirect_uri')).toMatch(/\/dns\/connect-return$/);
    expect(url.searchParams.get('key')).toBe('_dck1');
    // The signature verifies against our public key over the query string without sig/key.
    const signed = r.url.split('?')[1].split('&sig=')[0];
    expect(crypto.verify('sha256', Buffer.from(signed), key.publicKeyPem, Buffer.from(url.searchParams.get('sig')!, 'base64'))).toBe(true);
    expect((await one(`SELECT status, groups FROM domain_connect_sessions`))).toEqual({ status: 'started', groups: ['spf', 'dkim', 'dmarc'] });
  });

  it('trusts public DNS, not the redirect, when the owner comes back', async () => {
    const { admin, d, live } = await setup({});
    _setDomainConnectConfig(cfg);
    _setDomainConnectDeps({ fetch: dcFetch(true) });
    const r = await startDomainConnect(admin, d.id);
    const state = new URL(r.url).searchParams.get('state')!;
    // Owner approved, but only MX and DMARC have propagated so far.
    live.mx['acme.example'] = [{ exchange: 'mx1.mail.example', priority: 10 }];
    live.txt['_dmarc.acme.example'] = ['v=DMARC1; p=none; adkim=r; aspf=r'];
    const back = await completeDomainConnect(admin, { state });
    expect(back.status).toBe('incomplete');
    expect(back.message).toMatch(/spf, dkim/);
    expect((await completeDomainConnect(admin, { state })).status).toBe('incomplete'); // idempotent

    const r2 = await startDomainConnect(admin, d.id);
    const back2 = await completeDomainConnect(admin, { state: new URL(r2.url).searchParams.get('state')!, error: 'access_denied' });
    expect(back2).toMatchObject({ status: 'error', message: 'The change was cancelled at the DNS provider' });
    await expect(completeDomainConnect(admin, { state: 'x'.repeat(30) })).rejects.toThrow(/not found/);
  });

  it('produces a template that follows the spec guidance and chunked public-key records', () => {
    const t = buildTemplate(cfg);
    expect(t.syncPubKeyDomain).toBe('mailinfra.example');
    expect(t.records.find((r) => r.groupId === 'spf')).toMatchObject({ type: 'SPFM', spfRules: 'include:%spfinclude%' });
    expect(t.records.find((r) => r.groupId === 'dmarc')).toMatchObject({ txtConflictMatchingMode: 'Prefix', txtConflictMatchingPrefix: 'v=DMARC1' });
    const recs = publicKeyRecords(key.publicKeyPem);
    expect(recs.length).toBeGreaterThan(1);
    expect(recs[0]).toMatch(/^p=1,a=RS256,d=/);
  });
});

describe('pushing mailboxes to sending tools', () => {
  const PASSWORD = 'Super-Secret-pass-77';

  async function mailboxes() {
    const a = actorFor(orgId, 'owner');
    const p = await createProvider(a, { name: 'Maildoso', kind: 'manual', config: {}, smtpHost: 'smtp.p.example', smtpPort: 587, smtpSecurity: 'starttls', imapHost: 'imap.p.example', imapPort: 993 });
    await createDomain(a, { name: 'send.example', providerId: p.id, mailboxCapacity: 20 });
    const ids: string[] = [];
    const names: Array<[string | null, string | null]> = [['Anna', 'X'], ['Mark', 'Turner'], [null, null], ['Jo', 'Kim']];
    for (const [i, [firstName, lastName]] of names.entries()) {
      ids.push((await registerMailbox(a, { email: `m${i}@send.example`, providerId: p.id, firstName, lastName, smtpPassword: PASSWORD })).id);
    }
    await q(`UPDATE mailboxes SET auth_status='ok', status='active' WHERE id = ANY($1::uuid[])`, [ids.slice(0, 3)]); // m3 not verified
    return { a, p, ids };
  }

  it('Instantly: previews blockers, pushes verified mailboxes once, and never leaks the password', async () => {
    const { a, ids } = await mailboxes();
    const created: any[] = [];
    const f = (async (url: string, init: RequestInit) => {
      if ((init.headers as any).Authorization !== 'Bearer inst-key-123456') return json(401, { statusCode: 401, error: 'Unauthorized', message: 'Invalid API key' });
      const u = new URL(url);
      if ((init.method ?? 'GET') === 'GET') return json(200, { items: created.filter((c) => !u.searchParams.get('search') || c.email === u.searchParams.get('search')).map((c) => ({ email: c.email })) });
      const b = JSON.parse(String(init.body));
      if (b.email === 'm1@send.example') return json(400, { statusCode: 400, error: 'Bad Request', message: `SMTP login failed for password ${b.smtp_password}` });
      created.push(b); return json(200, { email: b.email, provider_code: 1 });
    }) as unknown as typeof fetch;
    _setToolFactory((kind, key) => new InstantlyClient(key, f));
    const acc = await createToolAccount(a, { kind: 'instantly', name: 'Instantly main', apiKey: 'inst-key-123456' });
    expect(await verifyToolAccount(a, acc.id)).toMatchObject({ ok: true });

    const prev = await pushPreview(orgId, { toolAccountId: acc.id, mailboxIds: ids });
    expect(prev.summary).toEqual({ total: 4, ready: 2, already: 0, blocked: 2 });
    expect(prev.items.find((i) => i.email === 'm2@send.example')!.reason).toMatch(/first and last name/);
    expect(prev.items.find((i) => i.email === 'm3@send.example')!.reason).toMatch(/login not verified/);

    const run = await startPush(a, { toolAccountId: acc.id, mailboxIds: ids });
    expect(run).toMatchObject({ queued: 2, skipped: 2 });
    await runPush(run.runId, { spacingMs: 0 });
    const r = await getPushRun(orgId, run.runId);
    expect(r).toMatchObject({ status: 'done', pushed: 1, failed: 1 });
    expect(created[0]).toMatchObject({ email: 'm0@send.example', provider_code: 1, smtp_password: PASSWORD, imap_password: PASSWORD, smtp_host: 'smtp.p.example', imap_port: 993, daily_limit: 30 });
    expect(created[0].warmup).toBeUndefined();
    const failed = r.items.find((i: any) => i.email === 'm1@send.example');
    expect(failed.error).toContain('[redacted]');
    // The password is nowhere in our database or audit log.
    const dump = JSON.stringify([await q(`SELECT * FROM tool_pushes`), await q(`SELECT * FROM tool_push_runs`), await q(`SELECT * FROM audit_logs`)]);
    expect(dump).not.toContain(PASSWORD);
    expect(dump).not.toContain('inst-key-123456');
    // A second run skips what is already there.
    expect((await pushPreview(orgId, { toolAccountId: acc.id, mailboxIds: ids })).summary).toMatchObject({ ready: 1, already: 1 });
  });

  it('Smartlead: warm-up stays off, duplicates are recognised, and the key is not echoed', async () => {
    const { a, ids } = await mailboxes();
    const seen: any[] = [];
    const f = (async (url: string, init: RequestInit) => {
      const u = new URL(url);
      if (u.searchParams.get('api_key') !== 'sl-key-abcdef') return json(401, { message: 'Invalid API key' });
      const b = JSON.parse(String(init.body ?? '{}')); seen.push(b);
      if (b.from_email === 'm1@send.example') return json(400, { error: 'ACCOUNT_ALREADY_EXIST', message: 'Email account already exists', emailAccountId: 991 });
      return json(200, { ok: true, message: 'Email account added/updated successfully!', emailAccountId: 1234, warmupKey: 'apple-river-cloud' });
    }) as unknown as typeof fetch;
    _setToolFactory((kind, key) => new SmartleadClient(key, f));
    const acc = await createToolAccount(a, { kind: 'smartlead', name: 'Smartlead', apiKey: 'sl-key-abcdef' });
    const run = await startPush(a, { toolAccountId: acc.id, mailboxIds: ids });
    await runPush(run.runId, { spacingMs: 0 });
    const r = await getPushRun(orgId, run.runId);
    expect(r.items.map((i: any) => `${i.email}:${i.status}:${i.remote_id}`)).toEqual(['m0@send.example:pushed:1234', 'm1@send.example:exists:991']);
    expect(seen[0]).toMatchObject({ from_name: 'Anna X', from_email: 'm0@send.example', password: PASSWORD, warmup_enabled: false, max_email_per_day: 30 });
    _setToolFactory((kind, key) => new SmartleadClient('wrong-key', f));
    const bad = await verifyToolAccount(a, acc.id);
    expect(bad.ok).toBe(false);
    expect(JSON.stringify(bad)).not.toContain('sl-key-abcdef');
  });

  it('CSV layouts match the files Maildoso produces, with passwords empty by default', async () => {
    const { ids } = await mailboxes();
    const inst = await exportToolCsv(orgId, 'instantly', { mailboxIds: ids });
    const lines = inst.csv.trim().split('\n');
    // Headers exactly as in Maildoso's Instantly / Smartlead exports.
    expect(lines[0]).toBe('Email,First Name,Last Name,IMAP Username,IMAP Password,IMAP Host,IMAP Port,SMTP Username,SMTP Password,SMTP Host,SMTP Port,Daily Limit,Warmup Enabled,Warmup Limit,Warmup Increment');
    expect(lines[1]).toBe('m0@send.example,Anna,X,m0@send.example,,imap.p.example,993,m0@send.example,,smtp.p.example,587,30,FALSE,80,4');
    const sl = await exportToolCsv(orgId, 'smartlead', {});
    expect(sl.csv.split('\n')[0]).toBe('from_name,from_email,user_name,password,smtp_host,smtp_port,imap_user_name,imap_password,imap_host,imap_port,custom_tracking_url,max_email_per_day,warmup_enabled,total_warmup_per_day,daily_rampup,reply_rate_percentage,bcc,signature,different_reply_to_address');
    expect(sl.count).toBe(4);
    expect(inst.csv).not.toContain('\r');
    expect(inst.csv + sl.csv).not.toContain(PASSWORD);
    expect(inst.withPassword + sl.withPassword).toBe(0);
  });

  it('includes passwords only when asked, in both password columns', async () => {
    const { ids } = await mailboxes();
    const sl = await exportToolCsv(orgId, 'smartlead', { mailboxIds: ids.slice(0, 1) }, { includePasswords: true });
    const row = sl.csv.trim().split('\n')[1].split(',');
    expect(row.slice(0, 4)).toEqual(['Anna X', 'm0@send.example', 'm0@send.example', PASSWORD]);
    expect(row[7]).toBe(PASSWORD);
    expect(sl.withPassword).toBe(1);
  });

  it('the password export route is owner-only, needs the typed confirmation, is not cached and logs no password', async () => {
    const { buildApp } = await import('../src/app.js');
    const { makeUser } = await import('./helpers.js');
    await mailboxes();
    await makeUser(orgId, 'owner'); await makeUser(orgId, 'admin');
    const app = await buildApp({ logger: false });
    try {
      const login = async (email: string) => {
        const res = await app.inject({ method: 'POST', url: '/api/auth/login', payload: { email, password: 'correct-horse-battery' } });
        const c = res.cookies.find((x: any) => x.name === 'mi_session')!;
        return { cookie: `mi_session=${c.value}`, 'x-csrf-token': res.json().csrfToken as string };
      };
      const admin = await login('admin@example.com');
      const owner = await login('owner@example.com');
      const url = '/api/mailboxes/export/instantly.csv';
      expect((await app.inject({ method: 'POST', url, headers: admin, payload: { confirm: 'INCLUDE PASSWORDS' } })).statusCode).toBe(403);
      expect((await app.inject({ method: 'POST', url, headers: owner, payload: { confirm: 'yes' } })).statusCode).toBe(400);
      const ok = await app.inject({ method: 'POST', url, headers: owner, payload: { confirm: 'INCLUDE PASSWORDS' } });
      expect(ok.statusCode).toBe(200);
      expect(ok.headers['cache-control']).toBe('no-store');
      expect(ok.body).toContain(PASSWORD);
      const plain = await app.inject({ method: 'GET', url, headers: owner });
      expect(plain.body).not.toContain(PASSWORD);
      const logs = await q(`SELECT action, metadata::text AS m FROM audit_logs WHERE action LIKE 'mailbox.export%' ORDER BY created_at`);
      expect(logs.map((l) => l.action)).toEqual(['mailbox.export_with_passwords', 'mailbox.export']);
      expect(logs.map((l) => l.m).join()).not.toContain(PASSWORD);
    } finally { await app.close(); }
  });

  it('the mailbox import reads both Maildoso layouts and ignores the tools\' daily limits', async () => {
    const { csvColumnMapping, importMailboxesCsv } = await import('../src/services/mailboxes.js');
    const { a, p } = await mailboxes();
    const instantly = 'Email,First Name,Last Name,IMAP Username,IMAP Password,IMAP Host,IMAP Port,SMTP Username,SMTP Password,SMTP Host,SMTP Port,Daily Limit,Warmup Enabled,Warmup Limit,Warmup Increment\n'
      + `i1@new-one.example,Ivy,Ng,i1@new-one.example,${PASSWORD},imap.p.example,993,i1@new-one.example,${PASSWORD},smtp.p.example,587,3,TRUE,80,4\n`
      + `i2@new-one.example,Ivo,Lu,i2@new-one.example,Other-imap-pw-9,imap.p.example,993,i2@new-one.example,${PASSWORD},smtp.p.example,587,3,TRUE,80,4\n`;
    const smartlead = 'from_name,from_email,user_name,password,smtp_host,smtp_port,imap_user_name,imap_password,imap_host,imap_port,custom_tracking_url,max_email_per_day,warmup_enabled,total_warmup_per_day,daily_rampup,reply_rate_percentage,bcc,signature,different_reply_to_address\n'
      + `Sam De Wit,s1@new-two.example,s1@new-two.example,${PASSWORD},smtp.p.example,587,s1@new-two.example,${PASSWORD},imap.p.example,993,,50,FALSE,50,50,30,,,\n`;
    expect(csvColumnMapping(instantly.split('\n')[0].split(',')).layout).toBe('instantly');
    expect(csvColumnMapping(smartlead.split('\n')[0].split(',')).layout).toBe('smartlead');

    const preview = await importMailboxesCsv(a, instantly, { providerId: p.id, createMissingDomains: true, dryRun: true });
    expect(preview.results.map((r: any) => r.result)).toEqual(['created', 'invalid']);
    expect(preview.results[1].message).toMatch(/IMAP password differs/);
    expect((await one(`SELECT count(*)::int n FROM mailboxes WHERE email LIKE '%new-one.example'`))!.n).toBe(0);

    await importMailboxesCsv(a, instantly, { providerId: p.id, createMissingDomains: true });
    await importMailboxesCsv(a, smartlead, { providerId: p.id, createMissingDomains: true });
    const rows = await q(`SELECT email, first_name, last_name, smtp_username, smtp_host, smtp_port, smtp_security, imap_host, daily_limit FROM mailboxes WHERE email IN ('i1@new-one.example','s1@new-two.example') ORDER BY email`);
    expect(rows).toEqual([
      { email: 'i1@new-one.example', first_name: 'Ivy', last_name: 'Ng', smtp_username: 'i1@new-one.example', smtp_host: 'smtp.p.example', smtp_port: 587, smtp_security: 'starttls', imap_host: 'imap.p.example', daily_limit: 30 },
      { email: 's1@new-two.example', first_name: 'Sam', last_name: 'De Wit', smtp_username: 's1@new-two.example', smtp_host: 'smtp.p.example', smtp_port: 587, smtp_security: 'starttls', imap_host: 'imap.p.example', daily_limit: 30 },
    ]);
  });
});

