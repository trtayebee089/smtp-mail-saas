# Handover: MailInfra (MVP 1)

> **Living document.** It is updated after every piece of work: see the *Change log* at the bottom.
> Read this first on a new device, together with [CLAUDE.md](CLAUDE.md) (current work, feature inventory, decisions, skills and tools; loaded automatically by Claude Code). The details are in `README.md` and `docs/`.

_Last updated: 2026-12-22 · branch `mvp1/nuxt-panel` (`mvp1/milestone-1` fast-forwarded to match) · last work: Laravel port of the mail servers and domains modules, `06db775`, pushed (see change log)_

---

## 1. What this is

MailInfra is an internal control panel for our own email infrastructure. It provisions, verifies and monitors sending mailboxes (the Maildoso cohort and our own mail server), runs permission-based campaigns with enforced limits, measures deliverability, and connects domains' DNS.

**Priority order (agreed):** Infrastructure → Mailbox provisioning → Internal campaign usage → Measurement → Scaling → SaaS.
**The SaaS layer** (multi-tenant, billing, onboarding) is deliberately **on hold until the pilot gives a Go verdict.** Ask before starting it.

## 2. Status by milestone

| # | Milestone | Status | Doc |
|---|---|---|---|
| M1 | Mailbox provisioning foundation and admin panel | ✅ done | `docs/M1_STATUS.md` |
| M2 | Sending engine, campaign API, bounce handling | ✅ done | `docs/M2_STATUS.md` |
| M3 | Pilot measurement, seed placement, go/no-go report | ✅ done | `docs/M3_STATUS.md` |
| M4 | Cloudflare DNS automation, DKIM, reputation, bulk allocation | ✅ done | `docs/M4_STATUS.md` |
| M5 | Own mail server (Postfix, Dovecot, OpenDKIM) with deployment check | ✅ done | `docs/M5_STATUS.md` |
| M6 | Pilot readiness: go-live checklist, warm-up ramp, import preview, production deploy | ✅ done | `docs/M6_STATUS.md`, `docs/DEPLOY_PANEL.md` |
| M7 | Automatic DNS connection, DNS record manager, Instantly/Smartlead export | ✅ done | `docs/M7_STATUS.md`, `docs/DNS_CONNECT.md` |

**Tests:** `npm test` runs 131 tests, all passing. The 6 own-mail-server end-to-end tests run only while the `mta` compose profile is up; otherwise they are skipped.

## 3. Set up on a new device

Prerequisites:
- **Node 20+** (developed on Node 24);
- **Docker** with Compose;
- **Git**.

```powershell
git clone https://github.com/trtayebee089/smtp-mail-saas.git
cd smtp-mail-saas
git checkout mvp1/milestone-1
npm install
docker compose -p mailinfra up -d            # Postgres :54329, Redis :63799 (+ GreenMail for tests)
Copy-Item .env.example .env
npm run keys:generate -w apps/api            # paste the output into CREDENTIAL_KEYS in .env
npm run migrate
npm run admin:create -w apps/api -- --email you@company.com --name "Your Name"
```

> **`.env` is not in git, on purpose.** A fresh device gets fresh keys and an empty database. To move existing dev data, copy the old `.env` (especially `CREDENTIAL_KEYS`) and a Postgres dump **privately**, never through git. Without the same `CREDENTIAL_KEYS`, stored mailbox passwords can't be decrypted.

Run each in its own terminal:

```powershell
npm run dev:api        # http://localhost:4100
npm run dev:worker     # queues: provisioning, sending, DNS, warm-up, tool push
npm run dev:web        # http://localhost:5180 (panel, hot reload)
```

Optional, all local only:
- `npm run sandbox:smtp -w apps/api`: a fake SMTP server on `127.0.0.1:2587`. Set `SMTP_PROBE_ALLOW_INVALID_CERTS=true` in `.env`.
- `docker compose -p mailinfra --profile mta up -d --build mailserver`: our own mail server. It uses ports 12525, 12587, 12143 and 12993, and relays everything to GreenMail.
- `.claude/launch.json` defines the `api` and `web` preview servers for Claude Code.

Checks:

```powershell
npm test               # uses the mailinfra_test / mailserver_test databases, never dev data
npm run typecheck
npm run build
```

## 4. Repository map

```
apps/api/src
  routes/        HTTP routes (index, sending, pilot, scale, golive, connect)
  services/      business logic (provisioning, mailboxes, sending, dnsAutomation, domainConnect, toolExport, warmup, readiness…)
  lib/           vault (AES-256-GCM), smtpProbe, dnsHealth, cloudflare + dnsProviders/, nsDetect, domainConnect, sendingTools, mtaCheck
  providers/     mailbox provider adapters: manual, maildoso, dovecot_sql
  queue/         BullMQ queues + worker
  db/migrations  001…007 SQL (applied in order, transactional)
  cli/           create-admin, keys, rotate, mta-check, dkim export, domainconnect-setup
apps/api/test    vitest suites (unit, API, sending, pilot, scale, golive, connect, mta, adapters)
apps/web/src     React + Vite panel (pages/, ui.tsx, anim.ts with GSAP, styles.css), still the one the API serves
apps/web-nuxt     Nuxt 4 port of the panel (branch mvp1/nuxt-panel), same API; own install, not a workspace
infra/mailserver/vps  one-shot VPS setup for the mail host (setup.sh, compose with host networking)
apps/api-laravel  Laravel 13 + MySQL port of apps/api (in progress; runs in Docker, profile "laravel")
infra/mailserver Postfix/Dovecot/OpenDKIM container
deploy/          production compose, Caddyfile, .env.production.example, install.sh, backup.sh
docs/            plan, milestone status, deploy guides
```

## 5. Rules that must not be broken (from the brief)

- No destructive changes to existing email services, DNS, domains, mailboxes or production campaigns without approval. Never interrupt Maildoso.
- **Never write DNS automatically.** Writes need an owner to enable them on the account, plus an approved plan or a confirmed edit, and every write is logged and can be rolled back. Never overwrite existing SPF, DKIM or DMARC: SPF is merged.
- **Never expose SMTP passwords** in tables, logs, API responses or the browser console. Credentials are encrypted at rest.
  - CSV exports leave password columns empty.
  - **Approved exception (2026-12-07):** an *owner* may download a ready-to-import Instantly or Smartlead file with passwords, like Maildoso's. It needs the typed phrase `INCLUDE PASSWORDS`, is rate-limited, is sent with `no-store`, and is audited without the values.
  - The API push (`Send to tool`) remains the preferred way.
- **Credential files never go into git.** `*.csv` is ignored; Maildoso exports full of passwords stay local, and should be deleted after import.
- No rotation or switching to dodge provider limits, no filter evasion, no fake engagement, no sending to opted-out recipients. Permission-based campaigns only.
- If a provider API or credential is missing, build the adapter and document the blocker. **Never simulate success** or show fake metrics.
- Maildoso account creation uses paid quota, so it stays behind `allowCreate=false` unless explicitly approved.
- Tests use only `*_test` databases, because the dev mail container serves `mailserver_dev`.
- Commit only when asked. End commit messages with the `Co-Authored-By` line used in history.

## 6. Blocked on real access (not code)

1. Maildoso: the API token (PAT, from app.maildoso.com → Settings → API Keys). **No longer blocking the import:** Maildoso's own Instantly/Smartlead files (1,000 mailboxes, 100 domains) can be imported now via **Mailboxes → Import CSV**, previewing first. The base URL is not in their spec, but `https://api.maildoso.com` answers with Bearer auth (probed 2026-11-28). **Health check** with the real token confirms it.
2. Seed inbox accounts for placement tests.
3. Public DNS and HTTPS hostnames for the panel and the unsubscribe host, so Let's Encrypt can be verified for real.
4. A mail host with port 25 open and control of reverse DNS (PTR).
5. A Spamhaus DQS key, or our own resolver.
6. Real DNS API accounts (Cloudflare, GoDaddy, DigitalOcean, Porkbun). These adapters are tested only against fakes built from the providers' docs.
7. Domain Connect: each DNS provider must onboard our template first. The steps are in `docs/DNS_CONNECT.md`.
8. Instantly and Smartlead API keys, for a first live push (try one mailbox first).

