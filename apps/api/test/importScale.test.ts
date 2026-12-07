import { afterAll, beforeEach, describe, expect, it } from 'vitest';
import { closePool, one, q } from '../src/db/pool.js';
import { closeQueues } from '../src/queue/queues.js';
import { exportToolCsv } from '../src/services/toolExport.js';
import { importMailboxesCsv } from '../src/services/mailboxes.js';
import { createProvider } from '../src/services/providers.js';
import { actorFor, resetDb } from './helpers.js';

let orgId: string;
beforeEach(async () => { orgId = await resetDb(); });
afterAll(async () => { await closeQueues(); await closePool(); });

/**
 * A synthetic file shaped like Maildoso's real export (1,000 mailboxes, 100 domains x 10, one SMTP host,
 * 12 IMAP hosts). Fake domains and passwords only; the real files never enter the repo.
 */
function maildosoInstantlyFile(domains = 100, perDomain = 10) {
  const head = 'Email,First Name,Last Name,IMAP Username,IMAP Password,IMAP Host,IMAP Port,SMTP Username,SMTP Password,SMTP Host,SMTP Port,Daily Limit,Warmup Enabled,Warmup Limit,Warmup Increment';
  const lines = [head];
  for (let d = 0; d < domains; d++) {
    for (let i = 0; i < perDomain; i++) {
      const email = `user${i}@scale-${d}.example`;
      const pw = `Fake-pw-${d}-${i}-xyz`;
      lines.push(`${email},First${i},Last${d},${email},${pw},imap${(d * perDomain + i) % 12}.mail.example,993,${email},${pw},smtp.mail.example,587,30,FALSE,80,4`);
    }
  }
  return lines.join('\n') + '\n';
}

describe('Maildoso-sized import', () => {
  it('previews and imports 1,000 mailboxes on 100 new domains, keeping each mailbox\'s IMAP host', async () => {
    const a = actorFor(orgId, 'owner');
    const p = await createProvider(a, { name: 'Maildoso', kind: 'manual', config: {}, smtpHost: 'smtp.mail.example', smtpPort: 587, smtpSecurity: 'starttls', defaultDailyLimit: 30, maxMailboxesPerDomain: 10 });
    const csv = maildosoInstantlyFile();
    expect(csv.length).toBeLessThan(5_000_000); // the route's limit

    let t = Date.now();
    const preview = await importMailboxesCsv(a, csv, { providerId: p.id, createMissingDomains: true, dryRun: true });
    const previewMs = Date.now() - t;
    expect(preview.summary).toMatchObject({ created: 1000 });
    expect((await one(`SELECT count(*)::int n FROM mailboxes`))!.n).toBe(0);
    expect((await one(`SELECT count(*)::int n FROM domains`))!.n).toBe(0);
    expect((await one(`SELECT count(*)::int n FROM credentials`))!.n).toBe(0);

    t = Date.now();
    const res = await importMailboxesCsv(a, csv, { providerId: p.id, createMissingDomains: true });
    const importMs = Date.now() - t;
    expect(res.createdIds).toHaveLength(1000);
    expect((await one(`SELECT count(*)::int n FROM domains`))!.n).toBe(100);
    expect((await one(`SELECT count(*)::int n FROM credentials`))!.n).toBe(1000);
    const hosts = await q(`SELECT imap_host, count(*)::int n FROM mailboxes GROUP BY imap_host`);
    expect(hosts).toHaveLength(12);
    expect(await q(`SELECT DISTINCT daily_limit, smtp_security FROM mailboxes`)).toEqual([{ daily_limit: 30, smtp_security: 'starttls' }]);
    // Nothing secret in the stored audit entry or the response.
    expect(JSON.stringify(res)).not.toContain('Fake-pw-');
    expect(JSON.stringify(await q(`SELECT metadata FROM audit_logs`))).not.toContain('Fake-pw-');

    // Re-running the same file is a no-op: everything is reported as already in the inventory.
    const again = await importMailboxesCsv(a, csv, { providerId: p.id, createMissingDomains: true, dryRun: true });
    expect(again.summary).toMatchObject({ created: 0, duplicate: 1000 });

    // Round trip: our Instantly file carries the same per-mailbox IMAP host back out.
    const out = await exportToolCsv(orgId, 'instantly', {}, { includePasswords: true });
    expect(out.count).toBe(1000);
    expect(out.csv).toContain('user3@scale-7.example,First3,Last7,user3@scale-7.example,Fake-pw-7-3-xyz,imap1.mail.example,993');

    // Generous bounds: a real run on a dev laptop takes a few seconds each.
    console.log(`1,000-row import: preview ${previewMs} ms, import ${importMs} ms`);
    expect(previewMs).toBeLessThan(60_000);
    expect(importMs).toBeLessThan(60_000);
  }, 180_000);
});
