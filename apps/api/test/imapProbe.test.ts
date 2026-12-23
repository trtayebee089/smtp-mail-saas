import { afterAll, beforeAll, describe, expect, it } from 'vitest';
import net from 'node:net';
import tls from 'node:tls';
import selfsigned from 'selfsigned';
import { probeImap, type ImapProbeInput } from '../src/lib/imapProbe.js';

/**
 * A tiny IMAP server: greeting, CAPABILITY, STARTTLS, AUTHENTICATE PLAIN, LOGIN, LOGOUT. It records every command
 * it received, so the tests can prove that the check signs in and out and never opens a folder.
 */
type FakeOpts = { implicit?: boolean; starttls?: boolean; authPlain?: boolean; loginDisabled?: boolean; greeting?: string; silent?: boolean };
const pems = selfsigned.generate([{ name: 'commonName', value: 'localhost' }], { days: 1, keySize: 2048 });
const USERS: Record<string, string> = { 'anna@imap.example': 'Corr3ct "quoted" pass\\word', 'uni@imap.example': 'pässwörd-ünï' };

async function startImap(o: FakeOpts = {}) {
  const commands: string[] = [];
  const sawSecure: boolean[] = [];
  const serve = (socket: net.Socket | tls.TLSSocket, secure: boolean) => {
    let buf = '';
    let pendingAuth: string | null = null;
    const send = (l: string) => { if (!socket.destroyed) socket.write(l + '\r\n'); };
    const caps = () => ['IMAP4rev1', !secure && o.starttls ? 'STARTTLS' : '', o.authPlain === false ? '' : 'AUTH=PLAIN', o.loginDisabled ? 'LOGINDISABLED' : ''].filter(Boolean).join(' ');
    if (o.silent) return;
    if (!secure || o.implicit) send(o.greeting ?? '* OK fake IMAP ready');
    socket.setEncoding('utf8');
    const onData = (chunk: string) => {
      buf += chunk;
      let i: number;
      while ((i = buf.indexOf('\n')) >= 0) {
        const line = buf.slice(0, i).replace(/\r$/, ''); buf = buf.slice(i + 1);
        if (pendingAuth) {
          const tag = pendingAuth; pendingAuth = null;
          const [, user, pass] = Buffer.from(line, 'base64').toString('utf8').split('\0');
          commands.push('AUTHENTICATE-RESPONSE'); sawSecure.push(secure);
          send(USERS[user] === pass ? `${tag} OK signed in` : `${tag} NO [AUTHENTICATIONFAILED] Authentication failed.`);
          continue;
        }
        const [tag, cmd = '', ...rest] = line.split(' ');
        commands.push(cmd.toUpperCase());
        switch (cmd.toUpperCase()) {
          case 'CAPABILITY': send(`* CAPABILITY ${caps()}`); send(`${tag} OK done`); break;
          case 'STARTTLS': {
            if (!o.starttls || secure) { send(`${tag} BAD not available`); break; }
            send(`${tag} OK begin TLS`);
            socket.removeListener('data', onData);
            const secured = new tls.TLSSocket(socket as net.Socket, { isServer: true, secureContext: tls.createSecureContext({ key: pems.private, cert: pems.cert }) });
            secured.on('error', () => undefined);
            serve(secured, true);
            return;
          }
          case 'AUTHENTICATE': pendingAuth = tag; send('+ '); break;
          case 'LOGIN': {
            sawSecure.push(secure);
            const m = /^"((?:[^"\\]|\\.)*)" "((?:[^"\\]|\\.)*)"$/.exec(rest.join(' '));
            const un = (s: string) => s.replace(/\\(.)/g, '$1');
            send(m && USERS[un(m[1])] === un(m[2]) ? `${tag} OK signed in` : `${tag} NO [AUTHENTICATIONFAILED] Authentication failed.`);
            break;
          }
          case 'LOGOUT': send('* BYE'); send(`${tag} OK bye`); socket.end(); break;
          default: send(`${tag} BAD unknown command`);
        }
      }
    };
    socket.on('data', onData);
    socket.on('error', () => undefined);
  };
  const server = o.implicit
    ? tls.createServer({ key: pems.private, cert: pems.cert }, (s) => serve(s, true))
    : net.createServer((s) => serve(s, false));
  await new Promise<void>((r) => server.listen(0, '127.0.0.1', () => r()));
  const port = (server.address() as net.AddressInfo).port;
  return { port, commands, sawSecure, close: () => new Promise<void>((r) => server.close(() => r())) };
}

