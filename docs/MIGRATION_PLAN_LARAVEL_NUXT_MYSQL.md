# Migration plan: Fastify + React + PostgreSQL → Laravel + Nuxt + MySQL

_Written 2026-12-11 · status: **proposal, not started** · branch at time of writing: `mvp1/mailbox-mode`_

This plan describes how to move MailInfra to a Laravel API, a Nuxt frontend and MySQL, what it costs, and where it can go wrong. Nothing in it has been started. **Ask before beginning.** It competes with the phase-1 pilot (`docs/PHASE1_SIMPLE_PLAN.md`) for the same developer time.

---

## 1. Summary

| | Today | After |
|---|---|---|
| API | Fastify 5 + TypeScript, `apps/api` (~8,500 lines, 128 routes) | Laravel 12 (PHP 8.3+), `apps/api-laravel` |
| Frontend | React 18 + Vite SPA, `apps/web` (~3,300 lines, 15 pages) | Nuxt in SPA mode (`ssr: false`), `apps/web-nuxt` |
| Database | PostgreSQL 16, raw SQL, 8 migrations, 51 tables | MySQL 8.0+ (InnoDB, `utf8mb4`), Laravel migrations |
| Queue | BullMQ on Redis, 6 schedulers | Laravel Queues on Redis + Horizon + Scheduler |
| Mail server | Postfix + Dovecot + OpenDKIM, user tables in Postgres | Same software, user tables in MySQL |
| Tests | 131 vitest tests | Pest (PHP) |

**Effort (one developer, full-time):**

- **Mailbox mode only** (`PRODUCT_MODE=mailboxes`, the phase-1 scope): **about 5–6 weeks** (about 25 backend days in section 5, plus import, testing and cutover; the Nuxt pages run in parallel).
- **Full parity** (campaigns, pilot, placement, reputation, warm-up, tool push, DNS connect): **about 6–7 more weeks on top of that, so 11–13 weeks in total**.

This is longer than my first rough estimate in chat (3–6 weeks). A closer look found the Postgres-specific SQL, the mail and DNS libraries, and the encryption compatibility work below, and all of it adds time.

**Recommended approach:** port in two waves. Ship mailbox mode on the new stack first and cut over. Port the full-mode modules afterwards, only if the pilot gives a Go. Keep the URL paths and JSON shapes of the API unchanged, so the new frontend and the new API can each be swapped in independently.

---

## 2. Decisions to make before starting

| # | Decision | Recommendation |
|---|---|---|
| D1 | Why are we moving? (team skills, hosting, client requirement) | Write the reason down. It decides whether wave 2 ever happens. |
| D2 | Where will it run? | A VPS (Docker, as today). Laravel workers, Horizon and the mail server need long-running processes, and **shared hosting cannot run them**. |
| D3 | Keep the API contract identical? | **Yes.** Same paths, same JSON, same error shape. Then the React panel keeps working against Laravel during the move. |
| D4 | Mail server database: move to MySQL or leave on Postgres? | Move it (section 7). It is a separate database, so this can be done last or skipped. |
| D5 | Feature freeze on the old stack during the port? | **Yes**, apart from bug fixes. Otherwise every feature has to be built twice. |
| D6 | Admin passwords (scrypt) | Reset them after cutover with an artisan command (section 6.2). There are only a few internal admins. |

---

## 3. Target architecture

```
apps/
  api-laravel/          Laravel 12
    app/Http/Controllers/   one controller per route group (/api/domains, /api/mailboxes, …)
    app/Services/           ports of apps/api/src/services/*.ts
    app/Providers/Mail/     Maildoso, Manual, DovecotSql provider adapters (interface + registry)
    app/Support/            Vault, DnsHealth, SmtpProbe, Rdap, NsDetect, CSV tools, …
    app/Jobs/               one job per BullMQ job name
    app/Enums/              PHP backed enums replacing Postgres enum types
    database/migrations/    MySQL schema
    routes/api.php          same paths as today
  web-nuxt/             Nuxt, ssr:false, same pages as apps/web
infra/mailserver/       Postfix/Dovecot configs switched to MySQL
deploy/                 FrankenPHP (Caddy-based) or nginx + php-fpm, Horizon, scheduler, MySQL, Redis
```

