import { afterAll, beforeAll, describe, expect, it } from 'vitest';
import { probeSmtp } from '../src/lib/smtpProbe.js';
import { startSmtpServer } from './helpers.js';

const base = { host: '127.0.0.1', ehloName: 'probe.test', connectTimeoutMs: 5000, authTimeoutMs: 5000, allowInvalidCerts: true };

describe('SMTP probe (against a real local SMTP server)', () => {
  let starttls: Awaited<ReturnType<typeof startSmtpServer>>;
  let implicit: Awaited<ReturnType<typeof startSmtpServer>>;
  let plainOnly: Awaited<ReturnType<typeof startSmtpServer>>;
  beforeAll(async () => {
    starttls = await startSmtpServer({ users: { 'ok@example.com': 'Right-Password-1' } });
    implicit = await startSmtpServer({ secure: true, users: { 'ok@example.com': 'Right-Password-1' } });
    plainOnly = await startSmtpServer({ noStartTls: true, users: { 'ok@example.com': 'Right-Password-1' } });
  });
  afterAll(async () => { await Promise.all([starttls.close(), implicit.close(), plainOnly.close()]); });

  it('STARTTLS + AUTH success records each stage', async () => {
    const r = await probeSmtp({ ...base, port: starttls.port, security: 'starttls', username: 'ok@example.com', password: 'Right-Password-1' });
    expect(r).toMatchObject({ connected: true, tls: 'starttls_ok', auth: 'ok', stageFailed: null, error: null, messageAccepted: null });
    expect(r.tlsDetail).toMatch(/TLS/);
  });

  it('wrong password is an auth failure, not a connection failure', async () => {
    const r = await probeSmtp({ ...base, port: starttls.port, security: 'starttls', username: 'ok@example.com', password: 'nope' });
    expect(r).toMatchObject({ connected: true, tls: 'starttls_ok', auth: 'failed', stageFailed: 'auth' });
    expect(r.smtpResponse).toMatch(/^535/);
  });

  it('implicit TLS (port-465 style)', async () => {
    const r = await probeSmtp({ ...base, port: implicit.port, security: 'ssl', username: 'ok@example.com', password: 'Right-Password-1' });
    expect(r).toMatchObject({ connected: true, tls: 'implicit_ok', auth: 'ok' });
  });

  it('refuses to send credentials when STARTTLS is not offered', async () => {
    const r = await probeSmtp({ ...base, port: plainOnly.port, security: 'starttls', username: 'ok@example.com', password: 'Right-Password-1' });
    expect(r).toMatchObject({ connected: true, tls: 'not_offered', auth: 'not_attempted', stageFailed: 'tls' });
  });

  it('rejects self-signed certificates unless explicitly allowed', async () => {
    const r = await probeSmtp({ ...base, allowInvalidCerts: false, port: starttls.port, security: 'starttls', username: 'ok@example.com', password: 'Right-Password-1' });
    expect(r).toMatchObject({ tls: 'failed', auth: 'not_attempted', stageFailed: 'tls' });
  });

  it('connection refused is a connect failure', async () => {
    const r = await probeSmtp({ ...base, port: 1, security: 'starttls', username: 'a', password: 'b' });
    expect(r).toMatchObject({ connected: false, stageFailed: 'connect', tls: 'not_attempted', auth: 'not_attempted' });
  });

  it('records message acceptance separately (and only acceptance)', async () => {
    const r = await probeSmtp({ ...base, port: starttls.port, security: 'starttls', username: 'ok@example.com', password: 'Right-Password-1',
      send: { from: 'ok@example.com', to: 'seed@test.example', subject: 'Test', text: 'hello\n.leading dot' } });
    expect(r).toMatchObject({ auth: 'ok', messageAccepted: true });
    expect(starttls.accepted.at(-1)).toContain('..leading dot'.slice(1)); // dot-stuffing undone by server
    const rejecting = await startSmtpServer({ rejectRcpt: true, users: { 'ok@example.com': 'Right-Password-1' } });
    const r2 = await probeSmtp({ ...base, port: rejecting.port, security: 'starttls', username: 'ok@example.com', password: 'Right-Password-1',
      send: { from: 'ok@example.com', to: 'x@test.example', subject: 'T', text: 'x' } });
    expect(r2).toMatchObject({ auth: 'ok', messageAccepted: false, stageFailed: 'rcpt_to' });
    await rejecting.close();
  });
});
