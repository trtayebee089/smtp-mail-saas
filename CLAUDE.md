# CLAUDE.md: project tracker for MailInfra (SMTP / mailbox SaaS)

> **Read this first, on any device and any Claude account.** Claude Code loads this file automatically when a session opens in this folder.
> It tracks: what we are doing right now, every feature, how to run it, the decisions and rules, the blockers, and the skills and tools used.
> **History of every change:** see the *Change log* in [HandOver.md](HandOver.md). Details: [README.md](README.md) and [docs/](docs/).

_Last updated: 2026-12-22 · active branch `mvp1/nuxt-panel` (`mvp1/milestone-1` is fast-forwarded to the same commit)_

---

## 0. How to keep this file current (rules for Claude)

After **every** piece of work in this project:
1. Update **section 1 (Now)** below: what was just done, what is in progress, what is next.
2. Update the feature table (section 3) if a feature was added, ported or changed status.
3. Add a dated entry at the top of the *Change log* in `HandOver.md` (what changed, commit hash, what's left).
4. Add new decisions to section 6, new blockers to section 7, and any new skill/tool used to section 8.
5. Commit these files together with the work, **only when the user asks**, and push to `origin` (never force-push). End commit messages with the `Co-Authored-By` line used in history.

Never put secrets here (passwords, `CREDENTIAL_KEYS`, API tokens, PATs). `.env` files move between devices privately, never through git.

---

## 1. Now: what I am doing

**Current phase:** Phase 1 = *Mailbox mode* (add domain → DNS → create mailboxes → hand to Instantly/Smartlead), plus moving the stack to **Laravel + Nuxt + MySQL**.

**Last done (2026-12-12 → pushed 2026-12-16, `4690dc3`):** own mail server supports several sending IPs (one fixed IP per domain, *not* rotation), mandatory postmaster/abuse addresses, delivery settings, and a VPS setup kit (`infra/mailserver/vps/`). Pushed to `mvp1/nuxt-panel` and fast-forwarded `mvp1/milestone-1` (the default branch, used as "main"; there is no `main`).

**Latest (2026-12-21, `10ed5cf`, pushed):** the Create mailboxes form now has one row per mailbox with separate First name, Last name and Email address fields, and an Address format dropdown (`first.last`, `flast`, `firstlast`, `f.last`, `firstl`, `first`). The address fills in from the format and can be overwritten per row. Done in both panels; the bulk-allocation API also accepts `flast` and `firstlast`.

**Also 2026-12-21 (committed and pushed to `mvp1/nuxt-panel`):** Dashboard redesigned in both panels (greeting and status line, "What to do next" list from live counts, linked number tiles, mailbox breakdown, self-ticking setup steps), and light is now the default theme.

**Also 2026-12-21 (`d27be5b`, pushed):** the panel is branded **MailVolt** (name in the UI only; repo, cookie and token names unchanged) with an SVG mark in `docs/brand/`; on small screens the menu is a drawer opened from the top bar; the other pages got a `PageHero` intro card and shared styles to match the Dashboard.

**Also 2026-12-21 (`d27be5b`, pushed):** deployment clean-up. Internal labels ("phase 1", "MVP 1", doc paths, React/Nuxt wording) are gone from both panels, and the Laravel seeder no longer creates a test user. Deploy scripts and migrations seed nothing. The local dev database still has test data.

**Latest (2026-12-22, `d27be5b`, pushed):** sending IP **pool**. A domain on our own mail server can have a small fixed set of sending IPs (1 to 4, set per mail server; default 1 = as before). Each mailbox always sends from the same IP of its domain's set. A blocklisted IP is paused automatically: its mailboxes get a temporary 450 error, nothing is re-routed, and only the owner resumes it. The owner Dashboard lists paused IPs. Source of the idea: the Maildoso build guide (Google Doc, link in Claude memory `reference-maildoso-build-guide-doc`); its IP swapping, wide spreading and sender-domain rotation were refused.

**Also 2026-12-22 (committed 2026-12-22, not pushed):** Laravel port, next module: **mail servers (providers)**. Ported: `GET /api/provider-kinds`, list/show/create/update/delete of `/api/providers`, the write-only secret (`PUT …/secret`, stored in the vault) and the health check, with the three adapters (`manual`, `maildoso`, `dovecot_sql`). Not ported yet from that area: inventory sync, the deployment check and the sending IP routes. The dev image now has `pdo_pgsql` (rebuild it once: `npm run dev:api-laravel`), and `artisan serve` runs with `--no-reload` so the repo-root `.env` settings reach the app.

**Latest (2026-12-22, committed, not pushed):** Laravel port, next module: **domains and DNS health**. Ported: list/show/create/update/delete of `/api/domains`, the health card (`GET …/health`), CSV import, the read-only DNS check for one domain (`POST …/dns-check`) and the queued check for many (`POST /api/domains/dns-check`, a Laravel job). DNS lookups go through `mikepultz/netdns2` (the new name of the plan's `pear/net_dns2`) so each configured resolver is asked on its own. Not ported yet from that area: the automatic setup after adding a domain (DNS host, registrar and mail server detection), the DNS automation routes (accounts, plan/apply, record manager, Domain Connect) and DKIM keys. Until then the Laravel API answers a new domain with `setup.error` saying automatic setup is not available, and a CSV import reports `autoSetup.ran = 0`.

**In progress / open threads:**
- **Laravel backend port** (`apps/api-laravel`): ported so far: health, auth, users, API tokens, system, mail servers (providers with vault-backed secrets and health check), and domains with the DNS health check. Next per plan: mailboxes and provisioning, then the automatic domain setup and DNS automation; the provider inventory sync, deployment check and sending IP routes come with those (docs/MIGRATION_PLAN_LARAVEL_NUXT_MYSQL.md, section 5).
- **Nuxt panel** (`apps/web-nuxt`): mailbox-mode pages ported (wave 1). Full-mode pages (Go-live, Reputation, Campaigns, Pilot, Suppressions) are placeholders. The API still serves the old React build (`apps/web/dist`).
- **Deployment:** not live anywhere. Hostinger "Cloud Professional" plan (hPanel, subdomain `smtp.zonhack.com` created) **cannot** run this stack (needs Docker, Postgres/MySQL, Redis, port 25). Needs a VPS. Deployment was cancelled on 2026-12-10; nothing was bought or changed there.
- **VPS kit** for the mail host is syntax-checked only, never run on a real VPS.

**Next candidates (ask the user which):**
1. Continue the Laravel port (mailboxes → provisioning → automatic domain setup and DNS automation; providers and domains are done).
2. Get a VPS, deploy the panel (`deploy/install.sh`) and the mail server (`infra/mailserver/vps/setup.sh`).
3. Import the 1,000 Maildoso mailboxes from the user's CSV files (Mailboxes → Import CSV, preview first).
4. Wave 2 of the Nuxt panel, then serve the Nuxt build from the API and retire `apps/web`.

**Known failing test:** `sending.test.ts` (unsubscribe) fails when `.env` has `PRODUCT_MODE=mailboxes`; pre-existing, not a regression. Last full run (2026-12-22, mail server container running so nothing skipped): 153 pass, 1 known failure. Laravel (2026-12-22, after the domains module): 56 pass, none skipped.

---

## 2. What the project is

**MailInfra** (shown in the panel as **MailVolt** since 2026-12-21): an internal control panel (later a SaaS) for our own email infrastructure, replacing/supplementing **Maildoso** (300 live mailboxes, 30 domains × 10; plus a 1,000-mailbox / 100-domain export). Users connect their domains, create the mailboxes they need, and get SMTP/IMAP settings (or a ready file / API push) for **Instantly, Smartlead** and similar tools. Users never see or pick the mail provider; mail servers are platform-owner only.

**Agreed priority:** Infrastructure → Mailbox provisioning → Internal campaign usage → Measurement → Scaling → SaaS.
**The SaaS layer** (sign-up, workspaces per customer, plans, billing) is **on hold until the pilot gives a Go verdict. Ask before starting it.**

**Repo:** https://github.com/trtayebee089/smtp-mail-saas · branches: `mvp1/milestone-1` (default), `mvp1/nuxt-panel` (active), `mvp1/mailbox-mode` (older, merged forward).

### Stacks (two, side by side during the migration)

| Layer | Current (in use) | Target (being built) |
|---|---|---|
| API | `apps/api`: Fastify + TypeScript, port **4100** | `apps/api-laravel`: Laravel 13, PHP 8.3 in Docker, port **4200** |
| DB | PostgreSQL (Docker, **54329**) | MySQL 8.4 (Docker profile `laravel`, **33069**) |
| Queue | BullMQ + Redis (**63799**) | Laravel queues (planned) |
| Panel | `apps/web`: React + Vite, port **5180** | `apps/web-nuxt`: Nuxt 4 SPA, port **5181** (→ Fastify) / **5182** (→ Laravel) |
| Mail server | `infra/mailserver`: Postfix + Dovecot + OpenDKIM (profile `mta`, ports 12525/12587/12143/12993) | same, reading MySQL later |
| Prod | `deploy/`: Docker + Caddy (HTTPS, IP-allowlisted panel host, public host serves only `/u/*`) | same idea |

---

## 3. Feature inventory

Status: ✅ built and tested · 🟡 partly / not verified live · ⏸ hidden in Mailbox mode (`PRODUCT_MODE=mailboxes`) · L = ported to Laravel

| Area | Feature | Status | Where |
|---|---|---|---|
| Dashboard | Greeting with status line, "What to do next" list from live counts, linked tiles, mailbox breakdown, setup steps, DNS and capacity cards; light theme by default, dark switch kept | ✅ | `pages/index.vue`, `Dashboard.tsx` |
| Shell | MailVolt brand and mark, menu drawer on small screens, `PageHero` intro card on every page | ✅ | `layouts/default.vue`, `App.tsx`, `BrandMark`, `PageHero` |
| Auth | Login/logout/me, session cookie `mi_session`, CSRF, roles viewer/operator/admin/owner, rate limits | ✅ L | `apps/api/src/auth`, `AuthController.php` |
| Auth | Users management, API tokens (`Bearer mi_…`) | ✅ L | Settings page |
| Security | Vault: AES-256-GCM, AAD bound to row, versioned keys, rotation CLI | ✅ L (vault, used by provider secrets; no rotation CLI) | `lib/vault.ts`, `Support/Vault.php` |
| Security | Audit log of sensitive actions (never values) | ✅ | Activity log page |
| Domains | Add domain by name only: auto-detect DNS host (NS), registrar (RDAP), mail provider (MX) | ✅ (Laravel: add, list, edit, delete are ported; the auto-detect is not) | `services/domainSetup.ts`, `Services/Domains.php` |
| Domains | CSV import of domains (≤25 with auto setup) | ✅ L (no auto setup on Laravel yet) | Domains page |
| DNS | Read-only health: MX, SPF, DKIM, DMARC over two resolvers, readiness score | ✅ L | `lib/dnsHealth.ts`, `Support/Dns/DnsHealth.php` |
| DNS | Provider adapters: Cloudflare, GoDaddy v3, DigitalOcean, Porkbun; auto-link by zone | 🟡 tested on fakes only | `lib/dnsProviders/` |
| DNS | Domain Connect (signed links, return verified) | 🟡 needs provider onboarding | `docs/DNS_CONNECT.md` |
| DNS | Plan / approved apply / rollback; record manager (A, AAAA, CNAME, MX, TXT); SPF merged, never overwritten | ✅ | DNS page |
| DNS | DKIM key generation (public part in panel, private via `npm run dkim:export`) | ✅ | `services/dkim.ts` |
| Mail servers | Providers: `manual`, `maildoso`, `dovecot_sql` (own server); owner-only; default provider | ✅ L (no sync, server check or sending IPs yet) | Mail servers page, `Services/Providers.php`, `Providers/Mail/` |
| Mail servers | Own server: Postfix/Dovecot/OpenDKIM, deployment check (open relay, TLS, AUTH, PTR) | ✅ local · 🟡 prod | `infra/mailserver`, `docs/mailserver/DEPLOY.md` |
| Mail servers | Several sending IPs: a fixed pool of 1 to 4 IPs per domain (default 1), least-loaded binding, each mailbox always on the same IP, owner "Change…" with reason | ✅ local | Sending IPs card, `services/sendingIps.ts` |
| Mail servers | Blocklisted sending IP is paused (450 at submission, no re-routing, manual resume refused while listed); IP blocklist sweep also runs in Mailbox mode; paused IPs on the owner Dashboard | ✅ local | `services/reputation.ts`, `pgsql-sender-transport.cf` |
| Mail servers | Mandatory settings: postmaster@/abuse@, unknown sender domains refused, bounce lifetime 2 days | ✅ local | `infra/mailserver` |
| Maildoso | Inventory import via API (preview, active-only, names) | 🟡 needs PAT | `providers/maildoso.ts` |
| Maildoso | Account creation | behind `allowCreate=false` (paid) | |
| Mailboxes | Provisioning queue (create on provider, atomic capacity check, idempotent jobs) | ✅ | Create mailboxes page |
| Mailboxes | Create form: one row per mailbox (first name, last name, address), address format dropdown (`first.last`, `flast`, …), address editable per row | ✅ | `provisioning.vue`, `Provisioning.tsx`, `addressFormat.ts` |
| Mailboxes | Quick-add role addresses (hello, info, contact, sales, support); no random fake names | ✅ | |
| Mailboxes | Bulk allocation across domains with free capacity | ✅ ⏸ | |
| Mailboxes | SMTP probe: connect, TLS, AUTH (refuses creds without TLS); verify throttled 30/min | ✅ | `lib/smtpProbe.ts` |
| Mailboxes | CSV import (both Maildoso layouts, dry-run preview, 1,000 rows tested) | ✅ | Mailboxes → Import CSV |
| Mailboxes | Connection settings card per mailbox + Reveal password (admin, audited, 60/h) | ✅ | Mailbox drawer |
| Export | Instantly (15 cols) / Smartlead (19 cols) CSV in Maildoso's exact layout, passwords empty | ✅ | |
| Export | Owner-only file *with* passwords: type `INCLUDE PASSWORDS`, 10/h, `no-store`, audited | ✅ | |
| Export | Push to Instantly / Smartlead APIs | 🟡 needs API keys | `services/toolExport.ts` |
| Sending | Campaign API, enforced limits, consent fields, bounce/DSN/ARF handling, unsubscribe `/u/:token` (RFC 8058) | ✅ ⏸ | `routes/sending.ts` |
| Sending | Suppression list | ✅ ⏸ | |
| Warm-up | Health-gated daily-limit ramp (never sends) | ✅ ⏸ | |
| Measurement | Seed inboxes (IMAP), placement tests, pilot report go/no-go (md/csv) | ✅ ⏸ | Pilot page, `docs/M3_STATUS.md` |
| Reputation | Blocklist + PTR monitoring (trust "clean" only after the list's test entry answers) | ✅ ⏸ | |
| Go-live | Checklist from live data | ✅ ⏸ | |
| Deploy | `deploy/install.sh` one-command install, `deploy/backup.sh` (restore needs `RESTORE`) | 🟡 not run on a real server | `docs/DEPLOY_PANEL.md` |
| Deploy | VPS kit for the mail host | 🟡 syntax-checked only | `infra/mailserver/vps/` |
| Docs/media | Narrated walkthrough video (Kokoro voice), tester guide | ✅ local only | `recordings/` (not in git), `docs/walkthrough/`, `docs/HOW_TO_TEST.md` |

Milestone docs: `docs/M1_STATUS.md` … `docs/M7_STATUS.md`. Plans: `docs/MVP1_PLAN.md`, `docs/PHASE1_SIMPLE_PLAN.md`, `docs/MIGRATION_PLAN_LARAVEL_NUXT_MYSQL.md`. Source audit: `MAILDOSO_AUDIT.md`, `SMTP_SaaS_Starter_Report.pdf`.

---

## 4. Set up and run on a new device

Prerequisites: **Node 20+** (developed on 24), **Docker Desktop** (start it first), **Git**. PHP is *not* needed locally (Laravel runs in Docker).

```powershell
git clone https://github.com/trtayebee089/smtp-mail-saas.git
cd smtp-mail-saas
git checkout mvp1/nuxt-panel
npm install
npm install --prefix apps/web-nuxt          # Nuxt has its own install (not a workspace)
docker compose -p mailinfra up -d           # Postgres, Redis, GreenMail
Copy-Item .env.example .env                 # or copy the old .env privately to keep data/keys
npm run keys:generate -w apps/api           # paste into CREDENTIAL_KEYS (only for a fresh setup)
npm run migrate
npm run admin:create -w apps/api -- --email you@company.com --name "Your Name"
```

Run (each in its own terminal): `npm run dev:api` (4100) · `npm run dev:worker` · `npm run dev:web` (5180) or `npm run dev:web-nuxt` (5181).

Laravel: first time `docker compose -p mailinfra --profile laravel run --rm api-laravel composer setup`, then `npm run dev:api-laravel` (4200) and `npm run dev:web-nuxt-laravel` (5182). Only one Nuxt dev server at a time. After a change to `infra/laravel/Dockerfile.dev`, `npm run dev:api-laravel` rebuilds the image. The Laravel dev database (MySQL) is separate from the Fastify one (Postgres) and has its own users (`php artisan admin:create`).

Optional: own mail server `docker compose -p mailinfra --profile mta up -d --build mailserver`; SMTP sandbox `npm run sandbox:smtp -w apps/api`.

Checks: `npm test` (uses `*_test` databases only) · `npm run typecheck` · `npm run build` · `npm run test:laravel`.

Claude Code preview servers are in `.claude/launch.json`: `api`, `web`, `web-nuxt`, `web-nuxt-laravel`.

**Moving dev data:** copy `.env` (especially `CREDENTIAL_KEYS`) and a Postgres dump privately. Without the same keys, stored mailbox passwords cannot be decrypted. Local-only files (gitignored): `.env`, `.env.nuxt-check` (local test logins), `*.csv` (Maildoso exports with passwords), `recordings/`.

---

## 5. Rules that must not be broken

- No destructive changes to existing email services, DNS, domains, mailboxes or production campaigns without approval. **Never interrupt Maildoso.**
- **Never write DNS automatically.** Writes need the owner to enable them, an approved plan or confirmed edit, are logged and can be rolled back. Never overwrite SPF/DKIM/DMARC; SPF is merged.
- **Never expose SMTP passwords** in tables, logs, API responses or the console. Encrypted at rest. Exceptions: owner-only export with `INCLUDE PASSWORDS`, admin Reveal (both audited without values).
- Credential files never go into git (`*.csv` ignored).
- **No IP rotation / switching to dodge limits**, no filter evasion, no fake engagement, no fake sender identities, no sending to opted-out recipients. Multi-IP = a fixed pool of at most 4 IPs per domain, each mailbox always on the same IP; no per-message rotation, a listed IP is paused (never swapped for a spare, its mail never re-routed), no sender-domain rotation.
- If an API or credential is missing, build the adapter and document the blocker. **Never simulate success** or show fake metrics.
- Maildoso creation uses paid quota: stays `allowCreate=false` unless explicitly approved.
- Tests use only `*_test` databases (the dev mail container serves `mailserver_dev`).
- Laravel port must keep: the vault format (don't use Laravel `Crypt`), API token hashes, Dovecot bcrypt hashes, the same paths/JSON/error shape `{error, message, details}`.
- Commit only when asked; push to `origin`, never force-push.

---

## 6. Decisions log

| Date | Decision | By |
|---|---|---|
| 2026-11-21 | Build our own SMTP/mailbox platform like Maildoso/Mailkoo; audit + starter report first | user |
| 2026-11-27 | Priority order infra → … → SaaS; SaaS waits for pilot Go | supervisor |
| 2026-11-27 | M5 own mail server, M6 pilot readiness, M7 auto DNS + tool export | supervisor / user |
| 2026-11-27 | Push mailboxes to Instantly/Smartlead APIs rather than passwords in CSV | user |
| 2026-12-07 | Owner-only "ready to import" file with passwords allowed (typed phrase, audited) | user |
| 2026-12-07 | Walkthrough voice: Kokoro `af_heart` ("Keep Heart") | user |
| 2026-12-07 | Phase 1 narrowed to mailbox creation only (voice note) → `PRODUCT_MODE=mailboxes` | supervisor |
| 2026-12-10 | Hostinger shared/cloud hosting can't run it; deployment cancelled until a VPS exists | user |
| 2026-12-11 | Move to Laravel 13 + Nuxt 4 + MySQL 8.4, Laravel in Docker (local XAMPP PHP is 8.2) | user |
| 2026-12-11 | Mail servers are platform-only; users get SMTP settings per mailbox | user |
| 2026-12-12 | "IP rotation" built as one fixed sending IP per domain (rotation = evasion, refused) | user / project rules |
| 2026-12-22 | One IP per domain widened to a fixed pool of 1 to 4 IPs per domain with pause-on-listing, after the Maildoso build guide. Refused from that guide: auto-swapping listed IPs for spares, spreading over many networks, sender-domain rotation, generated warm-up replies | user ("Build the pool") / project rules |
| 2026-12-22 | Laravel `dovecot_sql` adapter talks to the mail server's Postgres database through `pdo_pgsql`; moving that database to MySQL stays a later step (plan decision D4) | Claude, following the migration plan |

---

## 7. Blocked on real access (not code)

1. Maildoso PAT (app.maildoso.com → Settings → API Keys). Base URL is likely `https://api.maildoso.com` (unconfirmed until a health check).
2. A **VPS** with port 25 open and reverse DNS (PTR) control, for the mail server.
3. A server + two public hostnames for the panel and the unsubscribe host (Let's Encrypt).
4. Seed inbox accounts for placement tests.
5. Spamhaus DQS key (or own resolver).
6. Real DNS API accounts (Cloudflare, GoDaddy, DigitalOcean, Porkbun).
7. Domain Connect onboarding by each DNS provider.
8. Instantly and Smartlead API keys (first live push: one mailbox).

### Maildoso API facts (verified from developers.maildoso.com/openapi.json)
- Bearer PAT auth. `GET /v1/user/accounts-lookup` (keyword, limit, offset) → items with email, password, status, smtp/imap host+port. `POST /v1/user/accounts` → 202 async (setup_awaiting → setup_processing → active|failed); no task-status endpoint, poll lookup. `GET /v1/user/domains` (no paging). `GET /v1/user/stats` (quotas).
- Not documented: REST base URL, SMTP username (presumed = email), SMTP encryption mode. Sync imports only `active` by default.

---

## 8. Skills, plugins and tools

### Used in this project so far
| What | Used for |
|---|---|
| Skill `anthropic-skills:pdf` | `SMTP_SaaS_Starter_Report.pdf` (2026-11-21) |
| **Claude in Chrome** (user's logged-in Chrome) | Auditing every Maildoso feature → `MAILDOSO_AUDIT.md` |
| **Built-in browser** (`mcp__Claude_Browser__*`) + `.claude/launch.json` | Verifying every UI change, the walkthrough screen captures, reading Hostinger hPanel (read-only) |
| Subagents (`Agent`) | Wide code searches and research |
| Headless Chrome over CDP (`deviceScaleFactor: 2`) | Sharp 2× walkthrough frames |
| ffmpeg + Pillow (Python) | Building the walkthrough video |
| Whisper (local) | Transcribing the supervisor's voice note (`recordings/*.ogg`) |
| Kokoro TTS (`kokoro-onnx==0.4.7`, `soundfile`, model files ~350 MB, not in git) | Voiceover: `docs/walkthrough/kokoro_tts.py`, voice `af_heart`, speed 0.95 |
| `mikepultz/netdns2` (Composer, in `apps/api-laravel`) | DNS lookups against chosen resolvers for the Laravel DNS health check |

### Recommended for continuing work
- `superpowers:brainstorming` → `superpowers:writing-plans` → `superpowers:executing-plans` for each new module (e.g. the next Laravel module).
- `superpowers:test-driven-development` and `superpowers:systematic-debugging` for ports and bugs.
- `superpowers:verification-before-completion`, `/code-review`, `/security-review` before committing (credentials and DNS writes are sensitive here).
- `run` skill / built-in browser preview to check the panel after UI changes.

### Plugins installed on the original account (install the same on a new account)
`superpowers`, `anthropic-skills` (pdf, docx, xlsx, pptx, …), `searchfit-seo`, `seo-audit`, `seo-writers`, `marketing`, `social-media-skills`, `reverse-engineering`, plus user skills `find-skills` and `framer-motion`. Only superpowers, anthropic-skills and the browser tools matter for this project.

### Machine-local things that do not travel with git
- Claude memory: `~/.claude/projects/<project-path>/memory/` (its facts are copied into this file).
- `.env`, `.env.nuxt-check`, `apps/api-laravel/.env`, Docker volumes (dev data), `recordings/`, Maildoso CSVs, Kokoro model files.

---

## 9. Session history (what the user asked, by date)

- **2026-11-19 → 21:** audit Maildoso (300 mailboxes) in Chrome; report what a Maildoso/Mailkoo-like SaaS needs; short PDF starter report.
- **2026-11-27 → 12-10:** built M1–M7; HandOver.md + GitHub; Maildoso import; automatic domain setup; walkthrough recording with voiceover (simplified, then Kokoro voice); supervisor voice note → Mailbox mode plan and build; Hostinger deploy attempt (cancelled); "what tech stack?", "move to MySQL?".
- **2026-12-11 → 16:** Laravel + Nuxt + MySQL migration plan; Nuxt panel wave 1; Laravel backend start; mail servers platform-only + SMTP settings card; Postfix/Dovecot VPS questions; multi-IP + mandatory SMTP settings; ran everything locally; committed and pushed (`4690dc3`).
- **2026-12-17:** created this `CLAUDE.md` tracker.
- **2026-12-22:** ran the project; reviewed the Maildoso build guide (Google Doc) and built the fixed sending IP pool with pause-on-listing; continued the Laravel port (mail servers module).
- **2026-12-21:** separate input fields per mailbox and an address format dropdown on the Create mailboxes page; Dashboard redesign and light theme; other pages matched to it, small-screen menu fixed, MailVolt brand and logo.
