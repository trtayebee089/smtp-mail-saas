-- Multi-IP sending on our own mail server. Each domain is bound to ONE sending IP (sticky): chosen once, by load,
-- when its first mailbox is created, and changed only by the platform owner with a recorded reason.
-- `transport` is the Postfix transport name for that IP on the mail server (SENDING_IPS, e.g. ip1:203.0.113.10:mail1.example.com).
ALTER TABLE sending_ips
  ADD COLUMN IF NOT EXISTS transport text CHECK (transport IS NULL OR transport ~ '^[a-z][a-z0-9_-]{0,19}$'),
  ADD COLUMN IF NOT EXISTS active boolean NOT NULL DEFAULT true;
CREATE UNIQUE INDEX IF NOT EXISTS sending_ips_provider_transport ON sending_ips (provider_id, transport) WHERE transport IS NOT NULL;

ALTER TABLE domains ADD COLUMN IF NOT EXISTS sending_ip_id uuid REFERENCES sending_ips(id);
CREATE INDEX IF NOT EXISTS domains_sending_ip ON domains (sending_ip_id) WHERE sending_ip_id IS NOT NULL;
