-- 007_connect: automatic DNS provider detection, Domain Connect sessions, record-level DNS management,
-- and pushing mailboxes to sending tools (Instantly, Smartlead) without ever writing passwords to a file.

-- What the domain's public nameservers say about who hosts its DNS (detected, never typed by hand).
ALTER TABLE domains
  ADD COLUMN dns_zone_name      text,          -- zone apex at the DNS provider (may be a parent of the domain)
  ADD COLUMN nameservers        text[],
  ADD COLUMN dns_detected_kind  text,          -- cloudflare | godaddy | digitalocean | porkbun | namecheap | route53 | … | NULL (unknown)
  ADD COLUMN dns_detected_label text,
  ADD COLUMN dns_detected_at    timestamptz,
  ADD COLUMN domain_connect     jsonb,         -- last discovery result: {status, providerName, providerId, urlSyncUX, urlAPI, message}
  ADD COLUMN domain_connect_checked_at timestamptz;

-- Record-level edits made from the DNS manager are logged with full before/after so they can be rolled back.
ALTER TABLE dns_changes
  ADD COLUMN ttl       int,
  ADD COLUMN previous_priority int,
  ADD COLUMN previous_ttl int,
  ADD COLUMN source    text NOT NULL DEFAULT 'plan';   -- plan | manual | domain_connect

-- One row per "Connect with <provider>" click (Domain Connect synchronous flow).
CREATE TABLE domain_connect_sessions (
  id           uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  org_id       uuid NOT NULL REFERENCES organizations(id),
  domain_id    uuid NOT NULL REFERENCES domains(id) ON DELETE CASCADE,
  state        text NOT NULL UNIQUE,            -- random, echoed back by the DNS provider
  provider_name text,
  groups       text[] NOT NULL,                 -- template groups requested (mx, spf, dkim, dmarc)
  variables    jsonb NOT NULL,                  -- the values sent (public DNS values only, never secrets)
  status       text NOT NULL DEFAULT 'started',  -- started | returned | verified | incomplete | error | expired
  message      text,
  started_by   text NOT NULL,
  created_at   timestamptz NOT NULL DEFAULT now(),
  returned_at  timestamptz
);
CREATE INDEX domain_connect_sessions_domain_idx ON domain_connect_sessions(domain_id, created_at DESC);

-- Sending tools (Instantly, Smartlead). The API key lives encrypted in the vault.
CREATE TABLE tool_accounts (
  id             uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  org_id         uuid NOT NULL REFERENCES organizations(id),
  kind           text NOT NULL CHECK (kind IN ('instantly', 'smartlead')),
  name           text NOT NULL,
  credential_id  uuid NOT NULL REFERENCES credentials(id),
  last_verified_at timestamptz,
  last_verify_ok boolean,
  last_verify_message text,
  created_at     timestamptz NOT NULL DEFAULT now(),
  UNIQUE (org_id, name)
);

CREATE TABLE tool_push_runs (
  id             uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  org_id         uuid NOT NULL REFERENCES organizations(id),
  tool_account_id uuid NOT NULL REFERENCES tool_accounts(id) ON DELETE CASCADE,
  status         text NOT NULL DEFAULT 'queued',  -- queued | running | done
  total          int NOT NULL DEFAULT 0,
  pushed         int NOT NULL DEFAULT 0,
  already        int NOT NULL DEFAULT 0,
  skipped        int NOT NULL DEFAULT 0,
  failed         int NOT NULL DEFAULT 0,
  started_by     text NOT NULL,
  created_at     timestamptz NOT NULL DEFAULT now(),
  finished_at    timestamptz
);

-- Per mailbox, per run. "pushed"/"exists" rows make later runs skip the mailbox (no duplicates at the tool).
CREATE TABLE tool_pushes (
  id             bigserial PRIMARY KEY,
  run_id         uuid NOT NULL REFERENCES tool_push_runs(id) ON DELETE CASCADE,
  tool_account_id uuid NOT NULL REFERENCES tool_accounts(id) ON DELETE CASCADE,
  mailbox_id     uuid NOT NULL REFERENCES mailboxes(id) ON DELETE CASCADE,
  status         text NOT NULL DEFAULT 'pending', -- pending | pushed | exists | skipped | failed
  remote_id      text,
  error          text,
  updated_at     timestamptz NOT NULL DEFAULT now(),
  UNIQUE (run_id, mailbox_id)
);
CREATE INDEX tool_pushes_account_mailbox_idx ON tool_pushes(tool_account_id, mailbox_id, status);
