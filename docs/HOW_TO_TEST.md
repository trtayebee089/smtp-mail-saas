# How to test the mailbox panel (phase 1)

This version does one job: **add your domain, set up its DNS, create mailboxes on it, and hand them to Instantly or Smartlead.** Sending, warm-up and campaigns are left to those tools.

## Before you start

- You need a login to the panel. Ask the admin to create one for you.
- A mail provider must be set up under **Mail providers**: our own mail server, or Maildoso.

## The four steps

The dashboard shows these same four steps; click any of them to jump there.

1. **Add your domain**
   - Go to **Domains** and click **Add domain**. Type the name, for example `yourbrand.com`, and click **Add domain**.
   - The panel finds out by itself:
     - where the domain's DNS is hosted;
     - who it was registered with;
     - which mail provider to use.
2. **Add the DNS records**
   - The same window lists the records the domain still needs, with copy buttons. Add them at your DNS host.
   - Click **Check DNS again**. When all are green, continue.
   - The panel never changes or deletes existing DNS records on its own.
3. **Create mailboxes**
   - Click **Next: create mailboxes**. The domain is already selected.
   - Type the names the mailboxes are for, one per line. You can also use the quick-add buttons (hello, info, sales…).
   - Check the preview of the addresses, then click **Create**.
   - The panel creates each mailbox, saves its password encrypted, and logs in once to prove it works. Progress shows below the form.
4. **Send them to your tool**
   - Go to **Mailboxes**. When the mailboxes show **Active**:
     - **Send to tool** moves them straight into Instantly or Smartlead, with no file. This is recommended.
     - Alternatively, **Export → Instantly file / Smartlead file** downloads the same layout Maildoso gives.

## What to check

- [ ] Adding a domain found the DNS host and mail provider without typing them.
- [ ] The DNS records shown match what your DNS host needs.
- [ ] Created mailboxes reach **Active**, and a failed one says why in plain words.
- [ ] The Instantly or Smartlead hand-off works for a few test mailboxes.
- [ ] Anything confusing or missing? Note the page and what you expected.

## Good to know

- **Passwords are never shown** in the panel.
- **Every action is recorded** under **Activity log**.
- **Sending is not in this version.** Campaigns, warm-up and the pilot features are switched off, not deleted; an admin can turn them back on with `PRODUCT_MODE=full`.