## 7. Next steps

1. Deploy the panel: point two A records at a Linux server, then run `sudo deploy/install.sh …` (`docs/DEPLOY_PANEL.md`, *Quick install*). Back up `CREDENTIAL_KEYS` off the server and add `deploy/backup.sh` to cron. The mail server is deployed separately (`docs/mailserver/DEPLOY.md`).
2. Work through **Go-live checklist** in the panel until it says *Ready*:
   - import the Maildoso inventory: **Providers → Add provider → Maildoso API** (base URL `https://api.maildoso.com`, creation off), **Set secret** with the PAT, **Health check**, then **Import inventory…**, which previews before importing. The CSV import is the fallback;
   - provision our own cohort and start its warm-up;
   - add seed inboxes, the DQS key and the opt-out list.
3. Run the pilot using the M3 run-book. Then decide Go or No-go, and only after a Go, scale and start the SaaS layer.

---

## Change log

Newest first. Add an entry after every piece of work: date, what changed, the commit, and what's left.

### 2027-01-01: Oliul's reply recorded; domain cost added to the doc (no code change)
- Decisions: first Linux VPS-2 in any standard OVH location; deadline 4 January, then a dedicated server (KS-5 London, then RISE-1 Frankfurt); service domain `relaycedar.com`; Maildoso domains untouched until after the pilot; new target to leave Maildoso before 25 February.
- Hosting Google Doc, third tab: a Domains row (about 100 more, about 102 USD a month, Oliul's estimate), total now about 235 USD then 241 USD, Summary and the "Not included" note updated. The growth table and the 50-per-IP figure are still hosting only.
- Stock: VPS-2 Linux still out everywhere; VPS-1 in Canada and Singapore, VPS-4 in Mumbai. KS-5 (plan `24sk50-v1`, mapping unconfirmed) shows stock in London; RISE-1 unavailable in Frankfurt. Kimsufi Additional IP support and the KS-5 price are not confirmed.
- The hourly stock check is a Claude scheduled task on the user's computer (`ovh-vps2-stock-check`, Oliul's prompt, `linuxStatus` only); it runs only while the Claude app is open. Pause it once a server is ordered.
- Left: `docs/brand/mailvolt-logo-square.png` (square logo for WhatsApp) is new and untracked; the user's purchases (Hostinger KVM 1, Backblaze).

### 2027-01-01: OVH stock re-checked (no code change)

- OVH stock data: VPS-1 to VPS-4 out of stock for Linux in every location, Mumbai included (Mumbai: VPS-2 with Windows only). Nothing bought. The timeline's "server ordered by 1 January" is missed unless Oliul picks a fallback host.
- Fallback hosts checked on their own pages: OVH Public Cloud (port 25 blocked by default, support request), Vultr (blocked, ticket, not guaranteed), Akamai (some new accounts restricted, ticket for extra IPv4), netcup (terms forbid bulk mailing), Contabo (1 additional IPv4 per VPS; port 25 policy not found), RackNerd (nothing stated). None confirmed. Details in `CLAUDE.md` section 1.

### 2026-12-30: Oliul's goal to replace Maildoso by 25 January; cost of 1,000 inboxes estimated (no code change)

- Goal: running by about 4 January, 2 weeks warm-up, 1 week cold tests, decide before the 25 January renewal (about $500 a month).
- Estimate for 1,000 inboxes: about $133 to $140 a month at 25 mailboxes per IP (3 OVH VPS-2, 43 IPs), about $76 at 50 per IP; domains, Instantly and staff time not included. Details and risks in `CLAUDE.md` section 1, and on a new third tab of the hosting Google Doc, "1,000 inboxes: cost and timeline (30 Dec)".

### 2026-12-29: OVH stock re-checked (no code change)

- VPS-2 is out of stock in London and everywhere except Mumbai. The approved order cannot be placed yet; Mumbai is Oliul's call. Noted in the Summary of the doc's "Final plan (28 Dec)" tab.

### 2026-12-29: daily mail server backup to Backblaze B2 (`3373f3a`, pushed)

- New `infra/mailserver/vps/backup.sh`: database dump plus `/srv/mailserver/vmail`, encrypted by restic on the server, stored in a B2 bucket through its S3 API. 14 daily snapshots. Options `--init`, `--list`, `--check`, `--restore <snapshot> <empty directory>`.
- `setup.sh` installs restic, curl and cron, generates `BACKUP_PASSWORD`, checks the bucket and writes `/etc/cron.d/mailvolt-mail-backup` (02:30 UTC). New `BACKUP_*` lines in `env.example`. Guide and lost-server steps in `docs/mailserver/DEPLOY.md`.
- Check: `bash infra/mailserver/check-backup.sh` (33 of 33; local S3 stand-in, dump command replaced by a stand-in). Real `pg_dump` and `mysqldump` commands tried once on the dev databases.
- Left: run it for real once the Backblaze bucket and key exist (first backup, `--check`, a test restore); copy `BACKUP_PASSWORD` off the server; decide whether the panel's database backup should also go to B2.

### 2026-12-29: SpamCop and PSBL are alert-only (`e3dccec`, pushed)
- A new SpamCop or PSBL listing sends one webhook alert (`sending_ip.listed`) and never pauses the IP or blocks a resume. Spamhaus ZEN and Barracuda still pause. Both APIs, with tests; panel pill shows "(alert only)".
- Files: `apps/api/src/lib/blocklists.ts`, `services/alerts.ts`, `services/reputation.ts`, `services/sendingIps.ts`; Laravel `Reputation.php`, `Alerts.php`, `SendingIps.php`; `ReputationChecks.vue`; tests in both.
- Tests: Fastify 180 pass (no `mta.test.ts`), Laravel 295 pass and 1 skipped, typechecks clean. Pill not viewed in the browser.
- Left: the alert needs `ALERT_WEBHOOK_URL` set on the server; the daily backup to Backblaze B2 is still not built.

### 2026-12-28: Oliul's final pilot plan, on a new tab of the hosting doc (no code change)
- Plan: 50 mailboxes on 10 domains (5 each), 3 IPs (2 active, 1 warm spare) on one OVH VPS-2 in London (Erith), limit 35 a day, no paid Spamhaus (daily manual check), backups to Backblaze B2, server names and unsubscribe links on a separate domain.
- The Google Doc has a new tab "Final plan (28 Dec)"; Tab 1 is unchanged.
- Left to build before campaigns: SpamCop and PSBL as alert only (today they pause an IP), and the daily backup to Backblaze B2 with a restore test.
- Nothing bought. The OVH order, the service domain and the 5 sending domains are the user's purchases.

### 2026-12-28: OVH out of stock; doc updated with live prices and links (no code change)

- OVH VPS (all models, all locations) were out of stock; Kimsufi too. The first pilot purchase waits for stock or for Oliul to pick a fallback.
- Prices re-read: OVH VPS-2 $10.00 a month with no commitment, Additional IPv4 $2.39 each (up to 16 per VPS), Hostinger KVM 1 $83.88 first year. Spamhaus needs a paid subscription. Details in CLAUDE.md section 1.
- The Google Doc now has the status, a link to each price page and a fallback section.
- Later the same day the doc also got deployment and management sections (two servers, both installs, IP pool, daily tasks, blocklisted IP, backups).

### 2026-12-26: hosting Google Doc updated (no code change, not committed yet)

