# MVP 1 — Implementation Plan (Internal Mailbox Infrastructure)

_Based on `MAILDOSO_AUDIT.md` and `SMTP_SaaS_Starter_Report.pdf` (2026-11-19 / 2026-11-21)._

## 1. What the audit tells us (facts that drive the design)

| Fact | Consequence for MVP 1 |
|---|---|
| No code, servers, IPs or mail server exist yet. Repo held only the audit docs. | Greenfield build. Nothing to migrate or break. |
| Live today: **Maildoso**, 300 SMTP mailboxes on 30 of our domains (10/domain), $225/mo. | Maildoso must stay running. It is the first real provider we integrate with, **read-only first**. |
| Maildoso has a public REST API (OpenAPI 0.1.0, Bearer PAT). It covers account lookup (returns SMTP/IMAP host, port and password), async account creation (202 + `task_id`), and a domain list. | Build a `maildoso` adapter that does lookup, sync and import first. Creating accounts **costs plan quota**, so it is off by default and must be enabled explicitly. |
| Maildoso's spec has **no `servers` block**: the REST base URL is not documented. | Base URL is a required config value. **Blocked** until someone confirms it from the dashboard (Settings → API Keys) or Maildoso support. |
| The audit's recommended own infrastructure is Postfix or KumoMTA, plus **Dovecot with a Postgres virtual-user DB**, plus Cloudflare DNS. | Build a `dovecot_sql` adapter that writes virtual users into the mail server's Postgres DB. **Blocked** until that server exists (no /24 or port-25 host yet). |
| Audit Phase 1 says to move about 50 mailboxes and compare inbox placement with Maildoso. | The pilot can be 300 Maildoso mailboxes (already paid for) plus a 50-mailbox own-infra cohort, with the same tests and the same metrics. |
| Suggested stack: Node API, Postgres, Redis, queue workers. | TypeScript and Fastify API, Postgres 16, Redis with BullMQ workers, and a Vite + React + GSAP admin SPA. |
| Gaps worth fixing: no roles, limits are advice only, unsubscribe headers stripped. | Built in from day one: RBAC, enforced per-mailbox and per-domain limits, a suppression list and List-Unsubscribe (Phase 4). |

## 2. Provider strategy (adapters behind one interface)

| Adapter | Creates mailboxes? | Status |
|---|---|---|
| `manual` | No. Mailboxes come from CSV or a form, with credentials. The system **verifies** them (SMTP connect, TLS and auth) and checks DNS before marking them active. | Works now. This is how the existing 300 Maildoso mailboxes come in today (CSV with credentials). |
| `maildoso` | Yes, through `POST /v1/user/accounts`, async, polled via lookup. **Disabled unless `allowCreate=true`** on the provider. Lookup comes first, so a retry adopts an existing account instead of creating a duplicate. | Code done. Blocked on base URL and PAT. |
| `dovecot_sql` | Yes, with an idempotent `INSERT … ON CONFLICT` into the mail server's `mail_users`. The password is generated locally, hashed for Dovecot and stored encrypted in our vault. | Code done and tested against a local Postgres. Blocked on a real mail server. |
| Cloudflare DNS writer | Not in MVP 1. DNS is **read-only verified**, and the panel shows the exact records to set by hand. | Next milestone, and only with explicit authorization. |

## 3. Milestones

1. **M1 (this delivery): foundation, provisioning and health.** Schema and migrations, auth/RBAC/CSRF/API tokens, an encrypted credential vault with key rotation, domains (CRUD, CSV import, validation and duplicate checks), mailboxes (CRUD, CSV import and export, bulk pause/disable/test/retry), the provider adapter registry, BullMQ provisioning with idempotency, concurrency and rate limits, batch progress, an SMTP probe (connect → TLS → AUTH, recorded per stage), DNS health (MX, SPF, DKIM, DMARC, readiness score, recommended records, periodic sweep), dashboard, capacity report, audit log, and the GSAP admin panel.
2. **M2: sending and campaign API.** Send queue, per-mailbox and per-domain throttles, temp-failure retry with a cap, suppression enforcement, List-Unsubscribe and one-click unsubscribe, the internal `/api/v1/send` and campaign status endpoints, and an IMAP bounce poller.
3. **M3: pilot and measurement.** Import the 300 Maildoso mailboxes, test them all, run consent-based test sends to seed boxes, and compare placement for Maildoso against own-infra.
4. **M4: scale.** Cloudflare DNS writes (authorized), the own MTA cohort, a capacity-driven scaling report, then the multi-tenant SaaS layer. `org_id` is already on every table.
5. **M5: own mail server.** Postfix + Dovecot + OpenDKIM as code, tested end to end locally, with a deployment check (open relay, TLS, AUTH, PTR) and a production run-book. The multi-tenant SaaS layer stays deferred until the pilot says Go.
6. **M6: pilot readiness.** Go-live checklist from live data, health-gated warm-up ramp, credentials import preview, and the production deployment (one image, Caddy with an IP-restricted panel host and a public host serving only unsubscribe links).

## 4. Things to keep straight

- SMTP **connect**, **TLS**, **auth**, **message accepted**, **delivered** and **inbox placement** are recorded as separate measurements. Successful auth says nothing about deliverability.
- The readiness score is the sum of explainable DNS checks. It is not a deliverability guarantee.
- No mailbox or domain rotation to get around limits. When a limit is hit, sending pauses or defers and the event is reported.
