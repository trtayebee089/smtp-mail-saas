import { describe, expect, it } from 'vitest';
import crypto from 'node:crypto';
import { decryptSecret, encryptSecret, parseKeyRing } from '../src/lib/vault.js';
import { validateDomain, validateMailboxAddress, validateSmtpEndpoint } from '../src/lib/validation.js';
import { generateMailboxPassword, hashPassword, verifyPassword } from '../src/lib/passwords.js';
import { analyseSpf, checkDkim, checkDmarc, checkDomainHealth, checkMx, checkSpf, suggestSpf } from '../src/lib/dnsHealth.js';
import { scrub } from '../src/services/audit.js';
import { mapMaildosoAccount } from '../src/providers/maildoso.js';
import { dovecotPasswordHash } from '../src/providers/dovecotSql.js';
import bcrypt from 'bcryptjs';
import { fakeDns, healthyDns } from './helpers.js';

const exp = { expectedMx: ['mx.test-provider.example'], spfInclude: '_spf.test-provider.example', dkimSelectors: ['default'] };

describe('credential vault', () => {
  it('round-trips and binds ciphertext to its row via AAD', () => {
    const id = crypto.randomUUID();
    const enc = encryptSecret(id, 'org-1', 'smtp_password', 's3cret!');
    const row = { id, org_id: 'org-1', kind: 'smtp_password', key_version: enc.keyVersion, iv: enc.iv, auth_tag: enc.authTag, ciphertext: enc.ciphertext };
    expect(decryptSecret(row)).toBe('s3cret!');
    expect(enc.ciphertext.toString('utf8')).not.toContain('s3cret');
    expect(() => decryptSecret({ ...row, id: crypto.randomUUID() })).toThrow(); // moved to another row
    expect(() => decryptSecret({ ...row, org_id: 'org-2' })).toThrow();
  });
  it('rejects malformed key rings', () => {
    expect(() => parseKeyRing('', 'v1')).toThrow(/empty/);
    expect(() => parseKeyRing(`v1:${Buffer.alloc(16).toString('base64')}`, 'v1')).toThrow(/32 bytes/);
    expect(() => parseKeyRing(`v1:${Buffer.alloc(32).toString('base64')}`, 'v2')).toThrow(/not present/);
  });
});

describe('validation', () => {
  it('normalises and validates domains', () => {
    expect(validateDomain(' Example.COM. ')).toEqual({ ok: true, domain: 'example.com' });
    expect(validateDomain('münchen.de')).toEqual({ ok: true, domain: 'xn--mnchen-3ya.de' });
    for (const bad of ['http://x.com', 'x.com/path', 'localhost', '-a.com', 'a..com', '*.x.com', 'a.c0m1', '']) expect(validateDomain(bad).ok).toBe(false);
  });
  it('validates mailbox addresses strictly', () => {
    expect(validateMailboxAddress('John.Smith@Example.com')).toMatchObject({ ok: true, email: 'john.smith@example.com' });
    for (const bad of ['john..smith@x.com', '.john@x.com', 'john@', '"q"@x.com', 'postmaster@x.com', 'a b@x.com']) expect(validateMailboxAddress(bad).ok).toBe(false);
  });
  it('validates SMTP endpoint pairing', () => {
    expect(validateSmtpEndpoint('smtp.x.com', 587, 'starttls')).toEqual([]);
    expect(validateSmtpEndpoint('smtp.x.com', 465, 'starttls').join()).toMatch(/implicit TLS/);
    expect(validateSmtpEndpoint('smtp.x.com', 587, 'none').join()).toMatch(/Unencrypted/);
  });
});

describe('passwords', () => {
  it('hashes admin passwords with scrypt', async () => {
    const h = await hashPassword('hunter2-hunter2');
    expect(h.startsWith('scrypt$')).toBe(true);
    expect(await verifyPassword('hunter2-hunter2', h)).toBe(true);
    expect(await verifyPassword('wrong', h)).toBe(false);
  });
  it('generates mailbox passwords meeting provider rules', () => {
    for (let i = 0; i < 50; i++) {
      const p = generateMailboxPassword();
      expect(p).toMatch(/[A-Z]/); expect(p).toMatch(/[a-z]/); expect(p).toMatch(/\d/); expect(p.length).toBe(20);
    }
  });
  it('produces Dovecot BLF-CRYPT hashes', () => {
    const h = dovecotPasswordHash('Abcdefgh12345');
    expect(h).toMatch(/^\{BLF-CRYPT\}\$2y\$12\$/);
    expect(bcrypt.compareSync('Abcdefgh12345', h.replace('{BLF-CRYPT}', '').replace('$2y$', '$2b$'))).toBe(true);
  });
});

