# Deploying our own mail server

The image in [infra/mailserver](../../infra/mailserver) is Postfix + Dovecot + OpenDKIM, configured entirely from environment variables. It is the target of the panel's `dovecot_sql` provider. Mailboxes are rows in a small database that the panel writes and the mail server reads: PostgreSQL ([mailserver-schema.sql](mailserver-schema.sql), the default) or MySQL ([mailserver-schema.mysql.sql](mailserver-schema.mysql.sql)), chosen with `MAILDB_DRIVER` (see *Database engine* below).

The same image runs locally under the `mta` compose profile and is tested end to end there (see [M5_STATUS.md](../M5_STATUS.md)). This page covers what changes in production.

## What the server does, and refuses to do

| Port | Role | Rules |
|---|---|---|
| 25 | Inbound MX for our domains (replies, bounces, DMARC reports) | Accepts mail **only for our own domains**. Never relays. AUTH is not offered. STARTTLS is offered. |
| 587 | Authenticated submission (the panel's sending engine) | STARTTLS is **required** before AUTH. Unauthenticated mail is refused. A mailbox may only send **as its own address** (`reject_sender_login_mismatch`). |
| 993 / 143 | IMAP for bounce polling and seed checks | TLS required. |

- Outbound mail from authenticated users is DKIM-signed with the keys exported from the panel's vault.
- If OpenDKIM is unreachable, mail is **deferred (4xx), never sent unsigned** (`MILTER_DEFAULT_ACTION=tempfail`).
- Received headers are left intact; nothing hides the sending infrastructure.
- **Each mailbox's daily sending limit is enforced by the mail server itself** at submission (see *Daily sending limit per mailbox* below), so it also holds for outside tools such as Instantly and Smartlead that submit directly. The per-domain limit is still enforced only by the panel's own sending engine.
- Postfix adds connection rate limits and an AUTH rate limit against password guessing (20 AUTH commands a minute per client address).

## Quick start: one script on a fresh Ubuntu VPS

[`infra/mailserver/vps/setup.sh`](../../infra/mailserver/vps/setup.sh) does sections 2–4 below in one go, with a production [compose file](../../infra/mailserver/vps/docker-compose.yml) that uses host networking:

```bash
git clone <this repo> /opt/mailinfra && cd /opt/mailinfra
cp infra/mailserver/vps/env.example infra/mailserver/vps/.env    # MAIL_HOSTNAME, POSTMASTER_ADDRESS, SENDING_IPS
sudo bash infra/mailserver/vps/setup.sh
```

It installs Docker, the firewall (22, 25, 587, 993, 80), automatic security updates and certbot; checks the A record, reverse DNS of every IP and outbound port 25; gets the certificate with a renewal hook that restarts the mail server; starts the mailbox database (PostgreSQL, or MySQL when `.env` has `MAILDB_DRIVER=mysql`; bound to 127.0.0.1 or a private address only) with generated passwords and least-privilege roles; and starts the mail server. It is safe to run again. It has been syntax-checked but **not yet run on a real VPS**.

## Mandatory settings, and where they are

| Requirement | Where |
|---|---|
| `postmaster@` and `abuse@` for every domain and for the server's own hostname (RFC 5321, RFC 2142) | `POSTMASTER_ADDRESS` (required); per-domain overrides in `mail_aliases` |
| Forward-confirmed reverse DNS for every sending IP, matching the HELO name | Your VPS provider's panel; checked by `setup.sh` and by **Run check** for every IP |
| TLS: STARTTLS on 25, required on 587 and 993, TLS 1.2+, trusted certificate | Built in; Let's Encrypt via `setup.sh` |
| SPF covering every sending IP | Publish the TXT record the panel shows under Mail servers → Sending IPs at the provider's SPF include name |
| DKIM signing; never send unsigned | OpenDKIM, keys from the panel (section 5) |
| DMARC on every customer domain | Part of the DNS records the panel shows per domain |
| No open relay; AUTH only over TLS; senders can only send as themselves | Built in; verified by **Run check** |
| Bounces: undeliverable mail returns after 2 days; postmaster gets resource/software errors | Built in (`main.cf`) |
| Polite delivery: at most 10 parallel connections per destination, back-off on failures | Built in (`main.cf`) |
| Inbound sender checks: unknown sender domains refused on port 25 | Built in (`main.cf`) |

## Database engine: PostgreSQL or MySQL

The container setting `MAILDB_DRIVER` is `pgsql` (the default, as before) or `mysql`. It picks the Postfix lookup maps (`pgsql-*.cf` or `mysql-*.cf`), the Dovecot SQL driver and the client the daily-limit check uses. Any other value stops the container at start with a clear message. `DB_PORT` defaults to 5432 or 3306 to match.

| | PostgreSQL | MySQL 8.0.19+ / 8.4 |
|---|---|---|
| Schema | [mailserver-schema.sql](mailserver-schema.sql) | [mailserver-schema.mysql.sql](mailserver-schema.mysql.sql) |
| Users and grants | [roles.sql](roles.sql) | [roles.mysql.sql](roles.mysql.sql) |
| Panel's provider secret | `postgres://mailinfra_provisioner:…@host:5432/mailserver` | `mysql://mailinfra_provisioner:…@host:3306/mailserver` |
| Which panel can write it | Fastify API and Laravel API | Laravel API only |

Both hold the same tables and behave the same: same logins (`{BLF-CRYPT}` bcrypt hashes), same refusals, same fixed sending IP pool and pause, same daily limit. Two things differ:

- **Pool member per mailbox.** Inside a domain's pool a mailbox's IP comes from a stable hash of its local part: `hashtext()` in PostgreSQL, `CRC32()` in MySQL. Each is stable for ever on its own engine, but the two can pick a different member. So if a mail database is ever copied from one engine to the other, some mailboxes of domains with **more than one** IP change to another IP of the same pool, once, at that moment. Domains with one IP are not affected. Plan such a move like an owner "Change IPs" step.
- **Text comparison.** The MySQL tables use the `utf8mb4_bin` collation so that addresses compare exactly, as in PostgreSQL. The panel always writes lower-case addresses.

The MySQL path is checked end to end on a dev machine by `node infra/mailserver/check-mysql.mjs` (a second container, compose profile `mta-mysql`, ports 22525/22587/22143/22993, its own scratch database `mailserver_dev_mysql`); the PostgreSQL path by `apps/api/test/mta.test.ts`.

## Daily sending limit per mailbox

Mailboxes are handed to outside sending tools, which submit through port 587 directly. The limit therefore sits in the mail server, not only in the panel.

- `mail_users.daily_limit` holds the mailbox's limit (written by the panel's `dovecot_sql` adapter). `mail_send_counters` holds what the server accepted per mailbox and UTC day.
- Postfix asks a small policy service (`daily-limit-policy`, a shell script in the image, run by Postfix `spawn` as the unprivileged user `policyd`) **once per message, at the end of DATA on the submission port**. At that point the authenticated mailbox and the number of accepted recipients are known and the message has arrived whole, so each message is counted exactly once and a message refused earlier (wrong sender, unknown recipient) is never counted.
- **Recipients are counted**, not messages: a message to 3 recipients uses 3 of the day's allowance. The check and the increment are one SQL statement, so two messages arriving together cannot both take the last place.
- Under the limit the message is accepted as before. Over it the answer is `450 4.7.1 Daily sending limit reached for this mailbox (N a day), try again tomorrow`: a temporary error, so the sending tool keeps the message and retries. A message that would go over the limit is refused whole and adds nothing to the count. The day changes at 00:00 UTC, like the panel's own counters.
- **Nothing is moved**: mail over the limit is not sent from another mailbox or another IP.

