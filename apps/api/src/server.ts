import { buildApp } from './app.js';
import { config } from './config.js';
import { migrate } from './db/migrate.js';
import { closePool } from './db/pool.js';
import { closeQueues } from './queue/queues.js';
import { parseKeyRing } from './lib/vault.js';

async function main() {
  // Fail fast on a missing or invalid encryption key rather than at the first credential write.
  parseKeyRing(config.CREDENTIAL_KEYS, config.CREDENTIAL_ACTIVE_KEY);
  await migrate((m) => console.log(`[migrate] ${m}`));
  const app = await buildApp();
  await app.listen({ port: config.PORT, host: '0.0.0.0' });
  const shutdown = async () => {
    await app.close();
    await closeQueues();
    await closePool();
    process.exit(0);
  };
  process.on('SIGINT', shutdown);
  process.on('SIGTERM', shutdown);
}

main().catch((e) => {
  console.error(e);
  process.exit(1);
});
