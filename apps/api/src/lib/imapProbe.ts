import type net from 'node:net';
import type tls from 'node:tls';
import { connectPlain, connectTls, sni } from './smtpProbe.js';

/**
 * Minimal, dependency-free IMAP sign-in check used only for diagnostics (the twin of smtpProbe.ts).
 * It connects, secures the connection, signs in and signs out. It never selects a folder and reads no mail.
 *
 * Port 993 = implicit TLS. Any other port: STARTTLS when the server offers it. With `requireTls` (production)
 * the password is never sent over a connection that is not encrypted.
 */

export type ImapProbeInput = {
  host: string;
  port: number;
  username: string;
  password: string;
  connectTimeoutMs: number;
  authTimeoutMs: number;
  /** Refuse to sign in without TLS (always true in production). */
  requireTls: boolean;
  /** Test-only escape hatch for self-signed certificates. */
  allowInvalidCerts?: boolean;
};

export type ImapProbeResult = {
  connected: boolean;
  tls: 'implicit' | 'starttls' | 'none';
  auth: 'ok' | 'failed' | 'not_attempted';
  stageFailed: 'connect' | 'tls' | 'auth' | null;
  error: string | null;
  durationMs: number;
};

type Tagged = { status: 'OK' | 'NO' | 'BAD'; text: string; untagged: string[] };

class ImapConn {
  private buf = '';
  private queue: string[] = [];
  private waiter: ((r: string | Error) => void) | null = null;
  private closedErr: Error | null = null;
  private n = 0;

  constructor(public socket: net.Socket | tls.TLSSocket) {
    socket.setEncoding('utf8');
    socket.on('data', (chunk: string) => this.onData(chunk));
    socket.on('error', (e) => this.fail(e));
    socket.on('close', () => this.fail(new Error('Connection closed by server')));
  }

  /** Detach listeners before handing the raw socket to tls.connect for STARTTLS. */
  detach() {
    this.socket.removeAllListeners('data');
    this.socket.removeAllListeners('error');
    this.socket.removeAllListeners('close');
  }

  private fail(e: Error) {
    if (this.closedErr) return;
    this.closedErr = e;
    const w = this.waiter; this.waiter = null;
    if (w) w(e);
  }

  private onData(chunk: string) {
    this.buf += chunk;
    let idx: number;
    while ((idx = this.buf.indexOf('\n')) >= 0) {
      const line = this.buf.slice(0, idx).replace(/\r$/, '');
      this.buf = this.buf.slice(idx + 1);
      const w = this.waiter;
      if (w) { this.waiter = null; w(line); } else this.queue.push(line);
    }
  }

  line(timeoutMs: number, stage: string): Promise<string> {
    const queued = this.queue.shift();
    if (queued !== undefined) return Promise.resolve(queued);
    if (this.closedErr) return Promise.reject(this.closedErr);
    return new Promise((resolve, reject) => {
      const timer = setTimeout(() => {
        this.waiter = null;
        reject(new Error(`Timed out after ${timeoutMs}ms waiting for server reply (${stage})`));
      }, timeoutMs);
      this.waiter = (r) => { clearTimeout(timer); r instanceof Error ? reject(r) : resolve(r); };
    });
  }

  nextTag() { return `a${++this.n}`; }
  write(line: string) { this.socket.write(line + '\r\n'); }

  /** Reads until the tagged completion of `tag`. `onContinue` answers a "+" continuation request. */
  async finish(tag: string, timeoutMs: number, stage: string, onContinue?: () => string): Promise<Tagged> {
    const untagged: string[] = [];
    for (;;) {
      const l = await this.line(timeoutMs, stage);
      if (l.startsWith('+')) {
        // A continuation nobody asked for cannot be answered: cancel the exchange (RFC 3501 6.2.2).
        this.write(onContinue ? onContinue() : '*');
        onContinue = undefined;
        continue;
      }
      if (l.startsWith(`${tag} `)) {
        const m = /^(OK|NO|BAD)\b ?(.*)$/i.exec(l.slice(tag.length + 1));
        if (!m) throw new Error(`Unexpected reply: ${l.slice(0, 200)}`);
        return { status: m[1].toUpperCase() as Tagged['status'], text: m[2], untagged };
      }
      untagged.push(l);
    }
  }

  cmd(command: string, timeoutMs: number, stage: string) {
    const tag = this.nextTag();
    this.write(`${tag} ${command}`);
    return this.finish(tag, timeoutMs, stage);
  }
}

/** Capability names from a `* CAPABILITY ...` line or a `[CAPABILITY ...]` response code. */
function parseCaps(lines: string[]): string[] | null {
  for (const l of lines) {
    const m = /\[CAPABILITY ([^\]]*)\]/i.exec(l) ?? /^\* CAPABILITY (.*)$/i.exec(l);
    if (m) return m[1].trim().toUpperCase().split(/\s+/);
  }
  return null;
}

