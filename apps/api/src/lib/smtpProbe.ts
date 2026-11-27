import net from 'node:net';
import tls from 'node:tls';
import crypto from 'node:crypto';

/**
 * Minimal, dependency-free SMTP client used only for diagnostics.
 * It reports each stage separately (connect → TLS → AUTH → optional message acceptance) so that
 * "we could log in" is never confused with "mail was delivered" or "mail reached the inbox".
 */

export type ProbeInput = {
  host: string;
  port: number;
  security: 'ssl' | 'starttls' | 'none';
  username?: string;
  password?: string;
  ehloName: string;
  connectTimeoutMs: number;
  authTimeoutMs: number;
  /** Test-only escape hatch for self-signed certificates. Never enabled from the API. */
  allowInvalidCerts?: boolean;
  /** When set, a minimal test message is submitted after authentication. */
  send?: { from: string; to: string; subject: string; text: string };
};

export type TlsResult = 'implicit_ok' | 'starttls_ok' | 'not_offered' | 'failed' | 'not_attempted';
export type AuthResult = 'ok' | 'failed' | 'not_offered' | 'not_attempted';

export type ProbeResult = {
  connected: boolean;
  tls: TlsResult;
  tlsDetail: string | null;
  auth: AuthResult;
  messageAccepted: boolean | null;
  smtpResponse: string | null;
  error: string | null;
  stageFailed: 'connect' | 'greeting' | 'ehlo' | 'tls' | 'auth' | 'mail_from' | 'rcpt_to' | 'data' | null;
  durationMs: number;
  /** Server identification from the greeting, useful when diagnosing wrong hostnames. */
  greeting: string | null;
};

type Reply = { code: number; text: string };

export class SmtpConn {
  private buf = '';
  private waiters: Array<(r: Reply | Error) => void> = [];
  private pending: Reply[] = [];
  private lines: string[] = [];
  private closedErr: Error | null = null;

  constructor(public socket: net.Socket | tls.TLSSocket) {
    this.attach(socket);
  }

  attach(socket: net.Socket | tls.TLSSocket) {
    this.socket = socket;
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
    for (const w of this.waiters.splice(0)) w(e);
  }

  private onData(chunk: string) {
    this.buf += chunk;
    let idx: number;
    while ((idx = this.buf.indexOf('\n')) >= 0) {
      const line = this.buf.slice(0, idx).replace(/\r$/, '');
      this.buf = this.buf.slice(idx + 1);
      this.lines.push(line);
      // Final line of a (possibly multi-line) reply: "250 ok" vs continuation "250-PIPELINING"
      if (/^\d{3}(?: |$)/.test(line)) {
        const reply = { code: Number(line.slice(0, 3)), text: this.lines.join('\n') };
        this.lines = [];
        const w = this.waiters.shift();
        if (w) w(reply);
        else this.pending.push(reply);
      }
    }
  }

  read(timeoutMs: number, stage: string): Promise<Reply> {
    const queued = this.pending.shift();
    if (queued) return Promise.resolve(queued);
    if (this.closedErr) return Promise.reject(this.closedErr);
    return new Promise((resolve, reject) => {
      const timer = setTimeout(() => {
        const i = this.waiters.indexOf(handler);
        if (i >= 0) this.waiters.splice(i, 1);
        reject(new Error(`Timed out after ${timeoutMs}ms waiting for server reply (${stage})`));
      }, timeoutMs);
      const handler = (r: Reply | Error) => {
        clearTimeout(timer);
        r instanceof Error ? reject(r) : resolve(r);
      };
      this.waiters.push(handler);
    });
  }

  async cmd(line: string, timeoutMs: number, stage: string): Promise<Reply> {
    this.socket.write(line + '\r\n');
    return this.read(timeoutMs, stage);
  }
}

export function connectPlain(host: string, port: number, timeoutMs: number): Promise<net.Socket> {
  return new Promise((resolve, reject) => {
    const s = net.connect({ host, port });
    const t = setTimeout(() => { s.destroy(); reject(new Error(`TCP connect timed out after ${timeoutMs}ms`)); }, timeoutMs);
    s.once('connect', () => { clearTimeout(t); resolve(s); });
    s.once('error', (e) => { clearTimeout(t); reject(e); });
  });
}

