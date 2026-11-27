# Deploying the control panel

The panel (API, worker, Postgres, Redis) runs on one host behind Caddy, which gets Let's Encrypt certificates automatically. The mail server runs on its own host: see [mailserver/DEPLOY.md](mailserver/DEPLOY.md).

## Two hostnames, on purpose

| Host | Who uses it | What answers |
|---|---|---|
| `PANEL_HOST` (e.g. `panel.example.com`) | Operators | The panel and internal API, **only from `PANEL_ALLOWED_IPS`** (office or VPN ranges). Everyone else gets 403. |
| `PUBLIC_HOST` (e.g. `u.example.com`) | Recipients, through the unsubscribe link in every message | Only `/u/*` (unsubscribe page and RFC 8058 one-click) and `/health/live`. Everything else, including the admin API, is a plain 404. |

These rules are in [deploy/Caddyfile](../deploy/Caddyfile) and were verified locally (see [M6_STATUS.md](M6_STATUS.md)).

## Steps

1. **DNS:** point A records for both hostnames at the server, and open ports 80 and 443.
2. **Configuration:**

   ```powershell
   Copy-Item deploy/.env.production.example deploy/.env.production
   ```

   Fill in the hostnames, `PANEL_ALLOWED_IPS`, `POSTGRES_PASSWORD`, `CREDENTIAL_KEYS` (from `npm run keys:generate -w apps/api`), `CREDENTIAL_ACTIVE_KEY` and `UNSUBSCRIBE_SECRET`. The file is gitignored. **Back up `CREDENTIAL_KEYS` separately: without it, the stored mailbox passwords cannot be decrypted.**
3. **Start:**

   ```
   docker compose -f deploy/docker-compose.prod.yml --env-file deploy/.env.production up -d --build
   ```

   - The API applies database migrations on start.
   - Production mode refuses to start with a non-https `PUBLIC_BASE_URL`, with insecure cookies, or with invalid-certificate probing enabled.
4. **First admin.** The password is read from the environment so it never appears in the shell history:

   ```
   docker compose -f deploy/docker-compose.prod.yml --env-file deploy/.env.production exec -e ADMIN_PASSWORD api node apps/api/dist/cli/create-admin.js --email you@company.com --name "Your Name"
   ```

5. **Open `https://PANEL_HOST/golive`.** The checklist shows what still blocks the pilot. It probes `https://PUBLIC_HOST/health/live`, and warns if the admin API answers on the public host.

## Operations

- **Backups:**
  - the `pgdata` volume, for example with `pg_dump` from the `postgres` service;
  - `CREDENTIAL_KEYS`, kept apart from the database backups.
- **Upgrades:** `git pull`, then the same `up -d --build`. Migrations run automatically and are transactional.
- **Scaling the worker:** `docker compose … up -d --scale worker=3`. Jobs are idempotent and claimed atomically.
- **Other CLIs inside the image:**
  - `node apps/api/dist/cli/mta-check.js`
  - `node apps/api/dist/cli/export-opendkim.js`
  - `node apps/api/dist/cli/rotate-credentials.js`