**Runtime processes (production):**

| Process | Today | After |
|---|---|---|
| Web/API | `node dist/server.js` | FrankenPHP or php-fpm + nginx. FrankenPHP is built on Caddy, so it fits the existing `deploy/Caddyfile`. |
| Workers | `node dist/queue/worker.js` | `php artisan horizon` |
| Schedules | BullMQ `upsertJobScheduler` | `php artisan schedule:work` (or cron calling `schedule:run`) |
| Panel | static build served by Fastify | `nuxt generate` output served by Caddy/nginx |

---

## 4. Database: PostgreSQL → MySQL

### 4.1 Type mapping

| Postgres (count in code) | MySQL | Notes |
|---|---|---|
| `uuid` + `gen_random_uuid()` (142 / 18) | `CHAR(36)` + Laravel `HasUuids` | `Str::orderedUuid()` keeps index inserts in order. `BINARY(16)` is smaller but harder to debug, so not worth it at this size. |
| `timestamptz` (74) | `DATETIME(6)` storing UTC | Set `APP_TIMEZONE=UTC` and the connection `timezone=+00:00`. Do **not** use `TIMESTAMP` (year-2038 limit). |
| `jsonb` (15) | `JSON` | No GIN indexes needed. Check any `->>` queries and replace them with `JSON_EXTRACT` / Eloquent `where('col->key')`. |
| `text[]` (`expected_mx`, `dkim_selectors`, `spam_folders`, `ptr_actual`) | `JSON` with an `array` cast | Queries using `= ANY(col)` become `JSON_CONTAINS`. |
| `CREATE TYPE … AS ENUM` (about 20 types) | `VARCHAR(32)` + PHP backed enums | Avoid MySQL `ENUM`: adding a value later needs a table rebuild. |
| `CHECK (…)` | `CHECK (…)` | Enforced from MySQL 8.0.16. Keep them, and also validate in form requests. |
| `text` | `VARCHAR(n)` when indexed, `TEXT` otherwise | MySQL cannot index `TEXT` without a prefix length. Emails, domains and token hashes become `VARCHAR(255)`/`CHAR(64)`. |
| Partial indexes (`messages`, 3 of them) | See 4.3 | |

### 4.2 Query rewrites

There are 128 routes over about 40 service files, all written as raw SQL with Postgres syntax. Each query is rewritten, mostly into Eloquent or the query builder:

| Postgres | Laravel/MySQL |
|---|---|
| `INSERT … RETURNING *` (51) | `Model::create()` returns the row. For bulk inserts, insert then re-select by key. |
| `ON CONFLICT DO NOTHING / DO UPDATE` (22) | `insertOrIgnore()` / `upsert()`. **Careful:** `insertOrIgnore` hides *every* error, not only duplicates. Use it only where `ON CONFLICT DO NOTHING` was used deliberately, such as the Dovecot user insert that must never overwrite a password. |
| `= ANY($1)` (20) | `whereIn()` |
| `::int`, `::boolean`, `::text` casts (about 220) | Mostly removable. Eloquent `$casts` handle the PHP side. `COUNT(*)::int` becomes `COUNT(*)` with an int cast. |
| `ILIKE` (5) | `LIKE`. The default `utf8mb4_0900_ai_ci` collation is already case-insensitive. |
| `SELECT … FOR UPDATE` (5, domains and mailboxes) | `->lockForUpdate()` inside `DB::transaction()`. Same semantics on InnoDB. |
| `pg_advisory_lock` (migrator) | Not needed. `php artisan migrate --isolated` locks for you. |
| `now()` / `interval '…'` arithmetic | `now()` in PHP (Carbon) or `DATE_SUB(NOW(6), INTERVAL …)` |
| `DISTINCT ON`, window functions, CTEs | MySQL 8 supports CTEs and window functions. Rewrite any `DISTINCT ON` with `ROW_NUMBER()`. Check `services/analytics.ts` and `services/pilot.ts` first, because they hold the reporting queries. |

