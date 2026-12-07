-- Automatic domain setup: what was detected when a domain was added (DNS host, registrar, mail provider) and how.
ALTER TABLE domains
  ADD COLUMN IF NOT EXISTS auto_setup jsonb,
  ADD COLUMN IF NOT EXISTS auto_setup_at timestamptz;