const quotable = (s: string) => /^[\x20-\x7e]*$/.test(s);
const quoted = (s: string) => `"${s.replace(/[\\"]/g, '\\$&')}"`;

/** 993 is implicit TLS; so is a port that only remaps it (10993, 12993), as test and container setups do. */
export const isImplicitTlsPort = (port: number) => port % 1000 === 993;

export async function probeImap(input: ImapProbeInput): Promise<ImapProbeResult> {
  const started = Date.now();
  const implicit = isImplicitTlsPort(input.port);
  const r: ImapProbeResult = { connected: false, tls: implicit ? 'implicit' : 'none', auth: 'not_attempted', stageFailed: null, error: null, durationMs: 0 };
  const token = Buffer.from(`\0${input.username}\0${input.password}`, 'utf8').toString('base64');
  /** Server text is shown to people: make sure nothing secret can be echoed back through it. */
  const scrub = (s: string) => {
    let out = s;
    for (const secret of [input.password, token]) if (secret) out = out.split(secret).join('***');
    return out.slice(0, 500);
  };
  const done = (stage: ImapProbeResult['stageFailed'], err?: unknown) => {
    r.stageFailed = stage;
    r.error = err ? scrub(err instanceof Error ? err.message : String(err)) : null;
    r.durationMs = Date.now() - started;
    return r;
  };
  const rejectUnauthorized = !input.allowInvalidCerts;
  let conn: ImapConn | null = null;
  let stage: NonNullable<ImapProbeResult['stageFailed']> = 'connect';

  try {
    // 1. Connect (+ implicit TLS on 993)
    try {
      conn = new ImapConn(implicit
        ? await connectTls({ host: input.host, port: input.port, servername: sni(input.host), rejectUnauthorized }, input.connectTimeoutMs)
        : await connectPlain(input.host, input.port, input.connectTimeoutMs));
      r.connected = true;
    } catch (e) {
      const msg = (e as Error).message;
      // A TLS-level failure after TCP connected (certificate, protocol) is reported as a TLS failure.
      if (implicit && /certificate|self[- ]signed|SSL|TLS|handshake|altnames/i.test(msg) && !/connect timed out|ECONNREFUSED|ENOTFOUND/i.test(msg)) {
        r.connected = true;
        return done('tls', e);
      }
      return done('connect', e);
    }

    // 2. Greeting
    const greet = await conn.line(input.connectTimeoutMs, 'greeting');
    if (!/^\* OK\b/i.test(greet)) return done('connect', `Unexpected greeting: ${greet.slice(0, 200)}`);
    let caps = parseCaps([greet]);
    const loadCaps = async () => {
      const c = await conn!.cmd('CAPABILITY', input.connectTimeoutMs, 'capability');
      return parseCaps(c.untagged) ?? [];
    };

    // 3. STARTTLS on the other ports, when offered
    if (!implicit) {
      stage = 'tls';
      caps ??= await loadCaps();
      if (caps.includes('STARTTLS')) {
        r.tls = 'starttls';
        const st = await conn.cmd('STARTTLS', input.connectTimeoutMs, 'starttls');
        if (st.status !== 'OK') return done('tls', `STARTTLS rejected: ${st.text}`);
        conn.detach();
        conn = new ImapConn(await connectTls({ socket: conn.socket as net.Socket, servername: sni(input.host), rejectUnauthorized }, input.connectTimeoutMs));
        caps = null; // what the server said before TLS is not trusted (RFC 3501 6.2.1)
      } else if (input.requireTls) {
        return done('tls', 'The server does not offer STARTTLS. The password was not sent over an unencrypted connection.');
      }
    }

    // 4. Sign in
    stage = 'auth';
    caps ??= await loadCaps();
    let reply: Tagged;
    if (caps.includes('AUTH=PLAIN')) {
      const tag = conn.nextTag();
      conn.write(`${tag} AUTHENTICATE PLAIN`);
      reply = await conn.finish(tag, input.authTimeoutMs, 'auth', () => token);
    } else if (!caps.includes('LOGINDISABLED') && quotable(input.username) && quotable(input.password)) {
      reply = await conn.cmd(`LOGIN ${quoted(input.username)} ${quoted(input.password)}`, input.authTimeoutMs, 'auth');
    } else {
      r.auth = 'failed';
      return done('auth', 'The server offers no supported sign-in method');
    }
    if (reply.status !== 'OK') {
      r.auth = 'failed';
      return done('auth', `Sign-in failed: ${reply.text || reply.status}`);
    }
    r.auth = 'ok';

    // 5. Sign out. Nothing was selected and no mail was read.
    await conn.cmd('LOGOUT', Math.min(input.connectTimeoutMs, 5000), 'logout').catch(() => undefined);
    return done(null);
  } catch (e) {
    if (stage === 'auth') r.auth = 'failed';
    return done(stage, e);
  } finally {
    conn?.socket.end();
    const c = conn;
    setTimeout(() => c?.socket.destroy(), 1000).unref();
  }
}
