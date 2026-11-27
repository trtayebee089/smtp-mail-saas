-- 002_sending: campaigns, message queue, domain-level limits, bounce/complaint ingestion state.
-- Daily counters are UTC days.

ALTER TABLE domains
  ADD COLUMN daily_limit     int CHECK (daily_limit >= 0),         -- NULL → provider.domain_daily_limit (NULL = no domain cap)
  ADD COLUMN sent_today      int NOT NULL DEFAULT 0,
  ADD COLUMN sent_today_date date;

ALTER TABLE mailboxes
  ADD COLUMN next_send_at          timestamptz,                      -- per-mailbox spacing between sends
  ADD COLUMN consecutive_rejections int NOT NULL DEFAULT 0;          -- policy rejections in a row (circuit breaker)

CREATE TYPE campaign_status AS ENUM ('draft', 'queued', 'sending', 'paused', 'completed', 'cancelled');

CREATE TABLE campaigns (
  id                 uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  org_id             uuid NOT NULL REFERENCES organizations(id),
  name               text NOT NULL,
  status             campaign_status NOT NULL DEFAULT 'draft',
  from_name          text NOT NULL,
  reply_to           citext,
  subject            text NOT NULL,
  text_body          text NOT NULL,
  html_body          text,
  physical_address   text NOT NULL,                 -- sender identification (CAN-SPAM)
  consent_basis      text NOT NULL,                 -- how recipients consented
  consent_confirmed_by uuid REFERENCES users(id),
  consent_confirmed_token uuid REFERENCES api_tokens(id),
  external_ref       text,                          -- id in the calling campaign tool
  paused_reason      text,
  total_recipients   int NOT NULL DEFAULT 0,
  created_by_label   text NOT NULL,
  created_at         timestamptz NOT NULL DEFAULT now(),
  started_at         timestamptz,
  completed_at       timestamptz,
  updated_at         timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX campaigns_org_idx ON campaigns(org_id, created_at DESC);

-- Mailboxes the operator explicitly authorised for this campaign.
CREATE TABLE campaign_mailboxes (
  campaign_id uuid NOT NULL REFERENCES campaigns(id) ON DELETE CASCADE,
  mailbox_id  uuid NOT NULL REFERENCES mailboxes(id),
  PRIMARY KEY (campaign_id, mailbox_id)
);

CREATE TYPE message_status AS ENUM ('queued', 'deferred', 'sending', 'accepted', 'rejected', 'bounced', 'failed', 'suppressed', 'cancelled');

CREATE TABLE messages (
  id               uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  org_id           uuid NOT NULL REFERENCES organizations(id),
  campaign_id      uuid REFERENCES campaigns(id) ON DELETE CASCADE,
  mailbox_id       uuid NOT NULL REFERENCES mailboxes(id),
  domain_id        uuid NOT NULL REFERENCES domains(id),
  recipient        citext NOT NULL,
  recipient_name   text,
  variables        jsonb NOT NULL DEFAULT '{}'::jsonb,
  kind             text NOT NULL DEFAULT 'campaign',   -- campaign | test
  subject          text,                               -- for test messages (campaign messages use the campaign's)
  text_body        text,
  status           message_status NOT NULL DEFAULT 'queued',
  attempts         int NOT NULL DEFAULT 0,
  next_attempt_at  timestamptz NOT NULL DEFAULT now(),
  hold_reason      text,                               -- why it is waiting (limit, mailbox paused, ...)
  last_smtp_code   int,
  last_response    text,
  message_id_header text,
  idempotency_key  text,
  created_at       timestamptz NOT NULL DEFAULT now(),
  sent_at          timestamptz,
  updated_at       timestamptz NOT NULL DEFAULT now()
);
-- A recipient is in a campaign at most once; an idempotency key is used once per org.
CREATE UNIQUE INDEX messages_campaign_recipient ON messages(campaign_id, recipient) WHERE campaign_id IS NOT NULL;
CREATE UNIQUE INDEX messages_idempotency ON messages(org_id, idempotency_key) WHERE idempotency_key IS NOT NULL;
CREATE INDEX messages_due_idx ON messages(next_attempt_at) WHERE status IN ('queued', 'deferred');
CREATE INDEX messages_campaign_status_idx ON messages(campaign_id, status);
CREATE INDEX messages_mailbox_idx ON messages(mailbox_id, created_at DESC);

ALTER TABLE email_events
  ADD COLUMN message_ref uuid REFERENCES messages(id) ON DELETE SET NULL,
  ADD COLUMN campaign_id uuid REFERENCES campaigns(id) ON DELETE SET NULL;
CREATE INDEX email_events_campaign_idx ON email_events(campaign_id, type);

-- Inbound DSN / ARF reports, deduplicated by content hash so re-ingesting is harmless.
CREATE TABLE inbound_reports (
  id          bigserial PRIMARY KEY,
  org_id      uuid NOT NULL REFERENCES organizations(id),
  mailbox_id  uuid REFERENCES mailboxes(id) ON DELETE SET NULL,
  raw_sha256  text NOT NULL,
  kind        text NOT NULL,                 -- dsn | arf | unrecognised
  parsed      jsonb NOT NULL,
  applied     jsonb NOT NULL DEFAULT '[]'::jsonb,
  source      text NOT NULL,                 -- imap | api
  created_at  timestamptz NOT NULL DEFAULT now(),
  UNIQUE (org_id, raw_sha256)
);

CREATE TABLE mailbox_imap_state (
  mailbox_id      uuid PRIMARY KEY REFERENCES mailboxes(id) ON DELETE CASCADE,
  uid_validity    text,
  last_uid        bigint NOT NULL DEFAULT 0,
  last_polled_at  timestamptz,
  last_error      text,
  reports_found   int NOT NULL DEFAULT 0
);
