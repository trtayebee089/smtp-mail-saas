import { NotSupportedError, ProviderError } from '../lib/errors.js';
import {
  inferSecurityFromPort,
  type AdapterContext, type CreateMailboxRequest, type ProviderAdapter, type RemoteDomain, type RemoteMailbox,
} from './types.js';

/**
 * Maildoso REST adapter, written against Maildoso's published OpenAPI document (info.version 0.1.0).
 *
 * Facts taken from the spec:
 *  - Auth: `Authorization: Bearer <PAT>` (PAT from app.maildoso.com → Settings → API Keys).
 *  - GET  /v1/user/accounts-lookup?keyword=&limit=&offset=  → { items: EmailAccount[], meta }
 *         EmailAccount has email_account, password, status, smtp{smtp_host,port}, imap{imap_host,port}.
 *  - POST /v1/user/accounts  body EmailAccountInsert[] → 202 { results, task_id }. Async lifecycle:
 *         setup_awaiting → setup_processing → active | failed. No task-status endpoint is documented,
 *         so completion is detected by polling the lookup endpoint.
 *  - GET  /v1/user/domains → EmailDomain[] (no pagination).
 *  - GET  /v1/user/stats   → quotas { maildoso_accounts: { total, in_use }, ... }.
 *
 * NOT in the spec (and therefore configuration, not assumption):
 *  - The REST base URL: the OpenAPI doc has no `servers` block. `config.baseUrl` is required.
 *  - The SMTP username: the spec says to authenticate with the account's email and password, so we use
 *    email_account and let the SMTP auth test confirm it.
 *  - SMTP encryption: the spec gives host and port only, so the mode is inferred from the port
 *    (465 → ssl, otherwise starttls) and the probe verifies it.
 *
 * Creating accounts consumes paid Maildoso plan quota, so it is refused unless `config.allowCreate === true`.
 */

type MaildosoAccount = {
  id: number;
  email_account: string;
  password?: string;
  status?: string;
  is_active?: boolean;
  domain_id?: number;
  smtp?: { smtp_host: string; port: number } | null;
  imap?: { imap_host: string; port: number } | null;
  provider?: string;
  first_name?: string | null;
  last_name?: string | null;
};

const ACTIVE = new Set(['active']);
const PENDING = new Set(['pending', 'setup_awaiting', 'setup_processing']);
const FAILED = new Set(['failed']);

export function mapMaildosoAccount(a: MaildosoAccount): RemoteMailbox {
  const status = (a.status ?? '').toLowerCase();
  const state: RemoteMailbox['state'] = ACTIVE.has(status) ? 'active' : PENDING.has(status) ? 'pending' : FAILED.has(status) ? 'failed' : status ? 'inactive' : 'unknown';
  const out: RemoteMailbox = {
    externalId: String(a.id), email: a.email_account.toLowerCase(), state, rawStatus: a.status,
    username: a.email_account, domainExternalId: a.domain_id != null ? String(a.domain_id) : null,
    firstName: a.first_name?.trim() || null, lastName: a.last_name?.trim() || null,
  };
  if (a.smtp?.smtp_host && a.smtp.port) {
    const sec = inferSecurityFromPort(a.smtp.port);
    out.smtp = { host: a.smtp.smtp_host, port: a.smtp.port, security: sec.security, securityInferred: true };
  }
  if (a.imap?.imap_host && a.imap.port) out.imap = { host: a.imap.imap_host, port: a.imap.port };
  if (a.password) out.password = a.password;
  return out;
}

export class MaildosoAdapter implements ProviderAdapter {
  readonly kind = 'maildoso' as const;
  readonly capabilities = {
    createMailbox: true, lookupMailbox: true, listMailboxes: true, listDomains: true,
    asyncCreation: true, returnsPasswords: true,
  };
  private fetchImpl: typeof fetch;
  constructor(private ctx: AdapterContext) {
    this.fetchImpl = ctx.fetchImpl ?? fetch;
  }

  private get baseUrl(): string | null {
    const u = this.ctx.provider.config?.baseUrl as string | undefined;
    return u ? u.replace(/\/+$/, '') : null;
  }

  createBlockedReason(): string | null {
    if (!this.baseUrl) return 'Maildoso base URL is not configured (it is not stated in Maildoso\'s OpenAPI spec; confirm it with Maildoso).';
    if (!this.ctx.provider.secret_credential_id) return 'Maildoso API token (PAT) is not configured.';
    if (this.ctx.provider.config?.allowCreate !== true) return 'Mailbox creation on Maildoso is disabled for this provider (allowCreate=false). It uses paid plan quota; enable it explicitly.';
    return null;
  }

