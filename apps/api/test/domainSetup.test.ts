import { afterAll, afterEach, beforeEach, describe, expect, it } from 'vitest';
import { closePool, one, q } from '../src/db/pool.js';
import { _resetRdapCache, lookupRegistrar } from '../src/lib/rdap.js';
import type { NsLookup } from '../src/lib/nsDetect.js';
import { closeQueues } from '../src/queue/queues.js';
import { _setNsLookup } from '../src/services/dnsAutomation.js';
import { _setDomainConnectDeps } from '../src/services/domainConnect.js';
import { autoSetupDomain } from '../src/services/domainSetup.js';
import { createDomain, importDomainsCsv } from '../src/services/domains.js';
import { createProvider, updateProvider } from '../src/services/providers.js';
import { actorFor, fakeDns, resetDb } from './helpers.js';

afterAll(async () => { await closeQueues(); await closePool(); });
afterEach(() => { _setNsLookup(null); _setDomainConnectDeps(null); _resetRdapCache(); });

const nsFake = (map: Record<string, string[]>): NsLookup => ({ ns: async (n) => map[n] ?? [], txt: async () => [] });
const json = (status: number, body: unknown) => new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/rdap+json' } });

/** IANA bootstrap + one registry, shaped like the real responses (entities with role "registrar" and a vCard "fn"). */
function rdapFetch(registry: Record<string, string>, calls: string[] = []) {
  return (async (url: string) => {
    calls.push(url);
    if (url === 'https://data.iana.org/rdap/dns.json') return json(200, { version: '1.0', services: [[['example', 'test'], ['https://rdap.registry.example/v1/']]] });
    const m = url.match(/^https:\/\/rdap\.registry\.example\/v1\/domain\/(.+)$/);
    if (m) {
      const name = decodeURIComponent(m[1]);
      if (!registry[name]) return json(404, { errorCode: 404 });
      return json(200, { ldhName: name, entities: [
        { roles: ['registrant'], vcardArray: ['vcard', [['fn', {}, 'text', 'REDACTED']]] },
        { roles: ['registrar'], vcardArray: ['vcard', [['version', {}, 'text', '4.0'], ['fn', {}, 'text', registry[name]]]], publicIds: [{ type: 'IANA Registrar ID', identifier: '1234' }] },
      ] });
    }
    return json(404, {});
  }) as unknown as typeof fetch;
}

let orgId: string;
beforeEach(async () => { orgId = await resetDb(); });

describe('RDAP registrar lookup', () => {
  it('finds the registrar through the IANA bootstrap, walking up from a subdomain', async () => {
    const calls: string[] = [];
    const f = rdapFetch({ 'acme.example': 'Example Registrar, LLC' }, calls);
    expect(await lookupRegistrar('mail.acme.example', f)).toMatchObject({ status: 'found', registrar: 'Example Registrar, LLC', ianaId: '1234' });
    expect(calls).toContain('https://rdap.registry.example/v1/domain/acme.example');
    // The bootstrap file is cached.
    await lookupRegistrar('acme.example', f);
    expect(calls.filter((c) => c.includes('iana.org'))).toHaveLength(1);
  });
  it('says so for a TLD without RDAP, an unregistered name, and a dead registry; never guesses', async () => {
    const f = rdapFetch({});
    expect(await lookupRegistrar('acme.io', f)).toMatchObject({ status: 'unsupported' });
    expect(await lookupRegistrar('nobody.example', f)).toMatchObject({ status: 'not_found' });
    const down = (async (url: string) => url.includes('iana') ? json(200, { services: [[['example'], ['https://rdap.registry.example/v1/']]] }) : json(503, {})) as unknown as typeof fetch;
    _resetRdapCache();
    expect(await lookupRegistrar('acme.example', down)).toMatchObject({ status: 'error' });
  });
});

