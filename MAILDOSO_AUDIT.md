# Maildoso Audit & Own-SMTP SaaS Starter Report
_Date: 2026-11-19 · Sources: our logged-in Maildoso dashboard (every page, menu and modal opened, nothing changed), the public site, the help center, and the public API docs (developers.maildoso.com)._

---

## 1. Summary
Maildoso sells **cheap cold-email SMTP mailboxes** that run on its own servers through a shared, rotating IP pool. Customers connect or buy domains, and Maildoso takes over DNS through Cloudflare nameservers. Mailboxes are created in bulk and exported to sequencers such as Instantly and Smartlead. Its standout feature is **Insights**: it watches each mailbox's warmup and cold-sending volume and content, and gives advice.

**Our account:**
- Plan: 300 SMTP mailboxes at **$225/mo** (about $0.75 each), on 30 of our own domains with 10 mailboxes each.
- Every mailbox scores "High" for Google and Microsoft.
- About **25,000 warmup emails a day** across the pool. In the last 7 days, 51% went to Microsoft, 22% to Google and 27% to other providers.

---

## 2. Full feature inventory (what we have to match)

### Home
- Usage cards for SMTP mailboxes, Google mailboxes, domains (own plus external) and pre-warmed domains, each against its plan limit.
- Upsell buttons that add 10, 20, 50 or a custom number of mailboxes, plus pre-warmed domain and AI-integration banners.
- **Quick actions:**
  - Add domains: connect existing, register new (it recommends 4 mailboxes per domain), or buy pre-warmed.
  - Create email accounts, as SMTP or Google Workspace.
  - Guides for connecting a sequencer and setting up the Master Inbox.
- **Mailbox performance summary**, for example: low warmup, missing unsubscribe link, HTML-heavy emails, sending to free-provider addresses.

### Email accounts
- Table columns: email, provider (Maildoso or Google), status, latest sequencer, created date, forwarding address, redirect URL, **Google score, Microsoft score**, last reputation check.
- Search, filters on every column, and a "pre-warmed only" toggle. Pagination of 50 per page.
- A detail drawer for each mailbox with its reputation scores and help text ("what to do if burned").
- **Bulk actions:** change forwarding (SMTP or Google), change the Google profile photo, delete.
- **Export:** CSV download of all or selected mailboxes with SMTP/IMAP credentials, or push Google mailboxes straight to a sequencer.
- Mailbox statuses: Active, Inactive, Setup awaiting/processing, Failed, Already exists.

### Domains
- Table columns: domain (with an "Ext" badge for external domains), provider, status, created date, **mailboxes per domain (x of 99)**, redirect URL, **assigned nameservers**. Maildoso hands out a unique Cloudflare NS pair for each domain.
- **Bulk actions:** change redirect URL, create mailboxes, delete mailboxes, regenerate NS, delete domains.
- **CSV export:** domains still awaiting nameserver setup, or all external domains.
- **Connect existing domains:**
  1. Choose Maildoso SMTP or Google Workspace.
  2. Upload a CSV of up to 100 domains.
  3. The availability check runs.
  4. Maildoso generates dedicated NS.
  5. The customer updates NS at the registrar within 24 hours (NS expires otherwise).
  6. Maildoso detects the change automatically and the domain is active in about 2 hours.

  Maildoso **takes over all DNS** and rewrites the MX, CNAME and TXT records. Domains registered at Cloudflare are not supported.
- **Register new domains:** $15/yr, with automatic SPF, DKIM and DMARC.
- Domain statuses: Processing, NS not set, Ready, Active, Failed, Awaiting renewal, Expired, Blocked.
- Transfer out to Dynadot, renewals, domain replacement ($15).

### Pre-warmed domains
- A catalog of domains that have warmed up for 3+ weeks, at $11.99 per domain per month.
- Up to 50 mailboxes per domain, SMTP only, and they don't count against the domain limit.
- Shown as limit and usage cards, with a "Choose domains" button.

### Master Inbox
- A hosted catch-all inbox (`…@maildoso.email`) with mailboxes attached; ours has all 300.
- Read through IMAP in BlueMail or Outlook.
- **Warmup filters** that hide warmup emails, and "inbox full" warnings.

