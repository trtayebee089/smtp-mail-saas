-- 001_init: core inventory, auth, vault, provisioning, health, audit.
-- Every business table carries org_id so the system can become multi-tenant without a rewrite.

CREATE EXTENSION IF NOT EXISTS pgcrypto;
CREATE EXTENSION IF NOT EXISTS citext;

CREATE TABLE organizations (
  id          uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  name        text NOT NULL,
  created_at  timestamptz NOT NULL DEFAULT now()
);

-- ---------- Auth ----------
CREATE TYPE user_role AS ENUM ('owner', 'admin', 'operator', 'viewer');

CREATE TABLE users (
  id             uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  org_id         uuid NOT NULL REFERENCES organizations(id),
  email          citext NOT NULL UNIQUE,
  name           text NOT NULL,
  password_hash  text NOT NULL,
  role           user_role NOT NULL DEFAULT 'viewer',
  disabled_at    timestamptz,
  last_login_at  timestamptz,
  created_at     timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE sessions (
  id           text PRIMARY KEY,               -- sha256 of the cookie token, never the token itself
  user_id      uuid NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  csrf_token   text NOT NULL,
  ip           text,
  user_agent   text,
  expires_at   timestamptz NOT NULL,
  created_at   timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX sessions_user_idx ON sessions(user_id);

CREATE TABLE api_tokens (
  id            uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  org_id        uuid NOT NULL REFERENCES organizations(id),
  name          text NOT NULL,
  token_prefix  text NOT NULL,                 -- first chars, for identification in UI
  token_hash    text NOT NULL UNIQUE,          -- sha256
  role          user_role NOT NULL DEFAULT 'operator',
  created_by    uuid REFERENCES users(id),
  last_used_at  timestamptz,
  revoked_at    timestamptz,
  created_at    timestamptz NOT NULL DEFAULT now()
);

-- ---------- Credential vault ----------
CREATE TABLE credentials (
  id           uuid PRIMARY KEY,
  org_id       uuid NOT NULL REFERENCES organizations(id),
  kind         text NOT NULL,                  -- smtp_password | provider_api_token | provider_db_url
  key_version  text NOT NULL,
  iv           bytea NOT NULL,
  auth_tag     bytea NOT NULL,
  ciphertext   bytea NOT NULL,
  created_at   timestamptz NOT NULL DEFAULT now(),
  rotated_at   timestamptz
);

-- ---------- Providers ----------
CREATE TYPE provider_kind AS ENUM ('manual', 'maildoso', 'dovecot_sql');
CREATE TYPE smtp_security AS ENUM ('ssl', 'starttls', 'none');

CREATE TABLE providers (
  id                            uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  org_id                        uuid NOT NULL REFERENCES organizations(id),
  name                          text NOT NULL,
  kind                          provider_kind NOT NULL,
  config                        jsonb NOT NULL DEFAULT '{}'::jsonb,   -- non-secret settings only
  secret_credential_id          uuid REFERENCES credentials(id),     -- API token / DB url, encrypted
  smtp_host                     text,
  smtp_port                     int CHECK (smtp_port BETWEEN 1 AND 65535),
  smtp_security                 smtp_security,
  imap_host                     text,
  imap_port                     int CHECK (imap_port BETWEEN 1 AND 65535),
  connect_timeout_ms            int NOT NULL DEFAULT 10000,
  auth_timeout_ms               int NOT NULL DEFAULT 10000,
  default_daily_limit           int NOT NULL DEFAULT 30 CHECK (default_daily_limit >= 0),
  domain_daily_limit            int CHECK (domain_daily_limit >= 0),
  max_mailboxes_per_domain      int NOT NULL DEFAULT 10 CHECK (max_mailboxes_per_domain > 0),
  expected_mx                   text[] NOT NULL DEFAULT '{}',
  spf_include                   text,
  dkim_selectors                text[] NOT NULL DEFAULT '{}',
  enabled                       boolean NOT NULL DEFAULT true,
  last_health_at                timestamptz,
  last_health_ok                boolean,
  last_health_message           text,
  created_at                    timestamptz NOT NULL DEFAULT now(),
  updated_at                    timestamptz NOT NULL DEFAULT now(),
  UNIQUE (org_id, name)
);

-- ---------- Domains ----------
CREATE TYPE domain_status AS ENUM ('pending', 'configuring', 'active', 'warning', 'suspended', 'failed');
CREATE TYPE provisioning_state AS ENUM ('not_started', 'in_progress', 'complete', 'partial', 'failed');
CREATE TYPE check_status AS ENUM ('unknown', 'pass', 'warn', 'fail', 'pending');

CREATE TABLE domains (
  id                   uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  org_id               uuid NOT NULL REFERENCES organizations(id),
  name                 citext NOT NULL,
  registrar            text,
  dns_provider         text,
  provider_id          uuid REFERENCES providers(id),
  external_id          text,                      -- id at the provider (e.g. Maildoso domain id)
  mailbox_capacity     int NOT NULL DEFAULT 10 CHECK (mailbox_capacity >= 0),
  status               domain_status NOT NULL DEFAULT 'pending',
  provisioning_status  provisioning_state NOT NULL DEFAULT 'not_started',
  spf_status           check_status NOT NULL DEFAULT 'unknown',
  dkim_status          check_status NOT NULL DEFAULT 'unknown',
  dmarc_status         check_status NOT NULL DEFAULT 'unknown',
  mx_status            check_status NOT NULL DEFAULT 'unknown',
  dkim_selector        text,
  readiness_score      int,
  dns_verified_at      timestamptz,
  dns_checked_at       timestamptz,
  notes                text,
  created_at           timestamptz NOT NULL DEFAULT now(),
  updated_at           timestamptz NOT NULL DEFAULT now(),
  UNIQUE (org_id, name)
);
CREATE INDEX domains_provider_idx ON domains(provider_id);
CREATE INDEX domains_status_idx ON domains(org_id, status);

-- Latest DNS check per domain + record type (history is in dns_check_runs)
CREATE TABLE domain_dns_records (
  domain_id       uuid NOT NULL REFERENCES domains(id) ON DELETE CASCADE,
  record_type     text NOT NULL,                -- mx | spf | dkim | dmarc
  status          check_status NOT NULL,
  expected        text,
  actual          jsonb NOT NULL DEFAULT '[]'::jsonb,
  issues          jsonb NOT NULL DEFAULT '[]'::jsonb,
  recommendation  text,
  checked_at      timestamptz NOT NULL DEFAULT now(),
  PRIMARY KEY (domain_id, record_type)
);

CREATE TABLE dns_check_runs (
  id          bigserial PRIMARY KEY,
  domain_id   uuid NOT NULL REFERENCES domains(id) ON DELETE CASCADE,
  score       int NOT NULL,
  summary     jsonb NOT NULL,
  checked_at  timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX dns_check_runs_domain_idx ON dns_check_runs(domain_id, checked_at DESC);

-- ---------- Mailboxes ----------
CREATE TYPE mailbox_status AS ENUM ('pending', 'provisioning', 'active', 'testing', 'warning', 'failed', 'paused', 'disabled');
CREATE TYPE auth_state AS ENUM ('unknown', 'ok', 'failed');
CREATE TYPE sending_state AS ENUM ('not_ready', 'enabled', 'paused', 'limited', 'disabled');

CREATE TABLE mailboxes (
  id                     uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  org_id                 uuid NOT NULL REFERENCES organizations(id),
  domain_id              uuid NOT NULL REFERENCES domains(id),
  provider_id            uuid NOT NULL REFERENCES providers(id),
  email                  citext NOT NULL,
  local_part             citext NOT NULL,
  first_name             text,
  last_name              text,
  external_id            text,                  -- provider's mailbox identifier
  smtp_host              text,
  smtp_port              int CHECK (smtp_port BETWEEN 1 AND 65535),
  smtp_security          smtp_security,
  smtp_username          text,
  credential_id          uuid REFERENCES credentials(id),
  imap_host              text,
  imap_port              int CHECK (imap_port BETWEEN 1 AND 65535),
  status                 mailbox_status NOT NULL DEFAULT 'pending',
  auth_status            auth_state NOT NULL DEFAULT 'unknown',
  sending_status         sending_state NOT NULL DEFAULT 'not_ready',
  daily_limit            int NOT NULL DEFAULT 30 CHECK (daily_limit >= 0),
  sent_today             int NOT NULL DEFAULT 0,
  sent_today_date        date,
  last_test_at           timestamptz,
  last_success_test_at   timestamptz,
  last_error             text,
  paused_reason          text,
  created_at             timestamptz NOT NULL DEFAULT now(),
  updated_at             timestamptz NOT NULL DEFAULT now(),
  UNIQUE (org_id, email)
);
CREATE INDEX mailboxes_domain_idx ON mailboxes(domain_id);
CREATE INDEX mailboxes_provider_idx ON mailboxes(provider_id);
CREATE INDEX mailboxes_status_idx ON mailboxes(org_id, status);
CREATE INDEX mailboxes_created_idx ON mailboxes(org_id, created_at DESC);

-- ---------- Provisioning ----------
CREATE TYPE job_status AS ENUM ('queued', 'running', 'waiting_provider', 'succeeded', 'failed', 'cancelled');
CREATE TYPE job_mode AS ENUM ('create', 'verify');

CREATE TABLE provisioning_batches (
  id           uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  org_id       uuid NOT NULL REFERENCES organizations(id),
  label        text,
  mode         job_mode NOT NULL,
  total        int NOT NULL DEFAULT 0,
  created_by   uuid REFERENCES users(id),
  created_at   timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE provisioning_jobs (
  id               uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  org_id           uuid NOT NULL REFERENCES organizations(id),
  batch_id         uuid REFERENCES provisioning_batches(id),
  mailbox_id       uuid NOT NULL REFERENCES mailboxes(id) ON DELETE CASCADE,
  mode             job_mode NOT NULL,
  status           job_status NOT NULL DEFAULT 'queued',
  step             text,
  attempts         int NOT NULL DEFAULT 0,
  run_generation   int NOT NULL DEFAULT 1,      -- bumped on manual retry; part of the queue job id
  last_error       text,
  steps_log        jsonb NOT NULL DEFAULT '[]'::jsonb,
  waiting_since    timestamptz,
  started_at       timestamptz,
  finished_at      timestamptz,
  created_at       timestamptz NOT NULL DEFAULT now(),
  updated_at       timestamptz NOT NULL DEFAULT now()
);
-- At most one live job per mailbox: the idempotency guard against duplicate provisioning.
CREATE UNIQUE INDEX provisioning_jobs_one_live_per_mailbox
  ON provisioning_jobs(mailbox_id) WHERE status IN ('queued', 'running', 'waiting_provider');
CREATE INDEX provisioning_jobs_batch_idx ON provisioning_jobs(batch_id, status);
CREATE INDEX provisioning_jobs_status_idx ON provisioning_jobs(org_id, status, created_at DESC);

-- ---------- SMTP tests ----------
CREATE TYPE smtp_test_kind AS ENUM ('connect', 'auth', 'send');

CREATE TABLE smtp_tests (
  id                bigserial PRIMARY KEY,
  mailbox_id        uuid NOT NULL REFERENCES mailboxes(id) ON DELETE CASCADE,
  kind              smtp_test_kind NOT NULL,
  connected         boolean NOT NULL DEFAULT false,
  tls               text NOT NULL DEFAULT 'not_attempted',   -- implicit_ok | starttls_ok | not_offered | failed | not_attempted
  tls_detail        text,
  auth              text NOT NULL DEFAULT 'not_attempted',   -- ok | failed | not_offered | not_attempted
  message_accepted  boolean,                                  -- only for kind=send; NOT delivery, NOT inbox placement
  recipient         text,
  smtp_response     text,
  error             text,
  stage_failed      text,
  duration_ms       int NOT NULL,
  created_at        timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX smtp_tests_mailbox_idx ON smtp_tests(mailbox_id, created_at DESC);
CREATE INDEX smtp_tests_created_idx ON smtp_tests(created_at DESC);

-- ---------- Suppression + events (sending arrives in M2; schema lands now) ----------
CREATE TYPE suppression_reason AS ENUM ('unsubscribe', 'hard_bounce', 'complaint', 'manual');

CREATE TABLE suppressions (
  id          bigserial PRIMARY KEY,
  org_id      uuid NOT NULL REFERENCES organizations(id),
  email       citext NOT NULL,
  reason      suppression_reason NOT NULL,
  source      text,
  created_by  uuid REFERENCES users(id),
  created_at  timestamptz NOT NULL DEFAULT now(),
  UNIQUE (org_id, email)
);

CREATE TYPE email_event_type AS ENUM ('queued', 'accepted', 'delivered', 'deferred', 'soft_bounce', 'hard_bounce', 'rejected', 'complaint', 'unsubscribe');

CREATE TABLE email_events (
  id          bigserial PRIMARY KEY,
  org_id      uuid NOT NULL REFERENCES organizations(id),
  mailbox_id  uuid REFERENCES mailboxes(id) ON DELETE SET NULL,
  domain_id   uuid REFERENCES domains(id) ON DELETE SET NULL,
  message_id  text,
  recipient   citext,
  type        email_event_type NOT NULL,
  smtp_code   int,
  detail      text,
  source      text NOT NULL,                   -- smtp_session | bounce_parser | fbl | unsubscribe_endpoint | provider_webhook
  occurred_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX email_events_mailbox_idx ON email_events(mailbox_id, occurred_at DESC);
CREATE INDEX email_events_type_idx ON email_events(org_id, type, occurred_at DESC);

-- ---------- Audit log ----------
CREATE TABLE audit_logs (
  id            bigserial PRIMARY KEY,
  org_id        uuid NOT NULL REFERENCES organizations(id),
  actor_user_id uuid REFERENCES users(id),
  actor_token_id uuid REFERENCES api_tokens(id),
  actor_label   text NOT NULL,
  action        text NOT NULL,
  target_type   text,
  target_id     text,
  metadata      jsonb NOT NULL DEFAULT '{}'::jsonb,
  ip            text,
  created_at    timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX audit_logs_created_idx ON audit_logs(org_id, created_at DESC);
CREATE INDEX audit_logs_action_idx ON audit_logs(org_id, action);
