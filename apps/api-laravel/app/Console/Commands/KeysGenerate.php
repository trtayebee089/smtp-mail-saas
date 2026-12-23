<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Port of apps/api/src/cli/generate-key.ts. Prints a new 256-bit credential encryption key entry for
 * CREDENTIAL_KEYS ("<version>:<base64 key>"). Store it in your secrets manager.
 */
class KeysGenerate extends Command
{
    protected $signature = 'keys:generate {version? : Key version name (default: v<unix time>)}';

    protected $description = 'Print a new credential encryption key entry for CREDENTIAL_KEYS';

    public function handle(): int
    {
        $version = $this->argument('version') ?? 'v'.time();
        $this->line($version.':'.base64_encode(random_bytes(32)));

        return self::SUCCESS;
    }
}
