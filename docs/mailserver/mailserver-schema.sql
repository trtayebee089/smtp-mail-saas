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

-- Least-privilege role for the control panel:
-- CREATE ROLE mailinfra_provisioner LOGIN PASSWORD '...';
-- GRANT SELECT, INSERT, UPDATE ON mail_domains, mail_users TO mailinfra_provisioner;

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