| `daily_limit` | Behaviour |
|---|---|
| a number | at most that many recipients per UTC day |
| `0` | the mailbox may not send (`450 4.7.1 Sending is turned off for this mailbox`). The panel treats 0 the same way: nothing is sent. |
| `NULL` | the panel has not written a limit: mail is **counted but not limited**. Rows created before this feature are in this state until the panel writes their limit. The panel's own column is never NULL. |

Not limited and not counted:
- a message whose only recipient is `postmaster@…` or `abuse@…` (a report to a role address always passes; in a message with several recipients every recipient counts);
- bounces and other mail the server generates itself, and all inbound mail on port 25 (the check is on the submission port only).

**If the check cannot be made, mail is deferred, not let through.** When the database cannot be reached the answer is `451 4.3.0 Sending limit check is temporarily unavailable`, and when the policy service itself cannot answer Postfix answers `451 4.3.5` (`smtpd_policy_service_default_action`). Sending tools retry both. This is deliberate: a database outage must not turn into unlimited sending.

Things to know:
- The count is taken when the message is accepted at submission. If a later step still refuses that message (for example OpenDKIM is down and the mail is deferred), it has already been counted. The error is on the safe side.
- The mail server's database user (`mail_reader`) may insert and update `mail_send_counters` and nothing else; everything else stays read-only for it.
- Old counter rows are never read again. Delete them when you like, as the database admin: `DELETE FROM mail_send_counters WHERE day < CURRENT_DATE - 90` (MySQL: `WHERE day < UTC_DATE() - INTERVAL 90 DAY`).
- To see today's counts: `SELECT email, sent FROM mail_send_counters WHERE day = (now() AT TIME ZONE 'UTC')::date ORDER BY sent DESC` (MySQL: `WHERE day = UTC_DATE()`).