describe('automatic setup when a domain is added', () => {
  async function providers() {
    const a = actorFor(orgId);
    const maildoso = await createProvider(a, { name: 'Maildoso', kind: 'manual', config: {}, expectedMx: ['mx1.maildoso.example', 'mx2.maildoso.example'], spfInclude: '_spf.maildoso.example', maxMailboxesPerDomain: 10 });
    const own = await createProvider(a, { name: 'Own MTA', kind: 'manual', config: {}, expectedMx: ['mx.own-mail.example'], spfInclude: '_spf.own-mail.example', maxMailboxesPerDomain: 25 });
    return { a, maildoso, own };
  }

  it('detects the DNS host, registrar and provider (by MX), and returns the records still to add', async () => {
    const { a, own } = await providers();
    _setNsLookup(nsFake({ 'acme.example': ['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com'] }));
    _setDomainConnectDeps({
      fetch: rdapFetch({ 'acme.example': 'Example Registrar, LLC' }),
      lookups: () => [fakeDns({ mx: { 'acme.example': [{ exchange: 'mx.own-mail.example', priority: 10 }] }, txt: { 'acme.example': ['v=spf1 -all'] } })],
    });
    const d = await createDomain(a, { name: 'acme.example' });
    const r = await autoSetupDomain(a, d.id);

    expect(r.dnsHost).toMatchObject({ detected: 'Cloudflare', link: 'no_account' });
    expect(r.registrar).toEqual({ status: 'found', value: 'Example Registrar, LLC' });
    expect(r.provider).toMatchObject({ status: 'mx_match', id: own.id, name: 'Own MTA' });
    const row = await one(`SELECT registrar, dns_provider, provider_id, mailbox_capacity, auto_setup FROM domains WHERE id=$1`, [d.id]);
    expect(row).toMatchObject({ registrar: 'Example Registrar, LLC', dns_provider: 'Cloudflare', provider_id: own.id, mailbox_capacity: 25 });
    expect(row!.auto_setup.provider.status).toBe('mx_match');

    // The records come from the picked provider; the existing SPF is merged, never replaced.
    const recs = r.connect.manual.records.map((x: any) => `${x.group}:${x.present}`);
    expect(recs).toEqual(['mx:true', 'spf:false', 'dmarc:false']);
    expect(r.connect.manual.records.find((x: any) => x.group === 'spf')!.value).toMatch(/^merge include:_spf\.own-mail\.example into: v=spf1 -all/);
    expect(r.connect.detected).toMatchObject({ label: 'Cloudflare', apiSupported: true });
  });

  it('never replaces what the operator entered, and asks instead of guessing between providers', async () => {
    const { a, maildoso } = await providers();
    _setNsLookup(nsFake({ 'typed.example': ['ns1.domaincontrol.com'], 'new.example': ['ns1.domaincontrol.com'] }));
    _setDomainConnectDeps({ fetch: rdapFetch({ 'typed.example': 'RDAP Registrar', 'new.example': 'RDAP Registrar' }), lookups: () => [fakeDns({})] });

    const typed = await createDomain(a, { name: 'typed.example', registrar: 'Dynadot', providerId: maildoso.id, mailboxCapacity: 3 });
    const r1 = await autoSetupDomain(a, typed.id, { capacityGiven: true });
    expect(r1.registrar).toEqual({ status: 'kept', value: 'Dynadot' });
    expect(r1.provider).toMatchObject({ status: 'kept', id: maildoso.id });
    expect(await one(`SELECT registrar, provider_id, mailbox_capacity FROM domains WHERE id=$1`, [typed.id])).toEqual({ registrar: 'Dynadot', provider_id: maildoso.id, mailbox_capacity: 3 });

    // The first provider became the default, so a new domain with unrelated MX goes there without asking.
    expect(maildoso.is_default).toBe(true);
    const viaDefault = await createDomain(a, { name: 'default.example' });
    expect((await autoSetupDomain(a, viaDefault.id)).provider).toMatchObject({ status: 'default', id: maildoso.id });
    expect((await one(`SELECT provider_id FROM domains WHERE id=$1`, [viaDefault.id]))!.provider_id).toBe(maildoso.id);

    // With no default it asks rather than guessing.
    await updateProvider(a, maildoso.id, { isDefault: false });
    const fresh = await createDomain(a, { name: 'new.example' });
    const r2 = await autoSetupDomain(a, fresh.id);
    expect(r2.provider.status).toBe('choose');
    expect((r2.provider as any).candidates.map((c: any) => c.name)).toEqual(['Maildoso', 'Own MTA']);
    expect((await one(`SELECT provider_id FROM domains WHERE id=$1`, [fresh.id]))!.provider_id).toBeNull();
    expect(r2.dnsHost).toMatchObject({ detected: 'GoDaddy' });
  });

  it('uses the default provider, and reports a failed lookup without failing the setup', async () => {
    const a = actorFor(orgId);
    const only = await createProvider(a, { name: 'Solo', kind: 'manual', config: {}, expectedMx: ['mx.solo.example'], maxMailboxesPerDomain: 7 });
    _setNsLookup({ ns: async () => { throw new Error('SERVFAIL'); }, txt: async () => [] });
    _setDomainConnectDeps({ fetch: (async () => { throw new Error('network down'); }) as unknown as typeof fetch, lookups: () => [fakeDns({})] });
    const d = await createDomain(a, { name: 'solo.example' });
    const r = await autoSetupDomain(a, d.id);
    expect(r.provider).toMatchObject({ status: 'default', id: only.id });
    expect(r.registrar.status).toBe('error');
    expect(await one(`SELECT provider_id, mailbox_capacity, registrar FROM domains WHERE id=$1`, [d.id])).toEqual({ provider_id: only.id, mailbox_capacity: 7, registrar: null });
    const logs = await q(`SELECT action FROM audit_logs WHERE action='domain.auto_setup'`);
    expect(logs).toHaveLength(1);
  });

  it('keeps exactly one default provider per organization', async () => {
    const a = actorFor(orgId);
    const one1 = await createProvider(a, { name: 'First', kind: 'manual', config: {} });
    const two = await createProvider(a, { name: 'Second', kind: 'manual', config: {} });
    expect([one1.is_default, two.is_default]).toEqual([true, false]);
    expect((await updateProvider(a, two.id, { isDefault: true })).is_default).toBe(true);
    expect(await q(`SELECT name FROM providers WHERE org_id=$1 AND is_default`, [orgId])).toEqual([{ name: 'Second' }]);
    const three = await createProvider(a, { name: 'Third', kind: 'manual', config: {}, isDefault: true });
    expect(three.is_default).toBe(true);
    expect(await q(`SELECT name FROM providers WHERE org_id=$1 AND is_default`, [orgId])).toEqual([{ name: 'Third' }]);
  });

  it('imported domains keep their CSV values', async () => {
    const { a } = await providers();
    _setNsLookup(nsFake({}));
    _setDomainConnectDeps({ fetch: rdapFetch({ 'csv-one.example': 'RDAP Registrar' }), lookups: () => [fakeDns({})] });
    const res = await importDomainsCsv(a, 'domain,registrar\ncsv-one.example,Namecheap\n');
    const id = res.results[0].id!;
    const r = await autoSetupDomain(a, id, { capacityGiven: true });
    expect(r.registrar).toEqual({ status: 'kept', value: 'Namecheap' });
  });
});
