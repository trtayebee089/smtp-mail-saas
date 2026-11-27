import { NotSupportedError } from '../lib/errors.js';
import type { AdapterContext, ProviderAdapter } from './types.js';

/**
 * Manual provider: mailboxes are created outside this system (an existing provider dashboard, a hosting
 * panel, or by hand) and registered here with their SMTP credentials. "Provisioning" for these mailboxes
 * is verification only: SMTP connect, TLS and AUTH, plus DNS. Nothing is ever reported as created.
 */
export class ManualAdapter implements ProviderAdapter {
  readonly kind = 'manual' as const;
  readonly capabilities = {
    createMailbox: false, lookupMailbox: false, listMailboxes: false, listDomains: false,
    asyncCreation: false, returnsPasswords: false,
  };
  constructor(private ctx: AdapterContext) {}

  createBlockedReason() {
    return 'Manual providers cannot create mailboxes. Create the mailbox at the provider, then import it with its credentials.';
  }
  async healthCheck() {
    return { ok: true, message: 'Manual provider: no remote API to check. Mailboxes are verified individually by SMTP tests.' };
  }
  async lookupMailbox() {
    return null;
  }
  async createMailbox(): Promise<never> {
    throw new NotSupportedError(this.createBlockedReason());
  }
  async listMailboxes(): Promise<never> {
    throw new NotSupportedError('Manual providers have no remote inventory to list.');
  }
  async listDomains(): Promise<never> {
    throw new NotSupportedError('Manual providers have no remote inventory to list.');
  }
}