**Case-insensitive collation side effect:** unique keys on email and domain become case-insensitive. That is what we want for mail, but it means `Foo@x.com` and `foo@x.com` are now duplicates. The data import (section 9) must check for these before loading.

### 4.3 Partial indexes on `messages`

| Postgres | MySQL |
|---|---|
| `UNIQUE (campaign_id, recipient) WHERE campaign_id IS NOT NULL` | Plain `UNIQUE (campaign_id, recipient)`. MySQL allows many rows with a NULL in a unique key, so this behaves the same. |
| `UNIQUE (org_id, idempotency_key) WHERE idempotency_key IS NOT NULL` | Plain `UNIQUE (org_id, idempotency_key)`, for the same reason. |
| `INDEX (next_attempt_at) WHERE status IN ('queued','deferred')` | `INDEX (status, next_attempt_at)` |

---

## 5. Backend: module-by-module port

Wave 1 is what mailbox mode needs. Wave 2 is the rest of full mode.

| Area | Today (`apps/api/src`) | Laravel | Wave | Days |
|---|---|---|---|---|
| Config + env validation | `config.ts` (zod) | `config/mailinfra.php` + a boot-time validator | 1 | 1 |
| Auth: sessions, CSRF, API tokens, users | `auth/auth.ts`, `lib/passwords.ts` | Custom session guard + middleware (section 6.2) | 1 | 2 |
| Vault (encrypted credentials) | `lib/vault.ts` | `App\Support\Vault` (section 6.1) | 1 | 1 |
| Audit log | `services/audit.ts` | Service + model | 1 | 0.5 |
| Providers + registry (Maildoso, Manual, DovecotSql) | `providers/*`, `services/providers.ts` | `App\Providers\Mail\*` | 1 | 3 |
| Domains, DNS records, DNS checks | `services/domains.ts`, `dnsHealth.ts`, `nsDetect.ts`, `rdap.ts` | Services + `net_dns2` (section 8) | 1 | 3 |
| Domain setup (automatic) | `services/domainSetup.ts`, `dnsAutomation.ts`, `lib/dnsProviders/*`, `lib/cloudflare.ts` | Services + Laravel `Http` client | 1 | 3 |
| DKIM keys | `services/dkim.ts` | `openssl_pkey_new` | 1 | 1 |
| Mailboxes, provisioning batches/jobs | `services/mailboxes.ts`, `provisioning.ts`, `allocation.ts` | Services + `ProvisionMailbox` job | 1 | 4 |
| SMTP/IMAP tests | `lib/smtpProbe.ts`, `smtpClassify.ts`, `lib/imap.ts` | Socket-level SMTP client + `webklex/php-imap` (section 8) | 1 | 3 |
| CSV import/export, Maildoso-format tool files | `csv-parse`/`csv-stringify`, `services/toolExport.ts` | `league/csv` | 1 | 1.5 |
| Health, dashboard, capacity, system | small routes | Controllers | 1 | 1 |
| Sending engine, campaigns, messages, `/api/v1` | `services/sending.ts`, `lib/compose.ts`, `routes/sending.ts` | Symfony Mailer + jobs | 2 | 6 |
| Bounces, inbound, suppressions, unsubscribe | `bounceParser.ts`, `imapPoller.ts`, `inbound.ts`, `suppressions.ts`, `unsubscribe.ts` | Services + jobs | 2 | 4 |
| Pilot, placement tests, seed inboxes, analytics | `services/pilot.ts`, `placement.ts`, `analytics.ts` | Services + jobs | 2 | 5 |
| Reputation, sending IPs | `services/reputation.ts` | Services + jobs | 2 | 2 |
| Warm-up, go-live checklist | `services/warmup.ts`, `readiness.ts`, `routes/golive.ts` | Services + scheduled job | 2 | 2 |
| Domain Connect, DNS record manager, connect routes | `services/domainConnect.ts`, `routes/connect.ts` | Services | 2 | 3 |
| Tool push (Instantly / Smartlead) | `lib/sendingTools.ts`, tool routes | Services + job | 2 | 2 |
| CLI tools | `src/cli/*` | Artisan commands (`admin:create`, `keys:generate`, `keys:rotate`, `dkim:export`, `mta:check`, `domainconnect:setup`) | 1/2 | 2 |
| Dev SMTP sandbox | `cli/dev-smtp-sandbox.ts` | **Drop.** GreenMail in `docker-compose.yml` already covers it. | – | 0 |

