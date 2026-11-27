-- Milestone 6: pilot readiness.
-- Warm-up = a gradual ramp of a mailbox's own daily limit for real, permission-based sending.
-- It is NOT an engagement/warm-up network: nothing here sends mail; it only changes daily_limit, and only while
-- the mailbox's measured bounce and complaint rates stay healthy.
ALTER TABLE mailboxes
  ADD COLUMN warmup_status        text NOT NULL DEFAULT 'none' CHECK (warmup_status IN ('none', 'ramping', 'held', 'complete', 'stopped')),
  ADD COLUMN warmup_increment     int CHECK (warmup_increment > 0),
  ADD COLUMN warmup_target        int CHECK (warmup_target > 0),
  ADD COLUMN warmup_every_days    int NOT NULL DEFAULT 1 CHECK (warmup_every_days BETWEEN 1 AND 30),
  ADD COLUMN warmup_started_at    timestamptz,
  ADD COLUMN warmup_last_step_date date,
  ADD COLUMN warmup_note          text;
CREATE INDEX mailboxes_warmup_idx ON mailboxes(warmup_status) WHERE warmup_status IN ('ramping', 'held');
