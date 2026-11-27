import { getPool, one, type Db } from '../db/pool.js';
import { notFound } from '../lib/errors.js';
import { reveal } from '../lib/vault.js';
import { DovecotSqlAdapter } from './dovecotSql.js';
import { MaildosoAdapter } from './maildoso.js';
import { ManualAdapter } from './manual.js';
import type { AdapterContext, ProviderAdapter, ProviderKind, ProviderRow } from './types.js';

type Factory = (ctx: AdapterContext) => ProviderAdapter;

/** The only place that knows concrete adapter classes. Business logic depends on ProviderAdapter alone. */
const factories: Record<ProviderKind, Factory> = {
  manual: (ctx) => new ManualAdapter(ctx),
  maildoso: (ctx) => new MaildosoAdapter(ctx),
  dovecot_sql: (ctx) => new DovecotSqlAdapter(ctx),
};

/** Test hook: swap a factory (e.g. with a fake adapter). Returns a restore function. */
export function overrideAdapterFactory(kind: ProviderKind, f: Factory) {
  const prev = factories[kind];
  factories[kind] = f;
  return () => { factories[kind] = prev; };
}

export function adapterFor(provider: ProviderRow, db: Db = getPool()): ProviderAdapter {
  return factories[provider.kind]({
    provider,
    getSecret: async () => (provider.secret_credential_id ? reveal(db, provider.secret_credential_id) : null),
  });
}

export async function loadProvider(id: string, orgId: string, db: Db = getPool()): Promise<ProviderRow> {
  const p = await one<ProviderRow>(`SELECT * FROM providers WHERE id=$1 AND org_id=$2`, [id, orgId], db);
  if (!p) throw notFound('Provider');
  return p;
}

export const PROVIDER_KINDS: Array<{ kind: ProviderKind; label: string; description: string }> = [
  { kind: 'manual', label: 'Manual / existing provider', description: 'Register mailboxes created elsewhere (with credentials) and verify them. Never creates anything.' },
  { kind: 'maildoso', label: 'Maildoso API', description: 'Look up, sync and (only when explicitly enabled) create Maildoso SMTP mailboxes through the REST API.' },
  { kind: 'dovecot_sql', label: 'Self-hosted Postfix + Dovecot', description: 'Create virtual users in our own mail server database (audit Phase 1 infrastructure).' },
];
