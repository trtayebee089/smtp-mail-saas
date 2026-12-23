-- Runs once when the MySQL volume is first created (docker-entrypoint-initdb.d). Test database for php artisan test.
CREATE DATABASE IF NOT EXISTS mailinfra_test;
GRANT ALL ON mailinfra_test.* TO 'mailinfra'@'%';
-- Extra test databases for parallel test runs (MI_TEST_DB, see apps/api-laravel/tests/bootstrap.php).
CREATE DATABASE IF NOT EXISTS mailinfra_w1_test;
GRANT ALL ON mailinfra_w1_test.* TO 'mailinfra'@'%';
CREATE DATABASE IF NOT EXISTS mailinfra_w2_test;
GRANT ALL ON mailinfra_w2_test.* TO 'mailinfra'@'%';
CREATE DATABASE IF NOT EXISTS mailinfra_w3_test;
GRANT ALL ON mailinfra_w3_test.* TO 'mailinfra'@'%';
CREATE DATABASE IF NOT EXISTS mailinfra_w4_test;
GRANT ALL ON mailinfra_w4_test.* TO 'mailinfra'@'%';
CREATE DATABASE IF NOT EXISTS mailinfra_w5_test;
GRANT ALL ON mailinfra_w5_test.* TO 'mailinfra'@'%';
CREATE DATABASE IF NOT EXISTS mailinfra_w6_test;
GRANT ALL ON mailinfra_w6_test.* TO 'mailinfra'@'%';
CREATE DATABASE IF NOT EXISTS mailinfra_w7_test;
GRANT ALL ON mailinfra_w7_test.* TO 'mailinfra'@'%';
CREATE DATABASE IF NOT EXISTS mailinfra_w8_test;
GRANT ALL ON mailinfra_w8_test.* TO 'mailinfra'@'%';
