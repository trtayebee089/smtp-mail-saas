# Milestone 7 status: automatic DNS connection, DNS management and sending-tool export

_2026-11-27 · builds on M1–M6. Requested directly by the supervisor._

The supervisor chose two things:
- **Passwords:** push to the tools' APIs, with password-free CSV layouts as well, because the MVP rule forbids passwords in CSV exports.
- **DNS:** API auto-detection, Domain Connect where available, and copy-paste as the fallback.

Details and setup are in [DNS_CONNECT.md](DNS_CONNECT.md).

## Implemented and tested

| Area | What works |
|---|---|
| **Automatic DNS host detection** | NS lookup, walking up from subdomains. Recognises 18 hosts. **Detect & link all** links every domain whose host has an API account holding its zone. This only reads, and each result is reported: linked, already linked, needs an account, zone not found, no API, error. |
| **More DNS APIs** | A common adapter interface. Cloudflare has been refactored onto it, and GoDaddy (v3, personal access token), DigitalOcean and Porkbun are new. Credentials are one encrypted blob per account, and the zone name is stored on link. |
| **Domain Connect** | Discovery (`_domainconnect` TXT, then `/v2/{domain}/settings`, with only plain https hosts accepted), the template-support check, and RS256-signed sync apply URLs. Groups that would replace existing MX or DMARC records are left out and the reason is shown. The return page re-checks public DNS: *verified*, *incomplete* (still propagating) or *error*. Sessions expire after an hour. A setup CLI generates the key, the template and the public-key TXT records. |
| **DNS record manager** | Live zone listing, plus create, edit and delete of A, AAAA, CNAME, MX and TXT records:<br>• it refuses a second SPF or DMARC record, CNAME clashes, CNAMEs at the apex, names outside the zone, and invalid values;<br>• mail-auth records need an explicit acknowledgement, and deletes need the name typed back;<br>• every change is logged with its previous value, priority and TTL, and **delete can now be rolled back** (the record is recreated). |
| **Push to Instantly / Smartlead** | Encrypted API keys with a **Verify** check, then preview → confirm → run:<br>• the run is inline for up to 5 mailboxes, otherwise a worker job;<br>• it is idempotent and resumable, retries on 429, and is rate-paced;<br>• only verified logins with names are sent, already-sent mailboxes are skipped, and the tool's duplicate responses are recognised;<br>• warm-up stays off;<br>• passwords and keys are scrubbed from errors and are never stored, logged or returned. |
| **Tool CSV layouts** | Instantly and Smartlead column layouts, with password columns always empty. Audited. |
| **Panel** | A new **DNS** page:<br>• hero, route counts, table and detection result;<br>• domain drawer with Connect / Records / Plan & history / DKIM tabs and a GSAP segmented control;<br>• Domain Connect return page.<br>Settings has provider-aware DNS accounts and a **Sending tools** card. Mailboxes has an **Export** menu and a **Send to tool** dialog with live run progress. |

**Migration:** `007_connect.sql`. It adds:
- on domains: detection columns, the zone name and the Domain Connect cache;
- on dns_changes: the previous priority and TTL, and the source;
- new tables: domain_connect_sessions, tool_accounts, tool_push_runs and tool_pushes.

### Tests: `npm test` runs 118 tests, all passing (17 new in `test/connect.test.ts`)
- **Detection:** nameserver classification, including mixed and unknown nameservers, and walking up from a subdomain.
- **Auto-link:** linked, not found, needs an account, no API, and a second run that changes nothing. Unknown provider kinds and incomplete credentials are refused.
- **Record manager:**
  - read-only until writes are enabled;
  - every guard rejects what it should;
  - an update and a delete are logged, then both rolled back: the MX comes back with priority 5, and the SPF value is restored.
- **Adapters, against fakes built from the documentation:**
  - DigitalOcean: FQDN filter, relative names, trailing-dot MX, 401 handling;
  - Porkbun: header auth, apex as `""`, string ids, API access disabled;
  - GoDaddy v3: bearer auth, relative names, recordId.
- **Domain Connect:**
  - *template missing* and *not configured* are reported as such, never simulated;
  - the apply URL leaves out MX when MX exists, and its signature **verifies with the public key**;
  - the return reports *incomplete* until public DNS shows every group, a cancelled approval reports *error*, and the template follows the spec guidance.
- **Instantly:**
  - the preview flags missing names and unverified logins;
  - one mailbox is pushed with the right fields, and one failure has the password `[redacted]`;
  - **no password or key appears in tool_pushes, tool_push_runs or audit_logs**;
  - a re-run skips the mailbox already sent.
- **Smartlead:** `warmup_enabled: false`, `ACCOUNT_ALREADY_EXIST` reported as *exists* with the remote id, and a failed key check doesn't echo the key.
- **CSV layouts:** exact headers, empty password columns, and no password anywhere.

### Verified in the browser (dev panel)
- **DNS page:** **Detect & link all** on `example.com` used real public DNS. It found Cloudflare (`elliott.ns.cloudflare.com`) and reported *needs a Cloudflare API account*.
- **Domain drawer:**
  - Domain Connect discovery reached Cloudflare's real settings endpoint, and the panel correctly showed *not configured*.
  - The existing SPF (`v=spf1 -all`) was offered as a merge.
  - The existing DMARC was kept as is.
- **Settings and Mailboxes:** the provider-aware add-account dialog and the Sending tools card render correctly. So do the Mailboxes Export menu and the Send to tool dialog, which warns when no tool exists.
- **New endpoints:** all return 200, and both CSV layouts have the expected headers.
- **Clean-up:** the demo provider and domain were removed afterwards.

## Not verified / needs real access

| Item | Status |
|---|---|
| Live DNS writes through GoDaddy, DigitalOcean, Porkbun and Cloudflare | Built from documentation and tested against fakes. Needs a real account: run **Verify**, then a first reviewed plan. The GoDaddy v3 list format is parsed leniently. |
| Domain Connect apply | Discovery is proven live. Applying needs the template onboarded by each DNS provider (Domain-Connect/Templates PR, then each provider's review). This is outside our control; until then the panel offers the API or copy-paste. |
| Instantly / Smartlead live push | Field names come from their API docs. Instantly's duplicate response isn't documented, so we check with a search before creating. Needs real API keys; try one mailbox first. |
| Tool CSV headers | **Resolved 2026-12-07:** the layouts now match the files Maildoso generates for Instantly and Smartlead exactly (checked against real exports). |
