# Milestone 1 status: foundation, provisioning and health

_2026-11-27_

## Implemented and tested

| Area | What works |
|---|---|
| Schema | 16 tables in `001_init.sql`. Every business table carries `org_id`, ready for multi-tenancy later. |
| Auth & RBAC | Login with scrypt password hashes, httpOnly SameSite=Strict sessions, CSRF on writes, roles (viewer / operator / admin / owner), hashed API tokens, login rate limit. |
| Vault | AES-256-GCM with row-bound AAD and key versions. Rotation with `keys:rotate`. Secrets are write-only through the API, redacted in logs and scrubbed from audit metadata. |
| Domains | Manual add, CSV import with validation, IDN normalisation and duplicate detection, edit, suspend/resume, capacity checks, paginated list, detail view with DNS records. |
| DNS health | MX, SPF (missing, multiple, `+all`, lookup count, provider include), DKIM (configured or discovered selectors, revoked or weak keys), DMARC (missing, multiple, p=none, rua). Two resolvers detect propagation. Explainable score. Periodic sweep. Never writes DNS. |
| Mailboxes | Register with credentials, CSV import (flexible headers, per-row savepoints), edit, credential rotation, pause / resume / disable (bulk), bulk test, bulk verify, CSV export without credentials, paginated, filtered list. |
| Provider adapters | `manual` (verify only), `maildoso` (lookup, sync, gated create, written against Maildoso's OpenAPI 0.1.0), `dovecot_sql` (idempotent virtual users, BLF-CRYPT). |
| Provisioning | The 12-step workflow on a BullMQ queue. Configurable concurrency, rate limit, attempts and backoff. Waits for async providers with a timeout. Retry and cancel. Batch progress. Active only after AUTH and required DNS pass. |
| SMTP testing | Separate results for connect, TLS, AUTH and acceptance. Safe test send only to `AUTHORIZED_TEST_RECIPIENTS`. |
| Suppressions | List, add, CSV import and export, an audited removal that requires a justification, and a `check` endpoint. |
| Dashboard / capacity | Metrics come only from DB rows. Shows "no data" instead of placeholders. Filters for range, domain, provider and status. Capacity report includes queue backlog, measured throughput and resource usage. |
| Admin panel | 8 pages. GSAP page, row, drawer, modal and count-up animations that respect reduced motion. Dark and light themes. Lazy-loaded routes. |

### Tests: `npm test` runs 45 tests, all passing

- Unit tests: vault, validation, passwords, audit scrubbing, DNS analysis, Maildoso mapping.
- SMTP probe against a real local SMTP server: STARTTLS, implicit TLS, wrong password, STARTTLS not offered, self-signed rejection, connection refused, accepted vs rejected message.
- Adapters: Maildoso HTTP contract against a fake fetch, and Dovecot SQL against a real Postgres schema.
- API security: CSRF, RBAC, Bearer tokens, CSV import, no secret leakage, health endpoints.
- Provisioning: end to end, idempotency, capacity, async wait, temporary and permanent errors, retry, DNS gating, auth retry then fail, manual import and verify, no credential exposure, and **300 mailboxes through the real queue in about 17s with at most 3 concurrent jobs**.

### Manual verification in the browser (local)

Logged in, created a manual provider pointing at the local SMTP sandbox, and imported a CSV of 3 mailboxes plus 2 bad rows. The bad rows were reported. The worker then verified the 3 mailboxes:
- the two with correct passwords reached **Warning** (TLS 1.3, AUTH OK in about 120 ms, held back by MX/SPF failures on `.test` domains);
- the mailbox with the wrong password was retried and then failed.

The DNS drawer showed the expected record, the detected record, the issues and a manual fix for each check. The dashboard updated from those records.

## Blockers (need someone with access)

| # | Blocker | Impact | What we need |
|---|---|---|---|
| 1 | **Maildoso REST base URL is not documented.** The OpenAPI spec has no `servers` block. | We cannot sync or look up the 300 existing Maildoso mailboxes by API. | Confirm the URL in the Maildoso dashboard or with Maildoso support, then generate a PAT (Settings → API Keys). |
| 2 | **No own mail server exists yet** (no /24, no port-25 host, no Postfix/Dovecot). | The `dovecot_sql` adapter is built and tested against a local schema but has no real target. | Infrastructure from audit §4A. Apply [mailserver-schema.sql](mailserver/mailserver-schema.sql) and confirm the hash with `doveadm pw -t`. |
| 3 | **Maildoso SMTP settings for the existing mailboxes.** | The CSV import needs host, port, encryption and password per mailbox. | A Maildoso CSV export with credentials (dashboard → Export), **or** blocker 1 resolved so the API sync supplies them. |
| 4 | **Expected DNS values per provider** (MX hosts, SPF include, DKIM selectors). | DNS checks still run without them, but "expected" shows as provider-specific and DKIM depends on selector discovery. | Values from Maildoso (or our own MTA once it is built). Set them on the provider. |
| 5 | **Authorized test recipients / seed inboxes.** | Safe test sends are disabled. | Our own seed mailboxes for `AUTHORIZED_TEST_RECIPIENTS`. |

Nothing was simulated. If a provider cannot create mailboxes, the batch is refused with the reason.

## Next (Milestone 2: internal campaign usage)

1. Sending service: a send queue with per-mailbox and per-domain daily counters enforced atomically, provider caps, and pause or defer at the limit (no rotation to evade limits).
2. Temporary-failure retry with a cap and backoff. Permanent failures are never retried, and suppression is checked before every send.
3. List-Unsubscribe plus one-click (RFC 8058) unsubscribe endpoint, and a sender identification footer.
4. Internal `/api/v1/send` and campaign status endpoints for the existing campaign tools.
5. Bounce ingestion (IMAP poller with DSN parsing) and complaint ingestion (FBL / ARF), feeding `email_events` and suppressions.
6. Then the Phase 5 pilot: import the 300 Maildoso mailboxes, verify them all, and run consent-based seed tests.
