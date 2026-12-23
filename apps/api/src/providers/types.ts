export type ProviderKind = 'manual' | 'maildoso' | 'dovecot_sql';
export type SmtpSecurity = 'ssl' | 'starttls' | 'none';

export type ProviderRow = {
  id: string;
  org_id: string;
  name: string;
  kind: ProviderKind;
  config: Record<string, any>;
  secret_credential_id: string | null;
  smtp_host: string | null;
  smtp_port: number | null;
  smtp_security: SmtpSecurity | null;
  imap_host: string | null;
  imap_port: number | null;
  connect_timeout_ms: number;
  auth_timeout_ms: number;
  default_daily_limit: number;
  domain_daily_limit: number | null;
  max_mailboxes_per_domain: number;
  expected_mx: string[];
  spf_include: string | null;
  dkim_selectors: string[];
  enabled: boolean;
  is_default: boolean;
};

/** A mailbox as the provider reports it. */
export type RemoteMailbox = {
  externalId: string | null;
  email: string;
  /** Normalised lifecycle state. `pending` means the provider is still setting it up asynchronously. */
  state: 'active' | 'pending' | 'failed' | 'inactive' | 'unknown';
  rawStatus?: string;
  smtp?: { host: string; port: number; security: SmtpSecurity; securityInferred?: boolean };
  imap?: { host: string; port: number };
  username?: string;
  /** Only populated by providers that return the password (e.g. Maildoso lookup). Never logged or returned by the API. */
  password?: string;
  domainExternalId?: string | null;
  firstName?: string | null;
  lastName?: string | null;
};

export type RemoteDomain = { externalId: string; name: string; rawStatus: string; accountsLimit?: number | null; linkedAccounts?: number | null };

export type CreateMailboxRequest = {
  email: string;
  firstName: string;
  lastName: string;
  /** Password we generated and already stored in the vault (so retries reuse it). */
  password: string;
  /** Own mail server only: the Postfix transports (sending IPs) of the domain's fixed pool. Empty/absent = leave as is. */
  domainTransports?: string[] | null;
  /** Own mail server only: the daily sending limit the server enforces at submission. Absent = leave as is. */
  dailyLimit?: number | null;
};

export type ProviderCapabilities = {
  createMailbox: boolean;
  lookupMailbox: boolean;
  listMailboxes: boolean;
  listDomains: boolean;
  /** True if creation completes asynchronously and must be polled. */
  asyncCreation: boolean;
  /** True if the provider can hand back an existing mailbox's password (enables adopting without a reset). */
  returnsPasswords: boolean;
};

export type HealthResult = { ok: boolean; message: string; details?: Record<string, unknown> };

export interface ProviderAdapter {
  readonly kind: ProviderKind;
  readonly capabilities: ProviderCapabilities;
  /** Explains why creation is unavailable (missing config, disabled flag), or null when it is available. */
  createBlockedReason(): string | null;
  healthCheck(): Promise<HealthResult>;
  lookupMailbox(email: string): Promise<RemoteMailbox | null>;
  /** Must be idempotent at the provider (create-or-adopt). */
  createMailbox(req: CreateMailboxRequest): Promise<RemoteMailbox>;
  listMailboxes(): Promise<RemoteMailbox[]>;
  listDomains(): Promise<RemoteDomain[]>;
  /** Own mail server only: set the domain's fixed pool of sending IPs (Postfix transports). Empty = the server's default IP. */
  setDomainTransports?(domain: string, transports: string[]): Promise<void>;
  /** Own mail server only: hold (or release) the mail of every mailbox that leaves through this transport. */
  setTransportPaused?(transport: string, paused: boolean): Promise<void>;
  /** Own mail server only: the daily sending limit the server enforces for this mailbox at submission. */
  setMailboxDailyLimit?(email: string, limit: number | null): Promise<void>;
  /** Own mail server only: recipients accepted per mailbox and UTC day, for the last `days` days including today. */
  mailboxSendingHistory?(emails: string[], days: number): Promise<Array<{ email: string; day: string; sent: number }>>;
  /** Own mail server only: forward a copy of the mailbox's incoming mail to one address (null = stop). */
  setMailboxForward?(email: string, forwardTo: string | null): Promise<void>;
  close?(): Promise<void>;
}

export type AdapterContext = {
  provider: ProviderRow;
  /** Decrypts the provider's secret (API token / DB URL). Null if none is configured. */
  getSecret: () => Promise<string | null>;
  fetchImpl?: typeof fetch;
};

export function inferSecurityFromPort(port: number): { security: SmtpSecurity; inferred: true } {
  return { security: port === 465 ? 'ssl' : 'starttls', inferred: true };
}
