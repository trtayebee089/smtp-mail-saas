-- Milestone 5: own mail server. Last deployment check per provider (open relay, TLS, AUTH, PTR).
ALTER TABLE providers ADD COLUMN server_check jsonb;
ALTER TABLE providers ADD COLUMN server_checked_at timestamptz;
