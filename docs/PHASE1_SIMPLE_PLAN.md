# Plan: simplified phase 1, "Mailbox mode"

**Source:** the supervisor's voice note from 2026-12-07, after watching the walkthrough video. It was transcribed locally; the parts that couldn't be made out are listed under *Open questions*.

**Goal:** phase 1 is only about creating email accounts and handing them over, like Maildoso.
- We add our own domain.
- The panel sets up its DNS.
- We create as many mailboxes under it as we need.
- We hand them to Instantly or Smartlead.

Sending, warm-up, IP rotation and campaigns are left to those tools.

**Status (2026-12-08):** steps 1–4 and the test guide are built on `mvp1/mailbox-mode` (see the HandOver change log). The shorter walkthrough video is still to do. Bulk creation uses real names or role addresses rather than generated persona names, because the brief forbids concealing sender identity.

## Approach

The full product is kept. A **`PRODUCT_MODE=mailboxes`** switch, the default for the test version, hides everything outside phase 1:
- in the panel, the pages are hidden;
- in the API, the routes are not registered;
- in the worker, the queues don't run.

Switching back to `full` restores everything. Nothing is deleted, and no database migration is needed.

The work goes on a new branch, `mvp1/mailbox-mode`, taken from `mvp1/milestone-1`.

### Stays in Mailbox mode

| Page | Why |
|---|---|
| Dashboard (simplified) | Shows domains, mailboxes, mailboxes created this week, the share whose login works, and domains with complete DNS. |
| Domains | Add a domain by name; the DNS host, registrar and provider are detected automatically. |
| DNS | Shows the records to add, with Domain Connect or copy-paste. It never writes without approval. |
| Mailboxes | Inventory, login check, export, *Send to tool*. |
| Create mailboxes (was Provisioning) | Bulk creation under a domain. |
| Providers | Our own mail server, Maildoso, and the manual provider for imports. |
| Activity log, Settings | The audit trail, users, and the tool and DNS accounts. |

### Hidden in Mailbox mode

- Go-live checklist and warm-up ramp
- Campaigns and the sending engine
- Pilot and placement
- Reputation (blocklists, PTR)
- Suppressions
- Scaling and IP pools

## Steps

1. **Add the mode switch.**
   - `PRODUCT_MODE` in the API config, reported by `/api/auth/me`.
   - The navigation and routes filter on it.
   - The API skips the sending, pilot, scale and go-live routes.
   - The worker skips the sending, warm-up, IMAP-poll and blocklist jobs.
   - Tests cover both modes.
2. **Make the core flow one guided path.** On the Domains page, after a domain is added, show *Next: create mailboxes*:
   1. Add the domain.
   2. Add the DNS records. The panel re-checks them until they pass.
   3. Create mailboxes.
   4. Download the Instantly/Smartlead file, or send the mailboxes to the tool.
3. **Make bulk creation simpler.**
   - Choose a domain and either *how many* mailboxes, with names generated from a name list, or paste names.
   - Address pattern: first.last, first, or f.last.
   - Respect the domain's capacity.
   - The existing queue does the work: create the mailbox, store the password encrypted, test the login.
4. **Simplify the dashboard and wording.**
   - Remove the sending and reputation panels.
   - Use plain labels such as "Mailboxes ready", "Login works" and "DNS complete".
5. **Make a simple test release.**
   - Seed one demo domain on the local mail server.
   - Update the walkthrough video with the shorter tour.
   - Add a one-page "How to test" guide for the supervisor.
6. **Update the docs and the handover**, then commit and push.

## Open questions

1. **Unclear audio, 1:30–1:58.** "Subscribe/unsubscribe" is mentioned. The assumption is that unsubscribe handling is not needed in phase 1, since it belongs to sending.
2. **Unclear audio, 3:20–3:55.** There may be a final instruction or a deadline.
3. **Where are real mailboxes created?** This is the main blocker for a real, non-local test. Options:
   - **Our own mail server.** It's built (M5), but it needs a Linux server with port 25 open and reverse DNS.
   - **Maildoso API creation.** It's paid per mailbox and needs the API token plus approval to turn on `allowCreate`.

   Until one of them is available, the test version creates mailboxes on the **local** mail server only. That is enough to test the whole flow end to end, but not to send real email.
