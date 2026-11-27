-- 003_pilot: seed inboxes, inbox-placement tests, extra per-message metadata.

-- Seed inboxes are mailboxes WE own at receiving providers (Gmail, Outlook, Yahoo, ...), read over IMAP
-- to see whether a test message landed in the inbox or in spam.
CREATE TABLE seed_inboxes (
  id               uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  org_id           uuid NOT NULL REFERENCES organizations(id),
  email            citext NOT NULL,
  provider_label   text NOT NULL DEFAULT 'other',        -- gmail | outlook | yahoo | other
  imap_host        text NOT NULL,
  imap_port        int NOT NULL CHECK (imap_port BETWEEN 1 AND 65535),
  imap_username    text NOT NULL,
  credential_id    uuid NOT NULL REFERENCES credentials(id),
  spam_folders     text[] NOT NULL DEFAULT '{}',         -- extra names; \Junk special-use is detected automatically
  enabled          boolean NOT NULL DEFAULT true,
  last_checked_at  timestamptz,
  last_error       text,
  created_at       timestamptz NOT NULL DEFAULT now(),
  UNIQUE (org_id, email)
);

CREATE TABLE placement_tests (
  id                  uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  org_id              uuid NOT NULL REFERENCES organizations(id),
  name                text NOT NULL,
  status              text NOT NULL DEFAULT 'running',   -- running | completed | cancelled
  from_name           text NOT NULL,
  subject             text NOT NULL,
  text_body           text NOT NULL,
  include_unsubscribe boolean NOT NULL DEFAULT true,
  physical_address    text,
  wait_minutes        int NOT NULL DEFAULT 5,
  timeout_minutes     int NOT NULL DEFAULT 60,
  created_by_label    text NOT NULL,
  created_at          timestamptz NOT NULL DEFAULT now(),
  completed_at        timestamptz
);

CREATE TYPE placement_state AS ENUM ('pending', 'inbox', 'spam', 'missing', 'send_failed');

CREATE TABLE placement_results (
  id           bigserial PRIMARY KEY,
  test_id      uuid NOT NULL REFERENCES placement_tests(id) ON DELETE CASCADE,
  mailbox_id   uuid NOT NULL REFERENCES mailboxes(id),
  seed_id      uuid NOT NULL REFERENCES seed_inboxes(id),
  token        text NOT NULL UNIQUE,
  message_ref  uuid REFERENCES messages(id) ON DELETE SET NULL,
  placement    placement_state NOT NULL DEFAULT 'pending',
  folder       text,
  found_at     timestamptz,
  auth_spf     text,
  auth_dkim    text,
  auth_dmarc   text,
  auth_raw     text,
  note         text,
  checked_at   timestamptz,
  UNIQUE (test_id, mailbox_id, seed_id)
);
CREATE INDEX placement_results_test_idx ON placement_results(test_id, placement);
CREATE INDEX placement_results_mailbox_idx ON placement_results(mailbox_id);

-- Per-message metadata (seed token, sender display name, whether to add unsubscribe headers, ...).
ALTER TABLE messages ADD COLUMN meta jsonb NOT NULL DEFAULT '{}'::jsonb;
