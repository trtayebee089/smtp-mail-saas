// Runs before every test file (before src/config.ts is imported).
process.env.NODE_ENV = 'test';
process.env.DATABASE_URL ??= 'postgres://mailinfra:mailinfra_dev@127.0.0.1:54329/mailinfra_test';
process.env.TEST_DATABASE_URL ??= 'postgres://mailinfra:mailinfra_dev@127.0.0.1:54329/mailinfra_test';
// Separate from mailserver_dev, which the dev mail-server container serves (the adapter test drops its tables).
process.env.MAILSERVER_TEST_DB_URL ??= 'postgres://mailinfra:mailinfra_dev@127.0.0.1:54329/mailserver_test';
// Separate Redis logical DB so tests never touch dev queues.
process.env.REDIS_URL = 'redis://127.0.0.1:63799/15';
// Fixed test-only keys (two versions so rotation can be tested).
process.env.CREDENTIAL_KEYS = `t1:${Buffer.alloc(32, 1).toString('base64')},t2:${Buffer.alloc(32, 2).toString('base64')}`;
process.env.CREDENTIAL_ACTIVE_KEY = 't1';
process.env.PROVISIONING_REQUIRED_DNS = 'mx,spf';
process.env.AUTHORIZED_TEST_RECIPIENTS = 'seed@test.example';
process.env.LOG_LEVEL = 'silent';
// Tests measure correctness, not provider pacing; the limiter itself is BullMQ's (configured in worker.ts).
process.env.PROVISIONING_RATE_PER_MINUTE = '100000';
process.env.UNSUBSCRIBE_SECRET = 'test-unsubscribe-secret-0123456789abcdef';
process.env.PUBLIC_BASE_URL = 'https://unsub.test.example';
process.env.SEND_MIN_INTERVAL_SECONDS = '0';
process.env.SEND_MAX_ATTEMPTS = '3';
process.env.MAILBOX_PAUSE_AFTER_REJECTIONS = '3';