- The doc's "Pilot plan and next steps" section was rewritten with Oliul's decisions (one OVH server, 5 IPs, 35 emails a day, warm-up through Instantly only, manual move to the spare) and the OVH findings (port 25, Local Zones, reverse DNS, prices). Later the whole doc was replaced by one final version, "MailVolt pilot: hosting plan and costs": the OVH plan, costs (about €18 a month at OVH plus $83.88 first year for the Hostinger KVM 1), steps, open points, the hosts ruled out and the competitor table. The Hetzner price tables and setup totals were removed (still in the doc's version history). Later the same day (not committed yet) it was rewritten again as a deployment purchase list, "MailVolt pilot: what to buy for deployment": three stages (1: OVH VPS-2 monthly €9.99, test; 2: 1 extra IP €2.00, Hostinger KVM 1 $83.88, backup storage, Spamhaus key; 3: 3 more IPs €6.00, 5 new domains), cost by stage, what not to buy, steps and open points. The competitor table and IP growth table were removed (kept in the doc's version history).

### 2026-12-25: log-only blocklists (`f90f3ed`, pushed)

- Both APIs: the IP blocklist sweep also checks UCEPROTECT levels 2 and 3. A listing is recorded ("logged only") and never pauses the IP, blocks a resume, appears in the pause alert, or fails the go-live blocklist check.
- Panel: such a listing shows as a warning pill marked "(log only)" on the Reputation page (not viewed in the browser).
- Files: `apps/api/src/lib/blocklists.ts` (new), `services/reputation.ts`, `services/sendingIps.ts`, `services/readiness.ts`; Laravel `Services/Reputation.php`, `SendingIps.php`, `Readiness.php`; `ReputationChecks.vue`; one new test in each API.
- Tests: Fastify 179 pass (without `mta.test.ts`), Laravel 294 pass and 1 skipped, typecheck clean.
- Left: Oliul to say whether SpamCop and PSBL keep pausing an IP.

### 2026-12-25: hosting decision and pilot plan (no code change; `f90f3ed`, pushed)

- Panel: Hostinger VPS KVM 1 (1 vCPU, 4 GB, 50 GB). Mail server: Hetzner Cloud (CX23 to start), extra sending IPs as floating IPv4s.
- Hostinger cannot be the mail server: no extra IPs per VPS, and a fixed cap of 5 outgoing emails a minute on every VPS plan.
- Hetzner: ports 25 and 465 are blocked on new accounts; request the unblock after one month and a paid first invoice. Ask in writing whether cold B2B email is acceptable, and check reverse DNS on floating IPs.
- Nothing was bought. Prices are in `CLAUDE.md` section 1.
- Hetzner site check: CX23 $7.09 a month but the Cost-Optimized line was "not available"; CPX22 $20.09, CPX12 $11.59; floating IPv4 $3.50. Details in `CLAUDE.md` section 1.
- Service domain: `mailvolt.io` (`panel.`, `u.`, `mail1.`); DNS is at Namecheap, records not created yet.
- Later the same day the hosting Google Doc gained a "Pilot plan and next steps" section (not written by Claude): 100 mailboxes, OVH for sending with AlexHost as second host, panel on Hostinger. It replaces the Hetzner choice. Open conflicts with the project rules: moving a blocklisted IP's mailboxes to a spare, and 80 warm-up emails a day. See `CLAUDE.md` section 1.
- Oliul then decided: pause a listed IP automatically, manual move to the spare only; warm-up via Instantly only up to 20 a day, server limit 35 a day; 5 IPs on one OVH server, no AlexHost; start with 50 mailboxes on 2 IPs. OVH's docs say port 25 is open by default on a VPS (not in Local Zones) and an additional IPv4 costs €2.00 a month. Nothing ordered.

### 2026-12-23: IMAP sign-in test, daily volume views, mailbox forwarding (`f0701f1`, pushed)

- **Both APIs:** `POST /api/mailboxes/:id/test` gains an `imap` result; new `GET /api/mailboxes/:id/volume`, `GET /api/volume`, `PUT /api/mailboxes/:id/forwarding`, `POST /api/mailboxes/forwarding` (admin). New mailbox columns `forward_to`, `imap_status`, `last_imap_test_at`, `last_imap_error` (Fastify migration `012`, Laravel `2026_12_23_000010`; both applied to the dev databases).
- **Adapter (`dovecot_sql`):** `mailboxSendingHistory`, `setMailboxForward`. Forwarding writes `mail_aliases` (`source = mailbox`, `destination = 'mailbox, target'`); turning it off sets `active = false`. An active alias written by hand is refused, never changed. No mail server config change.
- **Rules:** IMAP result is information only. Volume is real counts or "not available". Forwarding target may not be the mailbox itself or one of our mailboxes that already forwards. Not blocked: a mailbox that others forward to may itself get a forward (a two-step chain).
- **Panel:** drawer shows the IMAP result, a 14-day "Sent per day" chart and a Forwarding block; Mailboxes table marks failed IMAP and has bulk "Set forwarding"; new page Sending volume in the menu.
- **Tests:** Node 191 pass, Laravel 293 pass (1 skipped on purpose), Nuxt typecheck and build clean. Checked in the browser on the Fastify side against the local mail server: IMAP test ok, forwarding on and off (alias row seen in the mail database), volume page. Not checked in the browser: the same screens on the Laravel API, the bulk forwarding dialog, a chart with non-zero days.
- **Docs:** `docs/mailserver/DEPLOY.md` has a forwarding section (SPF note).

### 2026-12-23: Laravel port finished, mail server limit and MySQL option, Nuxt panel complete, React panel removed (`2403756`, pushed)

**Laravel (`apps/api-laravel`)**
- All remaining modules ported, one route file each in `routes/modules/` (`core`, `dns`, `mailops`, `insights`, `sending`, `pilot`) and schedules in `routes/schedules/`. Full-mode routes answer 404 in Mailbox mode, decided at request time.
- Queue: database driver. Compose services `worker-laravel` and `scheduler-laravel` (started by `npm run dev:api-laravel`). Migration `2026_12_23_000009` adds `jobs`, `job_batches`, `failed_jobs`, `cache`, `cache_locks`.
- New commands: `keys:generate`, `keys:rotate`, `dkim:export`, `domainconnect:setup`, `mta:check`, `provisioning:recover`, `limits:sync`.
- New package `webklex/php-imap`. Shared helpers `App\Support\Imap`, `Csv::stringify`.
- Tests: 278 pass, 1 skipped on purpose. `tests/bootstrap.php` pins the sync queue and array cache, and `MI_TEST_DB=mailinfra_w<1-8>_test` lets several test runs go at once.
- Known differences from Fastify: validation messages use Laravel's wording; queue figures on the Capacity card have no "completed" count; the go-live "worker running" item is a heartbeat job; IMAP outside production does not upgrade to STARTTLS.

**Mail server (`infra/mailserver`)**
- `MAILDB_DRIVER=pgsql|mysql`. MySQL maps, Dovecot config, schema and roles added; compose service `mailserver-mysql` (profile `mta-mysql`); `node infra/mailserver/check-mysql.mjs` runs 14 end-to-end checks.
- Daily limit per mailbox enforced at submission by `daily-limit-policy` (new column `mail_users.daily_limit`, table `mail_send_counters`). Existing installs: apply the schema and grants before starting the new image (`docs/mailserver/DEPLOY.md`), then run `limits:sync`.
- On MySQL the IP of a mailbox in a multi-IP pool is picked with `CRC32`, on Postgres with `hashtext`; moving a mail database between engines moves some mailboxes to another IP of the same pool once.

**Fastify (`apps/api`)**
- `services/serverLimits.ts` and `npm run limits:sync -w apps/api`; `services/alerts.ts` with `ALERT_WEBHOOK_URL`; DMARC note in the DNS plan; `sending.test.ts` forces full mode; the API serves `apps/web-nuxt/.output/public`.
- Tests: 160 pass, none failing.