describe('audit scrubbing', () => {
  it('never persists secrets in metadata', () => {
    expect(scrub({ email: 'a@b.c', smtpPassword: 'x', nested: { apiKey: 'k', token: 't', ok: 1 } }))
      .toEqual({ email: 'a@b.c', smtpPassword: '[redacted]', nested: { apiKey: '[redacted]', token: '[redacted]', ok: 1 } });
  });
});

describe('DNS health', () => {
  const d = 'example.com';
  it('passes a correctly configured domain and scores it', async () => {
    const r = await checkDomainHealth(d, exp, [healthyDns(d)]);
    expect(Object.values(r.checks).map((c) => c.status)).toEqual(['pass', 'pass', 'pass', 'pass']);
    expect(r.score).toBe(100);
    expect(r.disclaimer).toMatch(/not a deliverability guarantee/);
  });
  it('detects missing and multiple SPF records', async () => {
    expect((await checkSpf(d, exp, [fakeDns({})])).status).toBe('fail');
    const multi = await checkSpf(d, exp, [fakeDns({ txt: { [d]: ['v=spf1 include:a.com ~all', 'v=spf1 include:b.com -all'] } })]);
    expect(multi.status).toBe('fail');
    expect(multi.issues[0]).toMatch(/2 SPF records/);
  });
  it('flags +all and missing provider include, and builds a merged suggestion', () => {
    expect(analyseSpf('v=spf1 +all', null).status).toBe('fail');
    const a = analyseSpf('v=spf1 include:_spf.google.com ~all', '_spf.test-provider.example');
    expect(a.status).toBe('warn');
    expect(suggestSpf('v=spf1 include:_spf.google.com ~all', '_spf.test-provider.example')).toBe('v=spf1 include:_spf.google.com include:_spf.test-provider.example ~all');
  });
  it('detects incorrect MX and propagation disagreement', async () => {
    const wrong = await checkMx(d, exp, [fakeDns({ mx: { [d]: [{ exchange: 'mx.other.net', priority: 10 }] } })]);
    expect(wrong.status).toBe('fail');
    expect(wrong.issues[0]).toMatch(/Incorrect MX/);
    const prop = await checkMx(d, exp, [healthyDns(d), fakeDns({}, 'stale')]);
    expect(prop.status).toBe('pending');
    expect(prop.issues.join()).toMatch(/propagating/);
  });
  it('reports a missing DKIM selector and weak DMARC', async () => {
    const dk = await checkDkim(d, { ...exp, dkimSelectors: ['s2048'] }, [healthyDns(d)]);
    expect(dk.status).toBe('fail');
    expect(dk.issues[0]).toMatch(/Missing DKIM selector "s2048"/);
    const dm = await checkDmarc(d, exp, [fakeDns({ txt: { [`_dmarc.${d}`]: ['v=DMARC1; p=none'] } })]);
    expect(dm.status).toBe('warn');
    expect((await checkDmarc(d, exp, [fakeDns({})])).status).toBe('fail');
  });
  it('treats resolver failures as pending, not as missing', async () => {
    const broken = { label: 'down', mx: async () => { throw new Error('ETIMEOUT'); }, txt: async () => { throw new Error('ETIMEOUT'); } };
    expect((await checkSpf(d, exp, [broken])).status).toBe('pending');
  });
});

describe('Maildoso mapping', () => {
  it('maps lifecycle states and infers SMTP security from the port', () => {
    const m = mapMaildosoAccount({ id: 7, email_account: 'A@x.com', password: 'pw', status: 'setup_processing', smtp: { smtp_host: 'smtp.m.io', port: 465 }, imap: { imap_host: 'imap.m.io', port: 993 } });
    expect(m).toMatchObject({ externalId: '7', email: 'a@x.com', state: 'pending', smtp: { host: 'smtp.m.io', port: 465, security: 'ssl', securityInferred: true } });
    expect(mapMaildosoAccount({ id: 1, email_account: 'b@x.com', status: 'active' }).state).toBe('active');
    expect(mapMaildosoAccount({ id: 1, email_account: 'b@x.com', status: 'failed' }).state).toBe('failed');
    expect(mapMaildosoAccount({ id: 1, email_account: 'b@x.com', status: 'suspended_domain_expired' }).state).toBe('inactive');
  });
});
