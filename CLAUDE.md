# CLAUDE.md: project tracker for MailInfra (SMTP / mailbox SaaS)

> **Read this first, on any device and any Claude account.** Claude Code loads this file automatically when a session opens in this folder.
> It tracks: what we are doing right now, every feature, how to run it, the decisions and rules, the blockers, and the skills and tools used.
> **History of every change:** see the *Change log* in [HandOver.md](HandOver.md). Details: [README.md](README.md) and [docs/](docs/).

_Last updated: 2027-01-01 · active branch `mvp1/nuxt-panel` (`mvp1/milestone-1` is fast-forwarded to the same commit)_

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

**Also 2026-12-22 (`06db775`, pushed):** Laravel port, next module: **mail servers (providers)**. Ported: `GET /api/provider-kinds`, list/show/create/update/delete of `/api/providers`, the write-only secret (`PUT …/secret`, stored in the vault) and the health check, with the three adapters (`manual`, `maildoso`, `dovecot_sql`). Not ported yet from that area: inventory sync, the deployment check and the sending IP routes. The dev image now has `pdo_pgsql` (rebuild it once: `npm run dev:api-laravel`), and `artisan serve` runs with `--no-reload` so the repo-root `.env` settings reach the app.

**Latest (2026-12-22, `06db775`, pushed):** Laravel port, next module: **domains and DNS health**. Ported: list/show/create/update/delete of `/api/domains`, the health card (`GET …/health`), CSV import, the read-only DNS check for one domain (`POST …/dns-check`) and the queued check for many (`POST /api/domains/dns-check`, a Laravel job). DNS lookups go through `mikepultz/netdns2` (the new name of the plan's `pear/net_dns2`) so each configured resolver is asked on its own. Not ported yet from that area: the automatic setup after adding a domain (DNS host, registrar and mail server detection), the DNS automation routes (accounts, plan/apply, record manager, Domain Connect) and DKIM keys. Until then the Laravel API answers a new domain with `setup.error` saying automatic setup is not available, and a CSV import reports `autoSetup.ran = 0`.

**Latest (2026-12-23, `2403756`, pushed):** the rest of the code list was built in one pass.
- **Laravel port finished.** Every route of the Fastify API now exists in `apps/api-laravel`: mailboxes and provisioning (with the SMTP test, CSV import, bulk allocation, capacity and provider inventory sync), automatic domain setup, DNS automation (accounts, plan/apply/rollback, record manager, Domain Connect), DKIM keys, sending IPs, the deployment check, reputation, dashboard, activity log, tool export and push, go-live, warm-up, the sending API with bounces, suppressions and unsubscribe, and the pilot. Each module has its own route file in `routes/modules/` and schedule file in `routes/schedules/`. Artisan commands: `admin:create`, `keys:generate`, `keys:rotate`, `dkim:export`, `domainconnect:setup`, `mta:check`, `provisioning:recover`, `limits:sync`.
- **Laravel queues.** Background work runs on Laravel's database queue. `npm run dev:api-laravel` now also starts `worker-laravel` (queues `provisioning`, `mailbox-tests`, `send`, `bounce-poll`, `default`) and `scheduler-laravel`. New migration for `jobs`, `failed_jobs`, `cache`.
- **Mail server.** New setting `MAILDB_DRIVER` (`pgsql` default, or `mysql`), with MySQL maps, schema and roles. The server now enforces each mailbox's daily limit itself at submission (Postfix policy service, counts recipients, answers 450 over the limit, fails closed). Both APIs write the limit to the mail server when a mailbox is created, when its limit is edited and when warm-up changes it; `limits:sync` backfills existing mailboxes.
- **Alert for a paused sending IP.** New optional `ALERT_WEBHOOK_URL`: when an IP is paused automatically, one JSON POST goes to that URL (both APIs). Empty = off.
- **DNS plan.** It already never proposed more than `p=none` for DMARC; it now says so with a note until DKIM passes.
- **Nuxt panel complete.** Go-live, Reputation, Campaigns, Pilot and Suppressions are real pages. The Fastify API serves the Nuxt build (`apps/web-nuxt/.output/public`), the production image builds it, and **the React panel (`apps/web`) is removed** from the repo.
- **Unsubscribe test fixed** (it needed full mode set in the test itself).

**Latest (2026-12-23, `f0701f1`, pushed):** three mailbox features taken from what Maildoso offers, in both APIs and the panel.
- **IMAP sign-in test.** The mailbox Test (and the automatic test after creation) also signs in over IMAP. The result is shown in the drawer and stored (`imap_status`, `last_imap_test_at`, `last_imap_error`); a failed row gets a warning mark in the Mailboxes table. It is information only and never changes a mailbox's status. Port 993 and ports that remap it (such as 12993) are implicit TLS.
- **Daily volume.** A "Sent per day" chart (14 days) in the mailbox drawer and a new **Sending volume** page (`/volume`, mailboxes × days, 7/14/30). Numbers come from the mail server's own counter (`mail_send_counters`), so they exist only for mailboxes on our own mail server; others show "n/a", never zeros.
- **Forwarding.** One forwarding address per mailbox (`forward_to`), set by admins in the drawer or in bulk; the mailbox keeps its own copy. Written to the mail server's `mail_aliases`; a hand-written alias there is never changed. Mail forwarded to an outside address keeps the original sender (no sender rewriting), so SPF alone will not pass there; DKIM does.
- New routes: `GET /api/mailboxes/:id/volume`, `GET /api/volume`, `PUT /api/mailboxes/:id/forwarding`, `POST /api/mailboxes/forwarding`. Migrations: Fastify `012`, Laravel `2026_12_23_000010`.

**Hosting chosen (2026-12-25, nothing bought yet):** the panel goes on a **Hostinger KVM 1** VPS and the mail server on **Hetzner Cloud**. Why two hosts: Hostinger sells no extra IPs for a VPS and caps every VPS at 5 outgoing emails a minute, so it cannot be the mail server. Prices checked that day (before VAT): Hostinger KVM 1 $83.88 first year, then $155.88 a year; Hetzner CX23 about €5.49 a month plus €0.50 for its IPv4, each extra (floating) IPv4 €3.00 a month. Hetzner blocks ports 25 and 465 on new accounts; the unblock can be requested after one month and a paid first invoice, and is decided case by case. Still to confirm with Hetzner: that cold B2B email is acceptable under its spam clause, and reverse DNS on floating IPs.

**Hetzner prices checked on hetzner.com (2026-12-25, USD, incl. the server's IPv4, before VAT):** CX23 $7.09 and CX33 $10.59 a month, but the whole Cost-Optimized (CX/CAX) line was marked "not available" that day. Regular Performance: CPX12 (1 vCPU, 2 GB, 40 GB) $11.59, CPX22 (2 vCPU, 4 GB, 80 GB) $20.09, CPX32 (4 vCPU, 8 GB, 160 GB) $36.09. Floating IPv4 €3.00 ($3.50), primary IPv4 €0.50 ($0.60), from Hetzner's IP pricing doc. If CX stays unavailable, a Hostinger KVM 1 is the cheaper home for the panel.

**Service domain (2026-12-25):** the service runs on **`mailvolt.io`**, not `zonhack.com`. Planned hostnames: `panel.mailvolt.io` (panel), `u.mailvolt.io` (unsubscribe links), `mail1.mailvolt.io` (mail server, with `mail2`… for extra sending IPs). The domain is registered and its DNS is at Namecheap (`registrar-servers.com`); none of these records exist yet.

**Pilot plan in the hosting Google Doc (read 2026-12-25, written by someone else, marked "agreed"; it replaces the Hetzner choice above):** 100 mailboxes on our own mail server, compared with Maildoso for 6 to 8 weeks. Sending servers at **OVH** (4 active IPs, 25 mailboxes each) with **AlexHost** as second host (1 spare IP); panel on Hostinger; up to 95 emails a day per mailbox (15 campaign, 80 warm-up). Nothing bought. Open points raised with the user, not settled: (1) the plan moves a blocklisted IP's mailboxes to the spare, which the project rules and the code refuse (a listed IP is paused, nothing re-routed); (2) 80 warm-up emails a day against the "no fake engagement" rule; (3) the spare IP at another host and "mailboxes kept off the sending servers" are not what the mail server image does today (one machine, Postfix and Dovecot together); (4) OVH port 25, reverse DNS on extra IPs, cold email policy and prices are unverified, AlexHost not checked at all; (5) new sending domains are needed, since Maildoso controls the DNS of the current ones.

**Oliul's pilot decisions (2026-12-25, relayed by the user; they settle the open points above):**
- Blocklisted IP: paused automatically; its mailboxes may then be moved to the spare IP **by hand** by the owner after checking the cause. No automatic swapping. Act on serious lists (Spamhaus, Barracuda); UCEPROTECT levels 2 and 3 are logged only. The spare is in SPF and has reverse DNS from the start.
- Warm-up: through Instantly only, as an exception for the pilot; our platform generates none. About 2 a day per mailbox rising to 20 (not 80). With 15 campaign emails the server limit is **35 a day per mailbox**.
- All 5 IPs (4 active, 1 spare) on one OVH server; no AlexHost for now. Mailboxes stay on the sending server; daily backup to another provider.
- Domains: 5 ready, 5 more to buy. Start with 50 mailboxes on 5 domains and 2 IPs, then add the rest.
- Order: one OVH VPS on a monthly plan, test it, then add IPs. Not ordered yet (the user's purchase).

**OVH facts read on OVH's own pages (2026-12-25):** outgoing port 25 is not blocked by default on a VPS, but OVH's anti-spam system can block it per IP if it detects spam; a VPS in a **Local Zone** has no port 25 and no additional IPs, so never order one there. Reverse DNS is set per IP in the console once an A record points at the IP. Additional IPv4: €2.00 a month (OVH price list of March 2026). VPS on ovhcloud.com (en-ie): VPS-1 2 vCores/4 GB/40 GB "from €3.81", VPS-2 4 vCores/8 GB/75 GB "from €7.21" (the "from" price is presumably for a long term; the March list gives €6.49 and €9.99 monthly); weekly backup included. Not confirmed: the no-commitment monthly price at checkout, how many additional IPs one VPS can hold, any setup fee per IP, OVH's wording on cold email.

**Code checked against the pilot rules (2026-12-25, Fastify; Laravel mirrors it):** the manual move already works: the owner's "Change…" (`setDomainSendingIps`) moves a domain off a paused IP, refuses a paused target and refuses a domain that is itself on a domain blocklist; the move is per domain, not per mailbox. A spare works as a sending IP added with a transport name and **Active off**: automatic binding skips inactive IPs but the owner can still pick it. The IP sweep checks Spamhaus ZEN, SpamCop, Barracuda and PSBL and any of them pauses (whether SpamCop and PSBL should keep pausing is still Oliul's call). Spamhaus only counts with `SPAMHAUS_DQS_KEY` or our own resolver. With 10 mailboxes per domain and pool size 1, IPs carry 20 or 30 mailboxes, not exactly 25.

**Latest (2026-12-25, `f90f3ed`, pushed):** log-only blocklists. The IP sweep now also checks **UCEPROTECT levels 2 and 3** (`dnsbl-2.uceprotect.net`, `dnsbl-3.uceprotect.net`). A listing there is recorded as an event ("logged only") and never pauses the IP, never blocks a resume, is left out of the pause alert, the go-live "Not on any blocklist" check and the Reputation summary count; the panel shows it as a warning pill marked "(log only)". The list names live in `apps/api/src/lib/blocklists.ts` and `Reputation::LOG_ONLY_IP_LISTS`. Tests: Fastify 179 pass (without `mta.test.ts`, not run), Laravel 294 pass, 1 skipped; typecheck clean. The pill was not looked at in the browser.

**Hosting Google Doc (2026-12-26, no code change):** the doc was replaced by one final version, "MailVolt pilot: hosting plan and costs": the OVH plan with Oliul's decisions, costs (OVH VPS-2 with 5 IPs about €18 a month, Hostinger KVM 1 $83.88 first year, about $336 for the first year), steps, open points, hosts ruled out and the competitor table. The Hetzner price tables were removed (kept in the doc's version history). Later the same day (not committed yet) it was rewritten again as a deployment purchase list, "MailVolt pilot: what to buy for deployment": three stages (1: OVH VPS-2 monthly €9.99, test; 2: 1 extra IP €2.00, Hostinger KVM 1 $83.88, backup storage, Spamhaus key; 3: 3 more IPs €6.00, 5 new domains), cost by stage, what not to buy, steps and open points. The competitor table and IP growth table were removed (kept in the doc's version history).

**OVH out of stock (checked 2026-12-28, nothing bought):** OVH's VPS order page says "No VPS is available at the moment"; its stock data shows VPS-1 to VPS-4 out of stock in all 11 standard locations and all 10 Local Zones, on every regional site. No restock date. Kimsufi dedicated servers also show "Soon available". The pilot's first purchase is blocked until stock returns or Oliul picks a fallback (OVH Public Cloud B2-7 $29.71 a month plus a public IPv4, or another host). Prices read that day on the OVHcloud Worldwide site (USD, the site OVH points Bangladesh visitors to): VPS-2 $10.00 a month with no commitment ($9.50 on 6 months, $8.50 on 12), no setup fee; Additional IPv4 $2.39 per IP a month, up to 16 per VPS (a setup fee per IP is not stated). Full pilot at OVH: $19.56 a month. Hostinger KVM 1 from the account's price list: $8.99 then $19.49 monthly; $83.88 then $155.88 yearly; $155.76 then $287.76 for 2 years. Spamhaus's free account is for non-commercial use only, so we need a paid subscription (by quote). Backup storage options: Backblaze B2 $6.95 per TB a month (first 10 GB free), Hetzner Storage Box 1 TB €3.20 a month. The hosting Google Doc was updated with this status, these prices, a fallback section and a link to each price page (still titled "MailVolt pilot: what to buy for deployment"). Seven sections were then added before "Still to confirm": how the two servers work together, deployment of the mail server on OVH and of the panel on Hostinger, managing the OVH IP pool, day-to-day management, what happens when an IP is blocklisted, and backups (taken from `docs/DEPLOY_PANEL.md` and `docs/mailserver/DEPLOY.md`).

**Oliul's final pilot plan (2026-12-28, relayed by the user; it replaces the sizes above, nothing bought yet):** order now one OVH VPS-2 in London (Erith), no commitment, $10 a month, never a Local Zone (he saw it in stock at 4:30 PM); test port 25 and reverse DNS and report before buying IPs. **50 mailboxes on 10 domains, 5 per domain** (25 on the first 5 domains, then 25 more; 100 only if the pilot works). **3 IPs: 2 active, 1 spare**, with one domain on the spare to keep it warm. Limit stays 35 a day. **No paid Spamhaus:** the IPs are checked by hand every day on check.spamhaus.org and a listed IP is paused by the owner (the manual pause route exists). **Barracuda still pauses automatically; SpamCop and PSBL must only alert** (built 2026-12-29, see below). **Backups to Backblaze B2**, working before campaigns start (built 2026-12-29, see below; not yet run against Backblaze). **Server names and unsubscribe links go on a separate domain** to be bought before `setup.sh` runs; `mailvolt.io` is for the panel only. The 5 new sending domains are bought now to age. Cost: $14.78 a month at OVH (VPS and 2 extra IPs) plus Hostinger $83.88 for the year. The plan is on a new tab, "Final plan (28 Dec)", of the hosting Google Doc (Tab 1 keeps the earlier version); the split of domains per IP in it (5, 4 and 1) is Claude's proposal.

**Latest (2026-12-29, `e3dccec`, pushed):** alert-only blocklists. A new listing on **SpamCop or PSBL** no longer pauses a sending IP and no longer blocks a resume. Instead one webhook message (`event: sending_ip.listed`, all newly listed alert-only lists in one message) goes to `ALERT_WEBHOOK_URL`, and the reputation event says "alert sent", "alert not sent: no alert address is set" or "alert could not be delivered". The listing still counts as listed in the Reputation summary and the go-live check; the panel pill reads "(alert only)". Spamhaus ZEN and Barracuda still pause. The pause alert's `listedOn` now names only lists that pause. Names live in `ALERT_ONLY_IP_LISTS` (`apps/api/src/lib/blocklists.ts`, `Reputation::ALERT_ONLY_IP_LISTS`). Without `ALERT_WEBHOOK_URL` set, a SpamCop or PSBL listing is visible only in the panel. Tests: Fastify 180 pass (without `mta.test.ts`, not run), Laravel 295 pass, 1 skipped; both typechecks clean. The pill was not looked at in the browser.

**Latest (2026-12-29, `3373f3a`, pushed):** daily backup of the mail server to **Backblaze B2**. New `infra/mailserver/vps/backup.sh`: dumps the mailbox database (PostgreSQL or MySQL), then restic encrypts the mail (`/srv/mailserver/vmail`) and the dump on the server and uploads them to a B2 bucket through B2's S3-compatible API; keeps 14 daily snapshots (`BACKUP_KEEP_DAYS`); `--list`, `--check` (fails when the newest snapshot is older than 36 hours) and `--restore <snapshot> <empty directory>` (never over live mail). A run with an incomplete dump uploads nothing; a failed run posts once to the optional `BACKUP_ALERT_WEBHOOK_URL`. `setup.sh` installs restic, generates `BACKUP_PASSWORD` (the encryption key: it must be copied off the server, it is not in the backup), checks the bucket and installs the daily cron (02:30 UTC); without `BACKUP_BUCKET` it warns. Settings are the `BACKUP_*` lines of `infra/mailserver/vps/env.example`; guide in `docs/mailserver/DEPLOY.md` ("Backups (Backblaze B2)", with the steps to bring back a lost server). Not in the backup on purpose: DKIM private keys, the TLS certificate, `.env`. Checked locally with `bash infra/mailserver/check-backup.sh` (33 of 33, against a local S3 stand-in with a stand-in for the dump command) and the real dump commands were run once on the dev databases (the PostgreSQL dump loaded into a scratch database with matching row counts). **Never run against Backblaze or on a real server**; needs the Backblaze account, bucket and key. The panel's own database backup (`deploy/backup.sh`) still writes to the panel server only.

**Hosting Google Doc (2026-12-29, no code change):** the "Final plan (28 Dec)" tab now marks the SpamCop and PSBL change as done and the Backblaze backup as built but not yet run against Backblaze.

**OVH stock re-checked (2026-12-29, nothing bought):** OVH's order page and stock data show VPS-2 out of stock in London (Erith) and every other location except Mumbai (`ap-south-mum`, a standard region); VPS-1 and VPS-4 are out everywhere, VPS-3 is Mumbai only. The London order Oliul approved cannot be placed yet; Mumbai would be his decision (port 25 and extra IPs there not checked). The status is in the Summary of the doc's "Final plan (28 Dec)" tab.

**Oliul's new goal (2026-12-30, relayed by the user):** replace Maildoso (about $500 a month, 1,000 inboxes) before it renews on **25 January**: our system running by about 4 January, 2 weeks of warm-up, about 1 week of cold email tests, then decide. He also asked for the monthly cost of 1,000 inboxes on our own system. Claude's estimate from the prices read on 28 December (not a quote): at the pilot's 25 mailboxes per IP, 40 active IPs and 3 spares on 3 OVH VPS-2 = about $126 a month, plus Hostinger ($6.99 a month in year one, $12.99 after) and Backblaze under $1: about **$133 to $140 a month**, about $0.13 per inbox; at 50 per IP about $76. Cost per inbox stays roughly flat as it grows. Not included: domains (200 at 5 per domain; price not checked), Instantly, staff time. Risks raised with the user: no server yet (London out of stock on 29 December), the scripts have never run on a real server, Maildoso controls the DNS of the current domains so new domains would be days old, whether OVH gives 40 IPs to a new account is unverified, and the timeline has no slack. Claude's advice: run the 50-mailbox pilot on this timeline but do not plan to move all 1,000 by 25 January. The estimate, a cost-as-we-grow table, the dated timeline, the risks and the points to confirm are on a third tab of the hosting Google Doc, "1,000 inboxes: cost and timeline (30 Dec)".

**OVH stock re-checked (2027-01-01, nothing bought):** OVH's stock data shows VPS-1 to VPS-4 out of stock for Linux in every location, Mumbai included (Mumbai has VPS-2 with Windows only). The server that the 30 December timeline wanted ordered by 1 January cannot be ordered at OVH; a fallback host is Oliul's decision. Fallback hosts read on their own pages the same day: **OVH Public Cloud** blocks port 25 by default (unblock by support request, conditions and delay not stated; never in a Local Zone), Additional IPs work with it (up to 256 per instance); **Vultr** blocks port 25 on new instances, ticket, "not guaranteed"; **Akamai (Linode)** restricts mail ports on some new accounts and needs a justification ticket for extra IPv4, Linode 4 GB $24 a month; **netcup** forbids "Bulk mailing" in its terms (ruled out); **Contabo** allows only 1 additional IPv4 per VPS (2 IPs in all; 15 on a VDS), its port 25 policy is not on its pages (third-party sites say open with about 25 emails a minute); **RackNerd** states nothing on port 25 or extra IPs. No host is confirmed to give port 25 and 3 IPs on a new account today.

**Oliul's reply (2027-01-01, relayed by the user; nothing bought yet):** take the first OVH VPS-2 with Linux that comes back in any standard location, Mumbai included (Europe or Canada preferred, never a Local Zone). If nothing is back by **Monday 4 January**, tell him: the fallback is an OVH dedicated server, KS-5 in London first, then RISE-1 in Frankfurt ($64 a month plus $64 setup), after confirming port 25, reverse DNS and extra IP rules for it. Buy the Hostinger KVM 1 and open the Backblaze account now (the user's purchases) and install the panel before the mail server arrives. **Service domain: `relaycedar.com`** (already bought): server names `mail1.relaycedar.com`… and unsubscribe links `u.relaycedar.com`; `mailvolt.io` stays for the panel. The 5 new sending domains are bought (names to come). We own the Maildoso domains and can change their nameservers, but none is to be changed yet (batches after the pilot). If we are not ready by 25 January, one more Maildoso month is paid on the current plan; **new target: leave before 25 February**. Domain cost for 1,000 inboxes: about 100 more domains, roughly $102 a month (his rough estimate), added to the doc's third tab (total about $235 a month, then $241). The hourly stock check he asked for runs as a Claude scheduled task on the user's computer (`ovh-vps2-stock-check`, with his prompt): it reads `https://ca.api.ovh.com/v1/vps/order/rule/datacenter?ovhSubsidiary=WE&planCode=vps-2027-model2`, looks at `linuxStatus` only, and speaks up only when a Linux VPS-2 is in stock or the check fails. It runs only while the Claude app is open, and orders nothing.

**Stock and fallback servers checked (2027-01-01, later the same day):** VPS-2 still has no Linux stock anywhere. New since the morning: VPS-1 (2 vCores, 4 GB) has Linux stock in Canada (BHS) and Singapore, VPS-4 in Mumbai; neither is what Oliul approved. OVH's public dedicated stock list shows plan `24sk50-v1` (taken to be KS-5; the name mapping is Claude's reading) deliverable in about an hour in London, Frankfurt, Gravelines, Strasbourg and Canada for at least one configuration, and RISE-1 (`24rise01`) unavailable in Frankfurt ("coming soon"), in stock in Mumbai only. OVH's mail guide says outgoing port 25 is not blocked by default on dedicated servers or VPS (the anti-spam system can block an IP), and reverse DNS is set by the customer in the console, Additional IPs included. **Not confirmed:** the KS-5 price and setup fee, and whether Kimsufi servers accept Additional IPs at all (the product pages did not load); this must be read on the order page before a KS-5 is ordered.