The panel reads these counters for its sending volume views (per mailbox up to 90 days back, and the table of all mailboxes for 7, 14 or 30 days), one query per mail server. If you delete rows younger than 90 days, those days show as zero. When the database cannot be reached the panel says so and shows no numbers.

## Forwarding a mailbox to another address

A mailbox can forward a copy of every incoming message to one other address. The mailbox always keeps its own copy. No mail server setting is needed: Postfix already reads `mail_aliases` (`virtual_alias_maps`, `conf/pgsql-aliases.cf` or `conf/mysql-aliases.cf`; both engines use the same query and behave the same).

- The panel writes one row per forwarding mailbox: `source = alice@example.com`, `destination = 'alice@example.com, archive@other.example'`, `active = true`. The mailbox's own address comes first, which is what keeps its own copy.
- Turning forwarding off sets `active = false`. The row stays, because the panel's database role has no `DELETE`.
- An **active** row for a mailbox whose destination does not contain the mailbox's own address is treated as written by hand. The panel refuses to change it and says so. Set it to `active = false` yourself if the panel should manage that address.
- The panel does not allow chains (forwarding to a mailbox that itself forwards) and accepts one address only.
- Forwarded copies are not counted against the daily sending limit. The limit counts mail a mailbox submits on port 587, not mail the server passes on.
- To see every forwarding rule: `SELECT source, destination FROM mail_aliases WHERE active ORDER BY source`.

**SPF and forwarding to an outside address.** The copy is sent on with the original sender unchanged (the envelope sender is not rewritten; there is no SRS). The receiving side therefore checks SPF against the original sender's domain, and this server's IP is not in that domain's SPF record, so **SPF alone will not pass**. What still passes is the original sender's **DKIM** signature, because the message is forwarded unmodified, and DMARC passes through DKIM. In practice:

- mail from senders who sign with DKIM (nearly all large providers) arrives as usual;
- mail from a sender with SPF only and a strict DMARC policy can be refused or filed as spam by the outside provider. That is a limit of plain forwarding, not a fault of this server;
- a refused copy bounces to the original sender, like any undeliverable mail (2 day lifetime);
- forwarding to another mailbox on this same server is delivered locally and is not affected.

Forwarding spam onward hurts the reputation of this server's IPs with the outside provider. Use forwarding for a few monitored mailboxes, not as a way to move all mail elsewhere.

## Several sending IPs

Each domain sends from a **small fixed pool of IPs** (1 to 4; the default is 1, which is one fixed IP per domain). The panel binds a domain to the active IPs with the fewest domains when its first mailbox is created, and the pool then stays. Inside the pool **every mailbox always leaves through the same IP** (a stable hash of its address), so each mailbox keeps one IP and one HELO name.

Set the pool size per mail server in the panel: Mail servers → your server → **Sending IPs → IPs per new domain**. It applies to domains that get their IPs from then on. Use IPs on hosts that allow this kind of mail, each with its own PTR, all published in one SPF record under a domain you own openly.

1. Add the IP to the host's network interface (netplan; your VPS provider documents how) and set its PTR to its own hostname, for example `mail2.example.com`, with an A record back to the IP.
2. In the panel: Mail servers → your server → **Sending IPs → Add IP** (IP, a short name such as `ip2`, the PTR hostname).
3. Copy the `SENDING_IPS=...` line the panel shows into `infra/mailserver/vps/.env` and rerun `setup.sh` (or restart the mail server). Each IP becomes a Postfix transport with its own source address and HELO name.
4. Publish the SPF record the panel shows, so every domain's `include:` covers all IPs.
5. **Run check**: it now checks the reverse DNS of every IP.

