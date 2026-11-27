import { ProviderError } from './errors.js';

/**
 * Clients for adding custom SMTP/IMAP mailboxes to sending tools, server to server.
 * Passwords travel only in the request body to the tool over HTTPS; they are never written to a file, a log,
 * an error message or an API response of ours (see scrub()).
 *
 * Instantly API v2 (developer.instantly.ai):
 *   GET  /api/v2/accounts?limit=1              key check (scope accounts:read)
 *   GET  /api/v2/accounts?search=<email>       duplicate check before create
 *   POST /api/v2/accounts                      provider_code 1 = custom IMAP/SMTP (scope accounts:create)
 *   Bearer auth. Body is strict (additionalProperties: false). Warm-up is NOT enabled at creation.
 * Smartlead (api.smartlead.ai):
 *   GET  /api/v1/email-accounts/?api_key=&limit=1
 *   POST /api/v1/email-accounts/save?api_key=  → { ok, emailAccountId }; 400 ACCOUNT_ALREADY_EXIST; 406 ACCOUNT_VERIFICATION_FAILED
 *   warmup_enabled is required by the API; we always send false.
 */

export type ToolMailbox = {
  email: string; firstName: string; lastName: string;
  smtpHost: string; smtpPort: number; imapHost: string; imapPort: number;
  username: string; password: string; dailyLimit: number;
};
export type PushOutcome = { status: 'pushed' | 'exists'; remoteId: string | null; message?: string };

export interface SendingToolClient {
  readonly kind: 'instantly' | 'smartlead';
  verify(): Promise<string>;
  push(m: ToolMailbox): Promise<PushOutcome>;
}

/** Remove any secret that might be echoed back inside a provider error. */
export function scrub(text: string, secrets: string[]) {
  let t = text;
  for (const s of secrets) if (s && s.length >= 4) t = t.split(s).join('[redacted]');
  return t.slice(0, 500);
}

const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));

async function request(fetchImpl: typeof fetch, url: string, init: RequestInit, label: string, attempts = 3): Promise<{ status: number; data: any; headers: Headers }> {
  for (let i = 1; ; i++) {
    const ctrl = new AbortController();
    const timer = setTimeout(() => ctrl.abort(), 30000);
    let res: Response;
    try {
      res = await fetchImpl(url, { ...init, signal: ctrl.signal });
    } catch (e) {
      // URLs may carry an API key (Smartlead): never include them in errors.
      throw new ProviderError(`${label} request failed: ${(e as Error).name === 'AbortError' ? 'timeout' : (e as Error).message}`, false);
    } finally { clearTimeout(timer); }
    const text = await res.text();
    let data: any = null;
    try { data = text ? JSON.parse(text) : null; } catch { data = { message: text.slice(0, 300) }; }
    if (res.status === 429 && i < attempts) {
      const wait = Number(res.headers.get('retry-after') ?? data?.error?.retry_after_seconds ?? 5);
      await sleep(Math.min(60, Math.max(1, wait)) * 1000);
      continue;
    }
    return { status: res.status, data, headers: res.headers };
  }
}
const errText = (d: any) => (typeof d?.message === 'string' ? d.message : d?.error?.message ?? d?.error ?? JSON.stringify(d ?? {})).toString();

export class InstantlyClient implements SendingToolClient {
  readonly kind = 'instantly' as const;
  constructor(private key: string, private fetchImpl: typeof fetch = fetch, private base = 'https://api.instantly.ai') {}
  private h() { return { Authorization: `Bearer ${this.key}`, 'Content-Type': 'application/json', Accept: 'application/json' }; }

  async verify() {
    const r = await request(this.fetchImpl, `${this.base}/api/v2/accounts?limit=1`, { method: 'GET', headers: this.h() }, 'Instantly');
    if (r.status === 401) throw new ProviderError('Instantly rejected the API key (401)', true, 401);
    if (r.status === 403) throw new ProviderError('The Instantly API key lacks the accounts:read / accounts:create scopes (403)', true, 403);
    if (r.status >= 400) throw new ProviderError(`Instantly key check failed: HTTP ${r.status} ${errText(r.data)}`, r.status < 500, r.status);
    return 'API key accepted';
  }