**In progress / open threads:**
- **Cutover to Laravel is not done.** The Laravel API is complete and tested, but nothing has moved: the dev and deploy setup still run Fastify + Postgres, `deploy/` builds the Node image only, and no data was migrated from Postgres to MySQL (plan section 10). Until cutover both APIs must be kept in step.
- **Deployment:** not live anywhere. Needs a VPS (see section 7). The VPS kit and `deploy/install.sh` have still never run on a real server.
- **Panel "sent today"** in the mailbox details still comes from the panel's own counter; the real per-day counts are in the new volume views.
- **Not exercised for real:** Laravel jobs under load on a real queue, the IMAP bounce reader against a real inbox, tool pushes (no API keys), the MySQL mail server outside the local check script.

**Next candidates (ask the user which):**
1. Pilot: order one OVH VPS on a monthly plan (not in a Local Zone), run the port 25 and reverse DNS tests, then add the extra IPs; panel on a Hostinger KVM 1.
2. Cut over to Laravel + MySQL: migrate the data, switch `deploy/` to the Laravel image, retire `apps/api`.
3. Import the 1,000 Maildoso mailboxes from the user's CSV files (Mailboxes → Import CSV, preview first).
4. More from the Maildoso comparison: reputation score per mailbox, advice cards, password reset, timed rest for a burned mailbox.

