-- MySQL form of roles.sql: least-privilege users for the mail-server database `mailserver`
-- (run once as root on the MAIL SERVER's MySQL, after mailserver-schema.mysql.sql).
-- Replace the passwords; store them only in the mail server's environment and in the panel's vault.
-- If your database has another name, replace `mailserver` below.

-- Postfix and Dovecot only ever read. The one thing the mail server writes is its own count of mail sent per
-- mailbox and day (the daily sending limit), so it may insert and update that single table and nothing else.
CREATE USER IF NOT EXISTS 'mail_reader'@'%' IDENTIFIED BY 'change-me-reader';
GRANT SELECT ON `mailserver`.mail_domains TO 'mail_reader'@'%';
GRANT SELECT ON `mailserver`.mail_users TO 'mail_reader'@'%';
GRANT SELECT ON `mailserver`.mail_aliases TO 'mail_reader'@'%';
GRANT SELECT ON `mailserver`.mail_transport_state TO 'mail_reader'@'%';
GRANT SELECT, INSERT, UPDATE ON `mailserver`.mail_send_counters TO 'mail_reader'@'%';

-- The control panel (dovecot_sql provider secret, a mysql:// URL) creates and updates mailboxes. No DELETE: the
-- panel never removes mailboxes; deactivation is `active = false`. It may read the send counters, never write them.
CREATE USER IF NOT EXISTS 'mailinfra_provisioner'@'%' IDENTIFIED BY 'change-me-provisioner';
GRANT SELECT, INSERT, UPDATE ON `mailserver`.mail_domains TO 'mailinfra_provisioner'@'%';
GRANT SELECT, INSERT, UPDATE ON `mailserver`.mail_users TO 'mailinfra_provisioner'@'%';
GRANT SELECT, INSERT, UPDATE ON `mailserver`.mail_aliases TO 'mailinfra_provisioner'@'%';
GRANT SELECT, INSERT, UPDATE ON `mailserver`.mail_transport_state TO 'mailinfra_provisioner'@'%';
GRANT SELECT ON `mailserver`.mail_send_counters TO 'mailinfra_provisioner'@'%';
