-- MySQL 8.0.19+ / 8.4 form of mailserver-schema.sql (the mail server runs with MAILDB_DRIVER=mysql).
-- Apply on the MAIL SERVER's database, not on the control-panel database. Safe to run again.
-- Same tables, columns and meaning as the PostgreSQL schema. Differences that MySQL forces:
--   - text columns are VARCHAR with the utf8mb4_bin collation, so comparisons are case-sensitive as in PostgreSQL
--     (the panel and Postfix always use lower-case addresses);
--   - mail_domains.transports is a JSON array of names instead of text[].

CREATE TABLE IF NOT EXISTS mail_domains (
  domain      VARCHAR(253) NOT NULL,
  active      BOOLEAN NOT NULL DEFAULT TRUE,
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  -- Multi-IP sending: the first transport of the domain's pool (kept for the single-IP lookup). NULL = default IP.
  transport   VARCHAR(20) NULL,
  -- A small FIXED pool of sending IPs per domain (1 to 4 Postfix transports), set by the control panel.
  -- Each mailbox always leaves through the same member of its domain's pool (a stable hash of the address);
  -- there is no per-message rotation. Empty = use `transport` above (or the server's default IP).
  transports  JSON NOT NULL DEFAULT (JSON_ARRAY()),
  PRIMARY KEY (domain),
  CONSTRAINT mail_domains_transport_check CHECK (transport IS NULL OR REGEXP_LIKE(transport, '^[a-z][a-z0-9_-]{0,19}$', 'c')),
  CONSTRAINT mail_domains_transports_check CHECK (
    JSON_TYPE(transports) = 'ARRAY' AND JSON_LENGTH(transports) <= 4
    AND REGEXP_LIKE(CAST(transports AS CHAR), '^\\[("[a-z][a-z0-9_-]{0,19}"(, "[a-z][a-z0-9_-]{0,19}")*)?\\]$', 'c'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS mail_users (
  email          VARCHAR(320) NOT NULL,
  domain         VARCHAR(253) NOT NULL,
  password_hash  VARCHAR(255) NOT NULL,          -- '{BLF-CRYPT}$2y$12$...'
  quota_mb       INT NOT NULL DEFAULT 1024,
  active         BOOLEAN NOT NULL DEFAULT TRUE,
  created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  -- Daily sending limit, enforced by the mail server at submission (infra/mailserver/daily-limit-policy).
  -- NULL = the panel has not set one: the server counts the mail but does not limit it. 0 = may not send.
  daily_limit    INT NULL,
  PRIMARY KEY (email),
  KEY mail_users_domain (domain),
  CONSTRAINT mail_users_domain_fk FOREIGN KEY (domain) REFERENCES mail_domains (domain),
  CONSTRAINT mail_users_daily_limit_check CHECK (daily_limit IS NULL OR daily_limit >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- A paused transport (for example a blocklisted IP): Postfix defers the mail of the mailboxes that leave through
-- it. The mail is NOT sent from another IP. A row is flipped, never deleted (the provisioner has no DELETE).
CREATE TABLE IF NOT EXISTS mail_transport_state (
  transport   VARCHAR(20) NOT NULL,
  paused      BOOLEAN NOT NULL DEFAULT FALSE,
  changed_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (transport),
  CONSTRAINT mail_transport_state_check CHECK (REGEXP_LIKE(transport, '^[a-z][a-z0-9_-]{0,19}$', 'c'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Aliases (forwarding), e.g. a customer's own postmaster@/abuse@. Without a row here, postmaster@ and abuse@
-- of every active domain go to the platform's POSTMASTER_ADDRESS (RFC 5321 section 4.5.1, RFC 2142).
CREATE TABLE IF NOT EXISTS mail_aliases (
  source       VARCHAR(320) NOT NULL,     -- full address: postmaster@example.com
  destination  TEXT NOT NULL,             -- one address, or several separated by commas
  active       BOOLEAN NOT NULL DEFAULT TRUE,
  created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (source)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Recipients accepted from each mailbox per UTC day. Written only by the mail server's policy service
-- (one row per mailbox and day; yesterday's row is simply no longer read). Old rows can be deleted at any time.
CREATE TABLE IF NOT EXISTS mail_send_counters (
  email       VARCHAR(320) NOT NULL,
  day         DATE NOT NULL,
  sent        INT NOT NULL DEFAULT 0,
  updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (email, day),
  CONSTRAINT mail_send_counters_sent_check CHECK (sent >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- The two least-privilege users (mail server, control panel) are in roles.mysql.sql.
