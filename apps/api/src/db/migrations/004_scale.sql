-- 004_scale: DNS automation (plan/apply with audit + rollback), DKIM keys, sending IPs and reputation checks.

-- A DNS provider account (Cloudflare first). Writes are OFF until an admin explicitly enables them.
CREATE TABLE dns_accounts (
  id             uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  org_id         uuid NOT NULL REFERENCES organizations(id),
  name           text NOT NULL,
  kind           text NOT NULL DEFAULT 'cloudflare',
  credential_id  uuid REFERENCES credentials(id),
  allow_writes   boolean NOT NULL DEFAULT false,
  last_verified_at timestamptz,
  last_verify_ok boolean,
  last_verify_message text,
  created_at     timestamptz NOT NULL DEFAULT now(),
  UNIQUE (org_id, name)
);

ALTER TABLE domains
  ADD COLUMN dns_account_id uuid REFERENCES dns_accounts(id),
  ADD COLUMN dns_zone_id    text,
  ADD COLUMN dmarc_rua      text;                 -- aggregate report address used when we propose a DMARC record

-- Every DNS write we make, with the previous value, so it can be audited and rolled back.
CREATE TABLE dns_changes (
  id             bigserial PRIMARY KEY,
  org_id         uuid NOT NULL REFERENCES organizations(id),
  domain_id      uuid NOT NULL REFERENCES domains(id) ON DELETE CASCADE,
  dns_account_id uuid NOT NULL REFERENCES dns_accounts(id),
  action         text NOT NULL,                  -- create | update | rollback_delete | rollback_update
  record_type    text NOT NULL,
  record_name    text NOT NULL,
  record_id      text,                           -- provider record id
  previous_content text,
  new_content    text,
  priority       int,
  status         text NOT NULL,                  -- applied | failed | rolled_back
  error          text,
  applied_by     text NOT NULL,
  rolled_back_by text,
  created_at     timestamptz NOT NULL DEFAULT now(),
  rolled_back_at timestamptz
);
CREATE INDEX dns_changes_domain_idx ON dns_changes(domain_id, created_at DESC);

-- DKIM keys for domains we sign ourselves (own MTA). The private key lives in the vault.
CREATE TABLE dkim_keys (
  id             uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  org_id         uuid NOT NULL REFERENCES organizations(id),
  domain_id      uuid NOT NULL REFERENCES domains(id) ON DELETE CASCADE,
  selector       text NOT NULL,
  algorithm      text NOT NULL DEFAULT 'rsa-sha256',
  bits           int NOT NULL DEFAULT 2048,
  public_txt     text NOT NULL,                  -- "v=DKIM1; k=rsa; p=..."
  private_credential_id uuid NOT NULL REFERENCES credentials(id),
  status         text NOT NULL DEFAULT 'active', -- active | retired
  created_at     timestamptz NOT NULL DEFAULT now(),
  retired_at     timestamptz,
  UNIQUE (domain_id, selector)
);

-- Sending IPs (own MTA) for PTR / blocklist monitoring.
CREATE TABLE sending_ips (
  id             uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  org_id         uuid NOT NULL REFERENCES organizations(id),
  ip             inet NOT NULL,
  provider_id    uuid REFERENCES providers(id),
  expected_ptr   text,
  ptr_actual     text[],
  fcrdns_ok      boolean,
  last_checked_at timestamptz,
  notes          text,
  created_at     timestamptz NOT NULL DEFAULT now(),
  UNIQUE (org_id, ip)
);

-- Latest blocklist result per (target, list). History of listings is in reputation_events.
CREATE TABLE reputation_checks (
  org_id       uuid NOT NULL REFERENCES organizations(id),
  target_type  text NOT NULL,                    -- ip | domain
  target       text NOT NULL,
  list         text NOT NULL,
  status       text NOT NULL,                    -- clean | listed | error
  response     text,
  checked_at   timestamptz NOT NULL DEFAULT now(),
  PRIMARY KEY (org_id, target_type, target, list)
);

CREATE TABLE reputation_events (
  id           bigserial PRIMARY KEY,
  org_id       uuid NOT NULL REFERENCES organizations(id),
  target_type  text NOT NULL,
  target       text NOT NULL,
  list         text NOT NULL,
  event        text NOT NULL,                    -- listed | delisted
  response     text,
  action_taken text,
  created_at   timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX reputation_events_idx ON reputation_events(org_id, created_at DESC);