**Panel**
- Nuxt: Go-live, Reputation, Campaigns, Pilot, Suppressions ported. Checked in the browser against a full-mode Laravel API with an empty database (pages load, empty states show); dialogs and tables with real data were not exercised.
- `apps/web` (React) removed; root `build` and `typecheck` now cover the API and the Nuxt panel; `Dockerfile` builds the Nuxt panel in its own stage.

**Left**
- Cutover to Laravel + MySQL (data migration, `deploy/` on the Laravel image). Nothing deployed anywhere. The panel's "sent today" does not yet read the mail server's counter.

### 2026-12-22: Laravel port: domains and DNS health (`06db775`, pushed)
- **Ported** (`apps/api-laravel`): `GET /api/domains` (search, status and provider filters, sorting, paging), `GET /api/domains/{id}` (with `dns_records`, `last_dns_run`, the fixed sending IPs), `GET /api/domains/{id}/health`, `POST /api/domains`, `POST /api/domains/import` (CSV), `PATCH` and `DELETE /api/domains/{id}`, `POST /api/domains/{id}/dns-check` and `POST /api/domains/dns-check` (queues one `CheckDomainDns` job per own domain). Same paths, roles, JSON and error shape as Fastify: viewers read, operators add and change, admins suspend and delete.
- **Code**: `app/Support/Dns/` (`DnsLookup` interface, `SystemLookup` on `mikepultz/netdns2`, `DnsHealth` with the same statuses, wording and score as `lib/dnsHealth.ts`, `TemporaryDnsError`), `app/Services/Domains.php`, `app/Http/Controllers/DomainController.php`, `app/Jobs/CheckDomainDns.php`, `app/Support/Csv.php`, `app/Support/Rows.php`. Tests bind `dns.lookups` to `tests/Support/FakeDns.php`, so no test touches real DNS.
- **New Composer package**: `mikepultz/netdns2` ^2.0. The migration plan names `pear/net_dns2`; that package is abandoned and points to this one (same library, same author).
- **Not ported, and the API says so**: the automatic setup after a domain is added (DNS host, registrar and mail server detection). `POST /api/domains` returns `setup: {error: "Automatic setup is not available on this API yet…"}`, which the Add domain dialog shows as a warning, and a CSV import returns `autoSetup: {ran: 0, skipped: <created>}`. Also not ported: `/api/domains/{id}/auto-setup`, the DNS automation routes (`/api/dns-accounts`, `dns/connect`, `dns-history`, plan/apply, record manager) and `/dkim`; those answer 404 on Laravel.
- **Small differences from Fastify**: the domain list search is case-insensitive through MySQL's collation (was `ILIKE`); a CSV row with the wrong number of columns is refused with a 400 (as before), worded slightly differently.
- **Verified**: `npm run test:laravel` → 56 passed, none skipped (40 before): 7 DNS unit tests ported from `unit.test.ts`, 9 domain API tests. Pint passes. Real lookups tried from the container against a public domain on both resolvers (records found, a missing name gives an empty answer, an unreachable resolver gives "pending"). In the browser (Nuxt on Laravel, port 5182): added a domain, saw the setup warning, ran the DNS check from the drawer (score 65, four records shown), then deleted the test domain from the dev database.
- **Not verified**: CSV import and the bulk DNS check through the browser (tests only); the queue runs `sync` in dev, so no real background worker was exercised.
- **Left**: nothing for this module. Next module: mailboxes and provisioning.

