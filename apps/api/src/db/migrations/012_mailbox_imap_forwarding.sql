-- IMAP sign-in test result and forwarding address per mailbox.
-- * imap_status / last_imap_test_at / last_imap_error: the result of the last IMAP sign-in check. Information only:
--   it never changes status, sending_status, auth_status or last_error.
-- * forward_to: a copy of every incoming message also goes to this address (own mail server only; the mail server's
--   mail_aliases row is written first, then this column).
ALTER TABLE mailboxes
  ADD COLUMN IF NOT EXISTS forward_to text,
  ADD COLUMN IF NOT EXISTS imap_status auth_state NOT NULL DEFAULT 'unknown',
  ADD COLUMN IF NOT EXISTS last_imap_test_at timestamptz,
  ADD COLUMN IF NOT EXISTS last_imap_error text;