### CRM connectors
- Native **Front** and **Close** connections. Any other CRM connects over IMAP/SMTP.

### AI integrations
- An **MCP server** at `mcp.maildoso.com`, over streamable HTTP or SSE, authenticated with a Bearer personal access token (PAT).
- Setup guides for ChatGPT, Claude, Cursor, Codex and n8n.
- What the MCP can do: register domains, create mailboxes (e.g. "100 accounts from this CSV"), connect sequencers, manage the Master Inbox, manage mailboxes, check insights.

### Insights (7, 14 or 30 days)
- **Warmup pool quality score** (ours is 9.3) and **cold-sending hygiene score** (ours is 7.9), each with a trend line.
- **Advice cards**, each with severity, number of mailboxes affected, why it matters, what to do, "View affected" and a CSV export. Our current cards:

  | Severity | Area | Issue | Mailboxes affected |
  |---|---|---|---|
  | Critical | Warmup volume | Fewer than 25 warmup emails a day | 10 |
  | Warning | Compliance | Cold emails with no unsubscribe link | 46 |
  | Tip | Deliverability | HTML-heavy emails | 60 |
  | Tip | List hygiene | Sending to free-provider recipients | 1 |
- A **warmup pool chart by provider** (Google, Microsoft, other) per day.
- A **mailbox volume table** for each mailbox and day, with Warmup and Cold views:
  - Warmup target: at least 80 a day.
  - Cold target: 15 or fewer a day. Values over the target are shown in red; some of our mailboxes hit 16–29.
- This means **Maildoso inspects outgoing mail.** It classifies each email as warmup or cold and checks its content: HTML, unsubscribe link, recipient domains.

### Billing and plans
- Subscriptions page with plan, status, type, next payment and amount, plus a Manage button. Payments go through Stripe.
- **Custom plan** (monthly):

  | Mailboxes in account | Price per mailbox per month |
  |---|---|
  | Fewer than 30 | $3.50 |
  | 30–299 | $2.99 |
  | 300–999 | $0.99 |
  | 1,000+ | $0.65 |

  Minimum purchase is 10 mailboxes. Domains are $15/yr; pre-warmed domains are $11.99/mo.
- **Packages** (quarterly, domains included): 32 mailboxes for $299, 68 for $499, 400 for $2,199.
- Usage limits and an "Upgrade" button in the user menu. Also a 30-day money-back guarantee, a referral program and KYC after signup.

### Settings
- **Global Custom Domain Tracking** toggle: Maildoso rewrites tracking links to its own tracking domains.
- **API token (PAT):** view, copy or regenerate.
- **Sequencers for Google Workspace:** PlusVibe, EmailBison, Instantly, ReachInbox, Warmy.io, Manyreach and Smartlead. Each stores that sequencer's API key.
- **One login per account; there are no team members or roles.** This is a gap we can fill.

### Public REST API (OpenAPI 3.1, Bearer PAT, auth via Logto)
| Area | Endpoints |
|---|---|
| User | me, data, settings, stats, regenerate PAT |
| Domains | list, create, update, search availability, provider availability, create external, restart setup, tracking toggle |
| Accounts | lookup, create, delete, update, forwarding get and set, **get TOTP** (2FA code per mailbox) |
| Forwarding | lookup, create, delete, reset password |
| Pre-warmed | catalog, activate, list, delete, set redirect, overdue invoice |
| Warmups | CRUD for the warmup-tool connection |
| Sequencers | CRUD and **export to sequencer** |
| Billing | subscriptions |

### Policies and limits
- Warm up for 14 days before sending. Warmup runs at 80 a day from day one with no ramp-up.
- Cold sending: 15 or fewer a day; total under 100 a day. **This is advice and not enforced.**
- 4–50 mailboxes per domain, 99 maximum.
- Mailboxes cannot send attachments, and List-Unsubscribe headers are stripped.
- Burned mailboxes are paused for 14 days. Blacklists watched: Spamhaus, SURBL, UCEPROTECT and Barracuda.
- No dedicated IPs and no PTR records; the IP list is not published.

---