  async push(m: ToolMailbox): Promise<PushOutcome> {
    const found = await request(this.fetchImpl, `${this.base}/api/v2/accounts?limit=10&search=${encodeURIComponent(m.email)}`, { method: 'GET', headers: this.h() }, 'Instantly');
    if (found.status < 300 && Array.isArray(found.data?.items) && found.data.items.some((a: any) => String(a.email).toLowerCase() === m.email.toLowerCase())) {
      return { status: 'exists', remoteId: m.email, message: 'Already in Instantly' };
    }
    const body = {
      email: m.email, first_name: m.firstName, last_name: m.lastName, provider_code: 1,
      imap_username: m.username, imap_password: m.password, imap_host: m.imapHost, imap_port: m.imapPort,
      smtp_username: m.username, smtp_password: m.password, smtp_host: m.smtpHost, smtp_port: m.smtpPort,
      daily_limit: m.dailyLimit,
    };
    const r = await request(this.fetchImpl, `${this.base}/api/v2/accounts`, { method: 'POST', headers: this.h(), body: JSON.stringify(body) }, 'Instantly');
    if (r.status < 300) return { status: 'pushed', remoteId: String(r.data?.email ?? m.email) };
    const msg = scrub(errText(r.data), [m.password, this.key]);
    if (/already exists|already added|duplicate/i.test(msg)) return { status: 'exists', remoteId: m.email, message: msg };
    if (r.status === 402) throw new ProviderError('Instantly requires a paid plan for this (402)', true, 402);
    throw new ProviderError(`Instantly HTTP ${r.status}: ${msg}`, r.status < 500, r.status);
  }
}

export class SmartleadClient implements SendingToolClient {
  readonly kind = 'smartlead' as const;
  constructor(private key: string, private fetchImpl: typeof fetch = fetch, private base = 'https://server.smartlead.ai') {}
  private url(path: string, extra = '') { return `${this.base}${path}?api_key=${encodeURIComponent(this.key)}${extra}`; }

  async verify() {
    const r = await request(this.fetchImpl, this.url('/api/v1/email-accounts/', '&offset=0&limit=1'), { method: 'GET', headers: { Accept: 'application/json' } }, 'Smartlead');
    if (r.status === 401) throw new ProviderError('Smartlead rejected the API key (401)', true, 401);
    if (r.status >= 400) throw new ProviderError(`Smartlead key check failed: HTTP ${r.status} ${scrub(errText(r.data), [this.key])}`, r.status < 500, r.status);
    return 'API key accepted';
  }

  async push(m: ToolMailbox): Promise<PushOutcome> {
    const body = {
      from_name: `${m.firstName} ${m.lastName}`.trim(), from_email: m.email, user_name: m.username, password: m.password,
      smtp_host: m.smtpHost, smtp_port: m.smtpPort, imap_host: m.imapHost, imap_port: m.imapPort,
      max_email_per_day: m.dailyLimit, warmup_enabled: false,
    };
    const r = await request(this.fetchImpl, this.url('/api/v1/email-accounts/save'), { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(body) }, 'Smartlead');
    if (r.status < 300 && r.data?.ok !== false) return { status: 'pushed', remoteId: r.data?.emailAccountId != null ? String(r.data.emailAccountId) : null };
    const raw = JSON.stringify(r.data ?? {});
    const msg = scrub(errText(r.data), [m.password, this.key]);
    if (/ACCOUNT_ALREADY_EXIST/i.test(raw) || /already exist/i.test(msg)) {
      const id = r.data?.emailAccountId ?? r.data?.error?.emailAccountId ?? r.data?.data?.emailAccountId;
      return { status: 'exists', remoteId: id != null ? String(id) : null, message: 'Already in Smartlead' };
    }
    if (r.status === 406) throw new ProviderError(`Smartlead could not log in to the mailbox over SMTP/IMAP: ${msg}`, true, 406);
    throw new ProviderError(`Smartlead HTTP ${r.status}: ${msg}`, r.status < 500, r.status);
  }
}

export type ToolFactory = (kind: string, key: string) => SendingToolClient;
export const defaultToolFactory: ToolFactory = (kind, key) => {
  if (kind === 'instantly') return new InstantlyClient(key);
  if (kind === 'smartlead') return new SmartleadClient(key);
  throw new Error(`Unknown sending tool ${kind}`);
};