### 5.1 Queues and schedules

| BullMQ today | Laravel |
|---|---|
| Provisioning queue with concurrency + rate per minute | `ProvisionMailbox` job with `RateLimited` middleware (`RateLimiter::for('provisioning', …)`) and the Horizon `maxProcesses` setting |
| `send-sweep` every 5 min | `$schedule->job(new SendSweep)->everyFiveMinutes()->withoutOverlapping()` |
| `bounce-sweep` every `BOUNCE_POLL_MINUTES` | `->cron()` built from config |
| `reputation-sweep`, `dns-sweep`, `warmup-sweep` | Scheduled jobs |
| Delayed re-checks (placement every 2 min) | `dispatch(...)->delay(now()->addMinutes(2))` |
| Per-mode worker gating (`PRODUCT_MODE`) | Register wave-2 schedules only when `config('mailinfra.product_mode') === 'full'` |

Every job must stay **idempotent**, as it is today. Laravel retries jobs the same way BullMQ does.

---

## 6. Compatibility traps (existing data must keep working)

### 6.1 Encrypted credentials (vault)

`lib/vault.ts` encrypts provider, DNS and tool credentials with **AES-256-GCM** (key, IV and tag stored per row). **Do not switch to Laravel's `Crypt`.** It uses a different cipher and format, and every stored secret would become unreadable. Instead, write `App\Support\Vault` with `openssl_encrypt(..., 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag)` and the same key from the environment. Before cutover, add a test that decrypts real rows copied from the old database.

### 6.2 Passwords and tokens

- **Admin passwords** use scrypt (N=32768, r=8, p=1) in a custom `scrypt$…` format. PHP has no built-in scrypt with these parameters. Options: (a) reset the few admin passwords after cutover with `php artisan admin:reset-password`, then store new ones with `password_hash()` (Argon2id). (b) Add a scrypt library only to verify old hashes, and rehash on first login. **Recommended: (a).**
- **Sessions and API tokens** are stored as SHA-256 hashes. `hash('sha256', $raw)` gives the same value, so existing API tokens keep working. Sessions can simply be cleared at cutover, which logs everyone out once.
- **Dovecot passwords** use `{BLF-CRYPT}$2y$…` (bcrypt). PHP's `password_hash(PASSWORD_BCRYPT, ['cost' => 12])` already produces `$2y$`, so this is compatible with no changes.

### 6.3 API contract

- Keep paths (`/api/...`, `/api/v1/...`, `/u/:token`, `/health/live`, `/health/ready`) and response JSON identical.
- Keep the error body shape from `lib/errors.ts`. Laravel's default validation error format is different, so override it in `bootstrap/app.php` (`withExceptions`).
- Keep the paging format from `lib/paging.ts`. Don't swap in Laravel's paginator JSON, which uses a different shape.
- The cookie name, the CSRF header and `SameSite` settings stay the same.

---

## 7. Mail server: Postgres → MySQL

The mail server reads `mail_domains` and `mail_users` from its own database (`docs/mailserver/mailserver-schema.sql`).

