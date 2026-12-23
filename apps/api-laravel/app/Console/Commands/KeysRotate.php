<?php

namespace App\Console\Commands;

use App\Support\Vault;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Port of apps/api/src/cli/rotate-credentials.ts. Key rotation:
 *  1. Add a new key to CREDENTIAL_KEYS (keep the old one) and set CREDENTIAL_ACTIVE_KEY to the new version.
 *  2. Run this command. It re-encrypts every credential with the active key in one transaction.
 *  3. Remove the old key from CREDENTIAL_KEYS after verifying the app still decrypts.
 */
class KeysRotate extends Command
{
    protected $signature = 'keys:rotate';

    protected $description = 'Re-encrypt every stored credential with the active key (CREDENTIAL_ACTIVE_KEY)';

    public function handle(): int
    {
        try {
            $n = DB::transaction(fn () => Vault::fromConfig()->rekeyAll());
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->line("Re-encrypted $n credential(s) with the active key.");

        return self::SUCCESS;
    }
}
