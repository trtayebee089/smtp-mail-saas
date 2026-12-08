# MailInfra: internal email infrastructure & mailbox provisioning (MVP 1)

An internal control panel for provisioning, verifying and monitoring our sending mailboxes. The plan is in [docs/MVP1_PLAN.md](docs/MVP1_PLAN.md), the milestone status and blockers are in [docs/M1_STATUS.md](docs/M1_STATUS.md), and the source audit is [MAILDOSO_AUDIT.md](MAILDOSO_AUDIT.md).

```
apps/api   Fastify + TypeScript API, Postgres (SQL migrations), BullMQ/Redis workers
apps/web   Vite + React admin panel, GSAP animations, lazy-loaded pages (~95 KB gzip first load)
docs/      plan, status, mail-server schema for the self-hosted provider
```

## Product mode

Phase 1 is **Mailbox mode** (`PRODUCT_MODE=mailboxes`, the default in `.env.example` and `deploy/.env.production.example`). It runs the mailbox flow only:
1. add a domain;
2. set up its DNS;
3. create mailboxes;
4. hand them to Instantly or Smartlead.

In this mode, sending, warm-up, pilot, reputation and suppressions are hidden from the panel. Their API routes aren't registered and their worker jobs don't run. Nothing is deleted: `PRODUCT_MODE=full` brings everything back (the code default, so existing setups are unchanged).
- Why: [docs/PHASE1_SIMPLE_PLAN.md](docs/PHASE1_SIMPLE_PLAN.md).
- Tester's guide: [docs/HOW_TO_TEST.md](docs/HOW_TO_TEST.md).

## Run locally

Requires Node 20+ (tested on Node 24) and Docker.

```powershell
npm install
docker compose -p mailinfra up -d            # Postgres :54329, Redis :63799
Copy-Item .env.example .env
npm run keys:generate -w apps/api            # paste the output into CREDENTIAL_KEYS in .env
npm run migrate
npm run admin:create -w apps/api -- --email you@company.com --name "Your Name"
```

Then run each of these in its own terminal:

```powershell
npm run dev:api        # http://localhost:4100 (API, plus the built panel if apps/web/dist exists)
npm run dev:worker     # provisioning, SMTP-test and DNS workers (run 1..N for horizontal scale)
npm run dev:web        # http://localhost:5180 (panel with hot reload, proxies /api)
```

Run the tests with `npm test`. They use the `mailinfra_test` database and Redis DB 15, and never touch dev data.

### Local SMTP sandbox (development only)

`npm run sandbox:smtp -w apps/api` starts a STARTTLS SMTP server on `127.0.0.1:2587` using the accounts in `SANDBOX_USERS`. Set `SMTP_PROBE_ALLOW_INVALID_CERTS=true` in `.env` so the probe accepts its self-signed certificate. The API refuses to start with that flag when `NODE_ENV=production`. Use the sandbox to run the import → verify → test flow end to end without touching real infrastructure.

## How the pieces fit

- **Provider adapters** ([apps/api/src/providers](apps/api/src/providers)): `manual`, `maildoso` and `dovecot_sql` share one `ProviderAdapter` interface. Only [registry.ts](apps/api/src/providers/registry.ts) knows the concrete classes.
- **Provisioning** ([services/provisioning.ts](apps/api/src/services/provisioning.ts)): requests are validated and reserved atomically, with the domain row locked for the capacity check. Jobs run on a BullMQ queue with global concurrency and a rate limit. A job claims its DB row before running, so redelivery is harmless. The password is stored before the provider call, and adapters adopt an existing mailbox instead of creating a duplicate. A mailbox becomes **Active** only after SMTP AUTH and the required DNS checks pass.
- **SMTP probe** ([lib/smtpProbe.ts](apps/api/src/lib/smtpProbe.ts)): records connect, TLS, AUTH and optional message acceptance as separate results. It refuses to send credentials without TLS.
- **DNS health** ([lib/dnsHealth.ts](apps/api/src/lib/dnsHealth.ts)): read-only checks for MX, SPF, DKIM and DMARC across two resolvers, which also detects propagation. Each check returns the expected record, the detected record, the issues and a recommended manual fix. The readiness score is explainable. Nothing writes DNS.
- **Vault** ([lib/vault.ts](apps/api/src/lib/vault.ts)): AES-256-GCM with AAD bound to the row and versioned keys. Rotate with `npm run keys:rotate -w apps/api`.

