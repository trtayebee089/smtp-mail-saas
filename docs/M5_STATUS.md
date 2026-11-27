# Milestone 5 status: our own mail server

_2026-11-27 · builds on M1–M4_

The plan stopped at M4. The supervisor chose **the own-mail-server kit** as M5, because the brief puts infrastructure before SaaS. The multi-tenant SaaS layer stays deferred until the pilot gives a Go verdict.

Until now the `dovecot_sql` adapter (M1) and the DKIM export (M4) had nothing real to talk to. M5 adds the server itself as code. It runs locally under Docker and is tested end to end, so deployment only needs a host with port 25 and PTR control.

## Implemented and tested

| Area | What works |
|---|---|
| **Mail server image** ([infra/mailserver](../infra/mailserver)) | Debian bookworm with Postfix 3.7, Dovecot 2.3 and OpenDKIM 2.11, configured entirely from the environment. Mailboxes are read from the mail-server Postgres schema the panel writes. Self-signed TLS only with `ALLOW_SELF_SIGNED=true`; the container otherwise refuses to start without a certificate. |
| Port 25 (MX) | Accepts mail for **our own domains only**, **never relays**, offers no AUTH, offers STARTTLS. HELO checks and connection rate limits. |
| Port 587 (submission) | STARTTLS **required** before AUTH (Dovecot SASL). Unauthenticated mail refused. A mailbox can send **only as its own address** (`reject_sender_login_mismatch`). AUTH rate limit against password guessing. |
| Delivery and IMAP | Postfix → Dovecot LMTP → Maildir, with per-mailbox quota from `quota_mb`. IMAP on 143/993 with TLS required. Inactive mailboxes and inactive domains cannot log in or receive mail. |
| **DKIM** | OpenDKIM signs authenticated outbound mail with keys from `npm run dkim:export`. The container watches `/dkim` and reloads keys **in place** (SIGUSR1) with no refusal window; several exports in subdirectories are merged. If OpenDKIM is down, mail is **deferred, never sent unsigned**. Inbound mail gets an `Authentication-Results` header. |
| Dev wiring | `docker compose --profile mta`: ports 12525, 12587, 12143 and 12993, schema applied to `mailserver_dev`, and **all outbound relayed to GreenMail**, so nothing can leave the machine. |
| **Deployment check** ([lib/mtaCheck.ts](../apps/api/src/lib/mtaCheck.ts)) | Banner versus hostname, STARTTLS and certificate trust/hostname, **open-relay test**, AUTH-before-TLS on 25 and 587, unauthenticated submission refused, IMAP TLS, and PTR/forward-confirmed DNS of the linked sending IP. It walks the SMTP dialogue only up to `RCPT TO` and **never sends a message**. |
| Where to run the check | CLI: `npm run mta:check -w apps/api -- --host … --ip …`; it exits 1 when not ready. API: `POST /api/providers/:id/server-check` (admin). Targets come **only from the saved provider config**, so it can't be aimed at arbitrary hosts. The result is stored on the provider and audited. |
| Panel | Providers → *Self-hosted Postfix + Dovecot* has **Server hostname** and **Inbound MX port** fields, plus a **Mail server check** section with per-check pass/warning/fail and a ready/not-ready verdict. |
| Run-book | [docs/mailserver/DEPLOY.md](mailserver/DEPLOY.md) covers host requirements, the database and least-privilege roles ([roles.sql](mailserver/roles.sql)), TLS, an example compose file, DKIM export, verification, then the pilot cohort. |

### Tests: `npm test` runs 88 tests, all passing (7 new)

`test/mta.test.ts` runs against the **real container**. It is skipped when the container isn't running.

1. **Provisioning through the panel's real job runner** creates mailboxes in the mail-server database. They pass SMTP AUTH against real Dovecot and become **Active**. This closes the M1 open item: Dovecot accepts the adapter's `{BLF-CRYPT}$2y$12$` hashes.
2. A wrong password is refused, a deactivated mailbox is refused, and re-enabling it works.
3. Mail between two of our mailboxes goes submission → LMTP → IMAP and is read with the provisioned password. It carries our `Authentication-Results` header.
4. A mailbox sending as another address is refused with `553 … not owned by user`.
5. **DKIM:**
   - generate a key in the vault and export it;
   - the container reloads it;
   - outbound mail relayed to GreenMail carries a signature, and **mailauth verifies it as `pass`** against the published TXT record.
6. The deployment check against the container reports the expected results: not an open relay, TLS before AUTH, unauthenticated submission refused, PTR pass. It also correctly reports **not ready**, because of the self-signed certificate.
7. **Negative case:** against a deliberately broken server (open relay, no TLS, plaintext AUTH, no PTR), the check **fails** on each of those.

**Test-isolation fix:** the M1 adapter test dropped and recreated the mail tables in `mailserver_dev`, which is now served by a live dev server. It now uses its own `mailserver_test` database, created automatically, and refuses any database not named `*_test`.

### Manual verification (local browser)

- Added the dev container as a provider through the panel form, including the new hostname and MX-port fields, and stored the database URL secret.
- **Health check** reported "Connected to mail-server DB", and provisioning showed as enabled.
- **Run check** showed every check with its detail: open relay refused with `554 5.7.1 Relay access denied`, and the self-signed certificate flagged. The verdict was **not ready** because the dev certificate isn't trusted and no sending IP was linked.
- Tidied the narrow-card header, and the port-25 label now names the real port.
- **Cleanup:** I removed the demo provider afterwards.

### Problems found while building

- **OpenDKIM reload race.** Restarting OpenDKIM to load new keys left about a second in which Postfix answered `451` (correctly deferring, not sending unsigned). Fixed by reloading in place with SIGUSR1; the logs show `configuration reloaded` followed by `DKIM-Signature field added`.
- **Dovecot slows logins from one IP after failed passwords** (up to about 15s). The panel sends from a single IP, so one mailbox with a bad password slows logins for all of them. The run-book says to set the auth timeout for this provider to 30s and to fix bad credentials instead of retrying.

## Not verified / needs real access

| Item | Status |
|---|---|
| Direct delivery to Gmail, Outlook or Yahoo | Not possible locally: dev relays everything to GreenMail. Needs a host with port 25 open, a PTR record and a real certificate. Measure with the M3 placement tests. |
| Let's Encrypt certificate and renewal | Documented, not exercised. |
| Production database roles ([roles.sql](mailserver/roles.sql)) | Written. Dev uses the superuser for simplicity. |
| Inbound spam filtering | Not included (mailboxes mostly receive replies and bounces). Add rspamd before exposing them widely. |

## Recommended order from here

1. Get the host: port 25 open, 1–2 static IPs with PTR, and a hostname. Deploy using [DEPLOY.md](mailserver/DEPLOY.md), then run the check until it says **ready**.
2. Create the own-infra provider in the panel, provision a small cohort on a few pilot domains, and export DKIM.
3. Run the pilot: placement tests and go/no-go, own infrastructure against Maildoso ([M3_STATUS.md](M3_STATUS.md)).
4. Only after **Go**: scale with bulk allocation, then the multi-tenant SaaS layer.
