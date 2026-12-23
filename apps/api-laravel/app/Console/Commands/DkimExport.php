<?php

namespace App\Console\Commands;

use App\Services\Dkim;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Port of apps/api/src/cli/export-opendkim.ts. Writes OpenDKIM KeyTable, SigningTable and private keys for the own
 * MTA. Run ON the mail server host (or a secure deploy box) only: private keys leave the vault here and nowhere else.
 *   php artisan dkim:export --out=/etc/opendkim
 */
class DkimExport extends Command
{
    protected $signature = 'dkim:export {--out= : Directory to write KeyTable, SigningTable and keys/ into}';

    protected $description = 'Write the OpenDKIM KeyTable, SigningTable and private keys of all active DKIM keys';

    public function handle(): int
    {
        $out = (string) $this->option('out');
        if ($out === '') {
            $this->error('--out <directory> is required');

            return self::FAILURE;
        }
        $orgId = DB::table('organizations')->orderBy('created_at')->value('id');
        if (! $orgId) {
            $this->error('No organization exists yet');

            return self::FAILURE;
        }
        $r = Dkim::exportOpenDkim($orgId);
        $out = rtrim($out, '/\\');
        $this->mkdir($out);
        file_put_contents("$out/KeyTable", $r['keyTable']);
        file_put_contents("$out/SigningTable", $r['signingTable']);
        foreach ($r['files'] as $f) {
            $target = $out.'/'.str_replace('/etc/opendkim/', '', $f['path']);
            $this->mkdir(dirname($target));
            // Created empty with owner-only permissions first, so the key is never readable by others.
            touch($target);
            chmod($target, 0600);
            file_put_contents($target, $f['pem']);
        }
        $this->info('Wrote '.count($r['files'])." key(s) to $out. Set KeyTable/SigningTable paths in opendkim.conf and chown to the opendkim user.");

        return self::SUCCESS;
    }

    private function mkdir(string $dir): void
    {
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
    }
}