## Internal API (for campaign tools)

Create a token under **Settings → API tokens** and send it as `Authorization: Bearer mi_…`. The token's role applies. Useful endpoints today:

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/mailboxes?status=active&domainId=…&page=1&pageSize=200` | Authorized, healthy mailboxes (no credentials) |
| GET | `/api/mailboxes/export.csv` | Inventory export (no credentials) |
| POST | `/api/mailboxes/:id/test` | Connect + TLS + AUTH test |
| POST | `/api/suppressions/check` `{ "emails": [...] }` | Pre-validate a recipient list against suppressions |
| POST | `/api/provisioning/batches` | Create mailboxes on a domain via its provider |
| GET | `/api/provisioning/batches/:id` | Batch progress |
| GET | `/api/dashboard`, `/api/capacity` | Metrics from real records |
| GET | `/health/live`, `/health/ready` | Liveness / readiness (DB + Redis) |
| GET | `/api/v1/mailboxes/sendable` | Mailboxes authorised to send, with today's remaining capacity |
| GET | `/api/v1/limits?mailboxIds=a,b` | Per-mailbox and per-domain daily usage and limits (UTC) |
| POST | `/api/v1/recipients/validate` | Syntax, duplicate and suppression check for a list |
| POST | `/api/v1/campaigns` | Create a campaign (`consentConfirmed: true`, `consentBasis`, `physicalAddress`, `mailboxIds`, `recipients`, `start`) |
| GET | `/api/v1/campaigns/:id`, `/api/v1/campaigns/:id/messages` | Campaign status, rates and per-message results |
| POST | `/api/v1/campaigns/:id/start \| pause \| resume \| cancel` | Campaign control |
| POST | `/api/v1/send` | Test message, only to `AUTHORIZED_TEST_RECIPIENTS`, with an `idempotencyKey` |
| POST | `/api/v1/inbound/raw` | Ingest a raw DSN or ARF report |
| GET/POST | `/u/:token` | Public unsubscribe page and RFC 8058 one-click |

| GET/POST | `/api/pilot/seeds`, `/api/pilot/seeds/:id/check` | Seed inboxes (IMAP, read-only) |
| GET/POST | `/api/pilot/placement-tests`, `…/:id/check`, `…/:id/cancel` | Inbox-placement tests and results |
| GET | `/api/pilot/report`, `/api/pilot/report.md`, `/api/pilot/report.csv?level=mailbox\|domain` | Pilot report, go/no-go checks and scaling projection |

| GET | `/api/domains/:id/dns-plan` · POST `/api/domains/:id/dns-apply` · POST `/api/dns-changes/:id/rollback` | Cloudflare DNS plan / approved apply / rollback |
| GET/POST | `/api/domains/:id/dkim` | DKIM keys (public parts only; private keys via `npm run dkim:export` on the mail server) |
| GET | `/api/reputation` · POST `/api/reputation/check` | Blocklist, PTR and listing events |
| POST | `/api/provisioning/allocation/plan` · `/apply` | Spread real identities across domains with free capacity |
| POST | `/api/providers/:id/server-check` | Deployment check of our own mail server: open relay, TLS, AUTH, PTR (never sends) |
| GET | `/api/golive` | Go-live checklist for the pilot (live data; blocking / to improve / done) |
| GET/POST | `/api/warmup`, `/api/warmup/start`, `/api/warmup/stop` | Health-gated daily-limit ramp for new mailboxes |
| POST | `/api/providers/:id/sync` `{ dryRun, includeNotActive, verify }` | Import a provider's existing inventory (Maildoso); preview first, read-only at the provider |
| POST | `/api/mailboxes/import` with `dryRun: true` | Credentials CSV preview: column mapping and per-row results, nothing saved |
| GET | `/api/dns/overview` · POST `/api/dns/auto-link` | DNS host per domain (from nameservers); link domains to the API account holding their zone (read-only) |
| GET | `/api/domains/:id/dns/connect?refresh=true` | Connection routes for a domain: API, Domain Connect, copy-paste records |
| POST | `/api/domains/:id/dns/domain-connect` · `/api/domain-connect/complete` | Signed Domain Connect link; return verified against public DNS |
| GET/POST/PUT/DELETE | `/api/domains/:id/dns/records[/:recordId]` | Live zone records (A, AAAA, CNAME, MX, TXT), guarded, logged, can be rolled back |
| GET/POST | `/api/tool-accounts`, `/api/tool-push/preview`, `/api/tool-push`, `/api/tool-push/:id` | Send verified mailboxes to Instantly / Smartlead through their APIs (no passwords in files) |
| GET | `/api/mailboxes/export/instantly.csv`, `/api/mailboxes/export/smartlead.csv` | Instantly / Smartlead files in Maildoso's exact layout, password columns empty |
| POST | `/api/mailboxes/export/instantly.csv` · `smartlead.csv` `{ confirm: "INCLUDE PASSWORDS", ids?, providerId?, status? }` | Owner only: the same file ready to import, with passwords; `no-store`, rate-limited, audited (no values) |
| POST | `/api/domains` (`autoSetup` default true) · `/api/domains/:id/auto-setup` | Add a domain by name; the DNS host (NS), registrar (RDAP) and mail provider (MX match or the only one) are detected, and the records to add are returned |

Sending rules, failure handling and what is still unverified: [docs/M2_STATUS.md](docs/M2_STATUS.md). Pilot tooling and run-book: [docs/M3_STATUS.md](docs/M3_STATUS.md). DNS automation, DKIM, reputation and allocation: [docs/M4_STATUS.md](docs/M4_STATUS.md). Own mail server: [docs/M5_STATUS.md](docs/M5_STATUS.md). Pilot readiness and deployment: [docs/M6_STATUS.md](docs/M6_STATUS.md). Automatic DNS connection (auto-detect, Domain Connect), DNS record management and Instantly/Smartlead export: [docs/M7_STATUS.md](docs/M7_STATUS.md) and [docs/DNS_CONNECT.md](docs/DNS_CONNECT.md).

### Production

One image runs the API, the worker and the CLIs. Caddy adds HTTPS and splits the panel host (IP allowlist) from the public unsubscribe host (only `/u/*`). See [docs/DEPLOY_PANEL.md](docs/DEPLOY_PANEL.md). Before the pilot, open **Go-live checklist** in the panel: it lists what still blocks it, measured from live data.

### Own mail server (Milestone 5)

`docker compose -p mailinfra --profile mta up -d --build` starts our Postfix + Dovecot + OpenDKIM server ([infra/mailserver](infra/mailserver)) with MX on `127.0.0.1:12525`, submission on `:12587` and IMAP on `:12993`. In dev it uses a self-signed certificate, serves the `mailserver_dev` database, and relays **all** outbound mail to GreenMail, so nothing leaves the machine. Point a *Self-hosted Postfix + Dovecot* provider at it and use **Run check** on the Providers page, or `npm run mta:check -w apps/api -- --host <host>`. Production deployment: [docs/mailserver/DEPLOY.md](docs/mailserver/DEPLOY.md).

The GreenMail container in `docker-compose.yml` is a dev/test IMAP+SMTP server; the pilot integration tests use it and are skipped when it isn't running.
