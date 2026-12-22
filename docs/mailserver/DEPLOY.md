# Deploying our own mail server

The image in [infra/mailserver](../../infra/mailserver) is Postfix + Dovecot + OpenDKIM, configured entirely from environment variables. It is the target of the panel's `dovecot_sql` provider. Mailboxes are rows in a Postgres database ([mailserver-schema.sql](mailserver-schema.sql)) that the panel writes and the mail server reads.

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
- Per-mailbox and per-domain sending quotas are enforced by the panel. Postfix adds connection rate limits and an AUTH rate limit against password guessing.

## Quick start: one script on a fresh Ubuntu VPS

[`infra/mailserver/vps/setup.sh`](../../infra/mailserver/vps/setup.sh) does sections 2–4 below in one go, with a production [compose file](../../infra/mailserver/vps/docker-compose.yml) that uses host networking:

```bash
git clone <this repo> /opt/mailinfra && cd /opt/mailinfra
cp infra/mailserver/vps/env.example infra/mailserver/vps/.env    # MAIL_HOSTNAME, POSTMASTER_ADDRESS, SENDING_IPS
sudo bash infra/mailserver/vps/setup.sh
```

It installs Docker, the firewall (22, 25, 587, 993, 80), automatic security updates and certbot; checks the A record, reverse DNS of every IP and outbound port 25; gets the certificate with a renewal hook that restarts the mail server; starts the mailbox database (bound to 127.0.0.1 or a private address only) with generated passwords and least-privilege roles; and starts the mail server. It is safe to run again. It has been syntax-checked but **not yet run on a real VPS**.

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

## 1. Before you start (blockers from the audit, §4A)

- **A host where outbound port 25 is open.** Most clouds block it by default. Hetzner, OVH and similar unblock it on request; AWS needs a removal request.
- **Static IPv4 with PTR control.** One or two IPs are enough for the pilot; a /24 is only needed at scale.
- **A hostname** such as `mail1.example.com`: an A record pointing to the IP, and a PTR record from the IP back to that name (forward-confirmed reverse DNS).
- **A Postgres database** for the mail-server schema, reachable from the mail server and from the panel over a private network (WireGuard, VPC or an SSH tunnel). **Never expose it publicly.**

## 2. Database

```sql
CREATE DATABASE mailserver;
\c mailserver
\i docs/mailserver/mailserver-schema.sql
\i docs/mailserver/roles.sql      -- after replacing the passwords
```

- The mail server connects as `mail_reader`, which has read-only access.
- The panel's provider secret is the `mailinfra_provisioner` URL, which can select, insert and update. It cannot delete.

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

## Operational notes

- **Dovecot slows logins after failed passwords.** The delay applies per client IP and reaches about 15 seconds. The panel's sending engine connects from one IP, so a single mailbox with a wrong stored password slows logins for all of them. The sending engine's auth timeout must stay above about 20 seconds, and the cause should be fixed rather than retried.
- **Inbound spam filtering is not included.** These mailboxes mostly receive replies and bounces. If they become reachable by the public, add rspamd before relying on them.
- **No IP rotation.** Each domain sends from the one IP it is bound to (see *Several sending IPs*). Moving domains between IPs is a manual, audited owner action, never a way around blocklists or limits.
- **Logs** go to the container's stdout (`docker logs mailserver`): Postfix delivery status, OpenDKIM signing and Dovecot logins.