## 3. Weaknesses and our opportunities
| Maildoso weakness | What we can offer instead |
|---|---|
| Shared IP pool, no dedicated IPs | Dedicated or isolated IP pools per customer tier |
| No PTR/rDNS on sending IPs | PTR on every IP, which Gmail and Outlook trust more |
| Sending limits are advice only | Enforced per-mailbox caps that protect the pool |
| No team or roles | Multi-user workspaces, agency or client sub-accounts, and white-label |
| No attachments, List-Unsubscribe stripped | Support both; one-click unsubscribe is a Google and Yahoo requirement |
| Warmup relies on outside tools | Built-in warmup network, or a native integration |
| Cloudflare-registered domains not supported | Support every registrar |

> **Cost reality:** we pay $225/mo for 300 mailboxes. Building our own **does not save money at our size.** It is worth it only for deliverability control or as a product we sell.

---

## 4. What we need to start

### A. Infrastructure
1. **Clean IPv4 /24 blocks**, leased from IPXO or a broker and checked against blacklists, with **PTR control**.
2. **Bare metal or colocation that allows port 25.** AWS, GCP and DigitalOcean block it.
3. **MTA:** KumoMTA or PowerMTA for IP pools, rotation and per-mailbox throttling, or Postfix for a simple start.
4. **IMAP and storage:** Dovecot with a Postgres virtual-user database, plus a catch-all **master inbox** domain.
5. **DNS:** Cloudflare API with one zone per customer domain (this is how Maildoso does it), or self-hosted PowerDNS. Automate SPF, DKIM, DMARC, MX and tracking CNAMEs.
6. **Registrar reseller API:** Dynadot, Namecheap or Porkbun.
7. **Tracking-domain service:** a redirect server for link tracking and domain redirects.
8. **Mail-analysis pipeline:** classify warmup vs. cold and check for HTML, unsubscribe links and free-provider recipients. This powers the Insights page.

### B. Deliverability operations
- Monitor blacklists and run seed inbox-placement tests that produce Google and Microsoft scores.
- Register with Google Postmaster Tools, Microsoft SNDS/JMRP and Yahoo CFL.
- A warmup network (ours or a partner's), automatic pausing of burned mailboxes, and IP rotation.

### C. SaaS application (modules to build, in priority order)
1. Auth and accounts (Logto, Clerk or similar), workspaces and **team roles**.
2. Domains: connect by CSV, register, NS generation and detection, bulk actions, status machine.
3. Email accounts: bulk create, CSV credentials export, forwarding, redirects, TOTP, delete.
4. Sequencer integrations: Instantly, Smartlead, EmailBison, PlusVibe, ReachInbox, Lemlist.
5. Master inbox with warmup filters.
6. Insights: scores, advice cards, per-mailbox volume tables.
7. Billing: Stripe tiered per-mailbox pricing, domains, add-ons, quarterly packages.
8. REST API, MCP server, CRM connectors (Front, Close) and an admin or abuse panel.

Suggested stack: Next.js, a Node or Python API, Postgres, Redis and queue workers.

### D. Legal and compliance
- Acceptable use policy, terms of service and a GDPR data processing agreement.
- An `abuse@` address, plus KYC and vetting of customers.
- Compliance with CAN-SPAM and the Google/Yahoo bulk-sender rules.

### E. Rough monthly starting budget
| Item | Cost |
|---|---|
| /24 IP lease | ~$100–150 |
| 2–3 SMTP servers | ~$150–400 |
| Domains, Cloudflare, monitoring and seed tests | ~$100–200 |
| **Total** | **~$350–750/mo**, plus development time |

---

## 5. Recommended path
1. **Fix now on Maildoso:**
   - Raise warmup on the 10 low-warmup mailboxes to 80 a day.
   - Add unsubscribe links in the 46 flagged mailboxes.
   - Switch to plain-text emails.
   - Keep cold sending at 15 or fewer a day.
2. **Phase 1 (4–6 weeks):** MTA, Dovecot and DNS automation on one /24. Move about 50 of our own mailboxes and compare inbox placement against Maildoso.
3. **Phase 2:** If results are equal or better, move all 300 mailboxes and build Insights and the sequencer exports.
4. **Phase 3 (SaaS):** Add the dashboard, billing, API and MCP, teams, and abuse controls, then onboard beta customers. Lead with dedicated IPs, PTR, team accounts and enforced limits.