**Tests (2026-12-23):** Node 191 pass, none failing (the old unsubscribe failure is fixed; `mta.test.ts` needs the mail server container and must not be run twice within a minute because of the AUTH rate limit). Laravel 293 pass, 1 skipped on purpose. Nuxt typecheck and build clean. MySQL mail server check script: 14 of 14.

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
| Queue | BullMQ + Redis (**63799**) | Laravel database queue (`worker-laravel`, `scheduler-laravel`) |
| Panel | `apps/web-nuxt`: Nuxt 4 SPA, port **5181** (→ Fastify), also served built by the API on 4100 (the React panel was removed 2026-12-23) | same panel, port **5182** (→ Laravel) |
| Mail server | `infra/mailserver`: Postfix + Dovecot + OpenDKIM (profile `mta`, ports 12525/12587/12143/12993), `MAILDB_DRIVER=pgsql` | same image with `MAILDB_DRIVER=mysql` (profile `mta-mysql`, ports 22525/22587/22143/22993) |
| Prod | `deploy/`: Docker + Caddy (HTTPS, IP-allowlisted panel host, public host serves only `/u/*`) | same idea |

---

## 3. Feature inventory

Status: ✅ built and tested · 🟡 partly / not verified live · ⏸ hidden in Mailbox mode (`PRODUCT_MODE=mailboxes`) · L = ported to Laravel. **Since 2026-12-23 every row is ported to Laravel**, whatever the older notes in a row say, and the `.tsx` files named below no longer exist (the panel is `apps/web-nuxt` only).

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
| Mail servers | Daily limit per mailbox enforced by the mail server at submission (recipients counted, 450 over the limit, fails closed); both APIs write the limit; `limits:sync` backfill | ✅ local | `infra/mailserver/daily-limit-policy`, `services/serverLimits.ts`, `Services/ServerLimits.php` |
| Mail servers | Mail server database on PostgreSQL or MySQL (`MAILDB_DRIVER`) | ✅ local | `infra/mailserver`, `docs/mailserver/*.mysql.sql`, `infra/mailserver/check-mysql.mjs` |
| Mail servers | Log-only blocklists: UCEPROTECT levels 2 and 3 are checked and recorded but never pause an IP or block a resume | ✅ L local | `lib/blocklists.ts`, `Reputation::LOG_ONLY_IP_LISTS`, `ReputationChecks.vue` |
| Mail servers | Alert-only blocklists: a SpamCop or PSBL listing sends one webhook alert and never pauses an IP or blocks a resume | ✅ L tested on fakes | `lib/blocklists.ts`, `Reputation::ALERT_ONLY_IP_LISTS`, `services/alerts.ts`, `Services/Alerts.php` |
| Mail servers | Webhook alert when a sending IP is paused automatically (`ALERT_WEBHOOK_URL`) | ✅ tested on fakes | `services/alerts.ts`, `Services/Alerts.php` |
| Mail servers | Daily encrypted backup of mail and the mailbox database to Backblaze B2 (restic), with check, restore into an empty directory and a failure alert | 🟡 tested locally on a stand-in, never against Backblaze | `infra/mailserver/vps/backup.sh`, `infra/mailserver/check-backup.sh` |
| Maildoso | Inventory import via API (preview, active-only, names) | 🟡 needs PAT | `providers/maildoso.ts` |
| Maildoso | Account creation | behind `allowCreate=false` (paid) | |
| Mailboxes | Provisioning queue (create on provider, atomic capacity check, idempotent jobs) | ✅ | Create mailboxes page |
| Mailboxes | Create form: one row per mailbox (first name, last name, address), address format dropdown (`first.last`, `flast`, …), address editable per row | ✅ | `provisioning.vue`, `Provisioning.tsx`, `addressFormat.ts` |
| Mailboxes | Quick-add role addresses (hello, info, contact, sales, support); no random fake names | ✅ | |
| Mailboxes | Bulk allocation across domains with free capacity | ✅ ⏸ | |
| Mailboxes | SMTP probe: connect, TLS, AUTH (refuses creds without TLS); verify throttled 30/min | ✅ | `lib/smtpProbe.ts` |
| Mailboxes | CSV import (both Maildoso layouts, dry-run preview, 1,000 rows tested) | ✅ | Mailboxes → Import CSV |
| Mailboxes | Connection settings card per mailbox + Reveal password (admin, audited, 60/h) | ✅ | Mailbox drawer |
| Mailboxes | IMAP sign-in test alongside the SMTP test (manual and after creation), stored per mailbox, information only | ✅ L | `lib/imapProbe.ts`, `Support/Imap/ImapProbe.php` |
| Mailboxes | Sent per day: drawer chart and Sending volume page, from the mail server's counter (own mail server only) | ✅ L | `services/volume.ts`, `pages/volume.vue` |
| Mailboxes | Forwarding to one address per mailbox, single and bulk, admin only, audited; mailbox keeps its copy | ✅ L local | `mailboxes.ts`, `MailboxesForwarding.vue` |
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