const servers: Array<Awaited<ReturnType<typeof startImap>>> = [];
const start = async (o: FakeOpts = {}) => { const s = await startImap(o); servers.push(s); return s; };
afterAll(async () => { await Promise.all(servers.map((s) => s.close())); });

const input = (port: number, over: Partial<ImapProbeInput> = {}): ImapProbeInput => ({
  host: '127.0.0.1', port, username: 'anna@imap.example', password: USERS['anna@imap.example'],
  connectTimeoutMs: 3000, authTimeoutMs: 3000, requireTls: false, allowInvalidCerts: true, ...over,
});

describe('IMAP sign-in probe', () => {
  let starttls: Awaited<ReturnType<typeof startImap>>;
  beforeAll(async () => { starttls = await start({ starttls: true }); });

  it('upgrades with STARTTLS, signs in, signs out, and never opens a folder', async () => {
    const r = await probeImap(input(starttls.port));
    expect(r).toMatchObject({ connected: true, tls: 'starttls', auth: 'ok', stageFailed: null, error: null });
    expect(typeof r.durationMs).toBe('number');
    expect(Object.keys(r).sort()).toEqual(['auth', 'connected', 'durationMs', 'error', 'stageFailed', 'tls']);
    expect(starttls.commands).toEqual(['CAPABILITY', 'STARTTLS', 'CAPABILITY', 'AUTHENTICATE', 'AUTHENTICATE-RESPONSE', 'LOGOUT']);
    expect(starttls.sawSecure).toEqual([true]); // the password only ever travelled inside TLS
  });

  it('reports a wrong password as an auth failure, without the password in the error', async () => {
    const r = await probeImap(input(starttls.port, { password: 'wrong-Secret-123' }));
    expect(r).toMatchObject({ connected: true, tls: 'starttls', auth: 'failed', stageFailed: 'auth' });
    expect(r.error).toMatch(/Authentication failed/);
    expect(JSON.stringify(r)).not.toContain('wrong-Secret-123');
  });

  it('refuses a certificate that is not trusted (TLS stage, password not sent)', async () => {
    const s = await start({ starttls: true });
    const r = await probeImap(input(s.port, { allowInvalidCerts: false }));
    expect(r).toMatchObject({ connected: true, tls: 'starttls', auth: 'not_attempted', stageFailed: 'tls' });
    expect(s.sawSecure).toEqual([]);
  });

  it('never sends the password without TLS when TLS is required (production)', async () => {
    const s = await start({ starttls: false });
    const r = await probeImap(input(s.port, { requireTls: true }));
    expect(r).toMatchObject({ connected: true, tls: 'none', auth: 'not_attempted', stageFailed: 'tls' });
    expect(r.error).toMatch(/STARTTLS/);
    expect(s.commands).toEqual(['CAPABILITY']);
    expect(s.sawSecure).toEqual([]);
  });

  it('outside production signs in on a server without STARTTLS and says the connection had no TLS', async () => {
    const s = await start({ starttls: false });
    const r = await probeImap(input(s.port));
    expect(r).toMatchObject({ connected: true, tls: 'none', auth: 'ok', stageFailed: null });
  });

  it('falls back to LOGIN with a correctly quoted password, and gives up politely when LOGIN is disabled', async () => {
    const s = await start({ starttls: false, authPlain: false });
    expect(await probeImap(input(s.port))).toMatchObject({ auth: 'ok', stageFailed: null });
    expect(s.commands).toContain('LOGIN');
    // A password that cannot be written as a quoted string is not sent with LOGIN.
    expect(await probeImap(input(s.port, { username: 'uni@imap.example', password: USERS['uni@imap.example'] }))).toMatchObject({ auth: 'failed', stageFailed: 'auth' });
    const off = await start({ starttls: false, authPlain: false, loginDisabled: true });
    const r = await probeImap(input(off.port));
    expect(r).toMatchObject({ auth: 'failed', stageFailed: 'auth' });
    expect(r.error).toMatch(/no supported sign-in method/);
    expect(off.commands).not.toContain('LOGIN');
  });

  it('sends a password with other characters through AUTHENTICATE PLAIN', async () => {
    expect(await probeImap(input(starttls.port, { username: 'uni@imap.example', password: USERS['uni@imap.example'] }))).toMatchObject({ auth: 'ok', stageFailed: null });
  });

  it('reports a closed port and a server that never greets as connect failures', async () => {
    const closed = await start(); const port = closed.port; await closed.close(); servers.pop();
    expect(await probeImap(input(port))).toMatchObject({ connected: false, auth: 'not_attempted', stageFailed: 'connect' });
    const silent = await start({ silent: true });
    const r = await probeImap(input(silent.port, { connectTimeoutMs: 400 }));
    expect(r).toMatchObject({ connected: true, auth: 'not_attempted', stageFailed: 'connect' });
    expect(r.error).toMatch(/Timed out/);
    const rude = await start({ greeting: '* BYE go away' });
    expect(await probeImap(input(rude.port))).toMatchObject({ auth: 'not_attempted', stageFailed: 'connect' });
  });

  it('uses implicit TLS on port 993 only', async () => {
    // The mode is chosen by the port number. A TLS server on another port is spoken to in plain text and fails.
    const s = await start({ implicit: true });
    const r = await probeImap(input(s.port, { connectTimeoutMs: 800 }));
    expect(r.auth).toBe('not_attempted');
    expect(r.stageFailed).toBe('connect');
    expect(s.sawSecure).toEqual([]);
  });
});

