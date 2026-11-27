import tls from 'node:tls';
import { connectPlain, connectTls, parseAuthMechs, SmtpConn, sni } from './smtpProbe.js';

/**
 * Deployment check for our own mail server. Read-only from the server's point of view: it opens SMTP/IMAP
 * connections and walks the dialogue up to RCPT TO, but never sends DATA, so no message is ever delivered.
 *
 * It answers the questions that matter before the first real send:
 *  - is port 25 reachable, and does the banner name match the hostname (and the PTR)?
 *  - does STARTTLS work, and is the certificate trusted and valid for the hostname?
 *  - is the server an OPEN RELAY? (unauthenticated mail to a foreign domain must be refused)
 *  - is AUTH only offered after TLS, and is unauthenticated submission refused?
 *  - does IMAP accept TLS connections?
 *  - does the sending IP have forward-confirmed reverse DNS that matches the hostname?
 */

export type CheckStatus = 'pass' | 'warn' | 'fail' | 'skip';
export type MtaCheck = { id: string; label: string; status: CheckStatus; detail: string };

export type MtaCheckInput = {
  /** Host to connect to (DNS name or IP). */
  host: string;
  /** The FQDN the server should present (banner, certificate, PTR). Defaults to host. */
  hostname?: string;
  mxPort?: number;
  submissionPort?: number | null;
  imapPort?: number | null;
  /** IMAP host when it differs from the SMTP host. */
  imapHost?: string | null;
  /** IP address that sends mail, for the PTR/FCrDNS check. */
  ip?: string | null;
  heloName: string;
  timeoutMs?: number;
  /** Reverse/forward lookups (injected so tests can run offline). */
  lookup?: { reverse(ip: string): Promise<string[]>; a(name: string): Promise<string[]> };
  /** Foreign addresses used for the relay test. Never receive anything: the dialogue stops before DATA. */
  relayTest?: { from: string; to: string };
};

type Conn = { conn: SmtpConn; greeting: string };

async function open(host: string, port: number, timeout: number): Promise<Conn> {
  const conn = new SmtpConn(await connectPlain(host, port, timeout));
  const g = await conn.read(timeout, 'greeting');
  if (g.code !== 220) throw new Error(`Unexpected greeting: ${g.text}`);
  return { conn, greeting: g.text };
}

async function startTls(c: SmtpConn, host: string, servername: string, timeout: number) {
  const r = await c.cmd('STARTTLS', timeout, 'starttls');
  if (r.code !== 220) throw new Error(`STARTTLS refused: ${r.text}`);
  c.detach();
  // Handshake without rejecting so we can report certificate problems separately from "TLS works".
  const s = await connectTls({ socket: c.socket, servername: sni(servername), rejectUnauthorized: false, minVersion: 'TLSv1.2' }, timeout);
  c.attach(s);
  return s;
}

export function certStatus(s: tls.TLSSocket, hostname: string): { trusted: boolean; detail: string } {
  const cert = s.getPeerCertificate();
  const protocol = `${s.getProtocol() ?? 'TLS'} ${s.getCipher()?.name ?? ''}`.trim();
  if (!s.authorized) return { trusted: false, detail: `${protocol}; certificate not trusted (${s.authorizationError})` };
  const idErr = tls.checkServerIdentity(hostname, cert);
  if (idErr) return { trusted: false, detail: `${protocol}; certificate does not cover ${hostname}` };
  return { trusted: true, detail: `${protocol}; trusted certificate for ${hostname}, expires ${cert.valid_to}` };
}

const quit = (c: SmtpConn) => { try { c.socket.write('QUIT\r\n'); c.socket.end(); } catch { /* closing anyway */ } };
const firstLine = (t: string) => t.split('\n')[0];