**A blocklisted IP is paused.** The panel checks every named IP against the blocklists; a new listing pauses that IP on the mail server (`REPUTATION_AUTO_PAUSE`, on by default) and shows it on the owner's Dashboard. While an IP is paused, the mailboxes on it get `450 4.7.1 The sending IP of this mailbox is paused` at submission, so the sending tool keeps the mail and retries. The other mailboxes of the domain keep sending through their own IP. Resuming is a manual owner step and is refused while the IP is still listed.

What it deliberately does **not** do:
- **No per-message rotation**, and nothing changes a domain's pool automatically. Spreading one sender thinly over many IPs, or moving a listed sender to a clean IP, is how spam filters get evaded; receivers treat it as such. The pool is capped at 4.
- **No re-routing and no spare IPs.** Mail of a paused IP is not sent through the other IPs of the pool, and no fresh IP is swapped in.
- **Stop new domains** on an IP only stops new bindings; its domains keep sending through it.
- **Changing a domain's IPs** is owner-only, needs a reason (kept in the activity log), and is refused while the domain itself is on a blocklist. A paused IP cannot be added to a pool. A change reaches new sender/recipient pairs at once and repeated ones within about two minutes (Postfix caches the last routing result per pair).

Existing installations: rerun `docs/mailserver/mailserver-schema.sql` and the grants in `roles.sql` on the mail-server database (both are safe to run again; the grants now include `mail_transport_state`), then set `POSTMASTER_ADDRESS` and restart the container. It refuses to start without it.

### Upgrading an existing installation to the daily sending limit

Do these in this order. The new image asks the limit check for every submitted message, so the table and the grant must exist **before** the new container starts; otherwise every submission is deferred with `451` until they do (nothing is lost, but nothing is accepted either).

1. Rerun `docs/mailserver/mailserver-schema.sql` as the database admin. It is safe to run again; it adds `mail_users.daily_limit` and the table `mail_send_counters`.
2. Run the new grants (the `CREATE ROLE` lines of `roles.sql` fail harmlessly when the roles exist; or run only these):
   ```sql
   GRANT SELECT ON mail_send_counters TO mail_reader, mailinfra_provisioner;
   GRANT INSERT, UPDATE ON mail_send_counters TO mail_reader;
   ```
   `setup.sh` does steps 1 and 2 when run again.
3. Rebuild and restart the mail server container.
4. Existing mailboxes have `daily_limit` NULL (counted, not limited) until the panel writes their limits.

## 1. Before you start (blockers from the audit, §4A)

- **A host where outbound port 25 is open.** Most clouds block it by default. Hetzner, OVH and similar unblock it on request; AWS needs a removal request.
- **Static IPv4 with PTR control.** One or two IPs are enough for the pilot; a /24 is only needed at scale.
- **A hostname** such as `mail1.example.com`: an A record pointing to the IP, and a PTR record from the IP back to that name (forward-confirmed reverse DNS).
- **A PostgreSQL or MySQL database** for the mail-server schema, reachable from the mail server and from the panel over a private network (WireGuard, VPC or an SSH tunnel). **Never expose it publicly.**

## 2. Database

```sql
CREATE DATABASE mailserver;
\c mailserver
\i docs/mailserver/mailserver-schema.sql
\i docs/mailserver/roles.sql      -- after replacing the passwords
```

MySQL instead (`MAILDB_DRIVER=mysql` on the mail server):

```sql
CREATE DATABASE mailserver;
USE mailserver;
SOURCE docs/mailserver/mailserver-schema.mysql.sql;
SOURCE docs/mailserver/roles.mysql.sql;      -- after replacing the passwords
```

- The mail server connects as `mail_reader`. It can only read, except for its own send counters (`mail_send_counters`: insert and update).
- The panel's provider secret is the `mailinfra_provisioner` URL (`postgres://…` or `mysql://…`), which can select, insert and update. It cannot delete, and it can only read the send counters.

## 3. TLS certificate

Use Let's Encrypt for the mail hostname, for example `certbot certonly --standalone -d mail1.example.com`, with port 80 open during issuance (or use a DNS-01 challenge). Mount the certificate read-only. After each renewal, restart the container so Postfix and Dovecot reload it. A certbot deploy hook can run `docker compose restart mailserver`.

The container **refuses to start without a certificate** unless `ALLOW_SELF_SIGNED=true`, which is for development only.

## 4. Run it

Example `docker-compose.yml` on the mail host:

```yaml
services:
  mailserver:
    image: mailinfra-mailserver:latest      # build: docker build -f infra/mailserver/Dockerfile -t mailinfra-mailserver .
    restart: unless-stopped
    hostname: mail1.example.com
    environment:
      MAIL_HOSTNAME: mail1.example.com       # must equal the PTR of the sending IP
      MAILDB_DRIVER: pgsql                   # or mysql (see Database engine)
      DB_HOST: 10.0.0.5                      # private address of the mail-server database
      DB_NAME: mailserver
      DB_USER: mail_reader
      DB_PASSWORD: ${MAIL_READER_PASSWORD}
      TLS_CERT: /etc/letsencrypt/live/mail1.example.com/fullchain.pem
      TLS_KEY: /etc/letsencrypt/live/mail1.example.com/privkey.pem
      POSTMASTER_ADDRESS: postmaster@example.com   # required: postmaster@/abuse@ of every domain go here
      SENDING_IPS: ""                          # optional: "ip1:203.0.113.10:mail1.example.com ip2:..." (see Several sending IPs)
      # RELAYHOST is left empty in production: deliver directly.
    ports: ["25:25", "587:587", "993:993"]
    volumes:
      - /etc/letsencrypt:/etc/letsencrypt:ro
      - /srv/mailserver/dkim:/dkim:ro
      - /srv/mailserver/vmail:/var/vmail     # back this up
```

Open ports 25, 587 and 993 in the firewall. Keep 143 and the database port closed.

## 5. DKIM keys

1. In the panel, generate a key per domain (domain drawer → **DKIM keys**) and publish the TXT record. Use **DNS automation** for Cloudflare domains, or add it by hand.
2. Export the private keys to the mail host:

   ```
   npm run dkim:export -w apps/api -- --out /srv/mailserver/dkim
   ```

   This needs the panel database and `CREDENTIAL_KEYS`. Run it on the panel host and copy the output over SSH, or run it on the mail host if that host is trusted with the vault keys. The files are written with mode 600; keep them that way.
3. The container notices changes in `/dkim` within about 5 seconds and reloads OpenDKIM in place, with no window where mail is refused. Several exports can live in subdirectories of `/dkim`; they are merged.

## 6. Verify before any real send

```
npm run mta:check -w apps/api -- --host mail1.example.com --ip 203.0.113.10
```

Then in the panel:
1. Add a **Self-hosted Postfix + Dovecot** provider:
   - SMTP: `mail1.example.com:587` with STARTTLS;
   - IMAP: `:993`;
   - server hostname: `mail1.example.com`;
   - auth timeout: 30000 ms (see the operational notes);
   - expected MX, SPF include and DKIM selector for your domains.
2. Set the provider secret to the provisioner URL.
3. Add the sending IP on the **Reputation** page, linked to this provider, with the expected PTR.
4. Press **Health check** (database connection), then **Run check** (server check). It must say **ready**.

The check opens connections and walks the SMTP dialogue only up to `RCPT TO`. It never sends a message.

| Check | Must be |
|---|---|
| Not an open relay | **pass**: unauthenticated mail to a foreign domain is refused |
| Unauthenticated submission refused | pass |
| AUTH only after TLS (25 and 587) | pass |
| TLS certificate on 587 | pass (trusted, covers the hostname) |
| Reverse DNS | pass (PTR = hostname and forward-confirmed) |

## 7. Then, and only then

1. Point a few pilot domains at this provider. Their MX, SPF and DKIM come from the provider's expected-DNS settings.
2. Provision a small cohort.
3. Run the placement tests from the [M3 run-book](../M3_STATUS.md), comparing against the Maildoso cohort.
4. Warm up slowly with the panel's per-mailbox and per-domain limits.
5. Scale only after the pilot's go/no-go report says **Go**.

## Backups (Backblaze B2)

`infra/mailserver/vps/backup.sh` backs up the mail host once a day: every mailbox's mail (`/srv/mailserver/vmail`) and a dump of the mailbox database. [restic](https://restic.net) encrypts everything on the server before upload and stores it in a Backblaze B2 bucket through B2's S3-compatible API (the way restic recommends for B2). After the first run only new and changed files are uploaded.

**Set it up (once):**

