import { closePool } from '../db/pool.js';
import { pushDailyLimits } from '../services/serverLimits.js';

/**
 * Writes every own-server mailbox's daily limit to the mail server, which enforces it at submission.
 * Run once after upgrading a mail server that had no limits, and whenever the two may have drifted.
 */
pushDailyLimits(null, null)
  .then(async (r) => { console.log(`Daily limits written to the mail server: ${r.pushed}. Failed: ${r.failed}.`); await closePool(); if (r.failed) process.exit(1); })
  .catch(async (e) => { console.error(e.message); await closePool(); process.exit(1); });
