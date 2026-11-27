import { closePool, withTx } from '../db/pool.js';
import { rekeyAll } from '../lib/vault.js';

/**
 * Key rotation:
 *  1. Add a new key to CREDENTIAL_KEYS (keep the old one) and set CREDENTIAL_ACTIVE_KEY to the new version.
 *  2. Run this command. It re-encrypts every credential with the active key in one transaction.
 *  3. Remove the old key from CREDENTIAL_KEYS after verifying the app still decrypts.
 */
withTx((db) => rekeyAll(db))
  .then(async (n) => { console.log(`Re-encrypted ${n} credential(s) with the active key.`); await closePool(); })
  .catch(async (e) => { console.error(e.message); await closePool(); process.exit(1); });