export function connectTls(opts: tls.ConnectionOptions, timeoutMs: number): Promise<tls.TLSSocket> {
  return new Promise((resolve, reject) => {
    const s = tls.connect(opts);
    const t = setTimeout(() => { s.destroy(); reject(new Error(`TLS handshake timed out after ${timeoutMs}ms`)); }, timeoutMs);
    s.once('secureConnect', () => { clearTimeout(t); resolve(s); });
    s.once('error', (e) => { clearTimeout(t); reject(e); });
  });
}

/** SNI must be a hostname, never an IP literal (RFC 6066). */
export const sni = (host: string) => (net.isIP(host) ? undefined : host);

function tlsSummary(s: tls.TLSSocket): string {
  const cipher = s.getCipher();
  return `${s.getProtocol() ?? 'TLS'} ${cipher?.name ?? ''}`.trim();
}

export function parseAuthMechs(ehlo: string): string[] {
  const line = ehlo.split('\n').find((l) => /^250[ -]AUTH[ =]/i.test(l));
  return line ? line.slice(9).trim().toUpperCase().split(/\s+/) : [];
}

function dotStuff(text: string) {
  return text.replace(/\r?\n/g, '\r\n').replace(/^\./gm, '..');
}

export async function probeSmtp(input: ProbeInput): Promise<ProbeResult> {
  const started = Date.now();
  const r: ProbeResult = {
    connected: false, tls: 'not_attempted', tlsDetail: null, auth: 'not_attempted', messageAccepted: null,
    smtpResponse: null, error: null, stageFailed: null, durationMs: 0, greeting: null,
  };
  const done = (stage: ProbeResult['stageFailed'], err?: unknown) => {
    if (stage) r.stageFailed = stage;
    if (err) r.error = err instanceof Error ? err.message : String(err);
    r.durationMs = Date.now() - started;
    return r;
  };
  const rejectUnauthorized = !input.allowInvalidCerts;
  let conn: SmtpConn | null = null;
  let stage: NonNullable<ProbeResult['stageFailed']> = 'connect';

  try {
    // 1. Connect (+ implicit TLS)
    try {
      if (input.security === 'ssl') {
        const s = await connectTls({ host: input.host, port: input.port, servername: sni(input.host), rejectUnauthorized }, input.connectTimeoutMs);
        r.connected = true;
        r.tls = 'implicit_ok';
        r.tlsDetail = tlsSummary(s);
        conn = new SmtpConn(s);
      } else {
        const s = await connectPlain(input.host, input.port, input.connectTimeoutMs);
        r.connected = true;
        conn = new SmtpConn(s);
      }
    } catch (e) {
      const msg = (e as Error).message;
      // A TLS-level failure after TCP connected (certificate, protocol) is reported as a TLS failure.
      if (input.security === 'ssl' && /certificate|self[- ]signed|SSL|TLS|handshake|altnames/i.test(msg) && !/connect timed out|ECONNREFUSED|ENOTFOUND/i.test(msg)) {
        r.connected = true;
        r.tls = 'failed';
        r.tlsDetail = msg;
        return done('tls', e);
      }
      return done('connect', e);
    }

    // 2. Greeting
    stage = 'greeting';
    const greet = await conn.read(input.connectTimeoutMs, 'greeting');
    r.greeting = greet.text.slice(0, 200);
    r.smtpResponse = greet.text;
    if (greet.code !== 220) return done('greeting', `Unexpected greeting: ${greet.text}`);

    stage = 'ehlo';
    let ehlo = await conn.cmd(`EHLO ${input.ehloName}`, input.connectTimeoutMs, 'ehlo');
    r.smtpResponse = ehlo.text;
    if (ehlo.code !== 250) return done('ehlo', `EHLO rejected: ${ehlo.text}`);

    // 3. STARTTLS
    if (input.security === 'starttls') {
      stage = 'tls';
      if (!/^250[ -]STARTTLS/im.test(ehlo.text)) {
        r.tls = 'not_offered';
        return done('tls', 'Server did not advertise STARTTLS; refusing to send credentials in clear text');
      }
      const st = await conn.cmd('STARTTLS', input.connectTimeoutMs, 'starttls');
      if (st.code !== 220) {
        r.tls = 'failed';
        r.tlsDetail = st.text;
        return done('tls', `STARTTLS rejected: ${st.text}`);
      }
      conn.detach();
      try {
        const secured = await connectTls(
          { socket: conn.socket as net.Socket, servername: sni(input.host), rejectUnauthorized },
          input.connectTimeoutMs,
        );
        r.tls = 'starttls_ok';
        r.tlsDetail = tlsSummary(secured);
        conn = new SmtpConn(secured);
      } catch (e) {
        r.tls = 'failed';
        r.tlsDetail = (e as Error).message;
        return done('tls', e);
      }
      stage = 'ehlo';
      ehlo = await conn.cmd(`EHLO ${input.ehloName}`, input.connectTimeoutMs, 'ehlo');
      r.smtpResponse = ehlo.text;
      if (ehlo.code !== 250) return done('ehlo', `EHLO after STARTTLS rejected: ${ehlo.text}`);
    }

    // 4. AUTH
    if (input.username !== undefined && input.password !== undefined) {
      stage = 'auth';
      if (input.security === 'none') {
        r.auth = 'not_attempted';
        return done('auth', 'Refusing to authenticate over an unencrypted connection');
      }
      const mechs = parseAuthMechs(ehlo.text);
      let reply: Reply;
      if (mechs.includes('PLAIN')) {
        const token = Buffer.from(`\0${input.username}\0${input.password}`, 'utf8').toString('base64');
        reply = await conn.cmd(`AUTH PLAIN ${token}`, input.authTimeoutMs, 'auth');
      } else if (mechs.includes('LOGIN')) {
        reply = await conn.cmd('AUTH LOGIN', input.authTimeoutMs, 'auth');
        if (reply.code === 334) reply = await conn.cmd(Buffer.from(input.username).toString('base64'), input.authTimeoutMs, 'auth');
        if (reply.code === 334) reply = await conn.cmd(Buffer.from(input.password).toString('base64'), input.authTimeoutMs, 'auth');
      } else {
        r.auth = 'not_offered';
        return done('auth', `Server offers no supported AUTH mechanism (advertised: ${mechs.join(' ') || 'none'})`);
      }
      r.smtpResponse = reply.text;
      if (reply.code !== 235) {
        r.auth = 'failed';
        return done('auth', `Authentication failed: ${reply.text}`);
      }
      r.auth = 'ok';
    }

    // 5. Optional message submission (acceptance only — not delivery, not inbox placement)
    if (input.send) {
      const m = input.send;
      stage = 'mail_from';
      let rep = await conn.cmd(`MAIL FROM:<${m.from}>`, input.authTimeoutMs, 'mail_from');
      r.smtpResponse = rep.text;
      if (rep.code !== 250) { r.messageAccepted = false; return done('mail_from', rep.text); }
      stage = 'rcpt_to';
      rep = await conn.cmd(`RCPT TO:<${m.to}>`, input.authTimeoutMs, 'rcpt_to');
      r.smtpResponse = rep.text;
      if (rep.code !== 250 && rep.code !== 251) { r.messageAccepted = false; return done('rcpt_to', rep.text); }
      stage = 'data';
      rep = await conn.cmd('DATA', input.authTimeoutMs, 'data');
      if (rep.code !== 354) { r.messageAccepted = false; r.smtpResponse = rep.text; return done('data', rep.text); }
      const domain = m.from.split('@')[1];
      const body = [
        `From: <${m.from}>`,
        `To: <${m.to}>`,
        `Subject: ${m.subject.replace(/[\r\n]/g, ' ')}`,
        `Date: ${new Date().toUTCString()}`,
        `Message-ID: <${crypto.randomUUID()}@${domain}>`,
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=utf-8',
        'Content-Transfer-Encoding: 8bit',
        '',
        dotStuff(m.text),
      ].join('\r\n');
      rep = await conn.cmd(`${body}\r\n.`, Math.max(input.authTimeoutMs, 30000), 'data');
      r.smtpResponse = rep.text;
      r.messageAccepted = rep.code === 250;
      if (!r.messageAccepted) return done('data', rep.text);
    }

    conn.socket.write('QUIT\r\n');
    return done(null);
  } catch (e) {
    if (stage === 'auth' && r.auth === 'not_attempted') r.auth = 'failed';
    if (stage === 'tls' && r.tls === 'not_attempted') r.tls = 'failed';
    if (['mail_from', 'rcpt_to', 'data'].includes(stage)) r.messageAccepted = false;
    return done(stage, e);
  } finally {
    conn?.socket.end();
    setTimeout(() => conn?.socket.destroy(), 1000).unref();
  }
}
