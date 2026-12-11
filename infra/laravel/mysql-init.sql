-- Runs once when the MySQL volume is first created (docker-entrypoint-initdb.d). Test database for php artisan test.
CREATE DATABASE IF NOT EXISTS mailinfra_test;
GRANT ALL ON mailinfra_test.* TO 'mailinfra'@'%';
