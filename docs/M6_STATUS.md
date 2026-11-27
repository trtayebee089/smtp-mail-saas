# Milestone 6 status: pilot readiness

_2026-11-27 · builds on M1–M5_

The supervisor chose **pilot readiness** as M6. The pilot (Maildoso against our own mail server) is the gate the brief sets before any scaling or SaaS work. This milestone makes it quick to see what still blocks the pilot, and safe to start it.

## Implemented and tested

| Area | What works |
|---|---|
| **Go-live checklist** (`GET /api/golive`, panel → *Go-live checklist*) | Live checks in six groups, all computed from real records and configuration. Each item is pass, warning or blocking, with the reason and a link to the page that fixes it. **Ready** means nothing is blocking. |
| Checklist: public endpoints and cohorts | Public endpoints: the public HTTPS URL **actually answers**, the admin API is **not reachable on the public host**, and the unsubscribe secret is set. Cohorts: the Maildoso cohort is imported and active, the own-infrastructure cohort is active, the SMTP login success rate meets the target, and new mailboxes have a warm-up ramp. |
| Checklist: mail server, DNS, measurement and operations | Mail server: the server check passed within 7 days, and every sending IP has forward-confirmed reverse DNS. DNS and reputation: readiness, no blocklist listings, and Spamhaus results that can be trusted (DQS key or own resolver). Measurement: seeds across at least two providers, bounce processing on, opt-outs imported. Operations: a worker is attached to the send queue, test recipients are set, production mode is on. |
| **Warm-up ramp** (`/api/warmup`, panel → Go-live → *Warm-up ramp*) | Starts a mailbox, or all active mailboxes of a provider, at a low daily limit and raises it by a fixed step every N days up to a target. A step is taken **only** when all of these hold: the mailbox is active and not paused; its hard-bounce and complaint rates over 7 days are within the pilot thresholds (once there are 20 sends); and it **actually used at least half its current limit**. Otherwise it is **held**, with the reason shown. It never lowers a limit, never sends anything and fakes no engagement. Steps are idempotent per UTC day, run from an hourly worker job and are audited. |
| **Credentials import preview** | Mailboxes → Import CSV → **Preview** runs every row through the real import (validation, duplicates, domains, capacity) inside a transaction, then **rolls it back**. Nothing is saved and no password is stored. It shows how each CSV header was understood and which columns are ignored, and flags a file with **no password column** before anything is imported. When the export gives only the port, the encryption mode is now inferred from it (465 → SSL, 587/25 → STARTTLS), as Maildoso's API does. |
| **Production deployment** | Covered in [DEPLOY_PANEL.md](DEPLOY_PANEL.md): a multi-stage [Dockerfile](../Dockerfile) (one image for the API, the worker and the CLIs), [deploy/docker-compose.prod.yml](../deploy/docker-compose.prod.yml), and a [Caddyfile](../deploy/Caddyfile) with automatic HTTPS. The **panel host** is limited to an IP allowlist; the **public host** serves only `/u/*` and `/health/live`. |
| Production guards | `COOKIE_SECURE` must be true in production, in addition to the existing https `PUBLIC_BASE_URL` and no-invalid-certificates guards. The API build now copies the SQL migrations into `dist`; without that, the built image would have started with no schema. |

### Tests: `npm test` runs 101 tests, all passing (13 new, `test/golive.test.ts`)

- **Warm-up rules:**
  - it steps up when healthy and used, and completes at the target without overshooting;
  - it holds on bounces or complaints above the pilot thresholds, on low use, and when the mailbox is paused or inactive;
  - rates are ignored until there is a sample.
- **Warm-up against the database:**
  - not due on day 0;
  - day 1: one mailbox steps 5 → 10 and the bouncing one is held at 5 with "hard bounces 12.0%";
  - running again the same day changes nothing;
  - day 2: the healthy mailbox completes at 12, not 15;
  - each step is audited, stop works, and invalid plans are rejected.
- **Import preview:**
  - a dry run reports 2 created and 1 invalid, maps the headers, and ignores `warmup_score`;
  - it leaves **0 mailboxes, 0 stored passwords and 0 audit rows**;
  - the real import then infers `ssl` for port 465 and `starttls` for 587;
  - a file without passwords is flagged.
- **Checklist:**
  - an empty setup is not ready, with the right items failing;
  - public host: healthy with the admin API hidden passes, the admin API answering 401 is a warning, unreachable is a failure;
  - cohorts, a failing mail server check (its reason is quoted), a missing PTR record and a blocklist listing are all reported.

### Verification

- **Production stack, run locally** (image built from the Dockerfile, real Caddy with HTTPS):
  - Postgres, Redis, the API and the worker came up healthy, and all 6 migrations were applied from the built image.
  - Public host: `/health/live` returned 200, the unsubscribe route answered (400 for a bad token), and `/`, `/api/auth/me` and `/api/mailboxes` returned **404**. HSTS and nosniff headers were present.
  - Panel host: it served the app, and the API required a login. **Logging in over HTTPS set a `Secure; HttpOnly; SameSite=Strict` cookie.** The checklist ran in production mode, found the worker, and correctly refused `https://u.localhost` as a public URL.
  - With the allowlist changed to exclude the client, the panel host returned **403** while the public host kept working.
  - The stack, its volumes and the throwaway env file were removed afterwards.
- **Dev panel in the browser:**
  - The Go-live page showed real results for the empty dev setup: 6 blocking, 5 to improve and 3 done, including the running dev worker.
  - The import preview showed the column mapping, the ignored column and the invalid row, and a database query confirmed nothing was written.
  - Fixed spacing in the column tags. The demo provider was removed afterwards.

## Not verified / needs real access

| Item | Status |
|---|---|
| Real Let's Encrypt issuance | Caddy's automatic certificate issuance was exercised only with its local CA (`*.localhost`). It needs public DNS and ports 80/443. |
| Maildoso's actual CSV export headers | Not documented. The preview exists to catch mismatches: run it on the real export first. Common aliases (`email_account`, `password`, `smtp_host`, `smtp_port`, …) are mapped. |
| Warm-up on real traffic | The rules are tested; the step sizes are a judgement call (start with about 5/day, +5 a day, target about 30–40 for new own-infrastructure mailboxes). |

## Recommended order from here

1. Deploy the panel ([DEPLOY_PANEL.md](DEPLOY_PANEL.md)) and the mail server ([mailserver/DEPLOY.md](mailserver/DEPLOY.md)).
2. Work through **Go-live checklist** until it says *Ready*. In practice:
   - import the Maildoso CSV, preview first;
   - provision the own-infrastructure cohort and start its ramp;
   - add seeds, a DQS key and the opt-out list.
3. Run the pilot from the [M3 run-book](M3_STATUS.md). Only after a **Go** verdict: scale, then the SaaS layer.