Run (each in its own terminal): `npm run dev:api` (4100) · `npm run dev:worker` · `npm run dev:web-nuxt` (5181). After `npm run build`, port 4100 also serves the built panel.

Laravel: first time `docker compose -p mailinfra --profile laravel run --rm api-laravel composer setup`, then `npm run dev:api-laravel` (4200, plus its queue worker and scheduler) and `npm run dev:web-nuxt-laravel` (5182). After pulling new migrations: `docker compose -p mailinfra --profile laravel exec api-laravel php artisan migrate`. Only one Nuxt dev server at a time. After a change to `infra/laravel/Dockerfile.dev`, `npm run dev:api-laravel` rebuilds the image. The Laravel dev database (MySQL) is separate from the Fastify one (Postgres) and has its own users (`php artisan admin:create`).

Optional: own mail server `docker compose -p mailinfra --profile mta up -d --build mailserver` (MySQL variant: `node infra/mailserver/check-mysql.mjs` starts and checks it); SMTP sandbox `npm run sandbox:smtp -w apps/api`.

Checks: `npm test` (uses `*_test` databases only) · `npm run typecheck` · `npm run build` · `npm run test:laravel`.

Claude Code preview servers are in `.claude/launch.json`: `api`, `web-nuxt`, `web-nuxt-laravel`. Laravel tests can run in parallel on separate databases with `-e MI_TEST_DB=mailinfra_w1_test` (to `w8`).