export async function checkMailServer(input: MtaCheckInput): Promise<{ ready: boolean; checks: MtaCheck[] }> {
  const t = input.timeoutMs ?? 10000;
  const hostname = (input.hostname ?? input.host).toLowerCase().replace(/\.$/, '');
  const mxPort = input.mxPort ?? 25;
  const relay = input.relayTest ?? { from: 'relay-test@example.net', to: 'relay-test@example.com' };
  const checks: MtaCheck[] = [];
  const add = (id: string, label: string, status: CheckStatus, detail: string) => checks.push({ id, label, status, detail });

  // ---- Port 25: banner, STARTTLS, no AUTH, not an open relay ----
  let mx: Conn | null = null;
  try {
    mx = await open(input.host, mxPort, t);
    const bannerHost = (mx.greeting.match(/^220[ -](\S+)/)?.[1] ?? '').toLowerCase();
    add('mx_banner', `Port ${mxPort} reachable`, bannerHost === hostname ? 'pass' : 'warn',
      bannerHost === hostname ? `Banner: ${firstLine(mx.greeting)}` : `Banner names "${bannerHost}", expected "${hostname}". Set myhostname to the PTR name.`);
  } catch (e) {
    add('mx_banner', `Port ${mxPort} reachable`, 'fail', `${(e as Error).message}. Inbound mail and bounces cannot arrive; many providers also block outbound port 25 by default.`);
  }

  if (mx) {
    const c = mx.conn;
    try {
      const ehlo = await c.cmd(`EHLO ${input.heloName}`, t, 'ehlo');
      if (ehlo.code !== 250) throw new Error(`EHLO refused: ${ehlo.text}`);
      add('mx_auth_plaintext', `No AUTH on port ${mxPort} before TLS`, parseAuthMechs(ehlo.text).length ? 'fail' : 'pass',
        parseAuthMechs(ehlo.text).length ? 'AUTH is offered over plaintext on port 25. Passwords could be sent unencrypted.' : 'AUTH is not offered before TLS.');

      // Relay test first, on the plaintext session, exactly as an abuser would try it.
      const mf = await c.cmd(`MAIL FROM:<${relay.from}>`, t, 'mail_from');
      if (mf.code >= 400) {
        add('open_relay', 'Not an open relay', 'pass', `Sender refused before RCPT: ${firstLine(mf.text)}`);
      } else {
        const rc = await c.cmd(`RCPT TO:<${relay.to}>`, t, 'rcpt_to');
        if (rc.code >= 500) add('open_relay', 'Not an open relay', 'pass', `Relay refused: ${firstLine(rc.text)}`);
        else if (rc.code >= 400) add('open_relay', 'Not an open relay', 'warn', `Temporarily refused (${firstLine(rc.text)}); re-run to confirm a permanent refusal.`);
        else add('open_relay', 'Not an open relay', 'fail', `OPEN RELAY: the server accepted mail for ${relay.to} without authentication (${firstLine(rc.text)}). Fix before sending anything.`);
      }
      await c.cmd('RSET', t, 'rset').catch(() => undefined);

      if (/^250[ -]STARTTLS/im.test(ehlo.text)) {
        const s = await startTls(c, input.host, hostname, t);
        const cs = certStatus(s, hostname);
        add('mx_tls', `STARTTLS on port ${mxPort}`, cs.trusted ? 'pass' : 'warn', cs.detail);
      } else {
        add('mx_tls', `STARTTLS on port ${mxPort}`, 'fail', 'STARTTLS is not offered. Gmail and Outlook mark unencrypted mail and some receivers refuse it.');
      }
    } catch (e) {
      add('mx_dialogue', `SMTP dialogue on port ${mxPort}`, 'fail', (e as Error).message);
    } finally {
      quit(c);
    }
  }

  // ---- Submission: TLS required before AUTH, unauthenticated mail refused ----
  if (input.submissionPort) {
    let sub: Conn | null = null;
    try {
      sub = await open(input.host, input.submissionPort, t);
      const c = sub.conn;
      const ehlo = await c.cmd(`EHLO ${input.heloName}`, t, 'ehlo');
      if (ehlo.code !== 250) throw new Error(`EHLO refused: ${ehlo.text}`);
      add('sub_auth_plaintext', 'Submission requires TLS before AUTH', parseAuthMechs(ehlo.text).length ? 'fail' : 'pass',
        parseAuthMechs(ehlo.text).length ? 'AUTH is offered before STARTTLS.' : 'AUTH is only offered after STARTTLS.');
      if (!/^250[ -]STARTTLS/im.test(ehlo.text)) throw new Error('STARTTLS is not offered on the submission port');
      const s = await startTls(c, input.host, hostname, t);
      const cs = certStatus(s, hostname);
      add('sub_tls', `TLS certificate on port ${input.submissionPort}`, cs.trusted ? 'pass' : 'fail',
        cs.trusted ? cs.detail : `${cs.detail}. Mail clients and the sending engine will refuse this certificate in production.`);
      const ehlo2 = await c.cmd(`EHLO ${input.heloName}`, t, 'ehlo');
      const mechs = parseAuthMechs(ehlo2.text);
      add('sub_auth', 'AUTH offered after TLS', mechs.length ? 'pass' : 'fail', mechs.length ? `Mechanisms: ${mechs.join(' ')}` : 'No AUTH mechanism offered after TLS; mailboxes cannot log in.');
      const mf = await c.cmd(`MAIL FROM:<postmaster@${hostname}>`, t, 'mail_from');
      const rc = mf.code < 400 ? await c.cmd(`RCPT TO:<${relay.to}>`, t, 'rcpt_to') : mf;
      add('sub_unauth', 'Unauthenticated submission refused', rc.code >= 500 ? 'pass' : rc.code >= 400 ? 'warn' : 'fail',
        rc.code >= 400 ? `Refused: ${firstLine(rc.text)}` : `Accepted without login (${firstLine(rc.text)}): anyone could send through this port.`);
      quit(c);
    } catch (e) {
      add('submission', `Submission port ${input.submissionPort}`, 'fail', (e as Error).message);
      if (sub) quit(sub.conn);
    }
  } else {
    add('submission', 'Submission port', 'skip', 'No submission port configured.');
  }

  // ---- IMAP (implicit TLS on 993, otherwise STARTTLS is not attempted here) ----
  if (input.imapPort) {
    try {
      const s = await connectTls({ host: input.imapHost ?? input.host, port: input.imapPort, servername: sni(hostname), rejectUnauthorized: false }, t);
      const greeting = await new Promise<string>((res, rej) => {
        const tm = setTimeout(() => rej(new Error('No IMAP greeting')), t);
        s.once('data', (d) => { clearTimeout(tm); res(d.toString()); });
      });
      const cs = certStatus(s, hostname);
      s.end();
      add('imap_tls', `IMAP TLS on port ${input.imapPort}`, !/^\* OK/.test(greeting) ? 'fail' : cs.trusted ? 'pass' : 'warn',
        /^\* OK/.test(greeting) ? cs.detail : `Unexpected greeting: ${greeting.slice(0, 80)}`);
    } catch (e) {
      add('imap_tls', `IMAP TLS on port ${input.imapPort}`, 'fail', (e as Error).message);
    }
  }

  // ---- PTR / forward-confirmed reverse DNS ----
  if (input.ip && input.lookup) {
    const names = (await input.lookup.reverse(input.ip).catch((): string[] => [])).map((n) => n.toLowerCase().replace(/\.$/, ''));
    let fcrdns = false;
    for (const n of names) if ((await input.lookup.a(n).catch((): string[] => [])).includes(input.ip)) fcrdns = true;
    if (!names.length) add('ptr', `Reverse DNS for ${input.ip}`, 'fail', 'No PTR record. Gmail, Outlook and Yahoo reject or junk mail from IPs without reverse DNS. Ask the IP owner to set it.');
    else if (!fcrdns) add('ptr', `Reverse DNS for ${input.ip}`, 'fail', `PTR ${names.join(', ')} does not resolve back to ${input.ip} (forward-confirmed reverse DNS fails).`);
    else if (!names.includes(hostname)) add('ptr', `Reverse DNS for ${input.ip}`, 'warn', `PTR is ${names.join(', ')}, but the server calls itself ${hostname}. Make them match.`);
    else add('ptr', `Reverse DNS for ${input.ip}`, 'pass', `${input.ip} ↔ ${hostname} (forward-confirmed)`);
  } else {
    add('ptr', 'Reverse DNS', 'skip', 'No sending IP given.');
  }

  return { ready: !checks.some((c) => c.status === 'fail'), checks };
}
