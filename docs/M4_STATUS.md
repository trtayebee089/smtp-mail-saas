# Milestone 4 status: scaling infrastructure

_2026-11-27 · builds on M1–M3_

The plan's M4 was "Cloudflare DNS writes (authorized), the own-MTA cohort, a capacity-driven scaling report, then the multi-tenant SaaS layer". The capacity-driven scaling report shipped in M3. **The multi-tenant SaaS layer is deliberately not started.** The brief fixes the order as infrastructure → provisioning → internal use → measurement → scaling → SaaS, and the pilot hasn't produced go/no-go data yet. Every table already carries `org_id`, so that layer can be added later without a rewrite.

## Implemented and tested

| Area | What works |
|---|---|
| Schema | `004_scale.sql`: dns_accounts, dns_changes (audit trail and rollback data), dkim_keys, sending_ips, reputation_checks, reputation_events; domains gain dns_account_id, dns_zone_id and dmarc_rua. |
| **DNS automation (Cloudflare)** | Link a domain to a Cloudflare account (read-only zone lookup), then **Plan** (diff of desired against live records) → **approve specific changes** → **Apply** → **Roll back**. |
| DNS safety rules | Accounts start **read-only**, and only an **owner** can enable writes. Each apply needs an admin plus the explicit change ids, and the plan is **recomputed at apply time** so stale approvals are skipped. Records are **never deleted**; rollback may delete only a record we created. Existing DMARC and DKIM are **never overwritten**. SPF is only **merged** (provider include added, every existing mechanism kept), and multiple SPF records are reported, not touched. Expected MX records are added; unexpected MX records are reported and left alone. Every write is stored with its previous value and audited. |
| **DKIM keys** | RSA-2048 per domain and selector. The private key is encrypted in the vault, the public TXT is fed into the DNS plan, and the domain's DKIM check switches to the new selector. Retire the old key after rotation. `npm run dkim:export -w apps/api -- --out /etc/opendkim` writes the OpenDKIM KeyTable, SigningTable and key files **on the mail server only**; private keys never go out over the API. |
| **Reputation monitoring** | Domain blocklists: Spamhaus DBL and SURBL. IP blocklists: Spamhaus ZEN, SpamCop, Barracuda and PSBL. Sending IPs also get PTR and **forward-confirmed reverse DNS**. A sweep runs every REPUTATION_CHECK_INTERVAL_MINUTES. A **newly listed domain has its mailboxes paused automatically** and the domain set to warning. Delisting is recorded but **never auto-resumes**. IP listings raise alerts only. |
| Blocklist validity | Before trusting a list, its **always-listed test entry** (`2.0.0.127`, `dbltest.com`, `test.surbl.org`) is queried. If the list doesn't answer, results are reported as **error ("not answering from this resolver")**, never as clean. |
| **Bulk allocation** | Spreads a list of **real** sender identities over domains whose provider can create mailboxes and that have free capacity, emptiest domain first, skipping addresses that already exist. Domains with DNS not ready are excluded by default. Preview first, then apply, which creates one normal provisioning batch per domain so all M1 safeguards still apply. It never invents identities. |
| Panel | Domain drawer gains **DNS automation** (link, plan with risk badges and warnings, approve and apply, history with rollback) and **DKIM keys**. New **Reputation** page with blocklist status, sending IPs (PTR/FCrDNS) and listing events. **Settings → DNS accounts** handles token verification and the owner-only write switch. **Provisioning → Bulk allocation** has preview and apply. |

### Tests: `npm test` runs 81 tests, all passing (10 new)

- DNS plan rules:
  - empty zone;
  - SPF merge keeps existing mechanisms;
  - multiple SPF, existing DMARC, a different DKIM key, a DKIM CNAME and foreign MX are all left untouched.
- Cloudflare contract (in-memory v4 API):
  - writes are refused while disabled, and an admin can't enable them (owner only);
  - only approved ids are written, and a stale id is skipped;
  - re-planning after apply is idempotent;
  - rollback of an update restores the previous value, and rollback of a create deletes our record;
  - double rollback is refused, and audit entries are written.
- DKIM: the published TXT verifies signatures made with the vault's private key (2048-bit), and nothing private appears in table reads.
- Reputation:
  - a new DBL listing auto-pauses mailboxes once and records the event;
  - delisting doesn't resume;
  - a Spamhaus refusal (`127.255.255.254`) and a silent list (test entry not answering) are both errors;
  - an IP listing raises an alert only, and FCrDNS passes and fails as expected.
- Allocation: even spread with capacity respected, a taken address is skipped, manual and DNS-not-ready domains are excluded, and apply queues exactly the planned mailboxes.

### Manual verification (local browser), with a real finding

- **Blocklist check on example.com, first run:** every lookup failed with ECONNREFUSED. Node's default resolver on this machine is 127.0.0.1. Fix: blocklist lookups fall back to `DNS_RESOLVERS` when `DNSBL_RESOLVERS` is empty.
- **Second run:** Spamhaus DBL then reported **clean**, but querying the lists' own test entries showed that **Spamhaus answers NXDOMAIN for everything via 1.1.1.1**, and via 8.8.8.8 ZEN answers but DBL doesn't. That "clean" would have been false. This led to the test-entry validation above. After the fix, the panel shows DBL as **error (not answering from this resolver)** and SURBL as a validated **clean**.
- **Panel checks:**
  - The domain drawer shows the DNS automation and DKIM sections.
  - The bulk allocation preview correctly excluded a manual-provider domain and explained why. Its reason text was improved for the "no eligible domains" case.
  - The DNS-notice copy was updated to mention approved automation.
- **Cleanup:** the demo data was removed afterwards.

## Not verified / needs real access

| Item | Status |
|---|---|
| Cloudflare against the real API | Tested against an in-memory implementation of the documented v4 endpoints and envelope. **Not yet run against a real Cloudflare account.** First use: link one low-risk domain, review the plan, apply one TXT change, then test rollback. |
| Spamhaus results | Need our own recursive resolver (`DNSBL_RESOLVERS`) or a free Spamhaus DQS key (`SPAMHAUS_DQS_KEY`). Until then Spamhaus shows as error, by design. |
| Own MTA | DKIM keys and the OpenDKIM export are ready. Postfix/Dovecot/OpenDKIM deployment still needs the servers, a /24 with PTR control, and port 25 (audit §4A). The `dovecot_sql` adapter and schema from M1 are the provisioning side. |
| PTR on real IPs | Needs the leased IPs. |

## Recommended order from here

1. **Unblock and run the pilot** ([M3_STATUS.md](M3_STATUS.md) run-book): Maildoso credentials, seed accounts, a public HTTPS unsubscribe host.
2. Add a Cloudflare account read-only and **plan** the 30 pilot domains. Review the diffs, enable writes, then apply in small sets.
3. Set up a resolver or DQS key and let the reputation sweep run daily.
4. When the own MTA exists: generate DKIM keys, export them to OpenDKIM, add the sending IPs, and run the own-MTA cohort through placement tests.
5. **Only after a "Go" verdict**: scale with the bulk allocation planner, then plan the multi-tenant SaaS layer (orgs and invites, per-tenant limits, billing, abuse controls).