**Moving dev data:** copy `.env` (especially `CREDENTIAL_KEYS`) and a Postgres dump privately. Without the same keys, stored mailbox passwords cannot be decrypted. Local-only files (gitignored): `.env`, `.env.nuxt-check` (local test logins), `*.csv` (Maildoso exports with passwords), `recordings/`.

---

## 5. Rules that must not be broken

- No destructive changes to existing email services, DNS, domains, mailboxes or production campaigns without approval. **Never interrupt Maildoso.**
- **Never write DNS automatically.** Writes need the owner to enable them, an approved plan or confirmed edit, are logged and can be rolled back. Never overwrite SPF/DKIM/DMARC; SPF is merged.
- **Never expose SMTP passwords** in tables, logs, API responses or the console. Encrypted at rest. Exceptions: owner-only export with `INCLUDE PASSWORDS`, admin Reveal (both audited without values).
- Credential files never go into git (`*.csv` ignored).
- **No IP rotation / switching to dodge limits**, no filter evasion, no fake engagement, no fake sender identities, no sending to opted-out recipients. Multi-IP = a fixed pool of at most 4 IPs per domain, each mailbox always on the same IP; no per-message rotation, a listed IP is paused (never swapped for a spare automatically, its mail never re-routed; since 2026-12-25 the owner may move its mailboxes to the spare by hand after checking the cause), no sender-domain rotation.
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
| 2026-12-23 | "Complete all the code left to build": Laravel port finished, mail server daily limit and MySQL option, pause alert, Nuxt full-mode pages, React panel removed | user |
| 2026-12-23 | Over the daily limit the mail server answers a temporary 450 and never moves mail to another mailbox or IP; if its database is unreachable it defers mail (fails closed) | Claude, following the project rules |
| 2026-12-23 | Pause alert goes to a webhook URL only (`ALERT_WEBHOOK_URL`); no email channel | Claude |
| 2026-12-23 | Build the first three items of the Maildoso comparison: daily volume view, IMAP sign-in test, forwarding. Forwarding is plain (no sender rewriting) and an IMAP failure never changes a mailbox's status | user / Claude |
| 2026-12-25 | Hosting: panel on Hostinger VPS KVM 1, mail server on Hetzner Cloud (Hostinger has no extra IPs and a 5 emails a minute cap) | user |
| 2026-12-25 | Service domain is `mailvolt.io` (panel, unsubscribe and mail server hostnames), not `zonhack.com` | user |
| 2026-12-25 | Pilot plan (hosting Google Doc): 100 mailboxes, sending at OVH with AlexHost as second host, panel on Hostinger; replaces the Hetzner choice. Its spare-IP move and warm-up volume conflict with section 5 and are not settled | supervisor's plan in the doc; conflicts flagged by Claude |
| 2026-12-25 | Pilot: a blocklisted IP is paused automatically and its mailboxes may be moved to the spare by hand after checking the cause (this amends the "never swapped for a spare" rule for manual owner moves only); warm-up through Instantly only, up to 20 a day, server limit 35; 5 IPs on one OVH server; start with 50 mailboxes on 2 IPs | Oliul (supervisor) |
| 2026-12-28 | Final pilot plan: 50 mailboxes on 10 domains (5 per domain), 3 IPs (2 active, 1 warm spare) on one OVH VPS-2 in London; no paid Spamhaus (daily manual check, manual pause); Barracuda pauses, SpamCop and PSBL alert only; backups to Backblaze B2 before campaigns; server names and unsubscribe links on a separate domain, `mailvolt.io` for the panel only | Oliul (supervisor) |
| 2027-01-01 | Take the first Linux VPS-2 in any standard OVH location; if none by 4 January, an OVH dedicated server (KS-5 London, then RISE-1 Frankfurt). Service domain `relaycedar.com` for server names and unsubscribe links. Maildoso domains stay untouched until after the pilot. One more Maildoso month if needed; target to leave before 25 February | Oliul (supervisor) |

