# DNS connection, DNS management and sending-tool export

## Connecting a domain's DNS without choosing a provider

Nobody types the DNS provider or registrar. The panel reads each domain's **public nameservers** and works out who hosts its DNS (Cloudflare, GoDaddy, DigitalOcean, Porkbun, Namecheap, Route 53, IONOS, Hostinger, Hetzner and others; see `apps/api/src/lib/nsDetect.ts`). Then it picks the best available route.

| Route | When it is used | What happens |
|---|---|---|
| **API** | The DNS host has an adapter (Cloudflare, GoDaddy, DigitalOcean, Porkbun) and an API account for it exists under *Settings → DNS accounts*. | **DNS → Detect & link all** finds the zone in the account and links the domain. This only reads. You then get the reviewed change plan (M4) and the record manager. |
| **Domain Connect** | The DNS host advertises Domain Connect **and** has onboarded our template. | **Connect with &lt;provider&gt;** sends you to the DNS provider, which shows the exact changes and asks the domain owner to approve them. We never hold their credentials. Afterwards the panel checks **public DNS** and does not trust the redirect alone. |
| **Copy-paste** | Always available. | The exact records with copy buttons, each marked as already in DNS or missing. |

### Safety rules (enforced on the server)
- Detection and linking only read.
- Nothing is written to an API account until an **owner** enables writes on it. Each write is then approved by an admin and logged with its previous value, so it can be **rolled back**.
- SPF is always merged and never replaced.
- Existing DMARC and DKIM records are never overwritten.
- Domain Connect:
  - The *MX* group is requested only when the domain has no MX yet, because Domain Connect replaces MX records at the host.
  - The *DMARC* group is requested only when no DMARC record exists.
  - The groups left out, and the reason for each, are shown before you click.

## DNS management (record manager)

*DNS → domain → Records* shows the live zone through the linked API account. You can add, edit and delete A, AAAA, CNAME, MX and TXT records. NS and SOA are read-only.

**Refused outright:** changes that receivers treat as broken:
- a second SPF record;
- a second DMARC record;
- a CNAME next to other records, or a CNAME at the zone apex;
- names outside the zone;
- invalid IPs or hostnames.

**Need extra confirmation:**
- MX, SPF, DKIM and DMARC changes need an explicit acknowledgement.
- Every deletion needs the record name typed back.

**Logging and undo:** every change appears in *Plan & history* with its before and after values, and can be undone with **Roll back**. A deleted record is recreated with its old priority and TTL.

### Adapter status

| Provider | Credentials | Tested against |
|---|---|---|
| Cloudflare | API token (Zone → DNS → Edit, Zone → Read) | The documented v4 API (fake in tests). Not yet against a real account. |
| GoDaddy | Personal access token, v3 API (`domains.dns:update`) | The documented v3 shapes. The list wrapper and id field are parsed leniently, because GoDaddy's reference pages are partial. GoDaddy restricts API access to eligible accounts (HTTP 403). |
| DigitalOcean | Personal access token | The documented v2 API. MX and CNAME targets are sent with a trailing dot. |
| Porkbun | API key and secret key (headers) | The documented v3 API. API access must be switched on per domain in Porkbun. |

Use **Verify** on a new account, and review the first plan carefully before you enable writes.

## Setting up Domain Connect (one-time, done by you)

Domain Connect needs us to be a registered *service provider*. Discovery works without any setup: the DNS page already shows which hosts support it. Applying changes needs all of the following:

1. Generate the signing key and the template. Nothing is written to DNS and no API is called:

   ```
   npm run domainconnect:setup -w apps/api -- --provider-id yourcompany.com --key-domain yourcompany.com --panel panel.yourcompany.com
   ```

   This writes `apps/api/.domainconnect/`:
   - `private-key.pem`: secret, and gitignored;
   - `yourcompany.com.mailbox-auth.json`: the template;
   - `public-key-records.txt`.
2. **Publish the public key** as the TXT records listed in `public-key-records.txt`, at `_dck1.yourcompany.com`. You do this yourself.
3. **Submit the template** as a pull request to [Domain-Connect/Templates](https://github.com/Domain-Connect/Templates):
   - test it in the online editor;
   - run `dc-template-linter`;
   - follow the PR template.
4. **Wait for each DNS provider** (Cloudflare, GoDaddy, IONOS, …) to onboard the template. Each provider decides separately; some need a contract. Until a provider has onboarded it, the panel shows **template missing** for that provider and offers the API or copy-paste instead. Nothing is simulated.
5. Set the following in the panel environment, then restart:
   - `DOMAIN_CONNECT_PROVIDER_ID`
   - `DOMAIN_CONNECT_SERVICE_ID` (default `mailbox-auth`)
   - `DOMAIN_CONNECT_KEY_DOMAIN`
   - `DOMAIN_CONNECT_KEY_HOST` (default `_dck1`)
   - `DOMAIN_CONNECT_PRIVATE_KEY_FILE`, or `DOMAIN_CONNECT_PRIVATE_KEY`

The DNS provider sends the browser back to `https://PANEL_HOST/dns/connect-return`. The template's `syncRedirectDomain` is set to the panel host for this.

## Getting mailboxes into Instantly or Smartlead

The MVP rule that **passwords never appear in CSV exports** is kept. There are two routes.

**Send to tool (with logins, no files)**
1. Add the tool's API key under *Settings → Sending tools*:
   - Instantly: an API v2 key with `accounts:read` and `accounts:create`;
   - Smartlead: the account API key.
2. On *Mailboxes*, select mailboxes, or choose a whole provider, then **Send to tool → Preview → Send**.

How the push behaves:
- The server decrypts each password in memory and posts it straight to the tool's API:
  - Instantly: `POST /api/v2/accounts` with `provider_code 1`;
  - Smartlead: `POST /api/v1/email-accounts/save`.
- Passwords are scrubbed from any error the tool echoes back. Nothing with a password is stored, logged or returned to the browser.
- Only mailboxes with a **verified login** and a first and last name are sent. Mailboxes already sent to the same tool account are skipped, and the tool's own duplicate check is respected (it shows as *already in the tool*).
- The panel's daily limit is sent along. The tool's warm-up is **left off**.
- Up to 5 mailboxes are sent at once. Larger sets run in the worker, which is rate-paced and safe to retry, and the dialog shows the progress.

**CSV in the tool's layout (no passwords)**
- **Export → Instantly layout / Smartlead layout** gives the tool's columns with the password columns left empty, for the selection or the current provider and status filter.
- Neither tool publishes its bulk-CSV header row as text; both link a sample Google Sheet. The columns follow each tool's API field names, so map any that differ in the tool's importer.