/** Implicit TLS needs port 993 itself; skipped when the port cannot be opened on this machine. */
describe('IMAP sign-in probe on port 993', () => {
  let server: tls.Server | null = null;
  const commands: string[] = [];
  beforeAll(async () => {
    const s = tls.createServer({ key: pems.private, cert: pems.cert }, (sock) => {
      sock.setEncoding('utf8');
      sock.on('error', () => undefined);
      sock.write('* OK [CAPABILITY IMAP4rev1 AUTH=PLAIN] ready\r\n');
      let pending: string | null = null;
      sock.on('data', (chunk: string) => {
        for (const line of chunk.split('\r\n').filter(Boolean)) {
          if (pending) { sock.write(`${pending} OK signed in\r\n`); pending = null; commands.push('RESPONSE'); continue; }
          const [tag, cmd] = line.split(' ');
          commands.push(cmd);
          if (cmd === 'AUTHENTICATE') { pending = tag; sock.write('+ \r\n'); }
          else if (cmd === 'LOGOUT') { sock.write(`* BYE\r\n${tag} OK\r\n`); sock.end(); }
          else sock.write(`${tag} BAD\r\n`);
        }
      });
    });
    server = await new Promise<tls.Server | null>((resolve) => {
      s.once('error', () => resolve(null));
      s.listen(993, '127.0.0.1', () => resolve(s));
    });
  });
  afterAll(async () => { if (server) await new Promise<void>((r) => server!.close(() => r())); });

  it('connects with implicit TLS and uses the capabilities from the greeting', async (ctx) => {
    if (!server) return ctx.skip();
    const r = await probeImap(input(993));
    expect(r).toMatchObject({ connected: true, tls: 'implicit', auth: 'ok', stageFailed: null });
    expect(commands).toEqual(['AUTHENTICATE', 'RESPONSE', 'LOGOUT']);
    const strict = await probeImap(input(993, { allowInvalidCerts: false }));
    expect(strict).toMatchObject({ connected: true, tls: 'implicit', auth: 'not_attempted', stageFailed: 'tls' });
  });
});
