# Deploying the control panel

The panel (API, worker, Postgres, Redis) runs on one host behind Caddy, which gets Let's Encrypt certificates automatically. The mail server runs on its own host: see [mailserver/DEPLOY.md](mailserver/DEPLOY.md).

## Two hostnames, on purpose

| Host | Who uses it | What answers |
|---|---|---|
| `PANEL_HOST` (e.g. `panel.example.com`) | Operators | The panel and internal API, **only from `PANEL_ALLOWED_IPS`** (office or VPN ranges). Everyone else gets 403. |
| `PUBLIC_HOST` (e.g. `u.example.com`) | Recipients, through the unsubscribe link in every message | Only `/u/*` (unsubscribe page and RFC 8058 one-click) and `/health/live`. Everything else, including the admin API, is a plain 404. |

These rules are in [deploy/Caddyfile](../deploy/Caddyfile) and were verified locally (see [M6_STATUS.md](M6_STATUS.md)).

## Quick install (recommended)

On a fresh Linux server with Docker Engine and the Compose plugin, after pointing both A records at it:

```bash
git clone https://github.com/trtayebee089/smtp-mail-saas.git /opt/mailinfra && cd /opt/mailinfra
git checkout mvp1/milestone-1
sudo deploy/install.sh --panel-host panel.example.com --public-host u.example.com      --allow "203.0.113.0/24 198.51.100.7/32" --admin-email you@company.com
```

`install.sh` does the following, and changes nothing until every preflight check passes:
- **Preflight:** checks that Docker and Compose are reachable, that ports 80 and 443 are free, and that both hostnames resolve to this server.
- **Secrets:** writes `deploy/.env.production` (mode 600) with generated secrets: the Postgres password, the credential key and the unsubscribe secret. **An existing file is never overwritten.** A new `CREDENTIAL_KEYS` would make every stored mailbox password unreadable.
- **Start:** builds and starts the stack, then waits until Caddy serves HTTPS. It also checks that the admin API is hidden on the public host.
- **First admin:** creates it with the password typed at a hidden prompt.

Options:
- `--dry-run` runs the preflight and writes the env file only.
- `--skip-dns-check` skips the DNS part of the preflight.

Re-running it is safe and is also how you upgrade: `git pull`, then `sudo deploy/install.sh`. **Back up `CREDENTIAL_KEYS` off the server straight after the first run.**

The manual steps below do the same thing by hand.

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

- **Backups:** `deploy/backup.sh`. It writes a compressed `pg_dump` to `deploy/backups/` (gitignored), refuses an incomplete dump, and keeps the newest 14 (set with `KEEP=`; `BACKUP_DIR=` changes the folder). To run it daily, add it to cron:
  `15 3 * * * /opt/mailinfra/deploy/backup.sh >> /var/log/mailinfra-backup.log 2>&1`
  Copy the backups off the server. Keep `CREDENTIAL_KEYS` apart from them: a dump is useless without it, and it shouldn't sit next to one.
- **Restore:** `deploy/backup.sh --restore deploy/backups/<file>.sql.gz`. You type `RESTORE` to confirm. It takes a safety backup first, stops the app while it replaces the database, then starts it again.
- **Upgrades:** `git pull`, then the same `up -d --build`. Migrations run automatically and are transactional.
- **Scaling the worker:** `docker compose … up -d --scale worker=3`. Jobs are idempotent and claimed atomically.
- **Other CLIs inside the image:**
  - `node apps/api/dist/cli/mta-check.js`
  - `node apps/api/dist/cli/export-opendkim.js`
  - `node apps/api/dist/cli/rotate-credentials.js`
