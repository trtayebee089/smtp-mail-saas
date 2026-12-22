-- Least-privilege roles for the mail-server database (run once as a superuser on the MAIL SERVER's database).
-- Replace the passwords; store them only in the mail server's environment and in the panel's vault.

-- Postfix and Dovecot only ever read.
CREATE ROLE mail_reader LOGIN PASSWORD 'change-me-reader';
GRANT CONNECT ON DATABASE mailserver TO mail_reader;
GRANT USAGE ON SCHEMA public TO mail_reader;
GRANT SELECT ON mail_domains, mail_users, mail_aliases, mail_transport_state TO mail_reader;

-- The control panel (dovecot_sql provider secret) creates and updates mailboxes. No DELETE: the panel never
-- removes mailboxes; deactivation is `active = false`.
CREATE ROLE mailinfra_provisioner LOGIN PASSWORD 'change-me-provisioner';
GRANT CONNECT ON DATABASE mailserver TO mailinfra_provisioner;
GRANT USAGE ON SCHEMA public TO mailinfra_provisioner;
GRANT SELECT, INSERT, UPDATE ON mail_domains, mail_users, mail_aliases, mail_transport_state TO mailinfra_provisioner;
