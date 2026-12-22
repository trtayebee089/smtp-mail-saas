-- A small FIXED pool of sending IPs per domain (1 to 4), instead of exactly one.
-- * The pool is chosen once, by load, when the domain's first mailbox is created, and changed only by the platform
--   owner with a recorded reason. Its size comes from the mail server's setting (default 1 = one IP per domain).
-- * Inside the pool every mailbox always leaves through the same IP (stable hash of the address on the mail server).
-- * A sending IP that gets blocklisted is PAUSED: its mailboxes' mail waits in the queue. Nothing is moved to another
--   IP automatically and nothing is un-paused automatically.
CREATE TABLE IF NOT EXISTS domain_sending_ips (
  domain_id     uuid NOT NULL REFERENCES domains(id) ON DELETE CASCADE,
  sending_ip_id uuid NOT NULL REFERENCES sending_ips(id),
  position      smallint NOT NULL CHECK (position BETWEEN 0 AND 3),
  created_at    timestamptz NOT NULL DEFAULT now(),
  PRIMARY KEY (domain_id, sending_ip_id),
  UNIQUE (domain_id, position)
);
CREATE INDEX IF NOT EXISTS domain_sending_ips_ip ON domain_sending_ips (sending_ip_id);

INSERT INTO domain_sending_ips (domain_id, sending_ip_id, position)
  SELECT id, sending_ip_id, 0 FROM domains WHERE sending_ip_id IS NOT NULL
  ON CONFLICT DO NOTHING;
DROP INDEX IF EXISTS domains_sending_ip;
ALTER TABLE domains DROP COLUMN IF EXISTS sending_ip_id;

ALTER TABLE sending_ips
  ADD COLUMN IF NOT EXISTS paused_at timestamptz,
  ADD COLUMN IF NOT EXISTS paused_reason text;

ALTER TABLE providers
  ADD COLUMN IF NOT EXISTS sending_pool_size smallint NOT NULL DEFAULT 1 CHECK (sending_pool_size BETWEEN 1 AND 4);