1. Install `postfix-mysql` and `dovecot-mysql` in `infra/mailserver/Dockerfile`.
2. `dovecot-sql.conf.ext`: `driver = mysql`. In `user_query`, replace `'*:storage=' || quota_mb || 'M'` with `CONCAT('*:storage=', quota_mb, 'M')`.
3. Rename `pgsql-*.cf` to `mysql-*.cf` (`hosts`, `user`, `password`, `dbname`, `query`) and change `main.cf` to `mysql:/etc/postfix/mysql-*.cf`.
4. Translate the schema and `roles.sql` (a `GRANT SELECT, INSERT, UPDATE` user in MySQL).
5. Re-run the 6 own-mail-server end-to-end tests (ported to Pest) with the `mta` profile.

This step is independent. Laravel can write to a Postgres mail database through a second connection, so this step can wait or be skipped.

---

## 8. Library replacements

| Node library | Use | PHP replacement | Risk |
|---|---|---|---|
| `pg` | Database | Eloquent / query builder | Low |
| `bullmq` + `ioredis` | Queues | Laravel Queues + Horizon + `phpredis` | Low |
| `fastify` (+ cookie, rate-limit, static) | HTTP | Laravel routing, middleware, `RateLimiter` | Low |
| `zod` | Validation | Form Requests | Low |
| `csv-parse` / `csv-stringify` | CSV | `league/csv` | Low |
| `bcryptjs` | Dovecot hashes | `password_hash` | Low |
| `nodemailer` | Sending, SMTP tests | Symfony Mailer (`EsmtpTransport`) | Medium: Laravel's mailer is built around one global transport, and we need one SMTP transport **per mailbox**. Build transports directly with Symfony Mailer. |
| `smtpProbe.ts` (raw SMTP conversation, response classification) | Probing | Own client on `stream_socket_client` + `stream_socket_enable_crypto` for STARTTLS | **High**: hand-written protocol code. Port the existing probe tests first and use them as the spec. |
| `imapflow` | Bounce polling, seed placement | `webklex/php-imap` (pure PHP, so it doesn't need `ext-imap`, which was removed from core in PHP 8.4) | **High**: different API for IDLE and special-use folders (`\Junk`). Test against GreenMail and a real Gmail/Outlook seed inbox. |
| `node:dns/promises` `Resolver` (asks several resolvers and compares answers) | DNS health | `pear/net_dns2`, which can query chosen nameservers. `dns_get_record()` **cannot**, because it only uses the system resolver. | Medium |
| `mailauth` (dev only) | DKIM/SPF checks in tests | `phpmailer/dkimvalidator` or test against GreenMail headers | Low |
| `crypto` (AES-GCM, scrypt, random) | Vault, tokens | `openssl_*`, `random_bytes` | See 6.1 / 6.2 |

---

## 9. Frontend: React → Nuxt

- Nuxt with `ssr: false` (it is an internal panel behind an IP allowlist, so server-side rendering adds nothing) and `nuxt generate` for static output.
- 15 pages map one to one: `Dashboard`, `Domains` (+ `domainDns`), `Dns`, `Mailboxes`, `Provisioning`, `Providers`, `Suppressions`, `Settings`, `Activity`, `Campaigns`, `Pilot`, `GoLive`, `Reputation`, `connect`, plus `accountCards`/`scaleCards`/`ui` components.
- The `PRODUCT_MODE=mailboxes` guided flow from commit `8f9e972` is ported in wave 1; the other pages in wave 2.
- Data fetching: `$fetch` with `credentials: 'include'` and the CSRF header in one composable (`useApi`).
- GSAP works unchanged in Vue (`onMounted` + `gsap.context`). Keep the animations from `anim.tsx`.
- Because the API contract does not change, the Nuxt panel can be built and tested against the **current** Fastify API before Laravel exists. Frontend and backend can therefore be worked on at the same time.

**Estimate:** wave 1 pages about 5 days, wave 2 pages about 6 days.

---

## 10. Data migration and cutover

`pgloader` only loads **into** Postgres, so it cannot be used here. Instead:

1. Write `php artisan mailinfra:import-from-pg`, which has a second `pgsql` connection to the old database. It copies table by table in foreign-key order, in chunks, converting UUIDs, arrays → JSON, `timestamptz` → UTC `DATETIME(6)`, and enums → strings.
2. Before inserting, it reports any duplicates that the case-insensitive collation would reject (section 4.2).
3. It checks row counts per table and a hash of selected columns afterwards.
4. Decrypt a sample of vault rows with the new `Vault` class. Stop if any fail.

**Cutover (planned 1–2 hour window):**

1. Stop the old worker (no new provisioning or sends). Keep the old API read-only.
2. `pg_dump` backup (`deploy/backup.sh`).
3. Run the import and its checks.
4. Start Laravel, Horizon and the scheduler. Point Caddy at the new panel and API.
5. Smoke test: log in (after the admin password reset), list domains and mailboxes, run an SMTP test, provision one test mailbox on the own mail server, export a tool CSV.
6. **Rollback:** point Caddy back at the old stack and restart the old worker. The old Postgres is untouched, so rollback is safe until the first new write on MySQL. After that, writes made on MySQL are lost on rollback. Decide the point of no return before starting.

---

## 11. Tests

- There are 131 vitest tests in 15 files. They are rewritten in Pest, file by file, as each module is ported. The port of a module is done only when its tests pass.
- Order: `unit`, `smtpProbe`, `adapters`, `provisioning`, `productMode`, `domainSetup`, `maildosoSync`, `api` (wave 1), then `sending`, `pilot`, `scale`, `importScale`, `golive`, `connect`, `mta` (wave 2).
- Tests use a real MySQL test database (`RefreshDatabase`), plus Redis and GreenMail from `docker-compose.yml`, the same way the current suite uses Postgres.

---

## 12. Timeline (one developer)

| Week | Work |
|---|---|
| 0 | Decisions D1–D6. Laravel and Nuxt skeletons. MySQL in `docker-compose.yml`. CI. |
| 1 | MySQL migrations for all 51 tables, enums, models. Config, vault, auth, audit. |
| 2 | Providers (Maildoso, Manual, DovecotSql). Domains and DNS health. |
| 3 | Domain setup, DNS provider adapters, DKIM. Wave-1 Nuxt pages start (in parallel, against the current API). |
| 4 | Mailboxes and provisioning jobs. SMTP/IMAP tests. |
| 5 | CSV and tool files, CLI commands, dashboard and health routes. Wave-1 tests green. |
| 6 | Import command, cutover rehearsal on a copy, side-by-side run, **cutover of mailbox mode**. |
| 7–13 | Wave 2: sending, bounces, pilot and placement, reputation, warm-up, Domain Connect, tool push, remaining pages and tests. Mail server to MySQL. Old stack removed. |

---

## 13. Risks

| Risk | Impact | Mitigation |
|---|---|---|
| The port stalls the pilot | Phase 1 is delayed by 5–6 weeks | Freeze features (D5). Do wave 2 only after a pilot Go. |
| SMTP probe / IMAP polling behave differently in PHP | Wrong mailbox health, missed bounces | Port the tests first. Run old and new side by side on the same mailboxes for a few days before cutover. |
| Vault incompatibility | All stored credentials unreadable | Section 6.1, plus a decrypt check on real rows before cutover. |
| Collation duplicates | Import fails on unique keys | Pre-check in the import command. |
| Long-running PHP workers leak memory | Workers die | Horizon `--max-jobs` / `--max-time`, and supervisor restarts. |
| Shared hosting chosen for production | Workers and mail server cannot run | D2: VPS only. |
| Behaviour drift on rarely used paths | Silent bugs after cutover | Contract tests: run the same HTTP requests against both APIs and compare JSON. |

---

## 14. Smaller alternatives (if the reason for moving allows)

| Option | Effort | When it fits |
|---|---|---|
| Keep Fastify, switch only to MySQL (`mysql2`, rewrite queries) | 2–3 weeks | The hosting or ops requirement is MySQL, but the team is fine with TypeScript. |
| Keep the API, rewrite only the panel in Nuxt | 1.5–2 weeks | The team prefers Vue for the UI. |
| Full move, wave 1 only, wave 2 later | about 5–6 weeks | The team must work in PHP and phase 1 is all that matters now. |
