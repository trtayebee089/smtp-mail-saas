# Milestone 3 status: pilot and measurement tooling

_2026-11-27 · builds on [M1_STATUS.md](M1_STATUS.md) and [M2_STATUS.md](M2_STATUS.md)_

Phase 5 of the plan is the pilot: provision a controlled batch, test it, send consent-based tests, measure, then recommend scaling. Running that pilot needs real access we don't have yet. This milestone builds the **measurement instruments** the pilot needs and proves them against real IMAP and SMTP servers locally, so the pilot can start the day access arrives.

## Implemented and tested

| Area | What works |
|---|---|
| Schema | `003_pilot.sql`: seed_inboxes, placement_tests, placement_results, and `messages.meta`. |
| Seed inboxes | Mailboxes we own at Gmail, Outlook, Yahoo and others. IMAP credentials are encrypted and write-only. A connection test lists folders and detects the spam folder via the `\Junk` special-use flag or common names (`[Gmail]/Spam`, `Junk`, `Junk Email`, `Bulk`), plus custom names. |
| Placement tests | One probe per (pilot mailbox × seed), sent **through the normal sending engine**, so limits, spacing and suppression apply. Probes can mirror campaign mail (List-Unsubscribe and footer) and carry `X-MI-Seed-Token`. A worker reads the seeds read-only (INBOX and spam folders) and records **inbox / spam / missing / send_failed**, the folder, and the receiver's **SPF/DKIM/DMARC verdict** from its `Authentication-Results` header. It re-checks every 2 minutes until resolved or timed out. |
| Pilot report | Groups by provider (cohort), e.g. Maildoso vs our own MTA. For each cohort: inventory, accepted, deferrals, hard bounces, complaints, unsubscribes, rejections, seed inbox rate, DMARC/SPF/DKIM pass at receivers, and DNS readiness. |
| Go / no-go | Seven explicit checks per cohort: auth success ≥ 98%, hard bounce ≤ 2%, complaints ≤ 0.1%, rejections ≤ 2%, seed inbox ≥ 80%, receiver DMARC pass ≥ 95%, DNS readiness ≥ 80. Each check shows target, measured value and sample. **Below the minimum sample (200 sends, 30 placement probes, 20 auth tests) the verdict is "insufficient data".** All thresholds are configurable (`PILOT_*`). |
| Cohort comparison | Inbox-rate gap against the best cohort; "parity" means within 5 points (the audit's go/no-go: "inbox placement equal to market leaders"). It only runs when two cohorts each have enough probes. |
| Scaling | Measured provisioning throughput (peak per hour, average job time), measured sending throughput, configured versus used capacity, and the extra mailboxes, domains and provisioning hours needed for 300, 1,000 and 2,000 mailboxes. Recommendations are generated from verdicts and measurements, e.g. "Do not scale X: …", "not enough data (…)", "scale in ×2 steps". |
| Exports | Shareable Markdown report, plus CSVs per mailbox and per domain. |
| Panel | New **Pilot & placement** page with three tabs: Report, Placement tests (live result matrix per mailbox × seed with auth verdicts), and Seed inboxes. |
| **M2 gap closed** | **IMAP bounce polling is now verified against a real IMAP server** (GreenMail): it ingests a DSN, ignores an ordinary reply, leaves both messages unread (`\Seen` not set), and does not re-read old UIDs. IMAP now requires STARTTLS in production on non-993 ports. |

### Tests: `npm test` runs 71 tests, all passing (6 new)

- **GreenMail integration** (skipped automatically if the container is not running):
  - the IMAP bounce poller, as described above;
  - placement end to end. The probes go through the sending engine to an SMTP server that acts as the receiving provider. It files gmail-seed mail into INBOX with passing auth, outlook-seed mail into Junk with failing DMARC, and drops yahoo-seed mail. Each probe is then read back over IMAP, and the timeout resolves the dropped one as "missing". The pilot report, Markdown and CSV are checked against the same data.
- **Unit tests:** go / pass / no-go / insufficient-data verdicts, and parsing of `Authentication-Results` (folded headers; the first header wins).

### Manual verification (local browser)

A sandbox sender with 2 mailboxes and 3 GreenMail seed inboxes. The dev SMTP sandbox can deliver `@seed.test` mail into GreenMail; "junk" seeds land in Junk.

- **Placement test:** I created it in the panel with 2 × 3 = 6 probes. They were sent at 5-second spacing, and "Check now" resolved all 6. The matrix showed inbox for the gmail and yahoo seeds, and spam with "DKIM none · DMARC fail" for the junk seed.
- **Report:** it showed 66.7% seed inbox from 6 probes, and every verdict was **insufficient data** with its sample, e.g. 6/200 sends and 6/30 probes. That is the correct answer for a tiny sample.
- **Fixes from this check:** cohort cards overflowed at 1024px (now responsive), and the volume line rounded 6 sends to "0/day" (it now states the total and a one-decimal daily average).
- **Cleanup:** the demo data was removed afterwards.

## What only real access can complete (the pilot itself)

| Step | Blocked on |
|---|---|
| Import and verify the 300 Maildoso mailboxes | Maildoso API base URL and PAT, or their credentials CSV export |
| Seed placement at real providers | Seed accounts we own: at least 2 each at Gmail, Outlook/Hotmail and Yahoo (the audit's mix is 51% Microsoft and 22% Google), with app passwords |
| Consent-based internal sending | A public HTTPS `PUBLIC_BASE_URL` for unsubscribe links, plus a consented internal list |
| Own-infrastructure cohort | Our own MTA (a /24 with PTR, port-25 hosts, Postfix/Dovecot) for the `dovecot_sql` provider |
| A go/no-go decision | 2–4 weeks of data reaching the minimum samples (≥ 200 sends and ≥ 30 probes per cohort) |

## Suggested pilot run-book (once unblocked)

1. Providers: add "Maildoso" (manual, or the API once confirmed). Import mailboxes, then run **verify**. Fix DNS findings from the Domains page.
2. Seeds: add 6–9 seed inboxes and press **Test** on each to confirm the spam folder is detected.
3. Week 1: a daily placement test from every active mailbox using real campaign copy, and a small consent-based campaign within the audit's limits (≤ 15 cold sends per mailbox per day, plain text).
4. Weeks 2–4: keep going, and add the own-MTA cohort when it exists. Watch the **Pilot report**: a no-go check names exactly what to fix.
5. Export the Markdown report for the supervisor, and scale in ×2 steps only when the cohort shows **Go**.
