import crypto from 'node:crypto';

/** Prints a new 256-bit credential encryption key entry for CREDENTIAL_KEYS. Store it in your secrets manager. */
const version = process.argv[2] ?? `v${Math.floor(Date.now() / 1000)}`;
console.log(`${version}:${crypto.randomBytes(32).toString('base64')}`);