---

## 7. Blocked on real access (not code)

1. Maildoso PAT (app.maildoso.com → Settings → API Keys). Base URL is likely `https://api.maildoso.com` (unconfirmed until a health check).
2. A **VPS** with port 25 open and reverse DNS (PTR) control, for the mail server. Chosen for the pilot: OVH (2026-12-25, replacing Hetzner); not ordered yet, and OVH VPS were out of stock everywhere on 2026-12-28.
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
| `webklex/php-imap` (Composer, in `apps/api-laravel`) | IMAP reading for bounce polling and seed inbox checks |
| restic (apt, on the mail host; installed by `setup.sh`) | Encrypted daily backup of the mail server to Backblaze B2 |
| Parallel subagents (`Agent`), one per module with its own route file and test database | Finishing the Laravel port, mail server and Nuxt pages on 2026-12-23 |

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
- **2026-12-23:** "anything left to build?", then "complete all of the code list": finished the Laravel port, mail server daily limit and MySQL option, pause alert, Nuxt full-mode pages; removed the React panel.
- **2026-12-23 (later):** read Oliul's forwarded Maildoso support thread (no IP details in it); "what should MailVolt add from Maildoso?"; built the IMAP sign-in test, daily volume views and forwarding.
- **2026-12-25:** deployment cost check (Hostinger KVM 1, extra IP prices at several hosts); chose Hostinger KVM 1 for the panel and Hetzner Cloud for the mail server.
