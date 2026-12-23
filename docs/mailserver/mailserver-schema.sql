-- Virtual-user schema for the self-hosted Postfix + Dovecot mail server (provider kind: dovecot_sql).
-- Apply on the MAIL SERVER's database, not on the control-panel database.
-- The control panel writes here using a role that has only INSERT/SELECT/UPDATE on these two tables.

CREATE TABLE IF NOT EXISTS mail_domains (
  domain      text PRIMARY KEY,
  active      boolean NOT NULL DEFAULT true,
  created_at  timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS mail_users (
  email          text PRIMARY KEY,
  domain         text NOT NULL REFERENCES mail_domains(domain),
  password_hash  text NOT NULL,          -- '{BLF-CRYPT}$2y$12$...'
  quota_mb       int  NOT NULL DEFAULT 1024,
  active         boolean NOT NULL DEFAULT true,
  created_at     timestamptz NOT NULL DEFAULT now()
);

-- ---- Multi-IP sending: each domain sends from ONE fixed IP (its Postfix transport), set by the control panel. ----
-- NULL = the server's default IP. The transport names are defined on the mail server (SENDING_IPS env); a name
-- that is not defined there makes Postfix defer the mail rather than send it from another IP.
ALTER TABLE mail_domains ADD COLUMN IF NOT EXISTS transport text
  CHECK (transport IS NULL OR transport ~ '^[a-z][a-z0-9_-]{0,19}$');

-- ---- A small FIXED pool of sending IPs per domain (1 to 4 transports), set by the control panel. ----
-- Each mailbox always leaves through the same member of its domain's pool (a stable hash of the address); there is
-- no per-message rotation. Empty = use `transport` above (or the server's default IP).
ALTER TABLE mail_domains ADD COLUMN IF NOT EXISTS transports text[] NOT NULL DEFAULT '{}'
  CHECK (cardinality(transports) <= 4 AND array_to_string(transports, ',') ~ '^([a-z][a-z0-9_-]{0,19}(,[a-z][a-z0-9_-]{0,19})*)?$');

-- A paused transport (for example a blocklisted IP): Postfix defers the mail of the mailboxes that leave through
-- it. The mail is NOT sent from another IP. A row is flipped, never deleted (the provisioner has no DELETE).
CREATE TABLE IF NOT EXISTS mail_transport_state (
  transport   text PRIMARY KEY CHECK (transport ~ '^[a-z][a-z0-9_-]{0,19}$'),
  paused      boolean NOT NULL DEFAULT false,
  changed_at  timestamptz NOT NULL DEFAULT now()
);

-- ---- Aliases (forwarding), e.g. a customer's own postmaster@/abuse@. Without a row here, postmaster@ and abuse@
-- of every active domain go to the platform's POSTMASTER_ADDRESS (RFC 5321 §4.5.1, RFC 2142). ----
CREATE TABLE IF NOT EXISTS mail_aliases (
  source       text PRIMARY KEY,        -- full address: postmaster@example.com
  destination  text NOT NULL,           -- one address, or several separated by commas
  active       boolean NOT NULL DEFAULT true,
  created_at   timestamptz NOT NULL DEFAULT now()
);

-- ---- Daily sending limit per mailbox, enforced by the mail server at submission (infra/mailserver/daily-limit-policy). ----
-- The control panel writes the mailbox's daily limit here. NULL = the panel has not set one: the server counts the
-- mail but does not limit it (this is how rows created before this column behave). 0 = the mailbox may not send.
ALTER TABLE mail_users ADD COLUMN IF NOT EXISTS daily_limit int
  CHECK (daily_limit IS NULL OR daily_limit >= 0);

-- Recipients accepted from each mailbox per UTC day. Written only by the mail server's policy service
-- (one row per mailbox and day; yesterday's row is simply no longer read). Old rows can be deleted at any time.
CREATE TABLE IF NOT EXISTS mail_send_counters (
  email       text NOT NULL,
  day         date NOT NULL,
  sent        int  NOT NULL DEFAULT 0 CHECK (sent >= 0),
  updated_at  timestamptz NOT NULL DEFAULT now(),
  PRIMARY KEY (email, day)
);

-- Least-privilege role for the control panel:
-- CREATE ROLE mailinfra_provisioner LOGIN PASSWORD '...';
-- GRANT SELECT, INSERT, UPDATE ON mail_domains, mail_users, mail_aliases, mail_transport_state TO mailinfra_provisioner;
-- Both roles with their exact grants are in roles.sql. The MySQL form of this schema is mailserver-schema.mysql.sql.

-- ---- Dovecot (dovecot-sql.conf.ext) ----
-- driver = pgsql
-- connect = host=127.0.0.1 dbname=mailserver user=dovecot password=...
-- default_pass_scheme = BLF-CRYPT
-- password_query = SELECT email AS user, password_hash AS password FROM mail_users WHERE email = '%u' AND active
-- user_query = SELECT 'maildir:/var/vmail/%d/%n' AS mail, 5000 AS uid, 5000 AS gid, '*:storage=' || quota_mb || 'M' AS quota_rule FROM mail_users WHERE email = '%u' AND active

-- ---- Postfix (pgsql lookup tables) ----
-- virtual_mailbox_domains = pgsql:/etc/postfix/pgsql-domains.cf   -> SELECT 1 FROM mail_domains WHERE domain='%s' AND active
-- virtual_mailbox_maps    = pgsql:/etc/postfix/pgsql-users.cf     -> SELECT 1 FROM mail_users WHERE email='%s' AND active
-- smtpd_sasl_type = dovecot ; submission on 587 with smtpd_tls_security_level=encrypt and smtpd_sasl_auth_enable=yes
