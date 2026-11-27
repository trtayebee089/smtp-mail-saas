# Milestone 2 status: internal campaign usage

_2026-11-27 · builds on [M1_STATUS.md](M1_STATUS.md)_

## Implemented and tested

| Area | What works |
|---|---|
| Schema | `002_sending.sql`: campaigns, campaign_mailboxes, messages (the send queue), inbound_reports, mailbox_imap_state, and domain-level daily counters. |
| Sending engine | BullMQ `send` queue with SEND_CONCURRENCY and a global SEND_RATE_PER_MINUTE. Before each send it checks, in order: campaign state → **suppression (at send time)** → mailbox health → domain status → spacing → **atomic reservation** of the per-mailbox daily quota and the per-domain daily quota (UTC days). It then submits with nodemailer over STARTTLS or TLS. |
| No limit evasion | A message stays bound to the mailbox it was assigned at creation. When that mailbox is limited, paused or unhealthy, the message **waits**. It is never moved to another mailbox or domain. |
| Throttling | SEND_MIN_INTERVAL_SECONDS spacing per mailbox. Campaign messages get staggered send slots, so the queue never thrashes. |
| Failure handling | 4xx and network errors retry with backoff (5m, 30m, 2h, 6h, 12h), capped at SEND_MAX_ATTEMPTS. 5.1.x is a hard bounce: the recipient is suppressed and never retried. 5.7.x is a rejection: never retried, and after MAILBOX_PAUSE_AFTER_REJECTIONS in a row the mailbox is auto-paused. A 535 auth failure pauses the mailbox and holds the message (it is not failed). Quota is released whenever a message was not accepted. |
| Campaign guards | A campaign auto-pauses when its hard-bounce rate is above 5% or its complaint rate above 0.3%, once it has at least 50 messages (all configurable). |
| Compliance | Campaigns require a consent basis, an explicit consent confirmation (audited with who confirmed), and a postal address. Every message has `List-Unsubscribe` + `List-Unsubscribe-Post: One-Click` (RFC 8058) and a visible footer. The From name is honest and the address is the mailbox itself. |
| Unsubscribe | Public `GET /u/:token` shows a confirmation page and never unsubscribes on its own, so link scanners can't trigger it. `POST /u/:token` handles one-click: it suppresses the address, records an event, and immediately stops any queued mail to that recipient. Tokens are HMAC-signed and forgery is rejected. |
| Bounces & complaints | DSN (RFC 3464), ARF (RFC 5965) and plain-text notices (Exim/Gmail style) are parsed and correlated through `X-MI-Message-Id` / `Message-ID`. Ingestion is idempotent (SHA-256). Sources are the `POST /api/v1/inbound/raw` endpoint and read-only IMAP polling. |
| Internal API | Sendable mailboxes with remaining capacity, limits, recipient validation, campaign create/start/pause/resume/cancel/status/messages, test sends (authorized recipients only, with an idempotency key), message lookup, inbound reports. |
| Panel | New **Campaigns** page: list with live progress, a create form (validate list, choose mailboxes, see today's capacity, consent checkbox), a detail drawer (KPIs, rates, per-mailbox usage, messages by status, pause/resume/cancel), and bounce reports with raw ingestion. |

### Tests: `npm test` runs 65 tests, all passing (20 new)

All sending tests use a real local SMTP server that returns scripted 550 5.1.1, 451, 554 5.7.1 and 535 responses:
- end-to-end campaign with header and footer checks;
- per-mailbox limit, with no reassignment to another mailbox;
- per-domain limit;
- spacing slots;
- hard bounce suppresses the recipient;
- temporary-failure backoff, then the attempt cap (exactly 3 SMTP attempts);
- circuit breaker after policy rejections;
- auth failure holds the message and releases the quota;
- suppression is re-checked at send time, plus pause/resume;
- bounce-rate guard;
- test-send restrictions and idempotency;
- one-click unsubscribe, idempotent, with a forged token rejected;
- DSN hard and soft bounces, 5.7.x DSN, ARF complaint, and duplicate ingestion.

New unit tests cover the classifier, plain-text bounce parsing, token tampering, and HTML/header-injection escaping.

### Manual verification (local browser, SMTP sandbox)

I created a campaign in the panel with 10 CSV rows. Validation showed 8 sendable, 1 invalid and 1 duplicate. The sandbox mailboxes were limited to 3 per day. Sending ran live at 5-second spacing: 6 messages were accepted, the 2 mailboxes showed **Limited**, and the remaining 2 messages were deferred to 00:01 UTC on their original mailboxes.

The sandbox mailboxes were marked Active by SQL for this walkthrough only, because `.test` domains have no DNS. That data was removed afterwards.

Real-world behaviour that was found and fixed:
- Fastify's default 100-character route-parameter limit returned **414** for unsubscribe links. It is now 1024.
- Nodemailer folds long `List-Unsubscribe` headers (valid RFC 5322).
- The `{{unsubscribe_url}}` variable is available in templates.

## Not verified / limits

- **IMAP bounce polling** (`services/imapPoller.ts`) is implemented with imapflow (read-only, BODY.PEEK) but has **not been run against a real IMAP server**. There is no local IMAP test server. It is off by default (`BOUNCE_POLLING_ENABLED=false`). Try it on one Maildoso mailbox first with `POST /api/v1/mailboxes/:id/poll-bounces`.
- **Delivery** and **inbox placement** are not measured. "Accepted" means our submission server accepted the message. Placement needs seed inboxes (blocker #5 in M1).
- Unsubscribe links need a public HTTPS `PUBLIC_BASE_URL` before real sending; `https` is enforced in production.
- Maildoso strips List-Unsubscribe headers, according to the audit. Messages sent through Maildoso mailboxes will therefore rely on the footer link. Verify this on the first seed test.

## Blockers carried over from M1

1. Maildoso API base URL and token, or a Maildoso credentials CSV export, to import the 300 mailboxes.
2. A public HTTPS host for `PUBLIC_BASE_URL` (unsubscribe endpoint).
3. Seed inboxes for `AUTHORIZED_TEST_RECIPIENTS`.
4. Our own mail server (Phase 1 infrastructure).

## Next: Phase 5 pilot (Milestone 3)

1. Import the 300 Maildoso mailboxes, verify them all, and fix DNS findings.
2. Seed placement tests per provider (Gmail, Outlook, Yahoo) to separate "accepted" from "inbox".
3. Run a small consent-based internal campaign at audit limits (≤15 cold/day/mailbox), measure bounces, complaints and deferrals per mailbox and domain, then write the scaling recommendation from that data.