1. In Backblaze B2 create a **private** bucket. Set its lifecycle rule to **Keep only the last version of the file**, or data that restic removes stays in the bucket (and on the bill) as hidden versions.
2. Create an **application key** limited to that bucket, with read and write access. Note the keyID and the applicationKey (shown once).
3. Fill in `BACKUP_BUCKET`, `BACKUP_S3_ENDPOINT` (shown on the bucket, such as `s3.eu-central-003.backblazeb2.com`), `BACKUP_KEY_ID` and `BACKUP_APP_KEY` in `infra/mailserver/vps/.env`. Leave `BACKUP_PASSWORD` empty.
4. Run `sudo bash infra/mailserver/vps/setup.sh` again. It installs restic, generates `BACKUP_PASSWORD`, connects to the bucket and installs the daily run (02:30 UTC, `/etc/cron.d/mailvolt-mail-backup`, log in `/var/log/mailvolt-mail-backup.log`).
5. **Copy `BACKUP_PASSWORD` to a password manager.** It is the encryption key. It is not in the backup, so if the server is lost and the password with it, nobody can read the backup.
6. Run `sudo infra/mailserver/vps/backup.sh` once and then `--check`. Do a test restore (below) before campaigns start: a backup nobody has restored is not yet a backup.

| Command | What it does |
|---|---|
| `backup.sh` | Back up now, then remove snapshots older than `BACKUP_KEEP_DAYS` (default 14 days) |
| `backup.sh --list` | Show the snapshots in the bucket |
| `backup.sh --check` | Verify the repository; fails when the newest snapshot is older than 36 hours |
| `backup.sh --restore latest /srv/restore` | Copy a snapshot into a new, empty directory. It never writes over live mail |

- A run stops without uploading when the database dump is incomplete. If `BACKUP_ALERT_WEBHOOK_URL` is set, a failed nightly run sends one JSON POST there (`event: mail_backup.failed`). Without it a failure is only in the log, so look at the log or run `--check`.
- **Not in the backup, on purpose:** DKIM private keys (export them again from the panel with `dkim:export`), the TLS certificate (certbot issues a new one) and `.env`.
- The panel has its own database backup (`deploy/backup.sh`, see `docs/DEPLOY_PANEL.md`). It writes to the panel server only and is not sent to Backblaze by this script.

**Bringing back a lost mail server:**

1. New VPS, same hostnames and reverse DNS, the repository, and a `.env` with the same `BACKUP_*` values (including the saved `BACKUP_PASSWORD`). Run `setup.sh`.
2. `backup.sh --restore latest /srv/restore`
3. Stop the mail server, copy the mail back and load the database:
   ```
   C="docker compose -f infra/mailserver/vps/docker-compose.yml --env-file infra/mailserver/vps/.env --profile pgsql"
   $C stop mailserver
   cp -a /srv/restore/srv/mailserver/vmail/. /srv/mailserver/vmail/ && chown -R 5000:5000 /srv/mailserver/vmail
   $C exec -T maildb psql -q -v ON_ERROR_STOP=1 -U maildb_admin -d mailserver < /srv/restore/srv/mailserver/backup/maildb.sql
   ```
   With `MAILDB_DRIVER=mysql`: `--profile mysql`, and load with `$C exec -T -e MYSQL_PWD=<MAILDB_PASSWORD> maildb-mysql mysql -uroot mailserver < …/maildb.sql`.
4. Run `setup.sh` once more (on PostgreSQL the dump recreates the tables, so the roles' permissions must be granted again; this also starts the mail server).
5. Export the DKIM keys from the panel again, update the mail server's secret in the panel if the database password changed, then run the panel's Health check and server check.

`bash infra/mailserver/check-backup.sh` runs the script on a development machine against a local S3 stand-in (33 checks). It does not talk to Backblaze.

## Operational notes

- **Dovecot slows logins after failed passwords.** The delay applies per client IP and reaches about 15 seconds. The panel's sending engine connects from one IP, so a single mailbox with a wrong stored password slows logins for all of them. The sending engine's auth timeout must stay above about 20 seconds, and the cause should be fixed rather than retried.
- **Inbound spam filtering is not included.** These mailboxes mostly receive replies and bounces. If they become reachable by the public, add rspamd before relying on them.
- **The AUTH rate limit is per client address** (20 a minute). A sending tool that opens a new connection per message from one address can reach it; it gets `450 4.7.1 too many AUTH commands` and retries. Running `mta.test.ts` twice within a minute fails for the same reason.
- **No IP rotation.** Each domain sends from the one IP it is bound to (see *Several sending IPs*). Moving domains between IPs is a manual, audited owner action, never a way around blocklists or limits.
- **Logs** go to the container's stdout (`docker logs mailserver`): Postfix delivery status, OpenDKIM signing and Dovecot logins.