  private async request<T>(method: string, path: string, body?: unknown): Promise<{ status: number; data: T }> {
    if (!this.baseUrl) throw new NotSupportedError('Maildoso base URL is not configured');
    const token = await this.ctx.getSecret();
    if (!token) throw new NotSupportedError('Maildoso API token is not configured');
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 20000);
    let res: Response;
    try {
      res = await this.fetchImpl(`${this.baseUrl}${path}`, {
        method,
        headers: { Authorization: `Bearer ${token}`, Accept: 'application/json', ...(body ? { 'Content-Type': 'application/json' } : {}) },
        body: body ? JSON.stringify(body) : undefined,
        signal: controller.signal,
      });
    } catch (e) {
      throw new ProviderError(`Maildoso request failed: ${(e as Error).name === 'AbortError' ? 'timeout' : (e as Error).message}`, false);
    } finally {
      clearTimeout(timer);
    }
    const text = await res.text();
    let data: any = null;
    try { data = text ? JSON.parse(text) : null; } catch { data = text; }
    if (res.ok) return { status: res.status, data };
    const detail = typeof data === 'object' && data ? JSON.stringify(data.detail ?? data).slice(0, 400) : String(text).slice(0, 400);
    // 429 and 5xx are temporary; 4xx are permanent (bad request, auth, quota, duplicates).
    const permanent = res.status >= 400 && res.status < 500 && res.status !== 429 && res.status !== 408;
    throw new ProviderError(`Maildoso ${method} ${path} → HTTP ${res.status}: ${detail}`, permanent, res.status);
  }

  async healthCheck() {
    if (!this.baseUrl) return { ok: false, message: 'Base URL not configured' };
    if (!this.ctx.provider.secret_credential_id) return { ok: false, message: 'API token not configured' };
    try {
      const { data } = await this.request<any>('GET', '/v1/user/stats');
      const acc = data?.maildoso_accounts;
      return {
        ok: true,
        message: acc ? `Connected. Maildoso mailboxes in use: ${acc.in_use} of ${acc.total}.` : 'Connected.',
        details: { quotas: data },
      };
    } catch (e) {
      return { ok: false, message: (e as Error).message };
    }
  }

  async lookupMailbox(email: string): Promise<RemoteMailbox | null> {
    const target = email.toLowerCase();
    const qs = new URLSearchParams({ keyword: target, limit: '50', offset: '0' });
    const { data } = await this.request<{ items: MaildosoAccount[] }>('GET', `/v1/user/accounts-lookup?${qs}`);
    const hit = (data?.items ?? []).find((a) => a.email_account?.toLowerCase() === target);
    return hit ? mapMaildosoAccount(hit) : null;
  }

  async createMailbox(req: CreateMailboxRequest): Promise<RemoteMailbox> {
    const blocked = this.createBlockedReason();
    if (blocked) throw new NotSupportedError(blocked);
    // Idempotency: adopt an existing account rather than creating a duplicate (Maildoso returns 400 on duplicates).
    const existing = await this.lookupMailbox(req.email);
    if (existing) return existing;
    const { data } = await this.request<{ results?: MaildosoAccount[]; task_id?: string | null }>('POST', '/v1/user/accounts', [
      { email_account: req.email, first_name: req.firstName, last_name: req.lastName, password: req.password },
    ]);
    const created = (data?.results ?? []).find((a) => a.email_account?.toLowerCase() === req.email.toLowerCase());
    if (!created) return { externalId: null, email: req.email, state: 'pending', rawStatus: 'submitted' };
    const mapped = mapMaildosoAccount(created);
    if (!mapped.password) mapped.password = req.password;
    return mapped;
  }

  async listMailboxes(): Promise<RemoteMailbox[]> {
    const out: RemoteMailbox[] = [];
    const limit = 500;
    for (let offset = 0; offset < 100000; offset += limit) {
      const qs = new URLSearchParams({ limit: String(limit), offset: String(offset), order_by: 'id' });
      const { data } = await this.request<{ items: MaildosoAccount[]; meta?: { total?: number } }>('GET', `/v1/user/accounts-lookup?${qs}`);
      const items = data?.items ?? [];
      out.push(...items.map(mapMaildosoAccount));
      if (items.length < limit || (data.meta?.total != null && out.length >= data.meta.total)) break;
    }
    return out;
  }

  async listDomains(): Promise<RemoteDomain[]> {
    const { data } = await this.request<any[]>('GET', '/v1/user/domains');
    return (data ?? []).map((d) => ({
      externalId: String(d.id), name: String(d.domain_name).toLowerCase(), rawStatus: d.domain_status,
      accountsLimit: d.accounts_limit ?? null, linkedAccounts: d.linked_accounts ?? null,
    }));
  }
}
