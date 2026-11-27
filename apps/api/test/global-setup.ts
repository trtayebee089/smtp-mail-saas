import pg from 'pg';

/** Resets the test database schema once per run. Refuses to run against anything not named *_test. */
export default async function setup() {
  const url = process.env.TEST_DATABASE_URL ?? 'postgres://mailinfra:mailinfra_dev@127.0.0.1:54329/mailinfra_test';
  if (!/_test(\?|$)/.test(url)) throw new Error(`Refusing to reset non-test database: ${url}`);
  const c = new pg.Client({ connectionString: url });
  await c.connect();
  await c.query('DROP SCHEMA public CASCADE; CREATE SCHEMA public;');
  // Scratch database for the dovecot_sql adapter test (it drops and recreates the mail tables).
  if (!(await c.query(`SELECT 1 FROM pg_database WHERE datname='mailserver_test'`)).rowCount) await c.query('CREATE DATABASE mailserver_test');
  await c.end();
}