### 2026-12-22: Laravel port: mail servers (providers) with vault-backed secrets (`06db775`, pushed)
- **Ported** (`apps/api-laravel`): `GET /api/provider-kinds`, `GET/POST /api/providers`, `GET/PATCH/DELETE /api/providers/{id}`, `PUT /api/providers/{id}/secret` (write-only, stored with `Support/Vault`), `POST /api/providers/{id}/health`. Same paths, roles (read: viewer, health: operator, change: owner), JSON and error shape as Fastify. Provider errors render as `provider_error` with 422 (permanent) or 502 (temporary).
- **Code**: `app/Providers/Mail/` (`ProviderAdapter` interface, `ManualAdapter`, `MaildosoAdapter` on Laravel's HTTP client, `DovecotSqlAdapter` on PDO, `Registry`, `ProviderError`, `NotSupportedError`), `app/Services/Providers.php`, `ProviderController.php`, `app/Support/Validation.php` (domain, hostname and DNS-name checks).
- **Own mail server adapter**: its database is still PostgreSQL, so the dev image gained `pdo_pgsql` (`infra/laravel/Dockerfile.dev`). It keeps the `{BLF-CRYPT}$2y$` hashes, never overwrites an existing user's password, and writes the sending IP pool and pause state like the Node adapter.
- **Fix found while checking in the browser**: `php artisan serve` hid the container's environment from its workers, so the repo-root `.env` (vault keys, `PRODUCT_MODE`) never reached the running Laravel API; the panel showed full mode and the secret could not be stored. The compose command now passes `--no-reload`.
- **Tests**: `ProvidersTest` (13), `ProviderAdaptersTest` (9, the own-server ones against a real Postgres scratch database `mailserver_laravel_test` with `docs/mailserver/mailserver-schema.sql`, mounted read-only into the container), `ValidationTest` (2). `npm run test:laravel`: 40 pass, none skipped. Pint clean.
- **Checked in the browser** (Nuxt on Laravel, port 5182, local owner test login): added an own-server provider, stored its secret, ran the health check ("Connected to mail-server DB"), Mailbox-mode menu shown. The test provider was removed from the dev database afterwards.
- **Left**: not ported from this area: `POST /api/providers/{id}/sync` (needs domains and mailboxes), `server-check`, the sending IP routes and `/api/capacity`, so those parts of the Mail servers page answer 404 on Laravel. Next module: domains and DNS health. Maildoso was only tested against a faked API (still no PAT).

### 2026-12-22: Sending IP pool per domain, pause on blocklisting (`d27be5b`, pushed)
- **Why**: the user shared the Maildoso build guide (Google Doc) and asked to replicate its IP system. Built the part that fits the project rules; refused auto-swapping listed IPs, wide spreading and sender-domain rotation.
- **Pool**: migration `011_sending_ip_pool.sql` adds `domain_sending_ips` (max 4 per domain, ordered), `sending_ips.paused_at/paused_reason`, `providers.sending_pool_size` (default 1), and drops `domains.sending_ip_id` after copying it over. `bindDomainSendingIps` picks as many least-loaded active IPs as the pool size on a domain's first mailbox; the pool then stays. Owner changes it with a reason (`setDomainSendingIps`, same route `POST /api/domains/:id/sending-ip`, now `sendingIpIds`).
- **Mail server**: `mail_domains.transports text[]` and table `mail_transport_state` (schema + grants in `mailserver-schema.sql`, `roles.sql`, `vps/setup.sh`). `pgsql-sender-transport.cf` picks the pool member by a stable hash of the mailbox's local part, so a mailbox always uses the same IP. A paused transport returns `retry:4.7.1 …`: Postfix answers 450 at submission and sends nothing from another IP.
- **Pause**: a new IP listing pauses that IP (`REPUTATION_AUTO_PAUSE`), is audited, and is saved even if the mail server is unreachable. Manual pause needs a reason; resume is manual and refused while still listed. The IP blocklist sweep (`ip-sweep`) now also runs in Mailbox mode. New routes: `PATCH /api/providers/:id/sending-pool`, `POST /api/sending-ips/:id/pause|resume`.
- **Panel**: Nuxt Sending IPs card (pool size, Pause/Resume, paused notice) and domain drawer ("Change…" with up to 4 IPs). The owner's Dashboard in both panels lists paused IPs. The React panel has no Sending IPs card (it never had one).
- **Laravel**: matching migration `2026_12_22_000008_sending_ip_pool.php` (schema only).
- **Checked**: `npm test` 153 pass, 1 known failure (unsubscribe); the 10 end-to-end tests against the real Postfix container pass, including the same-IP-per-mailbox and the 450-on-pause cases; Laravel 16 pass; typecheck clean; card, pause, resume, Dashboard alert and the Change dialog viewed in the Nuxt panel.
- **Left**: existing mail servers must rerun `mailserver-schema.sql` and the grants before the new lookup works (see DEPLOY.md). Never run on a real VPS. SPF for the pool is still the one record the card shows.

### 2026-12-21: Deployment clean-up: no internal labels, no seeded test data (`d27be5b`, pushed)
- **Labels removed from both panels**: sidebar tag "Mailbox setup · phase 1" / "Internal control panel · MVP 1" is now "Mailboxes for your domains" / "Email infrastructure"; sign-in subtitle is "Sign in to your panel"; the DNS page no longer points at `docs/DNS_CONNECT.md`; Settings no longer shows `npm run keys:rotate`; the Nuxt placeholder for full-mode pages no longer mentions React, `apps/web`, "wave 2" or the pilot; the own-mail-server description no longer says "audit Phase 1".
- **Kept on purpose**: the "Step 1…4" page subtitles (user guidance), and the `npm run dkim:export` instruction on the DKIM card (the operator needs the exact command).
- **Test data**: `deploy/install.sh`, the production compose file and the SQL migrations seed nothing, and production has no GreenMail or SMTP sandbox. The only seeded test record was the Laravel `DatabaseSeeder` user `test@example.com`; removed. The **local dev database still holds test domains, mailboxes and logins** (`ip-demo.test`, `nuxt-check.test`, `nuxt-admin@…`): it is not part of a deployment and was not wiped.
- Checked: typecheck clean (API, React, Nuxt); `npm run build` passes, so port 4100 now serves the current React build; `npm test` 140 pass, 8 skipped, 1 known failure.

### 2026-12-21: Small-screen menu, page intro cards, MailVolt brand (`d27be5b`, pushed)
- **Menu on small screens** (both panels): below 900px the sidebar used to sit on top of every page and push the content down. It is now a drawer: a menu button in the top bar opens it, and it closes on the X, a tap outside, or when a page is chosen (`layouts/default.vue`, `App.tsx`, styles under "Small screens").
- **Other pages match the Dashboard**: new `PageHero` intro card (icon, title, one sentence) on Domains, Create mailboxes, Mailboxes, Activity log, Settings and Mail servers, in both panels. Shared styles: card header icons sit in a tinted chip, table headers are tinted, empty states have an icon chip.
- **Brand**: the panel is now called **MailVolt** (sidebar, sign-in, page title). The mark (envelope with a bolt) is an SVG: `BrandMark` component in each panel, `public/favicon.svg`, and `docs/brand/mailvolt-mark.svg` / `mailvolt-logo.svg`. Internal names are unchanged (repo, `mi_session` cookie, `mi-theme` key, `mi_` API tokens, docs).
- **ChatGPT logo**: a MailVolt logo (gradient envelope with a yellow bolt, plus the wordmark) was generated in the user's ChatGPT account (chat "Create MailVolt Logo") and saved as `docs/brand/mailvolt-logo-chatgpt.png` (1254×1254 PNG, white background). The panel's SVG mark and `docs/brand/mailvolt-logo.svg` were then redrawn to follow that design (filled gradient envelope, white flap lines, yellow bolt at the lower right; "Mail" navy, "Volt" gradient), so the panel stays sharp at small sizes and works in dark theme.
- Checked: typecheck clean (API, React, Nuxt); menu drawer opened and closed in both panels; Domains, Mailboxes and DNS pages viewed in the Nuxt panel at 850px width.

### 2026-12-21: Dashboard redesign, light theme by default (committed and pushed to mvp1/nuxt-panel)
- **Dashboard** rebuilt in both panels (`apps/web-nuxt/app/pages/index.vue`, `apps/web/src/pages/Dashboard.tsx`), same API data, no new endpoints:
  - Greeting card with a one-sentence status and the two main actions (Add a domain, Create mailboxes; operators and up).
  - **What to do next**: a list built from live counts (failed mailboxes, DNS problems, warnings, unchecked domains, first steps), most urgent first, each linking to the page that fixes it. Shows "Everything is working" when there is nothing to do.
  - Number tiles are links to their pages and carry an icon. **Your mailboxes** card splits the total by state. **Getting set up** steps tick themselves from live data (step 4 cannot be detected, so it never ticks).
  - DNS card reads "MX, receiving mail: 1 of 3 pass"; capacity card leads with free slots; filter bar has plain labels and a Clear filters button.
  - Full mode keeps its eight tiles and the sending card.
- **Theme**: light is now the default for anyone who has not picked a theme (`nuxt.config.ts` head script, `apps/web/index.html`). The Dark/Light switch still works and is remembered.
- New styles under "Dashboard" in both `styles.css` files; `DashboardKpi.vue` takes an optional `to` link.
- Checked: typecheck clean (API, React, Nuxt); Nuxt dashboard viewed in light, dark and phone width; React dashboard viewed in light. Only Mailbox mode was viewed; full mode was not opened in the browser. The API still serves the old React build until `npm run build` is run.

### 2026-12-21: Create mailboxes: one row per mailbox with separate fields and an address format (`10ed5cf`, pushed)
- The Create mailboxes form no longer uses one text box of names. Each mailbox is a row with **First name**, **Last name** and **Email address** fields, plus "Add another" and remove. Both panels: `apps/web-nuxt/app/pages/provisioning.vue` and `apps/web/src/pages/Provisioning.tsx`; shared helper `addressFormat.ts` in each app.
- New **Address format** dropdown: `first.last`, `flast`, `firstlast`, `f.last`, `firstl`, `first`. The address fills in from the name and the format; typing in the address box overrides it for that row ("Use the format instead" goes back). Invalid or repeated addresses are marked on the row and block the Create button; the API still validates.
- Quick-add role buttons add a row. Pasting several lines into a field adds one row per line, so a name list from a sheet still works.
- API: `flast` and `firstlast` added to the bulk-allocation formats (`services/allocation.ts`, `routes/scale.ts`); the create-batch route is unchanged (it already takes `localPart`, `firstName`, `lastName`). New unit test for the formats.
- Checked: typecheck (API, React, Nuxt) clean; `npm test` 140 pass, 8 skipped, 1 known failure (`sending.test.ts` unsubscribe, `PRODUCT_MODE=mailboxes`); Nuxt form checked in the browser (format change, custom address, duplicate warning). Not checked in the browser: the React form and multi-line paste. Left: nothing for this change.

### 2026-12-17: CLAUDE.md project tracker
- Added `CLAUDE.md` at the repo root, so another Claude account or device starts with the full picture. It holds what is in progress and next, a feature inventory with status (incl. what is ported to Laravel), run commands and ports for both stacks, the rules, a decisions log, blockers, the Maildoso API facts, the skills/plugins/tools used, and a session history.
- Claude Code loads `CLAUDE.md` automatically; Claude's own memory notes are local to one machine, so their facts were copied into it.
- From now on, update both `CLAUDE.md` (section 1 "Now" and the feature table) and this change log after every piece of work.

### 2026-12-12: Own mail server: several sending IPs, mandatory settings, VPS setup script (branch mvp1/nuxt-panel)

Asked for "IP rotation and the mandatory SMTP settings". Built multi-IP as **one fixed IP per domain**, not rotation: per-message rotation, or moving listed senders to clean IPs, is filter evasion and is against the project rules (MVP1_PLAN "no rotation to get around limits").

- **Mail server** (`infra/mailserver`): `SENDING_IPS="ip1:IP:helo ip2:IP:helo"` creates one Postfix transport per IP (own source address and HELO). `mail_domains.transport` picks a domain's IP; an unknown name defers mail rather than using another IP. `POSTMASTER_ADDRESS` is now **required**: postmaster@/abuse@ of every domain and of the hostname go there, with per-domain overrides in the new `mail_aliases` table. Also: unknown sender domains refused on 25, 2-day bounce lifetime, 10 connections per destination, TLS received headers.
- **Panel**: migration `010_sending_ip_binding.sql` (`sending_ips.transport/active`, `domains.sending_ip_id`). A domain is bound to the least-loaded active IP when its first mailbox is provisioned, then never moved automatically. Owner-only routes: `GET/POST /api/providers/:id/sending-ips`, `PATCH /api/sending-ips/:id`, `POST /api/domains/:id/sending-ip` (needs a reason, refused while the domain is blocklisted, pushes to the mail server first). Mail servers page has a **Sending IPs** card (add IP, stop new domains, the `SENDING_IPS` line and the SPF record to copy); the domain drawer shows the sending IP with **Move…**. **Run check** covers the PTR of every IP.
- **Fix:** an SPF include such as `_spf.example.com` was rejected by the provider form (underscore label); now accepted.
- **VPS kit**: `infra/mailserver/vps/` (`setup.sh`, `docker-compose.yml` with host networking, `env.example`). Syntax-checked only; **not run on a real VPS yet**.
- **Tests**: new `test/sendingIps.test.ts` (8), adapter transport test, and 2 new end-to-end tests against the real container (domain mail leaves with its bound IP's HELO, an owner move switches it; postmaster@/abuse@ delivered, unknown address refused). 146 of 147 pass; the one failure is the pre-existing `PRODUCT_MODE=mailboxes` unsubscribe test.
- **Docs**: DEPLOY.md has *Quick start*, *Mandatory settings* and *Several sending IPs*. Existing mail-server databases must rerun the schema and grants, and set `POSTMASTER_ADDRESS`.
- Dev data: provider "Own mail server (dev container)" with IPs 192.0.2.1/192.0.2.2 (documentation range) and domain `ip-demo.test` in the Postgres dev DB. Docker Desktop must be running for the `mta` tests.

### 2026-12-11: Mail servers are platform-only; SMTP settings per mailbox (branch mvp1/nuxt-panel)

Feedback: users connect domains, create mailboxes and copy SMTP settings into Instantly, Smartlead or other tools; they should never see or pick the mail provider.

- **Provider setup is owner-only.** API: create/edit/delete/secret/sync/server-check on `/api/providers` now need `owner` (was `admin`). Panel: the page is "Mail servers" in the sidebar for owners only, and other roles are redirected home. Provider pickers and "All providers" filters are hidden from non-owners.
- **Default mail server.** Migration `009_default_provider.sql` adds `providers.is_default` (one per organization; existing installs get their oldest enabled provider). New domains go to the provider their MX already points at, else the default, else the only provider; "choose" only appears with several providers and no default. The owner sets it with "Make default" on the Mail servers page (`PATCH /api/providers/:id {isDefault: true}`). Laravel has the same column (`2026_12_11_000006_default_provider`).
- **Connection settings card** on each mailbox (Mailboxes → open one): email, username, SMTP/IMAP host, port, security, each with Copy, plus "Copy all". Admins can **Reveal** the password: `POST /api/mailboxes/:id/reveal-password`, admin+, 60/hour, audited as `mailbox.reveal_password` without the value, `Cache-Control: no-store`. The bulk export with passwords stays owner-only.
- **Tests:** new API tests for owner-only providers, the reveal endpoint, and the default rules; 129 pass. `sending.test.ts` (unsubscribe) fails because the repo `.env` sets `PRODUCT_MODE=mailboxes`; it fails the same way without these changes.
- **Checked in the browser** (Nuxt on 5181 against Fastify): as an admin, no Mail servers item, `/providers` redirects home, settings card and Reveal work; as the owner, Mail servers shows the default.
- Local dev data added: admin `nuxt-admin@mailinfra.test` (password in `.env.nuxt-check`), domain `nuxt-check.test` and mailbox `anna@nuxt-check.test` in the Postgres dev DB.
- **Not done:** the old React panel (`apps/web`) still shows providers to admins; it is being replaced by the Nuxt panel. Real multi-customer SaaS (sign-up, a workspace per customer, plans, billing) is a separate piece of work.

### 2026-12-11: Laravel backend started (branch mvp1/nuxt-panel)

Week 0 and the first part of week 1 of docs/MIGRATION_PLAN_LARAVEL_NUXT_MYSQL.md. The Fastify API is still the one in use; Laravel runs beside it.

- **Laravel 13 in `apps/api-laravel`, run in Docker** (PHP 8.3 image `infra/laravel/Dockerfile.dev`). Laravel 13 needs PHP 8.3 and the local XAMPP PHP is 8.2; Laravel 12 would run on 8.2 but its security support ends Feb 2027. Production will be Docker anyway (plan decision D2).
- **MySQL 8.4** added to `docker-compose.yml` under the `laravel` profile (port 33069), with `mailinfra_test` for tests. Plain `docker compose up` is unchanged.
- **Schema:** all 34 tables ported as 5 Laravel migrations (the plan said 51; corrected). UUIDs default in the DB, DATETIME(6) in UTC, JSON for jsonb/arrays, enums as VARCHAR. The partial unique "one live provisioning job per mailbox" is a virtual generated column with a unique key (a stored one is not allowed with the cascading FK). Checked by hand: cascade, CHECKs, case-insensitive emails.
- **Ported:** `/health/live|ready`, `/api/auth/login|logout|me`, `/api/users`, `/api/api-tokens`, `/api/system`. Same paths, JSON, error shape `{error, message, details}`, cookie `mi_session`, `X-CSRF-Token`, roles, rate limits. Everything else answers 404 until ported.
- **Vault** (`App\Support\Vault`) is AES-256-GCM compatible with Node: a test decrypts rows written by `apps/api/src/lib/vault.ts` (fixture `tests/fixtures/node-vault.json`, throwaway keys).
- **Passwords:** new hashes are Argon2id. Old scrypt hashes are refused (plan D6): reset with `php artisan admin:create --email ...` at cutover. API tokens (SHA-256) stay valid.
- **Tests:** `npm run test:laravel`: 16 passing (vault + auth/CSRF/roles/users/tokens) against MySQL.
- **First time on a device:** `docker compose -p mailinfra --profile laravel run --rm api-laravel composer setup` (installs vendor/, creates apps/api-laravel/.env from .env.example, generates APP_KEY, migrates).
- **Run:** `npm run dev:api-laravel` (API on http://localhost:4200, migrate with `docker compose -p mailinfra --profile laravel exec api-laravel php artisan migrate`), then `npm run dev:web-nuxt-laravel` (panel on http://localhost:5182, proxied to Laravel). Only one Nuxt dev server can run at a time.
- **Checked in the browser:** sign in, reload, Settings (system, users, tokens) and creating an API token through the Nuxt panel against Laravel.
- Local test owner `nuxt-check@mailinfra.test` also exists in the MySQL dev DB (same password as in `.env.nuxt-check`); one local test token "laravel-check" was created there.
- **Next (week 1–2):** providers + vault-backed secrets, domains and DNS health, then the rest of section 5.

### 2026-12-11: Nuxt panel, wave 1 (branch mvp1/nuxt-panel)

First step of docs/MIGRATION_PLAN_LARAVEL_NUXT_MYSQL.md: the panel is ported to Nuxt 4 in `apps/web-nuxt`. The Fastify API is unchanged and the React panel is still what the API serves in production.

- Ported (mailbox mode): Dashboard, Domains, DNS setup (incl. `/dns/connect-return`), Create mailboxes, Mailboxes, Mail providers, Activity log, Settings. Full-mode pages (Go-live, Reputation, Campaigns, Pilot, Suppressions) show a "not ported yet" placeholder and redirect to `/` in mailbox mode.
- Client-only SPA (`ssr: false`), `nuxt generate` builds static files to `apps/web-nuxt/.output/public`. Same session cookie + in-memory CSRF token as the React panel. GSAP animations kept.
- **Own install, not an npm workspace.** Nuxt 4.7 needs Vite 8 and vue-router 5; the root workspace hoists Vite 5 (React panel, vitest), which crashed the Nuxt dev server. Install with `npm install --prefix apps/web-nuxt`; it has its own `package-lock.json`.
- Run: API on 4100 (`npm run dev:api`), then `npm run dev:web-nuxt`, open http://localhost:5181 (`/api` is proxied to 4100). Launch config `web-nuxt` exists.
- Checked: `npx nuxi typecheck` clean (vue-tsc 3), `nuxi generate` builds (~630 KB), every ported page loads against the real API with no console errors, adding a provider works (CSRF write path).
- Not done: serving the Nuxt build from the API (app.ts still serves `apps/web/dist`), wave-2 pages, removing the React panel.
- Local test owner `nuxt-check@mailinfra.test` was created in the dev DB (password in gitignored `.env.nuxt-check`), and a "Manual (Nuxt check)" provider was added there.

### 2026-12-11: Plan for moving to Laravel + Nuxt + MySQL (proposal only)
- Added `docs/MIGRATION_PLAN_LARAVEL_NUXT_MYSQL.md`: how the Fastify API, React panel and Postgres would move to Laravel, Nuxt and MySQL. It covers type and query mapping, a module-by-module port with estimates, library replacements, the mail server switch, data import and cutover, tests, risks and smaller alternatives.
- **Estimate:** about 5–6 weeks for mailbox mode, 11–13 weeks for full parity (one developer).
- **Must not break:** stored credentials (AES-256-GCM vault: don't use Laravel `Crypt`), API token hashes, Dovecot bcrypt hashes. Admin passwords (scrypt) get reset at cutover.
- **Nothing started.** It needs decisions D1–D6 (section 2) first, and competes with the phase-1 pilot for time.

### 2026-12-08: Mailbox mode built (branch `mvp1/mailbox-mode`)
- **`PRODUCT_MODE=mailboxes`** is the phase-1 simple version. It's the default in `.env.example` and `deploy/.env.production.example`; the code default stays `full`, so nothing changes elsewhere.
  - **Panel:** only Dashboard, Domains, DNS setup, Create mailboxes, Mailboxes, Mail providers, Activity log and Settings, with plain step-by-step labels.
  - **API:** the sending, pilot, go-live/warm-up, suppression and reputation routes are not registered (they return 404).
  - **Worker:** the send, bounce and placement workers and the warm-up and reputation schedules don't run.
  - `PRODUCT_MODE=full` restores everything; nothing was deleted.
- **Guided flow:**
  - After **Add domain**, a **Next: create mailboxes →** button opens Create mailboxes with that domain already selected.
  - The dashboard shows the four steps as clickable cards.
  - Create mailboxes has quick-add role addresses (hello, info, contact, sales, support) and plain explanations.
  - **Deliberate change from the plan:** there is no random person-name generator. The brief forbids concealing sender identity, so mailboxes are for real names or role addresses.
- **Docs:** `docs/HOW_TO_TEST.md` is a one-page tester's guide for the supervisor. README has a *Product mode* section.
- **Tests:** `productMode.test.ts` covers both modes. The full suite: 133, of which 127 passed and 6 were skipped (the mail-server container was off). Typecheck and build pass.
- **Browser check (headless Chrome):**
  - the navigation shows only the phase-1 pages;
  - adding a domain leads to Next, which leads to Create mailboxes with the domain preselected;
  - the quick-add preview works;
  - `/campaigns` and `/golive` redirect to the dashboard.

  The test data was removed and the temporary user disabled.
- **Local `.env` now has `PRODUCT_MODE=mailboxes`.**
- **Not done yet:**
  - a shorter walkthrough video for Mailbox mode;
  - DNS re-checks are still manual (**Check DNS again**), not automatic.
- **Still blocked:** creating *real* mailboxes needs our mail server deployed (a server with port 25) or Maildoso creation enabled (paid, needs the token and approval).

### 2026-12-08: Supervisor feedback, plan for a simpler phase 1
- **The supervisor's voice note** (sent 2026-12-07, after the walkthrough) was transcribed locally with Whisper. It narrows phase 1 to **creating mailboxes on our own domains and handing them to Instantly or Smartlead**, like Maildoso.
  - Sending, warm-up, IP rotation and campaigns are left to those tools.
- **Plan:** `docs/PHASE1_SIMPLE_PLAN.md`. A `PRODUCT_MODE=mailboxes` switch hides the out-of-scope parts; nothing is deleted. The work goes on the branch `mvp1/mailbox-mode`.
- **Not started yet; it waits for the user to confirm the plan.** Open questions:
  - two unclear stretches of the audio;
  - where real mailboxes get created: our own mail server, which needs a server, or Maildoso creation, which is paid.

### 2026-12-07: Narrated walkthrough
- **The walkthrough video now has a voiceover** that explains, page by page, what each page is for and how it works.
  - Each scene stays on screen for as long as its narration.
  - It runs 6:51 at 1920×1200, 28 MB, with a normalised audio level.
  - It's still local only, in `recordings/`.
- **The voice** is "Microsoft Mark", a Windows voice generated offline; no text was sent to any service.
- **Simplified the same day** at the user's request: plain everyday words, short sentences, no jargon, and the voice slowed to 0.9. The video is now 6:11.
- **Human-like voice, also the same day:** the Windows voice was too robotic, so the user chose **Kokoro**, an open-source neural voice that runs offline.
  - Script: `docs/walkthrough/kokoro_tts.py`, voice `af_heart`, speed 0.95. The video is now 5:27.
  - It needs `pip install kokoro-onnx==0.4.7 soundfile` (use a venv) and two model files, `kokoro-v1.0.onnx` and `voices-v1.0.bin` (about 350 MB), from the kokoro-onnx GitHub release `model-files-v1.0`. They are not in git.
  - `recordings/voice-samples.m4a` compares six voices, so the voice can be switched with `--voice`.
- **To change the wording or rebuild the video,** edit `docs/walkthrough/narration.json` and follow `docs/walkthrough/README.md`. The capture, voice and build scripts are in that folder.

### 2026-12-07: Sharp walkthrough video; 1,000-mailbox import test
- **The walkthrough video was blurry**, because the built-in browser returns roughly 800 px screenshots, which were stretched to 1280×800.
  - **Fix:** the 26 scenes were recaptured in headless Chrome over CDP at 2× pixel density (2560×1472 each), and the video rebuilt at **1920×1200** (`recordings/…mp4`, 15.9 MB, 1:53; still local only).
  - The same labelled demo data was used and removed afterwards; the temporary user is disabled again.
  - **To redo it:** capture in headless Chrome with `deviceScaleFactor: 2`, not with the browser pane.
- **New test `importScale.test.ts`:** a synthetic file shaped like Maildoso's export (1,000 mailboxes, 100 domains × 10, 12 IMAP hosts, fake passwords).
  - Preview and import each take about 5 s locally.
  - The preview writes nothing, a re-run reports 1,000 duplicates, and each mailbox keeps its own IMAP host through the Instantly export.
  - No password appears in the response or the audit log.
- **Verification after an import is throttled** to 30 logins per minute (3 at a time), so 1,000 imported mailboxes take about 35 minutes to verify, without hammering Maildoso's SMTP.
- **Tests:** 131 in total.

### 2026-12-07: Walkthrough recording
- Recorded a 1:53 walkthrough of every page in the local panel: `recordings/mailinfra-walkthrough-2026-12-07.mp4` (and a `.gif`).
  - **Not in git**, because of the binary size; share the file directly.
  - It uses labelled demo data: 3 mailboxes verified for real against the local SMTP sandbox, discord.com added through the automatic setup, and 2 suppressions. All of it was removed afterwards and the temporary user disabled.
- **How it was made:** frames from the built-in browser, captioned and cross-faded with Pillow and ffmpeg. The script is not in the repo; ask Claude to regenerate it.
- **Tip:** the built-in browser pane must be visible for GSAP entrance animations to run. While it's hidden, scroll the page once before capturing.

### 2026-12-07: Automatic domain setup; Maildoso-format Instantly/Smartlead files
- **Add domain asks only for the name.** On submit the server detects:
  - the **DNS host** from the nameservers, and links the API account holding the zone if there is one (read-only);
  - the **registrar** over RDAP: IANA bootstrap, then the registry, with no third-party service. TLDs without RDAP (e.g. .io) report unknown and nothing is guessed;
  - the **mail provider**: the one the domain's MX already points at, else the only provider; with several candidates the operator picks.

  The dialog then shows the records still to add (API / Domain Connect / copy-paste), with **Check DNS again**. Values typed by the operator are never replaced. CSV imports of up to 25 domains get the same setup. The DNS page's Connect view moved to `pages/connect.tsx` and is shared. Migration `008_domain_setup.sql` adds `domains.auto_setup`.
- **Tool files now match Maildoso's exactly** (same headers and order), checked against the real files: Instantly has 15 columns, Smartlead 19.
  - Tool warm-up is set to FALSE, as in the API push.
  - **Owner-only *ready to import* variant with passwords**, approved by the user. It needs the typed `INCLUDE PASSWORDS`, is POST-only and rate-limited (10 per hour), is sent with `no-store`, and is audited as `mailbox.export_with_passwords` (who and how many, never the values).
- **The mailbox CSV import reads both Maildoso layouts:**
  - Smartlead's `from_email`, `user_name` and `from_name` are understood (`from_name` is split into first and last);
  - the tools' daily-limit columns are ignored, so our provider limit and warm-up ramp apply;
  - a row whose IMAP password differs from its SMTP password is refused rather than silently losing one.

  In the user's files, IMAP equals SMTP for all 1,000 rows.
- **The NS lookup is now fault-tolerant:** a failed lookup leaves the DNS host unknown instead of failing the Connect view.
- `*.csv` is now gitignored, because the user's Maildoso files with passwords sit in the repo folder.
- **Tests:** 6 new (`domainSetup.test.ts`) and 4 rewritten or added in `connect.test.ts`, for 130 in total.
- **Browser check:** cloudflare.com, live. The registrar Cloudflare, Inc. came from RDAP, the only provider was picked, and the SPF merge was offered. The Export menu and the confirmation dialog render. Demo data was removed and the temporary user disabled.
- **Next:** import the 1,000 Maildoso mailboxes from the user's file: Providers → Manual provider "Maildoso" (SMTP smtp.maildoso.com:587), then Mailboxes → Import CSV with "create missing domains", preview first.

### 2026-12-07: One-command install and backups
- **`deploy/install.sh`:** a server install in one command.
  - **Preflight first:** Docker and Compose, ports 80 and 443 free, and both hostnames resolving to this server. It refuses an allow-list of `0.0.0.0/0`, identical hostnames and bad hostnames.
  - **Secrets:** writes `deploy/.env.production` (mode 600) only if it doesn't exist; a new `CREDENTIAL_KEYS` would lock every stored password. A re-run (the upgrade path) refuses changed hostnames.
  - **Start and first admin:** starts the stack, waits for HTTPS, checks the admin API is hidden on the public host, and creates the first admin from a hidden prompt.
- **`deploy/backup.sh`:** gzipped `pg_dump` with a completeness check and retention. `--restore` requires typing `RESTORE`, takes a safety backup first, and restarts only the app services that were running. `deploy/backups/` is gitignored.
- **Checks:**
  - shellcheck is clean;
  - 24 dry-run checks pass in a plain Debian container: bad input, DNS mismatch and missing records against real DNS, secret formats, mode 600, and a re-run that keeps the secrets;
  - the generated key round-trips through the real vault;
  - 9 backup and restore checks pass against the production Postgres image.
- **Not verified:** the full install on a real server (it needs public DNS for Let's Encrypt).
- After another machine restart, Docker, the API, the panel and the worker were brought back up.
- **Still open:** a server and two hostnames for the panel; the Maildoso PAT; everything in section 6.

### 2026-11-28: Maildoso import preview
- **Import inventory…** on a Maildoso provider now opens a preview: what will be imported, what is skipped and why, and what is already here. It replaces the one-click sync behind a bare confirm. The preview reads the provider and writes nothing.
- **Only accounts that are `active` at Maildoso are imported by default.** The spec now has setup, failed, suspended and `deletion_scheduled` statuses; a checkbox includes them.
- **First and last names are imported** (the Instantly/Smartlead push needs them). For mailboxes already in the inventory, only empty names are filled; nothing else changes.
- **The base URL field suggests `https://api.maildoso.com`.** It answers `/v1/user/stats` with 401 and `www-authenticate: Bearer`. It isn't confirmed until a health check with the real token.
- The API takes `POST /api/providers/:id/sync` with `{ dryRun, includeNotActive, verify }`.
- **Tests:** 3 new, in `test/maildosoSync.test.ts`, against a fake built from the spec. They cover a preview that writes nothing, skip reasons, encrypted passwords, no password in the response or audit log, re-runs that change nothing, and that only GET requests reach Maildoso.
- **Browser check:** 30 accounts from a local fake of the API previewed as 28 to import and 2 skipped, the import ran, and a second run found everything existing. The demo data was removed afterwards. `Seg` moved into `ui.tsx` so both pages share it.
- **Still open:** the real Maildoso PAT. With it, the steps in section 7 import the 300 mailboxes.

### 2026-11-28: Dev environment restart, README endpoints
- After the machine restart, Docker Desktop was stopped and the API, panel and worker were down. The worker's "exit code 4" was that shutdown, not a crash.
- Brought everything back up and confirmed: `/health/ready` reports the database and Redis OK, the panel answers on :5180, and the worker started with no pending migrations.
- The README API table now lists the M7 endpoints (DNS overview and auto-link, connection routes, Domain Connect, record manager, tool push, tool CSV layouts).
- **Still open:** everything in section 6 (blocked on real access).
- **On a fresh start:** run Docker Desktop first, then `docker compose -p mailinfra up -d`.

### 2026-11-27: Handover file and GitHub
- Added this `HandOver.md`.
- Added the GitHub remote `origin` (https://github.com/trtayebee089/smtp-mail-saas) and pushed branch `mvp1/milestone-1`.

### 2026-11-27: M7 automatic DNS connection, DNS management, sending-tool export (`8e26ad7`)
- **DNS host detection:** the host is read from each domain's nameservers. **Detect & link all** links domains to the API account that holds their zone. New adapters: GoDaddy v3, DigitalOcean and Porkbun, alongside Cloudflare.
- **Domain Connect:** discovery, signed apply links, and the return page checked against public DNS, plus a setup CLI (`npm run domainconnect:setup`).
- **DNS record manager:** with guards against mistakes, confirmation for mail records, and rollback that now covers deletes.
- **Push to Instantly and Smartlead:** through their APIs, without passwords in any file. The tools' CSV layouts are exported with empty password columns.
- **Migration:** `007_connect.sql`. 17 new tests, 118 in total.

### 2026-11-27: M6 pilot readiness (`5d4b110`)
- Go-live checklist, a health-gated warm-up ramp, the CSV import preview, and production deployment (Docker plus Caddy, with the panel host IP-allowlisted). 101 tests.

### 2026-11-27: M1–M5 (`7dfbb92` … `9170789`)
- Provisioning foundation, sending engine, pilot measurement, DNS automation, reputation, and our own mail server. See each `docs/Mx_STATUS.md`.
